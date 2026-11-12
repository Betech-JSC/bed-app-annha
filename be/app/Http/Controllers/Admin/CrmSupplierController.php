<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Constants\Permissions;
use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;

class CrmSupplierController extends Controller
{
    use CrmAuthorization;
    public function index(Request $request)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SUPPLIER_VIEW);

        // Self-heal: đồng bộ chi phí cho các phiếu vật tư còn thiếu và tính lại tài chính
        \App\Models\MaterialBill::whereNotNull('project_id')
            ->whereNotIn('id', \App\Models\Cost::whereNotNull('material_bill_id')->pluck('material_bill_id'))
            ->each(fn($b) => $b->syncToCost());

        Supplier::all()->each(function ($supplier) {
            $supplier->recalculateFinancials();
        });

        $query = Supplier::withCount(['contracts', 'acceptances'])->orderByDesc('created_at');

        // Filters
        if ($search = $request->get('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%")
                  ->orWhere('category', 'like', "%{$search}%")
                  ->orWhere('contact_person', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($status = $request->get('status')) {
            $query->where('status', $status);
        }

        if ($category = $request->get('category')) {
            $query->where('category', $category);
        }

        // Lọc theo trạng thái thanh toán (công nợ còn lại)
        if ($paymentStatus = $request->get('payment_status')) {
            if ($paymentStatus === 'unpaid') {
                $query->whereRaw('(COALESCE(total_debt, 0) - COALESCE(total_paid, 0)) > 0');
            } elseif ($paymentStatus === 'paid') {
                $query->whereRaw('(COALESCE(total_debt, 0) - COALESCE(total_paid, 0)) <= 0');
            }
        }

        $suppliers = $query->paginate(20)->withQueryString();

        // Stats
        $totalPayable = (float) (Supplier::sum('total_debt') ?: 0);
        $totalPaid = (float) (Supplier::sum('total_paid') ?: 0);
        $totalRemainingDebt = (float) Supplier::all()->sum(fn($s) => max(0, $s->total_debt - $s->total_paid));

        $stats = [
            'totalSuppliers' => Supplier::count(),
            'totalPayable' => $totalPayable,
            'totalDebt' => $totalPayable,
            'totalPaid' => $totalPaid,
            'remainingDebt' => $totalRemainingDebt,
            'activeSuppliers' => Supplier::where('status', 'active')->count(),
        ];

        // Categories for filter
        $categories = Supplier::whereNotNull('category')->distinct()->pluck('category');

        return Inertia::render('Crm/Suppliers/Index', [
            'suppliers' => $suppliers,
            'stats' => $stats,
            'categories' => $categories,
            'filters' => [
                'search' => $request->get('search', ''),
                'status' => $request->get('status', 'active'),
                'category' => $request->get('category', ''),
                'payment_status' => $request->get('payment_status', ''),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SUPPLIER_CREATE);
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'nullable|string|max:50|unique:suppliers,code',
            'category' => 'nullable|string|max:255',
            'contact_person' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string|max:500',
            'tax_code' => 'nullable|string|max:50',
            'bank_name' => 'nullable|string|max:255',
            'bank_account' => 'nullable|string|max:50',
            'bank_account_holder' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:1000',
            'status' => 'required|in:active,inactive',
        ]);

        // Auto-generate code if not provided
        if (empty($validated['code'])) {
            $lastSupplier = Supplier::where('code', 'like', 'NCC-%')->orderByRaw("CAST(SUBSTRING(code, 5) AS UNSIGNED) DESC")->first();
            $nextNumber = $lastSupplier ? ((int) substr($lastSupplier->code, 4)) + 1 : 1;
            $validated['code'] = 'NCC-' . str_pad($nextNumber, 3, '0', STR_PAD_LEFT);
        }

        Supplier::create([
            ...$validated,
            'uuid' => (string) Str::uuid(),
            'total_debt' => 0,
            'total_paid' => 0,
        ]);

        return redirect()->back()->with('success', 'Đã thêm nhà cung cấp.');
    }

    public function update(Request $request, $id)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SUPPLIER_UPDATE);
        $supplier = Supplier::findOrFail($id);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:50|unique:suppliers,code,' . $id,
            'category' => 'nullable|string|max:255',
            'contact_person' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string|max:500',
            'tax_code' => 'nullable|string|max:50',
            'bank_name' => 'nullable|string|max:255',
            'bank_account' => 'nullable|string|max:50',
            'bank_account_holder' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:1000',
            'status' => 'required|in:active,inactive',
        ]);

        $supplier->update($validated);

        return redirect()->back()->with('success', 'Đã cập nhật nhà cung cấp.');
    }

    public function destroy($id)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SUPPLIER_DELETE);
        $supplier = Supplier::findOrFail($id);

        // Optional: check if supplier has contracts/acceptances before deleting
        if ($supplier->contracts()->exists() || $supplier->acceptances()->exists()) {
            return redirect()->back()->with('error', 'Không thể xóa nhà cung cấp đã có hợp đồng hoặc nghiệm thu.');
        }

        $supplier->delete();

        return redirect()->back()->with('success', 'Đã xóa nhà cung cấp.');
    }

    /**
     * Get supplier payment history and project breakdown
     */
    public function history($id)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SUPPLIER_VIEW);

        $supplier = Supplier::findOrFail($id);

        // Tự động đồng bộ các phiếu vật tư của NCC chưa có bản ghi Cost
        \App\Models\MaterialBill::where('supplier_id', $id)
            ->whereNotNull('project_id')
            ->whereNotIn('id', \App\Models\Cost::whereNotNull('material_bill_id')->pluck('material_bill_id'))
            ->each(fn($b) => $b->syncToCost());

        $supplier->recalculateFinancials();

        // Fetch all valid debt/payment costs linked to this supplier
        $costs = \App\Models\Cost::where('supplier_id', $id)
            ->whereNotIn('status', ['draft', 'rejected', 'cancelled'])
            ->with(['project:id,name,code', 'creator:id,name', 'attachments'])
            ->orderByDesc('cost_date')
            ->orderByDesc('created_at')
            ->get();

        // Gộp thêm các phiếu vật tư nhập kho tổng (project_id = null) vào lịch sử chi trả
        $warehouseBills = \App\Models\MaterialBill::where('supplier_id', $id)
            ->whereNull('project_id')
            ->whereNotIn('status', ['draft', 'rejected', 'cancelled'])
            ->with(['creator:id,name', 'attachments'])
            ->get()
            ->map(function ($b) {
                // Tắt incrementing để Eloquent không ép kiểu khóa 'mb_...' thành số nguyên 0
                $c = new \App\Models\Cost();
                $c->incrementing = false;
                $c->forceFill([
                    'id' => 'mb_' . $b->id, 'material_bill_id' => $b->id, 'project_id' => null,
                    'name' => 'Phiếu vật tư kho #' . ($b->bill_number ?? $b->id), 'amount' => $b->total_amount,
                    'cost_date' => $b->bill_date, 'created_at' => $b->created_at, 'description' => $b->notes,
                    'status' => $b->status === 'pending_management' ? 'pending_management_approval' : ($b->status === 'pending_accountant' ? 'pending_accountant_approval' : $b->status),
                ]);
                return $c->setRelation('project', null)->setRelation('creator', $b->creator)
                    ->setRelation('attachments', $b->attachments)->setRelation('materialBill', $b);
            });
        $costs = $costs->concat($warehouseBills)->sortByDesc('cost_date')->values();

        // Project summary calculation (group costs per project)
        $projectGroups = $costs->groupBy(function ($cost) {
            return $cost->project ? $cost->project->name : 'Chi phí công ty';
        });

        $projectSummaries = [];
        foreach ($projectGroups as $projectName => $groupCosts) {
            $projectSummaries[] = [
                'project_name' => $projectName,
                'project_code' => $groupCosts->first()->project->code ?? 'COMPANY',
                'is_company' => !$groupCosts->first()->project_id,
                'count' => $groupCosts->count(),
                'total_amount' => (float) $groupCosts->sum('amount'),
                'approved_amount' => (float) $groupCosts->where('status', 'approved')->sum('amount'),
                'pending_amount' => (float) $groupCosts->whereIn('status', ['pending_management_approval', 'pending_accountant_approval', 'pending_management_revert'])->sum('amount'),
            ];
        }

        // Sort project summaries by total_amount DESC
        usort($projectSummaries, fn($a, $b) => $b['total_amount'] <=> $a['total_amount']);

        return response()->json([
            'supplier' => [
                'id' => $supplier->id,
                'name' => $supplier->name,
                'code' => $supplier->code,
                'phone' => $supplier->phone,
                'email' => $supplier->email,
                'contact_person' => $supplier->contact_person,
                'category' => $supplier->category,
                'address' => $supplier->address,
                'tax_code' => $supplier->tax_code,
                'bank_name' => $supplier->bank_name,
                'bank_account' => $supplier->bank_account,
                'bank_account_holder' => $supplier->bank_account_holder,
                'status' => $supplier->status,
                'description' => $supplier->description,
                'total_debt' => (float) $supplier->total_debt,
                'total_paid' => (float) $supplier->total_paid,
                'remaining_debt' => (float) $supplier->remaining_debt,
            ],
            'costs' => $costs->map(function ($c) {
                // Tạo URL điều hướng tới đúng phiếu chi tiết tại dự án hoặc chi phí công ty
                $navUrl = null;
                if ($c->material_bill_id && $c->project_id) {
                    $navUrl = "/projects/{$c->project_id}?tab=materials&type=material_bill&id={$c->material_bill_id}";
                } elseif ($c->material_bill_id) {
                    $navUrl = "/warehouse-inventory?tab=bills&id={$c->material_bill_id}";
                } elseif ($c->project_id) {
                    $navUrl = "/projects/{$c->project_id}?tab=costs&type=project_cost&id={$c->id}";
                } else {
                    $navUrl = "/finance/company-costs?id={$c->id}";
                }

                return [
                    'id' => $c->id,
                    'material_bill_id' => $c->material_bill_id,
                    'name' => $c->name,
                    'amount' => (float) $c->amount,
                    'cost_date' => $c->cost_date ? $c->cost_date->format('Y-m-d') : null,
                    'created_at' => $c->created_at ? $c->created_at->format('Y-m-d H:i:s') : null,
                    'status' => $c->status,
                    'description' => $c->description,
                    'expense_category' => $c->expense_category,
                    'navigation_url' => $navUrl,
                    'project' => $c->project ? [
                        'id' => $c->project->id,
                        'name' => $c->project->name,
                        'code' => $c->project->code,
                    ] : null,
                    'creator' => $c->creator ? [
                        'id' => $c->creator->id,
                        'name' => $c->creator->name,
                    ] : null,
                    'attachments' => $c->attachments->map(fn($a) => [
                        'id' => $a->id,
                        'original_name' => $a->original_name,
                        'file_name' => $a->file_name,
                        'file_url' => $a->file_url,
                        'file_size' => $a->file_size,
                        'mime_type' => $a->mime_type,
                        'type' => $a->type,
                        'description' => $a->description,
                    ]),
                ];
            }),
            'project_summaries' => $projectSummaries,
            'grand_total' => (float) $costs->sum('amount'),
            'grand_approved' => (float) $costs->where('status', 'approved')->sum('amount'),
        ]);
    }
}
