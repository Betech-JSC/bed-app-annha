<?php

namespace App\Services;

use App\Models\MaterialBill;
use App\Models\MaterialBillItem;
use App\Models\Material;
use App\Models\Cost;
use App\Models\CostGroup;
use App\Models\Project;
use App\Models\Attachment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;

class MaterialBillService
{
    /**
     * Create or update a Material Bill with unified logic.
     */
    public function upsert(array $data, ?MaterialBill $bill = null, $user = null): MaterialBill
    {
        $rules = [
            'project_id'    => $bill ? 'sometimes|nullable|exists:projects,id' : 'nullable|exists:projects,id',
            'supplier_id'   => 'nullable|exists:suppliers,id',
            'bill_date'     => 'required|date',
            'cost_group_id' => 'nullable|exists:cost_groups,id',
            'notes'         => 'nullable|string',
            'items'         => 'required|array|min:1',
            'items.*.material_id' => 'required|exists:materials,id',
            'items.*.quantity'    => 'required|numeric|min:0.01',
            'items.*.unit_price'  => 'required|numeric|min:0',
            'items.*.notes'       => 'nullable|string',
            'attachment_ids'      => 'nullable|array',
        ];

        $validator = Validator::make($data, $rules);
        if ($validator->fails()) {
            throw new \Illuminate\Validation\ValidationException($validator);
        }

        return DB::transaction(function () use ($data, $bill, $user) {
            $projectId = $data['project_id'] ?? ($bill ? $bill->project_id : null);
            
            $costGroupId = $data['cost_group_id'] ?? null;
            if (!$costGroupId && !empty($data['items'])) {
                $firstMatId = $data['items'][0]['material_id'] ?? null;
                if ($firstMatId) {
                    $costGroupId = Material::where('id', $firstMatId)->value('cost_group_id');
                }
            }

            if (!$bill) {
                // Auto-generate bill number if not provided (matching CRM logic)
                $billNumber = $data['bill_number'] ?? $this->generateBillNumber($projectId);
                
                $bill = MaterialBill::create([
                    'project_id'    => $projectId,
                    'supplier_id'   => $data['supplier_id'] ?? null,
                    'bill_number'   => $billNumber,
                    'bill_date'     => $data['bill_date'],
                    'cost_group_id' => $costGroupId,
                    'total_amount'  => 0, // Calculated below
                    'notes'         => $data['notes'] ?? null,
                    'status'        => 'draft',
                    'created_by'    => $user ? $user->id : null,
                ]);
            } else {
                if (!in_array($bill->status, ['draft', 'rejected', 'pending_management', 'pending_management_approval', 'pending_accountant', 'pending_accountant_approval'])) {
                    throw new \Exception('Chỉ có thể chỉnh sửa phiếu vật tư ở trạng thái Nháp, Từ chối, hoặc đang chờ duyệt.');
                }
                $bill->update([
                    'supplier_id'   => $data['supplier_id'] ?? $bill->supplier_id,
                    'bill_date'     => $data['bill_date'] ?? $bill->bill_date,
                    'cost_group_id' => $costGroupId ?? $bill->cost_group_id,
                    'notes'         => $data['notes'] ?? $bill->notes,
                    'status'        => 'draft', // Reset to draft if was rejected
                ]);
            }

            // Sync items
            if (isset($data['items'])) {
                $bill->items()->delete();
                $totalAmount = 0;
                foreach ($data['items'] as $itemData) {
                    $totalPrice = $itemData['quantity'] * $itemData['unit_price'];
                    $totalAmount += $totalPrice;
                    MaterialBillItem::create([
                        'material_bill_id' => $bill->id,
                        'material_id'      => $itemData['material_id'],
                        'quantity'         => $itemData['quantity'],
                        'unit_price'       => $itemData['unit_price'],
                        'total_price'      => $totalPrice,
                        'notes'            => $itemData['notes'] ?? null,
                    ]);
                }
                $bill->update(['total_amount' => $totalAmount]);
            }

            // Ensure linked Cost record exists
            $this->ensureLinkedCost($bill, $user);

            // Handle attachment linkage
            if (isset($data['attachment_ids'])) {
                $attachmentIds = array_values(array_filter(array_map('intval', (array) $data['attachment_ids'])));

                // Unlink any attachments that were removed (preserve accountant proof attachments with description 'after')
                Attachment::where('attachable_type', MaterialBill::class)
                    ->where('attachable_id', $bill->id)
                    ->whereNotIn('id', $attachmentIds)
                    ->where(function ($q) {
                        $q->whereNull('description')->orWhere('description', '!=', 'after');
                    })
                    ->update([
                        'attachable_id'   => null,
                        'attachable_type' => null,
                    ]);

                if (!empty($attachmentIds)) {
                    Attachment::whereIn('id', $attachmentIds)->update([
                        'attachable_id'   => $bill->id,
                        'attachable_type' => MaterialBill::class,
                    ]);
                }
            }

            return $bill;
        });
    }

