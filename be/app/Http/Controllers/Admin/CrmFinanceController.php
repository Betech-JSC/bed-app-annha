<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Constants\Permissions;
use App\Models\Contract;
use App\Models\Cost;
use App\Models\CostGroup;
use App\Models\Project;
use App\Models\Supplier;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class CrmFinanceController extends Controller
{
    use CrmAuthorization;

    protected $financialService;
    protected $attachmentService;

    public function __construct(\App\Services\FinancialService $financialService, \App\Services\AttachmentService $attachmentService)
    {
        $this->financialService = $financialService;
        $this->attachmentService = $attachmentService;
    }
    public function index(Request $request)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::FINANCE_VIEW);
        // Summary stats (bao gồm cả phụ lục phát sinh hợp đồng đã duyệt)
        $totalContractValue = Contract::sum('contract_value')
            + \App\Models\AdditionalCost::whereIn('status', ['approved', 'confirmed', 'customer_paid'])->sum('amount');
        $totalCosts = Cost::sum('amount');
        $projectCount = Project::count();

        // Recent costs
        $recentCosts = Cost::with(['project:id,name,code', 'creator:id,name'])
            ->orderByDesc('created_at')
            ->paginate(20)
            ->withQueryString();

        // Contract summary by project
        $contracts = Contract::with('project:id,name,code')
            ->orderByDesc('created_at')
            ->get();

        return Inertia::render('Crm/Finance/Index', [
            'stats' => [
                'total_contract_value' => $totalContractValue,
                'total_costs' => $totalCosts,
                'profit' => $totalContractValue - $totalCosts,
                'project_count' => $projectCount,
            ],
            'recentCosts' => $recentCosts,
            'contracts' => $contracts,
        ]);
    }

    /**
     * Company Costs — Chi phí công ty (không thuộc dự án nào)
     */
    public function companyCosts(Request $request)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::COMPANY_COST_VIEW);
        $query = Cost::companyCosts()
            ->with(['creator:id,name', 'managementApprover:id,name', 'accountantApprover:id,name', 'costGroup:id,name', 'supplier:id,name', 'attachments'])
            ->orderByDesc('cost_date');

        // Filter by status
        if ($status = $request->get('status')) {
            $query->where('status', $status);
        }

        // Filter by expense_category
        if ($expenseCategory = $request->get('expense_category')) {
            $query->where('expense_category', $expenseCategory);
        }

        // Filter by date range
        if ($startDate = $request->get('start_date')) {
            $query->whereDate('cost_date', '>=', $startDate);
        }
        if ($endDate = $request->get('end_date')) {
            $query->whereDate('cost_date', '<=', $endDate);
        }

        // Search
        if ($search = $request->get('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $costs = $query->paginate(20)->withQueryString();

        // Stats: Total amount includes all costs (approved + unapproved)
        $totalAmount = Cost::companyCosts()->sum('amount') ?: 0;
        $approvedAmount = Cost::companyCosts()->approved()->sum('amount') ?: 0;
        $pendingCount = Cost::companyCosts()->pending()->count();
        $draftCount = Cost::companyCosts()->draft()->count();
        $rejectedCount = Cost::companyCosts()->where('status', 'rejected')->count();
        $totalCount = Cost::companyCosts()->count();

        // Chart: Monthly Company Costs (6 months)
        $monthlyCosts = [];
        $monthLabels = [];
        $now = Carbon::now();
        for ($i = 5; $i >= 0; $i--) {
            $month = $now->copy()->subMonths($i);
            $monthLabels[] = 'T' . $month->format('m');
            $monthlyCosts[] = Cost::companyCosts()
                ->approved()
                ->whereBetween('cost_date', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()])
                ->sum('amount') ?: 0;
        }

        // Chart: By Expense Category
        $byExpenseCategory = Cost::companyCosts()
            ->approved()
            ->whereNotNull('expense_category')
            ->selectRaw('expense_category, SUM(amount) as total')
            ->groupBy('expense_category')
            ->orderByDesc('total')
            ->get();
        
        $expenseCategoryLabels = [
            'capex' => 'CAPEX',
            'opex' => 'OPEX',
            'payroll' => 'Lương',
        ];

        // Chart: By Status
        $byStatus = Cost::companyCosts()
            ->selectRaw('status, COUNT(*) as cnt, SUM(amount) as total')
            ->groupBy('status')
            ->get();

        $statusLabels = [
            'draft' => 'Nháp',
            'pending_management_approval' => 'Chờ BĐH',
            'pending_management_revert' => 'Chờ BĐH duyệt hiệu chỉnh',
            'pending_accountant_approval' => 'Chờ KT',
            'approved' => 'Đã duyệt',
            'rejected' => 'Từ chối',
        ];

        $statusColors = [
            'draft' => '#9CA3AF',
            'pending_management_approval' => '#F59E0B',
            'pending_management_revert' => '#D97706',
            'pending_accountant_approval' => '#3B82F6',
            'approved' => '#10B981',
            'rejected' => '#EF4444',
        ];



        // Suppliers for form
        $suppliers = Supplier::orderBy('name')->get(['id', 'name']);
        
        // Active cost groups for company costs (ordered with type)
        $costGroups = CostGroup::active()->ordered()->get(['id', 'name', 'type', 'expense_category']);

        $selectedCost = null;
        if ($id = $request->get('id')) {
            $selectedCost = Cost::companyCosts()
                ->with(['creator:id,name', 'managementApprover:id,name', 'accountantApprover:id,name', 'costGroup:id,name', 'supplier:id,name', 'attachments'])
                ->find($id);
        }

        return Inertia::render('Crm/Finance/CompanyCosts', [
            'costs' => $costs,
            'selectedCost' => $selectedCost,
            'costGroups' => $costGroups,
            'stats' => [
                'totalAmount' => $totalAmount,
                'approvedAmount' => $approvedAmount,
                'pendingCount' => $pendingCount,
                'draftCount' => $draftCount,
                'rejectedCount' => $rejectedCount,
                'totalCount' => $totalCount,
            ],
            'charts' => [
                'monthly' => [
                    'labels' => $monthLabels,
                    'data' => $monthlyCosts,
                ],
                'byGroup' => [
                    'labels' => $byExpenseCategory->map(fn($g) => $expenseCategoryLabels[$g->expense_category] ?? 'Khác')->toArray(),
                    'data' => $byExpenseCategory->pluck('total')->toArray(),
                ],
                'byStatus' => [
                    'labels' => $byStatus->map(fn($s) => $statusLabels[$s->status] ?? $s->status)->toArray(),
                    'data' => $byStatus->pluck('cnt')->toArray(),
                    'amounts' => $byStatus->pluck('total')->toArray(),
                    'colors' => $byStatus->map(fn($s) => $statusColors[$s->status] ?? '#9CA3AF')->toArray(),
                ],
            ],
            'suppliers' => $suppliers,
            'filters' => [
                'search' => $request->get('search', ''),
                'status' => $request->get('status', ''),
                'expense_category' => $request->get('expense_category', ''),
                'start_date' => $request->get('start_date', ''),
                'end_date' => $request->get('end_date', ''),
            ],
        ]);
    }

    /**
     * Xuất Excel danh sách chi phí công ty đã duyệt
     */
    public function exportCompanyCosts(Request $request)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::COMPANY_COST_VIEW);

        $query = Cost::companyCosts()
            ->with(['creator:id,name', 'managementApprover:id,name', 'accountantApprover:id,name', 'costGroup:id,name', 'supplier:id,name'])
            ->orderByDesc('cost_date');

        if ($status = $request->get('status')) {
            $query->where('status', $status);
        } else {
            // Mặc định xuất các bill đã được BĐH hoặc Kế toán duyệt nếu không chỉ định
            $query->where(fn($q) => $q->whereNotNull('management_approved_at')->orWhereNotNull('accountant_approved_at')->orWhere('status', 'approved'));
        }

        if ($expenseCategory = $request->get('expense_category')) {
            $query->where('expense_category', $expenseCategory);
        }
        if ($startDate = $request->get('start_date')) {
            $query->whereDate('cost_date', '>=', $startDate);
        }
        if ($endDate = $request->get('end_date')) {
            $query->whereDate('cost_date', '<=', $endDate);
        }
        if ($search = $request->get('search')) {
            $query->where(fn($q) => $q->where('name', 'like', "%{$search}%")->orWhere('description', 'like', "%{$search}%"));
        }

        $costs = $query->get();
        $fileName = 'Chi_phi_cong_ty_' . now()->format('Ymd_His') . '.xlsx';
        return \Maatwebsite\Excel\Facades\Excel::download(new \App\Exports\CompanyCostsExport($costs), $fileName);
    }

    /**
     * Store company cost from CRM
     */
    public function storeCompanyCost(Request $request)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::COMPANY_COST_CREATE);
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0',
            'expense_category' => 'required|in:capex,opex,payroll',
            'cost_group_id' => 'nullable|exists:cost_groups,id',
            'cost_date' => 'required|date',
            'description' => 'nullable|string',
            'quantity' => 'nullable|numeric|min:0',
            'unit' => 'nullable|string|max:50',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'attachment_ids' => 'nullable|array',
            'attachment_ids.*' => 'exists:attachments,id',
            'files' => 'nullable|array',
            'files.*' => 'nullable|file|max:102400',
        ]);

        try {
            $validated['project_id'] = null; // Explicitly company cost
            $cost = $this->financialService->upsertCost($validated, null, $user);

            // Attach files uploaded directly via FormData
            $this->attachFilesToEntity($request, $cost, "company-costs/{$cost->id}", false);

            return redirect()->back()->with('success', 'Đã tạo chi phí công ty thành công.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * Update company cost
     */
    public function updateCompanyCost(Request $request, $id)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::COMPANY_COST_UPDATE);
        $cost = Cost::companyCosts()->findOrFail($id);

        $allowedStatuses = ['draft', 'rejected'];
        if ($user->hasPermission(Permissions::COMPANY_COST_APPROVE_MANAGEMENT)) $allowedStatuses[] = 'pending_management_approval';
        if ($user->hasPermission(Permissions::COMPANY_COST_APPROVE_ACCOUNTANT)) $allowedStatuses[] = 'pending_accountant_approval';

        if (!($user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) && !in_array($cost->status, $allowedStatuses)) {
            return redirect()->back()->with('error', 'Chỉ có thể chỉnh sửa chi phí công ty ở trạng thái nháp hoặc khi đang chờ bạn duyệt.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0',
            'expense_category' => 'required|in:capex,opex,payroll',
            'cost_group_id' => 'nullable|exists:cost_groups,id',
            'cost_date' => 'required|date',
            'description' => 'nullable|string',
            'quantity' => 'nullable|numeric|min:0',
            'unit' => 'nullable|string|max:50',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'attachment_ids' => 'nullable|array',
            'attachment_ids.*' => 'exists:attachments,id',
            'files' => 'nullable|array',
            'files.*' => 'nullable|file|max:102400',
            'deleted_attachment_ids' => 'nullable',
        ]);

        try {
            // Remove attachments if deleted
            $this->attachmentService->handleDeletedRequest($request, $cost);

            $validated['project_id'] = null; // Explicitly company cost
            $cost = $this->financialService->upsertCost($validated, $cost, $user);

            // Attach files uploaded directly via FormData
            $this->attachFilesToEntity($request, $cost, "company-costs/{$cost->id}", false);

            return redirect()->back()->with('success', 'Đã cập nhật chi phí công ty.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * Delete company cost
     */
    public function destroyCompanyCost($id)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::COMPANY_COST_DELETE);
        $cost = Cost::companyCosts()->findOrFail($id);

        if (!in_array($cost->status, ['draft', 'rejected', 'approved'])) {
            return redirect()->back()->with('error', 'Chỉ có thể xóa chi phí ở trạng thái nháp, bị từ chối hoặc đã duyệt.');
        }

        $cost->delete();

        return redirect()->back()->with('success', 'Đã xóa chi phí công ty.');
    }

    /**
     * Submit company cost for approval
     */
    public function submitCompanyCost(Request $request, $id)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::COMPANY_COST_SUBMIT);
        $cost = Cost::companyCosts()->findOrFail($id);

        try {
            // Handle file attachments if uploaded during submission
            if ($request->hasFile('files') || $request->filled('attachment_ids')) {
                if ($request->filled('attachment_ids')) {
                    $this->attachmentService->linkExistingAttachments($request->input('attachment_ids'), $cost);
                }
                $this->attachFilesToEntity($request, $cost, "company-costs/{$cost->id}", false);
                $cost->refresh();
            }

            $this->financialService->submitCost($cost, $user);
            return redirect()->back()->with('success', 'Đã gửi chi phí để ban điều hành duyệt.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * Revert company cost to draft (Hoàn duyệt)
     */
    public function revertCompanyCostToDraft(Request $request, $id)
    {
        $user = Auth::guard('admin')->user();
        $cost = Cost::companyCosts()->findOrFail($id);
        $isSuperAdmin = method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();

        $canRevert = $isSuperAdmin
            || $user->can(Permissions::COMPANY_COST_REVERT)
            || ($cost->created_by === $user->id && in_array($cost->status, ['pending_management_approval', 'rejected', 'approved']))
            || ($cost->status === 'approved' && $user->can(Permissions::COMPANY_COST_APPROVE_ACCOUNTANT))
            || (in_array($cost->status, ['pending_accountant_approval', 'pending_management_revert']) && $user->can(Permissions::COMPANY_COST_APPROVE_MANAGEMENT));

        if (!$canRevert) {
            return redirect()->back()->with('error', 'Bạn không có quyền hoàn duyệt chi phí này.');
        }

        try {
            $this->financialService->revertCostToDraft($cost, $user, $request->input('reason'));
            $msg = $cost->status === 'pending_management_revert'
                ? 'Đã gửi yêu cầu hiệu chỉnh chờ BĐH duyệt.'
                : 'Đã hoàn duyệt chi phí công ty.';
            return redirect()->back()->with('success', $msg);
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * Approve company cost (Management or Accountant)
     */
    public function approveCompanyCost(Request $request, $id)
    {
        $user = Auth::guard('admin')->user();
        $cost = Cost::companyCosts()->findOrFail($id);

        try {
            if (in_array($cost->status, ['pending_management_approval', 'pending_management_revert'])) {
                $this->crmRequire($user, Permissions::COMPANY_COST_APPROVE_MANAGEMENT);
                $this->financialService->approveCostByManagement($cost, $user);
            } elseif ($cost->status === 'pending_accountant_approval') {
                $this->crmRequire($user, Permissions::COMPANY_COST_APPROVE_ACCOUNTANT);
                // Mandatorily attach uploaded files to the Company Cost
                $request->merge(['description' => 'after']);
                $this->attachmentService->handleCrmUpload($request, $cost, "company-costs/{$cost->id}", false);
                $this->financialService->approveCostByAccountant($cost, [], $user);
            } else {
                throw new \Exception('Trạng thái không hợp lệ để duyệt.');
            }

            return redirect()->back()->with('success', 'Đã duyệt chi phí thành công.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * Reject company cost
     */
    public function rejectCompanyCost(Request $request, $id)
    {
        $user = Auth::guard('admin')->user();
        $cost = Cost::companyCosts()->findOrFail($id);
        $reason = $request->get('reason', 'Không có lý do');

        try {
            if (in_array($cost->status, ['pending_management_approval', 'pending_management_revert'])) {
                $this->crmRequire($user, Permissions::COMPANY_COST_APPROVE_MANAGEMENT);
            } elseif ($cost->status === 'pending_accountant_approval') {
                $this->crmRequire($user, Permissions::COMPANY_COST_APPROVE_ACCOUNTANT);
            } else {
                throw new \Exception('Trạng thái không hợp lệ để từ chối.');
            }

            $this->financialService->rejectCost($cost, $reason, $user);
            return redirect()->back()->with('success', 'Đã từ chối chi phí.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    private function attachFilesToEntity(Request $request, $entity, string $storagePath, bool $validate = true): int
    {
        return $this->attachmentService->handleCrmUpload($request, $entity, $storagePath, $validate);
    }
}
