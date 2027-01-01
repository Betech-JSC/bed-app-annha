<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Constants\Permissions;
use App\Models\Equipment;
use App\Models\AssetAssignment;
use App\Models\Contract;
use App\Models\Cost;
use App\Models\Project;
use App\Models\Shareholder;
use App\Models\User;
use App\Services\CashflowAnalyticsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;

class CrmOperationsController extends Controller
{
    use CrmAuthorization;

    protected CashflowAnalyticsService $cashflowService;

    public function __construct(CashflowAnalyticsService $cashflowService)
    {
        $this->cashflowService = $cashflowService;
    }

    // ================================================================
    // DASHBOARD — Tổng hợp dòng tiền (đồng bộ CashflowAnalyticsService — chỉ approved)
    // ================================================================
    public function index(Request $request)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::OPERATIONS_DASHBOARD_VIEW);

        $range = (string) $request->get('range', 'all');
        $includePayroll = $request->boolean('include_payroll', false);

        return Inertia::render('Crm/Operations/Index', $this->buildOperationsPayload($range, $includePayroll, true));
    }

    /**
     * Lightweight JSON endpoint for 30s auto-polling & range/toggle updates on /operations.
     */
    public function realtimeData(Request $request)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::OPERATIONS_DASHBOARD_VIEW);

        $range = (string) $request->get('range', 'all');
        $includePayroll = $request->boolean('include_payroll', false);

        $payload = $this->buildOperationsPayload($range, $includePayroll, false);
        $payload['updated_at'] = now()->toIso8601String();

        return response()->json($payload);
    }

    private function buildOperationsPayload(string $range = 'all', bool $includePayroll = false, bool $includeStaticLists = true): array
    {
        $summary = $this->cashflowService->getFinancialSummary(null);

        // Nguồn vốn (chỉ hiển thị KPI nguồn vốn, KHÔNG cộng vào dòng tiền thu KH)
        $totalCapital = (float) (Shareholder::active()->sum('contributed_amount') ?: 0);
        $shareholderCount = Shareholder::active()->count();

        // Doanh thu dự án
        $totalContractValue = (float) (Contract::whereNotIn('status', ['rejected', 'cancelled'])->sum('contract_value') ?: 0);
        $completedProjectsValue = (float) (Contract::whereNotIn('status', ['rejected', 'cancelled'])
            ->whereHas('project', fn ($q) => $q->where('status', 'completed'))
            ->sum('contract_value') ?: 0);

        // Chi phí phân tách chuẩn (CHỈ status = 'approved')
        $totalProjectCosts = (float) $summary['projectCosts'];
        $totalOperatingCosts = (float) $summary['operatingCosts'];
        $totalPayrollCosts = (float) $summary['payrollCosts'];
        $totalAssetPurchaseCosts = (float) $summary['assetPurchaseCosts'];
        $warehouseInventoryCosts = (float) $summary['warehouseInventoryCosts'];
        $costsByCategory = $this->cashflowService->getOperatingCostsByCategory();
        $operatingCategoryMeta = $this->cashflowService->getOperatingCategoryMeta();

        // Tài sản
        $totalAssetValue = (float) (Equipment::active()->sum('current_value') ?: 0);
        $assetCount = Equipment::active()->count();
        $totalDepreciation = (float) (Equipment::sum('accumulated_depreciation') ?: 0);

        // Monthly trend (6 months — chỉ approved, tách lương khỏi vận hành)
        $monthlyTrend = [];
        $now = Carbon::now();
        for ($i = 5; $i >= 0; $i--) {
            $month = $now->copy()->subMonths($i);
            $start = $month->copy()->startOfMonth()->toDateString();
            $end   = $month->copy()->endOfMonth()->toDateString();

            $monthlyTrend[] = [
                'month' => $month->format('m/Y'),
                'label' => 'T' . $month->format('m'),
                'project_costs' => (float) (Cost::whereNotNull('project_id')
                    ->where('status', 'approved')
                    ->whereBetween('cost_date', [$start, $end])
                    ->sum('amount') ?: 0),
                'operating_costs' => (float) (Cost::whereNull('project_id')
                    ->where('status', 'approved')
                    ->whereNull('payroll_id')
                    ->whereNull('equipment_purchase_id')
                    ->whereNull('equipment_id')
                    ->where(fn ($q) => $q->whereNull('expense_category')->orWhereNotIn('expense_category', ['payroll', 'capex']))
                    ->whereBetween('cost_date', [$start, $end])
                    ->sum('amount') ?: 0),
                'payroll_costs' => (float) (Cost::whereNull('project_id')
                    ->where('status', 'approved')
                    ->where(fn ($q) => $q->whereNotNull('payroll_id')->orWhere('expense_category', 'payroll'))
                    ->whereBetween('cost_date', [$start, $end])
                    ->sum('amount') ?: 0),
            ];
        }

        // Biểu đồ 3 (Ảnh 5) & Biểu đồ 4 (Ảnh 6)
        $operatingCostMonthly = $this->cashflowService->getMonthlyOperatingCostsChart($includePayroll, 12);
        $dailyNetCashflow = $this->cashflowService->getDailyNetCashflowChart($range);

        $data = [
            'stats' => [
                'totalCapital'            => $totalCapital,
                'shareholderCount'        => $shareholderCount,
                'totalContractValue'      => $totalContractValue,
                'validContractTotal'      => (float) $summary['validContractTotal'],
                'completedProjectsValue'  => $completedProjectsValue,
                'paidPayments'            => (float) $summary['paidPayments'],
                'totalReceivables'        => (float) $summary['totalReceivables'],
                'totalPayables'           => (float) $summary['totalPayables'],
                'expectedProfit'          => (float) $summary['expectedProfit'],
                'expectedProfitMargin'    => (float) $summary['expectedProfitMargin'],
                'totalProjectCosts'       => $totalProjectCosts,
                'totalOperatingCosts'     => $totalOperatingCosts,
                'payrollCosts'            => $totalPayrollCosts,
                'assetPurchaseCosts'      => $totalAssetPurchaseCosts,
                'warehouseInventoryCosts' => $warehouseInventoryCosts,
                'companyNetCashFlow'      => (float) $summary['companyNetCashFlow'],
                'totalAssetValue'         => $totalAssetValue,
                'assetCount'              => $assetCount,
                'totalDepreciation'       => $totalDepreciation,
                'costsByCategory'         => $costsByCategory,
            ],
            'monthlyTrend'          => $monthlyTrend,
            'operatingCostMonthly'  => $operatingCostMonthly,
            'dailyNetCashflow'      => $dailyNetCashflow,
            'operatingCategoryMeta' => $operatingCategoryMeta,
            'filters' => [
                'range' => in_array($range, ['1m', '3m', 'all'], true) ? $range : 'all',
                'include_payroll' => $includePayroll,
            ],
        ];

        if ($includeStaticLists) {
            // Shareholders
            $data['shareholders'] = Shareholder::active()
                ->orderByDesc('contributed_amount')
                ->get();

            // Tài sản summary
            $data['assetsByCategory'] = Equipment::active()
                ->selectRaw('category, COUNT(*) as cnt, SUM(current_value) as total_value')
                ->groupBy('category')
                ->get();

            $data['assetsByStatus'] = Equipment::selectRaw('status, COUNT(*) as cnt')
                ->groupBy('status')
                ->pluck('cnt', 'status')
                ->toArray();
        }

        return $data;
    }

    // ================================================================
    // SHAREHOLDERS — Quản lý nguồn vốn
    // ================================================================
    public function shareholders()
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SHAREHOLDER_VIEW);
        $shareholders = Shareholder::with(['creator:id,name', 'user:id,name'])
            ->orderByDesc('contributed_amount')
            ->get();

        $totalCapital = $shareholders->where('status', 'active')->sum('contributed_amount');

        // Fetch employees
        $employees = User::employees()
            ->orderBy('name')
            ->get(['id', 'name', 'phone', 'email']);

        // Fetch share issuances
        $shareIssuances = \App\Models\ShareIssuance::with('creator:id,name')
            ->orderByDesc('issue_date')
            ->orderByDesc('id')
            ->get();

        $totalShares = $shareIssuances->sum('shares_count');
        $sharePrice = $shareIssuances->first()?->share_price ?? 10000;

        return Inertia::render('Crm/Operations/Shareholders', [
            'shareholders'   => $shareholders,
            'totalCapital'   => $totalCapital,
            'employees'      => $employees,
            'shareIssuances' => $shareIssuances,
            'totalShares'    => $totalShares,
            'sharePrice'     => $sharePrice,
        ]);
    }

    public function storeShareholder(Request $request)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SHAREHOLDER_CREATE);
        $validated = $request->validate([
            'user_id'            => 'nullable|exists:users,id',
            'name'               => 'required|string|max:255',
            'phone'              => 'nullable|string|max:20',
            'email'              => 'nullable|email|max:255',
            'id_number'          => 'nullable|string|max:50',
            'shares_count'       => 'required|integer|min:0',
            'contributed_amount' => 'required|numeric|min:0',
            'share_percentage'   => 'required|numeric|min:0|max:100',
            'contribution_date'  => 'nullable|date',
            'notes'              => 'nullable|string',
        ]);

        $totalIssuedShares = \App\Models\ShareIssuance::sum('shares_count');
        $allocatedShares = Shareholder::active()->sum('shares_count');
        $newSharesCount = $validated['shares_count'];
        if ($allocatedShares + $newSharesCount > $totalIssuedShares) {
            return redirect()->back()->withErrors(['shares_count' => "Tổng số cổ phiếu phân bổ cho các cổ đông (" . number_format($allocatedShares + $newSharesCount) . ") không được vượt quá tổng số cổ phiếu phát hành của công ty (" . number_format($totalIssuedShares) . ")."]);
        }

        $validated['created_by'] = $user->id;

        Shareholder::create($validated);
        return redirect()->back()->with('success', 'Đã thêm cổ đông thành công.');
    }

    public function updateShareholder(Request $request, $id)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SHAREHOLDER_UPDATE);
        $shareholder = Shareholder::findOrFail($id);

        $validated = $request->validate([
            'user_id'            => 'nullable|exists:users,id',
            'name'               => 'required|string|max:255',
            'phone'              => 'nullable|string|max:20',
            'email'              => 'nullable|email|max:255',
            'id_number'          => 'nullable|string|max:50',
            'shares_count'       => 'required|integer|min:0',
            'contributed_amount' => 'required|numeric|min:0',
            'share_percentage'   => 'required|numeric|min:0|max:100',
            'contribution_date'  => 'nullable|date',
            'status'             => 'nullable|in:active,inactive',
            'notes'              => 'nullable|string',
        ]);

        $status = $validated['status'] ?? $shareholder->status;
        $totalIssuedShares = \App\Models\ShareIssuance::sum('shares_count');
        $allocatedShares = Shareholder::active()->where('id', '!=', $id)->sum('shares_count');
        $newSharesCount = $status === 'active' ? $validated['shares_count'] : 0;
        
        if ($allocatedShares + $newSharesCount > $totalIssuedShares) {
            return redirect()->back()->withErrors(['shares_count' => "Tổng số cổ phiếu phân bổ cho các cổ đông (" . number_format($allocatedShares + $newSharesCount) . ") không được vượt quá tổng số cổ phiếu phát hành của công ty (" . number_format($totalIssuedShares) . ")."]);
        }

        $shareholder->update($validated);
        return redirect()->back()->with('success', 'Đã cập nhật thông tin cổ đông.');
    }

    public function destroyShareholder($id)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SHAREHOLDER_DELETE);
        Shareholder::findOrFail($id)->delete();
        return redirect()->back()->with('success', 'Đã xóa cổ đông.');
    }

    public function storeShareIssuance(Request $request)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SHAREHOLDER_CREATE);

        $validated = $request->validate([
            'issue_date'   => 'required|date',
            'shares_count' => 'required|integer|min:1',
            'share_price'  => 'required|numeric|min:1',
            'description'  => 'nullable|string|max:255',
        ]);

        $validated['created_by'] = $user->id;

        \App\Models\ShareIssuance::create($validated);

        return redirect()->back()->with('success', 'Đã phát hành thêm cổ phiếu thành công.');
    }

    // ================================================================
    // COMPANY ASSETS — Quản lý tài sản
    // ================================================================
    public function assets(Request $request)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::COMPANY_ASSET_VIEW);
        $query = Equipment::with(['assignedTo:id,name', 'project:id,name', 'creator:id,name'])
            ->orderByDesc('created_at');

        if ($cat = $request->get('category')) {
            $query->where('category', $cat);
        }
        if ($status = $request->get('status')) {
            $query->where('status', $status);
        }
        if ($search = $request->get('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%")
                  ->orWhere('serial_number', 'like', "%{$search}%");
            });
        }

        $assets = $query->paginate(20)->withQueryString();

        // Stats
        $totalValue = Equipment::active()->sum('current_value');
        $totalPurchase = Equipment::active()->sum('purchase_price');
        $totalDepreciation = Equipment::sum('accumulated_depreciation');
        $counts = Equipment::selectRaw('status, COUNT(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status')
            ->toArray();

        $users = User::orderBy('name')->get(['id', 'name']);
        $projects = Project::orderBy('name')->get(['id', 'name']);

        return Inertia::render('Crm/Operations/Assets', [
            'assets' => $assets,
            'stats' => [
                'totalValue'        => $totalValue,
                'totalPurchase'     => $totalPurchase,
                'totalDepreciation' => $totalDepreciation,
                'counts'            => $counts,
            ],
            'users'    => $users,
            'projects' => $projects,
            'filters' => [
                'search'   => $request->get('search', ''),
                'category' => $request->get('category', ''),
                'status'   => $request->get('status', ''),
            ],
        ]);
    }

    public function storeAsset(Request $request)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::COMPANY_ASSET_CREATE);
        $validated = $request->validate([
            'name'                => 'required|string|max:255',
            'category'            => 'required|in:computer,machinery,vehicle,furniture,other',
            'purchase_price'      => 'required|numeric|min:0',
            'purchase_date'       => 'required|date',
            'useful_life_months'  => 'required|integer|min:1|max:600',
            'depreciation_method' => 'nullable|in:straight_line,declining_balance',
            'residual_value'      => 'nullable|numeric|min:0',
            'serial_number'       => 'nullable|string|max:100',
            'brand'               => 'nullable|string|max:100',
            'location'            => 'nullable|string|max:255',
            'description'         => 'nullable|string',
            'notes'               => 'nullable|string',
        ]);

        $validated['current_value'] = $validated['purchase_price'];
        $validated['depreciation_method'] = $validated['depreciation_method'] ?? 'straight_line';
        $validated['residual_value'] = $validated['residual_value'] ?? 0;
        $validated['type'] = 'owned';

        Equipment::create($validated);

        return redirect()->back()->with('success', 'Đã thêm tài sản thành công.');
    }

    public function updateAsset(Request $request, $id)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::COMPANY_ASSET_UPDATE);
        $asset = Equipment::findOrFail($id);

        $validated = $request->validate([
            'name'                => 'required|string|max:255',
            'category'            => 'required|in:computer,machinery,vehicle,furniture,other',
            'purchase_price'      => 'required|numeric|min:0',
            'purchase_date'       => 'required|date',
            'useful_life_months'  => 'required|integer|min:1|max:600',
            'residual_value'      => 'nullable|numeric|min:0',
            'serial_number'       => 'nullable|string|max:100',
            'brand'               => 'nullable|string|max:100',
            'location'            => 'nullable|string|max:255',
            'description'         => 'nullable|string',
            'notes'               => 'nullable|string',
        ]);

        $asset->update($validated);
        return redirect()->back()->with('success', 'Đã cập nhật tài sản.');
    }

    public function destroyAsset($id)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::COMPANY_ASSET_DELETE);
        Equipment::findOrFail($id)->delete();
        return redirect()->back()->with('success', 'Đã xóa tài sản.');
    }

    public function assignAsset(Request $request, $id)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::COMPANY_ASSET_ASSIGN);
        $asset = Equipment::findOrFail($id);

        $validated = $request->validate([
            'action'     => 'required|in:assign,return,transfer,repair,dispose',
            'user_id'    => 'nullable|exists:users,id',
            'project_id' => 'nullable|exists:projects,id',
            'location'   => 'nullable|string|max:255',
            'notes'      => 'nullable|string',
        ]);

        // Log assignment
        $asset->assignments()->create($validated);

        // Update asset status & assignment
        $statusMap = [
            'assign'   => 'in_use',
            'return'   => 'available',
            'transfer' => 'in_use',
            'repair'   => 'maintenance',
            'dispose'  => 'retired',
        ];

        $updateData = ['status' => $statusMap[$validated['action']]];

        if ($validated['action'] === 'return') {
            $updateData['assigned_to'] = null;
            $updateData['project_id'] = null;
            $updateData['location'] = $validated['location'] ?? 'Kho';
        } else {
            if (isset($validated['user_id'])) $updateData['assigned_to'] = $validated['user_id'];
            if (isset($validated['project_id'])) $updateData['project_id'] = $validated['project_id'];
            if (isset($validated['location'])) $updateData['location'] = $validated['location'];
        }

        $asset->update($updateData);

        return redirect()->back()->with('success', 'Đã cập nhật trạng thái tài sản.');
    }

    public function runDepreciation()
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::COMPANY_ASSET_DEPRECIATE);
        $assets = Equipment::active()
            ->where('current_value', '>', DB::raw('residual_value'))
            ->get();

        $count = 0;
        foreach ($assets as $asset) {
            if ($asset->runMonthlyDepreciation()) {
                $count++;
            }
        }

        return redirect()->back()->with('success', "Đã chạy khấu hao cho {$count} tài sản.");
    }
}