    /**
     * Submit for approval.
     */
    public function submit(MaterialBill $bill, $user): void
    {
        if (!in_array($bill->status, ['draft', 'rejected'])) {
            throw new \Exception('Trạng thái không hợp lệ để gửi duyệt.');
        }

        $bill->submitForManagementApproval();
        $this->ensureLinkedCost($bill, $user);
        $bill->notifyEvent('submitted', $user);
    }

    /**
     * Multilevel approval.
     */
    public function approve(MaterialBill $bill, $user, array $extraData = []): void
    {
        if ($bill->status === 'pending_management') {
            $bill->approveByManagement($user);
            $this->ensureLinkedCost($bill, $user);
            $bill->notifyEvent('approved_management', $user);
        } elseif ($bill->status === 'pending_accountant') {
            if ($bill->attachments()->count() === 0) {
                throw new \Exception('Bắt buộc phải có ít nhất một chứng từ trước khi Kế toán duyệt.');
            }

            $bill->approveByAccountant($user);
            $this->ensureLinkedCost($bill, $user);
            $bill->triggerApprovalSideEffects();
            $bill->notifyEvent('approved_accountant', $user);
        } else {
            throw new \Exception('Phiếu vật tư không ở trạng thái chờ duyệt.');
        }
    }

    /**
     * Reject.
     */
    public function reject(MaterialBill $bill, $user, string $reason): void
    {
        if (!in_array($bill->status, ['pending_management', 'pending_accountant'])) {
            throw new \Exception('Phiếu vật tư không ở trạng thái chờ duyệt.');
        }

        $bill->reject($user, $reason);
        $this->ensureLinkedCost($bill, $user);
        $bill->notifyEvent('rejected', $user, ['reason' => $reason]);
    }

    /**
     * Revert to Draft.
     */
    public function revertToDraft(MaterialBill $bill, $user): void
    {
        $status = $bill->status;
        $revertibleStatuses = ['pending_management', 'pending_accountant', 'approved', 'rejected'];
        if (!in_array($status, $revertibleStatuses)) {
            throw new \Exception('Trạng thái hiện tại không thể hoàn duyệt.');
        }

        $isSuperAdmin = $user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();

        DB::transaction(function () use ($bill, $status, $user, $isSuperAdmin) {
            if ($status === 'pending_management') {
                if (!$isSuperAdmin && (!$user || $bill->created_by !== $user->id)) {
                    throw new \Exception('Chỉ người tạo hoặc quản trị viên mới có thể hoàn duyệt phiếu vật tư ở trạng thái này.');
                }
                $bill->status = 'draft';
                $bill->management_approved_by = null;
                $bill->management_approved_at = null;
                $bill->accountant_approved_by = null;
                $bill->accountant_approved_at = null;
            } elseif ($status === 'pending_accountant') {
                if (!$isSuperAdmin && (!$user || !$user->can(\App\Constants\Permissions::MATERIAL_APPROVE_MANAGEMENT))) {
                    throw new \Exception('Chỉ Ban điều hành hoặc quản trị viên mới có thể hoàn duyệt phiếu vật tư ở trạng thái này.');
                }
                $bill->status = 'draft';
                $bill->management_approved_by = null;
                $bill->management_approved_at = null;
                $bill->accountant_approved_by = null;
                $bill->accountant_approved_at = null;
            } elseif ($status === 'approved') {
                if (!$isSuperAdmin && (!$user || !$user->can(\App\Constants\Permissions::MATERIAL_APPROVE_ACCOUNTANT))) {
                    throw new \Exception('Chỉ Kế toán hoặc quản trị viên mới có thể hoàn duyệt phiếu vật tư ở trạng thái này.');
                }
                $bill->status = 'pending_accountant';
                $bill->accountant_approved_by = null;
                $bill->accountant_approved_at = null;

                // Reverse supplier debt
                if ($bill->supplier) {
                    $bill->supplier->reverseDebt($bill->total_amount);
                }
            } elseif ($status === 'rejected') {
                if (!$isSuperAdmin && (!$user || (!$user->can(\App\Constants\Permissions::MATERIAL_REVERT) && $bill->created_by !== $user->id))) {
                    throw new \Exception('Bạn không có quyền hoàn duyệt phiếu vật tư ở trạng thái này.');
                }
                $bill->status = 'draft';
                $bill->management_approved_by = null;
                $bill->management_approved_at = null;
                $bill->accountant_approved_by = null;
                $bill->accountant_approved_at = null;
            }

            $bill->save();

            // Sync with linked Cost record
            $this->ensureLinkedCost($bill, $user);
            
            $bill->notifyEvent('reverted_to_draft', $user);
        });
    }

