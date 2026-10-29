<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Equipment;
use App\Models\GlobalEquipment;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\Supplier;
use App\Models\EquipmentPurchase;
use App\Models\EquipmentPurchaseItem;
use App\Constants\Permissions;
use App\Services\EquipmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class CrmEquipmentController extends Controller
{
    use CrmAuthorization;

    protected $equipmentService;
    protected $attachmentService;

    public function __construct(EquipmentService $equipmentService, \App\Services\AttachmentService $attachmentService)
    {
        $this->equipmentService = $equipmentService;
        $this->attachmentService = $attachmentService;
    }
    public function index(Request $request)
    {
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::EQUIPMENT_VIEW);

        $tab = $request->query('tab', 'approvals');
        $search = $request->query('search');
        $fromDate = $request->query('from_date');
        $toDate = $request->query('to_date');

        $applyDateFilter = function ($q) use ($fromDate, $toDate) {
            if ($fromDate) {
                $q->whereDate('created_at', '>=', $fromDate);
            }
            if ($toDate) {
                $q->whereDate('created_at', '<=', $toDate);
            }
        };

        if ($tab === 'catalog') {
            $query = GlobalEquipment::query();
            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%")
                        ->orWhere('brand', 'like', "%{$search}%")
                        ->orWhere('model', 'like', "%{$search}%");
                });
            }
            $applyDateFilter($query);
            $equipment = $query->orderByDesc('created_at')->paginate(20)->withQueryString();
        } elseif ($tab === 'usages') {
            $query = \App\Models\AssetUsage::with(['project:id,name', 'asset:id,name,code,purchase_price,unit', 'receiver:id,name', 'creator:id,name', 'attachments']);
            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->whereHas('asset', function ($aq) use ($search) {
                        $aq->where('name', 'like', "%{$search}%")
                            ->orWhere('code', 'like', "%{$search}%");
                    })->orWhereHas('project', function ($pq) use ($search) {
                        $pq->where('name', 'like', "%{$search}%");
                    })->orWhereHas('receiver', function ($uq) use ($search) {
                        $uq->where('name', 'like', "%{$search}%");
                    });
                });
            }
            if ($status = $request->query('status')) {
                $query->where('status', $status);
            } else {
                $query->whereIn('status', ['draft', 'pending_management', 'pending_accountant', 'pending_management_revert', 'in_use', 'pending_return', 'returned', 'rejected']);
            }
            $applyDateFilter($query);
            $equipment = $query->orderByDesc('created_at')->paginate(20)->withQueryString();
        } elseif ($tab === 'exports') {
            $query = Equipment::with(['creator:id,name', 'approver:id,name', 'confirmer:id,name', 'supplier:id,name', 'attachments'])
                ->whereNull('project_id')
                ->where('status', 'available');
            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%")
                        ->orWhere('serial_number', 'like', "%{$search}%");
                });
            }
            $applyDateFilter($query);
            $equipment = $query->orderByDesc('created_at')->paginate(20)->withQueryString();
        } elseif ($tab === 'activity_logs') {
            $query = \App\Models\ActivityLog::with('user:id,name,email,image as avatar');
            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('action', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhere('subject_type', 'like', "%{$search}%")
                        ->orWhereHas('user', function ($uq) use ($search) {
                            $uq->where('name', 'like', "%{$search}%");
                        });
                });
            }
            if ($status = $request->query('status')) {
                $query->where('action', $status);
            }
            $applyDateFilter($query);
            $equipment = $query->orderByDesc('created_at')->paginate(20)->withQueryString();
        } else {

            if ($tab === 'approvals') {
                $query = EquipmentPurchase::with(['creator:id,name', 'approver:id,name', 'confirmer:id,name', 'project:id,name', 'supplier:id,name,phone,bank_name,bank_account,bank_account_holder', 'items', 'attachments']);
                if ($search) {
                    $query->where(function ($q) use ($search) {
                        $q->where('notes', 'like', "%{$search}%")
                            ->orWhereHas('project', function ($pq) use ($search) {
                                $pq->where('name', 'like', "%{$search}%");
                            })
                            ->orWhereHas('items', function ($iq) use ($search) {
                                $iq->where('name', 'like', "%{$search}%")
                                    ->orWhere('code', 'like', "%{$search}%");
                            });
                    });
                }
                if ($status = $request->query('status')) {
                    $query->where('status', $status);
                } else {
                    $query->whereIn('status', ['draft', 'pending_management', 'pending_accountant', 'pending_management_revert', 'completed', 'rejected']);
                }
                $applyDateFilter($query);
                $equipment = $query->orderByDesc('created_at')->paginate(20)->withQueryString();
            } else { // tab === 'assets'
                $query = Equipment::with(['creator:id,name', 'approver:id,name', 'confirmer:id,name', 'supplier:id,name', 'attachments']);
                if ($search) {
                    $query->where(function ($q) use ($search) {
                        $q->where('name', 'like', "%{$search}%")
                            ->orWhere('code', 'like', "%{$search}%")
                            ->orWhere('serial_number', 'like', "%{$search}%");
                    });
                }
                if ($status = $request->query('status')) {
                    $query->where('status', $status);
                } else {
                    $query->whereIn('status', ['available', 'in_use', 'maintenance', 'retired']);
                }
                $applyDateFilter($query);
                $equipment = $query->orderByDesc('created_at')->paginate(20)->withQueryString();
            }
        }

        $stats = [
            'total'       => Equipment::count() + EquipmentPurchase::count(),
            'total_value' => (float) Equipment::sum('current_value'),
            'draft'       => EquipmentPurchase::where('status', 'draft')->count(),
            'pending'     => EquipmentPurchase::whereIn('status', ['pending_management', 'pending_accountant'])->count(),
            'available'   => Equipment::where('status', 'available')->count(),
            'in_use'      => Equipment::where('status', 'in_use')->count(),
            'maintenance' => Equipment::where('status', 'maintenance')->count(),
        ];

        // Retrieve all global equipments to show in the dropdown for creating new equipment purchases
        $globalEquipments = GlobalEquipment::orderBy('name')->get(['id', 'name', 'code', 'category', 'brand', 'model', 'unit', 'unit_price']);

        $projects = Project::orderBy('name')->get(['id', 'name', 'code']);
        $suppliers = Supplier::orderBy('name')->get(['id', 'name', 'phone', 'bank_name', 'bank_account', 'bank_account_holder']);
        $users = \App\Models\User::orderBy('name')->get(['id', 'name']);

        return Inertia::render('Crm/Equipment/Index', [
            'equipment' => $equipment,
            'stats'     => $stats,
            'globalEquipments' => $globalEquipments,
            'projects'  => $projects,
            'suppliers' => $suppliers,
            'users'     => $users,
            'filters'   => $request->only(['search', 'status', 'tab', 'from_date', 'to_date']),
        ]);
    }

    /**
     * Tạo phiếu mua thiết bị mới (draft status)
     */
    public function store(Request $request)
    {
        $user = auth('admin')->user();

        $request->validate([
            'project_id' => 'nullable|exists:projects,id',
            'supplier_id' => 'required|exists:suppliers,id',
            'purchase_date' => 'required|date',
            'expense_category' => 'required|string|in:capex,opex',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.name' => 'required|string|max:255',
            'items.*.code' => 'nullable|string|max:50',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'required|numeric|min:0',
        ]);

        $project = $request->project_id ? Project::find($request->project_id) : null;
        $this->crmRequire($user, Permissions::EQUIPMENT_CREATE, $project);

        try {
            $purchase = $this->equipmentService->upsertPurchase($request->all(), null, $user);

            // Handle file uploads
            if ($request->hasFile('attachments')) {
                foreach ($request->file('attachments') as $file) {
                    $originalName = $file->getClientOriginalName();
                    $fileSize = $file->getSize();
                    $exists = $purchase->attachments()
                        ->where('original_name', $originalName)
                        ->where('file_size', $fileSize)
                        ->exists();
                    if ($exists) continue;

                    $path = $file->store('equipment-purchase-attachments', 'public');
                    $purchase->attachments()->create([
                        'file_path'     => $path,
                        'file_name'     => $originalName,
                        'original_name' => $originalName,
                        'file_url'      => '/storage/' . $path,
                        'mime_type'     => $file->getClientMimeType(),
                        'file_size'     => $fileSize,
                        'type'          => $file->getClientOriginalExtension(),
                        'uploaded_by'   => $user->id ?? null,
                    ]);
                }
            }

            return back()->with('success', 'Đã tạo phiếu mua thiết bị (Nháp). Vui lòng gửi duyệt.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function update(Request $request, $id)
    {
        $user = auth('admin')->user();
        $tab = $request->query('tab', 'approvals');

        try {
            if ($tab === 'approvals') {
                $request->validate([
                    'project_id' => 'nullable|exists:projects,id',
                    'supplier_id' => 'required|exists:suppliers,id',
                    'purchase_date' => 'required|date',
                    'expense_category' => 'required|string|in:capex,opex',
                    'notes' => 'nullable|string',
                    'items' => 'required|array|min:1',
                    'items.*.name' => 'required|string|max:255',
                    'items.*.code' => 'nullable|string|max:50',
                    'items.*.quantity' => 'required|integer|min:1',
                    'items.*.unit_price' => 'required|numeric|min:0',
                ]);

                $purchase = EquipmentPurchase::findOrFail($id);
                $this->crmRequire($user, Permissions::EQUIPMENT_UPDATE, $purchase->project);
                $this->equipmentService->upsertPurchase($request->all(), $purchase, $user);

                // Handle file uploads (append)
                if ($request->hasFile('attachments')) {
                    foreach ($request->file('attachments') as $file) {
                        $originalName = $file->getClientOriginalName();
                        $fileSize = $file->getSize();
                        $exists = $purchase->attachments()
                            ->where('original_name', $originalName)
                            ->where('file_size', $fileSize)
                            ->exists();
                        if ($exists) continue;

                        $path = $file->store('equipment-purchase-attachments', 'public');
                        $purchase->attachments()->create([
                            'file_path'     => $path,
                            'file_name'     => $originalName,
                            'original_name' => $originalName,
                            'file_url'      => '/storage/' . $path,
                            'mime_type'     => $file->getClientMimeType(),
                            'file_size'     => $fileSize,
                            'type'          => $file->getClientOriginalExtension(),
                            'uploaded_by'   => $user->id ?? null,
                        ]);
                    }
                }
            } else {
                $eq = Equipment::findOrFail($id);
                $this->crmRequire($user, Permissions::EQUIPMENT_UPDATE, $eq->project);
                $this->equipmentService->upsert($request->all(), $eq, $user);

                // Handle file uploads
                if ($request->hasFile('attachments')) {
                    foreach ($request->file('attachments') as $file) {
                        $originalName = $file->getClientOriginalName();
                        $fileSize = $file->getSize();
                        $exists = $eq->attachments()
                            ->where('original_name', $originalName)
                            ->where('file_size', $fileSize)
                            ->exists();
                        if ($exists) continue;

                        $path = $file->store('equipment-attachments', 'public');
                        $eq->attachments()->create([
                            'file_path'     => $path,
                            'file_name'     => $originalName,
                            'original_name' => $originalName,
                            'file_url'      => '/storage/' . $path,
                            'mime_type'     => $file->getClientMimeType(),
                            'file_size'     => $fileSize,
                            'type'          => $file->getClientOriginalExtension(),
                            'uploaded_by'   => $user->id ?? null,
                        ]);
                    }
                }
            }

            return back()->with('success', 'Đã cập nhật thành công.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function destroy(Request $request, $id)
    {
        $user = auth('admin')->user();
        $tab = $request->query('tab', 'approvals');

        try {
            if ($tab === 'approvals') {
                $purchase = EquipmentPurchase::findOrFail($id);
                $this->crmRequire($user, Permissions::EQUIPMENT_DELETE, $purchase->project);
                
                $isSuperAdmin = $user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();
                if (!$isSuperAdmin && $purchase->status !== 'draft') {
                    throw new \Exception('Chỉ có thể xóa phiếu mua ở trạng thái Nháp.');
                }
                $purchase->items()->delete();
                $purchase->delete();
            } else {
                $eq = Equipment::findOrFail($id);
                $this->crmRequire($user, Permissions::EQUIPMENT_DELETE, $eq->project);
                $this->equipmentService->delete($eq);
            }
            return back()->with('success', 'Đã xóa thành công.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function destroyItem(Request $request, $id, $itemId)
    {
        $user = auth('admin')->user();
        try {
            $purchase = EquipmentPurchase::findOrFail($id);
            $this->crmRequire($user, Permissions::EQUIPMENT_DELETE, $purchase->project);
            
            $isSuperAdmin = $user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();
            if (!$isSuperAdmin && !in_array($purchase->status, ['draft', 'rejected'])) {
                throw new \Exception('Chỉ có thể xóa thiết bị của phiếu ở trạng thái Nháp hoặc Từ chối.');
            }
            
            if ($purchase->items()->count() <= 1) {
                throw new \Exception('Phiếu mua phải có ít nhất 1 thiết bị. Không thể xóa dòng cuối cùng.');
            }
            
            $item = $purchase->items()->findOrFail($itemId);
            $item->delete();
            
            $purchase->recalculateTotal();
            
            return back()->with('success', 'Đã xóa thiết bị khỏi phiếu mua.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    // ====================================================================
    // APPROVAL WORKFLOW: draft → pending_management → pending_accountant → completed
    // ====================================================================

    /**
     * Gửi duyệt (draft/rejected → pending_management)
     */
    public function submit($id)
    {
        $user = auth('admin')->user();
        $purchase = EquipmentPurchase::findOrFail($id);
        $this->crmRequire($user, Permissions::EQUIPMENT_CREATE, $purchase->project);

        if (!in_array($purchase->status, ['draft', 'rejected'])) {
            $msg = 'Chỉ có thể gửi duyệt khi ở trạng thái Nháp hoặc Từ chối.';
            return back()->with('error', $msg);
        }

        $purchase->update([
            'status'           => 'pending_management',
            'rejection_reason' => null,
        ]);

        return back()->with('success', 'Đã gửi duyệt phiếu mua thiết bị.');
    }

    public function approveManagement($id)
    {
        $user = auth('admin')->user();
        $purchase = EquipmentPurchase::findOrFail($id);

        $this->crmRequire($user, Permissions::COST_APPROVE_MANAGEMENT, $purchase->project);

        if (!in_array($purchase->status, ['pending_management', 'pending_management_revert'])) {
            return back()->with('error', 'Phiếu mua thiết bị không ở trạng thái chờ Ban điều hành duyệt.');
        }

        $wasRevert = $purchase->status === 'pending_management_revert';
        $this->equipmentService->approvePurchaseByManagement($purchase, $user);

        return back()->with('success', $wasRevert
            ? 'Ban điều hành đã duyệt hiệu chỉnh phiếu mua thiết bị về Nháp.'
            : 'Ban điều hành đã duyệt phiếu mua thiết bị.');
    }

    public function confirmAccountant(Request $request, $id)
    {
        $user = auth('admin')->user();
        $purchase = EquipmentPurchase::findOrFail($id);
        
        $this->crmRequire($user, Permissions::COST_APPROVE_ACCOUNTANT, $purchase->project);

        if ($purchase->status !== 'pending_accountant') {
            return back()->with('error', 'Phiếu mua thiết bị không ở trạng thái chờ Kế toán xác nhận.');
        }

        try {
            // Handle file uploads (must have files)
            if (!$request->hasFile('files') && $purchase->attachments()->count() === 0) {
                return back()->with('error', 'Bắt buộc phải có ít nhất một chứng từ trước khi Kế toán duyệt.');
            }

            DB::transaction(function () use ($request, $purchase, $user) {
                if ($request->hasFile('files')) {
                    foreach ($request->file('files') as $file) {
                        $originalName = $file->getClientOriginalName();
                        $fileSize = $file->getSize();

                        // Prevent duplicate attachment
                        $exists = $purchase->attachments()
                            ->where('original_name', $originalName)
                            ->where('file_size', $fileSize)
                            ->where('description', 'after')
                            ->exists();

                        if ($exists) continue;

                        $path = $file->store('equipment-purchase-attachments', 'public');
                        $purchase->attachments()->create([
                            'file_path'     => $path,
                            'file_name'     => $originalName,
                            'original_name' => $originalName,
                            'file_url'      => '/storage/' . $path,
                            'mime_type'     => $file->getClientMimeType(),
                            'file_size'     => $fileSize,
                            'description'   => 'after', // accountant proof
                            'type'          => $file->getClientOriginalExtension(),
                            'uploaded_by'   => $user->id ?? null,
                        ]);
                    }
                }

                $this->equipmentService->confirmPurchaseByAccountant($purchase, $user);
            });

            return back()->with('success', 'Kế toán xác nhận và nhập kho thiết bị thành công.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function reject(Request $request, $id)
    {
        $request->validate([
            'reason' => 'required|string|max:500',
        ]);

        $user = auth('admin')->user();
        $purchase = EquipmentPurchase::findOrFail($id);

        // Can reject if they can approve at current stage
        if (in_array($purchase->status, ['pending_management', 'pending_management_revert'])) {
            $this->crmRequire($user, Permissions::COST_APPROVE_MANAGEMENT, $purchase->project);
        } else {
            $this->crmRequire($user, Permissions::COST_APPROVE_ACCOUNTANT, $purchase->project);
        }

        $this->equipmentService->rejectPurchase($purchase, $request->reason, $user);

        return back()->with('success', 'Đã từ chối phiếu mua thiết bị.');
    }

    public function revertToDraft(Request $request, $id)
    {
        $user = auth('admin')->user();
        $purchase = EquipmentPurchase::findOrFail($id);

        $isSuperAdmin = $user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();
        $isCreator = $purchase->created_by === $user->id;
        if (!$isSuperAdmin && !$isCreator && !$user->can(Permissions::EQUIPMENT_REVERT) && !$user->can(Permissions::COST_APPROVE_ACCOUNTANT) && !$user->can(Permissions::COST_APPROVE_MANAGEMENT)) {
            $this->crmRequire($user, Permissions::EQUIPMENT_REVERT, $purchase->project);
        }

        $wasCompleted = $purchase->status === 'completed';
        $this->equipmentService->revertPurchaseToDraft($purchase, $user, $request->input('reason'));

        return back()->with('success', $wasCompleted
            ? 'Đã gửi yêu cầu xin hiệu chỉnh phiếu mua thiết bị đến Ban điều hành.'
            : 'Đã hoàn duyệt phiếu mua thiết bị về Nháp.');
    }

    public function export(Request $request, $id)
    {
        $user = auth('admin')->user();
        $equipment = Equipment::findOrFail($id);

        $this->crmRequire($user, Permissions::EQUIPMENT_UPDATE);

        // Tính số lượng khả dụng thực tế trong kho tổng
        $maxAvailable = $equipment->remaining_quantity;

        $request->validate([
            'project_id' => 'required|exists:projects,id',
            'quantity' => 'required|integer|min:1|max:' . $maxAvailable,
            'export_date' => 'required|date',
            'receiver_id' => 'required|exists:users,id',
            'notes' => 'nullable|string',
        ]);

        $targetProjectId = $request->project_id;
        $exportQuantity = $request->quantity;
        $exportDate = $request->export_date;
        $receiverId = $request->receiver_id;
        $notes = $request->notes;

        // Kiểm tra quyền tự động duyệt (Kế toán hoặc Super Admin)
        $hasAccountantPermission = $user && ($user->can(Permissions::COST_APPROVE_ACCOUNTANT) || (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()));
        $status = $hasAccountantPermission ? 'in_use' : 'pending_accountant';

        DB::transaction(function () use ($equipment, $targetProjectId, $exportQuantity, $exportDate, $receiverId, $notes, $status, $user) {
            // Tạo bản ghi phiếu mượn (AssetUsage)
            \App\Models\AssetUsage::create([
                'project_id' => $targetProjectId,
                'equipment_id' => $equipment->id,
                'quantity' => $exportQuantity,
                'receiver_id' => $receiverId,
                'received_date' => $exportDate,
                'notes' => $notes,
                'status' => $status,
                'created_by' => $user->id,
                'confirmed_by' => $status === 'in_use' ? $user->id : null,
                'confirmed_at' => $status === 'in_use' ? now() : null,
            ]);

            // Nếu tự động duyệt, cập nhật trạng thái thiết bị thành Đang sử dụng (nếu cũ là available)
            if ($status === 'in_use') {
                if ($equipment->status === 'available') {
                    $equipment->update(['status' => 'in_use']);
                }
            }
        });

        if ($status === 'in_use') {
            return back()->with('success', 'Điều chuyển thiết bị sang dự án thành công (Đã duyệt).');
        } else {
            return back()->with('success', 'Đã gửi yêu cầu điều chuyển thiết bị, chờ Kế toán xác nhận.');
        }
    }
}