    /**
     * Delete.
     */
    public function delete(MaterialBill $bill): void
    {
        $user = auth('admin')->user();
        $isSuperAdmin = $user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();
        if (!$isSuperAdmin && !in_array($bill->status, ['draft'])) {
            throw new \Exception('Chỉ có thể xóa phiếu ở trạng thái Nháp.');
        }

        DB::transaction(function () use ($bill) {
            $bill->items()->delete();
            // Also delete linked Cost if matches
            Cost::where('material_bill_id', $bill->id)->delete();
            $bill->delete();
        });
    }

    /**
     * Generate bill number PVT-XXX or PVT-KHO-XXX.
     */
    protected function generateBillNumber(?string $projectId): string
    {
        if ($projectId) {
            $lastBill = MaterialBill::where('project_id', $projectId)->count();
            return 'PVT-' . str_pad($lastBill + 1, 3, '0', STR_PAD_LEFT);
        } else {
            $lastBill = MaterialBill::whereNull('project_id')->count();
            return 'PVT-KHO-' . str_pad($lastBill + 1, 3, '0', STR_PAD_LEFT);
        }
    }

    /**
     * Gom nhóm các vật tư trong phiếu theo Nhóm chi phí.
     */
    protected function groupBillItems(MaterialBill $bill): array
    {
        $bill->load(['items.material', 'supplier']);
        $groups = [];
        foreach ($bill->items as $item) {
            $groupId = $item->material?->cost_group_id ?? $bill->cost_group_id;
            $key = $groupId ? (string)$groupId : 'ungrouped';
            if (!isset($groups[$key])) {
                $groups[$key] = ['cost_group_id' => $groupId, 'amount' => 0];
            }
            $groups[$key]['amount'] += (float) $item->total_price;
        }
        return $groups;
    }

    /**
     * Tạo dữ liệu Cost cho từng nhóm chi phí bóc tách theo vật tư liên kết.
     */
    protected function buildCostPayload(MaterialBill $bill, array $groupInfo, string $billCode, string $supplier): array
    {
        $costGroupId = $groupInfo['cost_group_id'];
        $groupName = $costGroupId ? CostGroup::where('id', $costGroupId)->value('name') : 'Vật tư khác';
        $costName = "Phiếu vật liệu #{$billCode} - {$groupName}" . ($supplier ? " - {$supplier}" : '');

        return [
            'project_id'             => $bill->project_id,
            'cost_group_id'          => $costGroupId,
            'supplier_id'            => $bill->supplier_id,
            'category'               => 'construction_materials',
            'material_bill_id'       => $bill->id,
            'name'                   => $costName,
            'amount'                 => $groupInfo['amount'],
            'description'            => $bill->notes ?? "Từ phiếu vật tư {$billCode} ({$groupName})",
            'cost_date'              => $bill->bill_date,
            'status'                 => $this->mapStatusToCost($bill->status),
            'budget_item_id'         => $bill->budget_item_id,
            'management_approved_by' => $bill->management_approved_by,
            'management_approved_at' => $bill->management_approved_at,
            'accountant_approved_by' => $bill->accountant_approved_by,
            'accountant_approved_at' => $bill->accountant_approved_at,
            'rejected_reason'        => $bill->rejected_reason,
        ];
    }

    /**
     * Bóc tách và đồng bộ các bản ghi Cost tương ứng với các nhóm vật liệu trong phiếu.
     */
    public function ensureLinkedCost(MaterialBill $bill, $user = null): void
    {
        if (is_null($bill->project_id)) {
            Cost::where('material_bill_id', $bill->id)->delete();
            return;
        }

        $groups = $this->groupBillItems($bill);
        if (empty($groups)) {
            Cost::where('material_bill_id', $bill->id)->delete();
            return;
        }

        $existingCosts = Cost::where('material_bill_id', $bill->id)->get();
        $matchedCostIds = [];
        $supplierName = $bill->supplier ? $bill->supplier->name : '';
        $billCode = $bill->bill_number ?? $bill->id;

        foreach ($groups as $groupInfo) {
            $costGroupId = $groupInfo['cost_group_id'];
            $costData = $this->buildCostPayload($bill, $groupInfo, $billCode, $supplierName);

            $matchedCost = $existingCosts->first(fn($c) => !in_array($c->id, $matchedCostIds) && $c->cost_group_id == $costGroupId)
                ?: $existingCosts->first(fn($c) => !in_array($c->id, $matchedCostIds));

            if ($matchedCost) {
                $matchedCost->update($costData);
                $matchedCostIds[] = $matchedCost->id;
            } else {
                $costData['created_by'] = $bill->created_by ?? ($user ? $user->id : 1);
                $newCost = Cost::create($costData);
                $matchedCostIds[] = $newCost->id;
            }
        }

        $existingCosts->whereNotIn('id', $matchedCostIds)->each(fn($c) => $c->delete());
    }

    protected function mapStatusToCost(string $status): string
    {
        return match ($status) {
            'approved'           => 'approved',
            'pending_management' => 'pending_management_approval',
            'pending_accountant' => 'pending_accountant_approval',
            'rejected'           => 'rejected',
            default              => 'draft',
        };
    }
}
