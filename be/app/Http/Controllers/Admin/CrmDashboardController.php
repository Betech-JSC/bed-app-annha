<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Constants\Permissions;
use App\Models\Project;
use App\Models\User;
use App\Models\Cost;
use App\Models\Equipment;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\Subcontractor;
use App\Models\SubcontractorPayment;
use App\Models\ProjectPayment;
use App\Models\Approval;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use App\Models\Supplier;
use App\Models\GlobalEquipment;
use App\Models\ConstructionLog;
use App\Services\CashflowAnalyticsService;
use App\Services\ProjectReportingService;

class CrmDashboardController extends Controller
{

    protected ProjectReportingService $reportingService;
    protected CashflowAnalyticsService $cashflowService;

    public function __construct(
        ProjectReportingService $reportingService,
        CashflowAnalyticsService $cashflowService
    ) {
        $this->reportingService = $reportingService;
        $this->cashflowService = $cashflowService;
    }

    public function index(Request $request)
    {
        $user = Auth::guard('admin')->user();
        if (!$user->hasPermission(Permissions::DASHBOARD_VIEW)) {
            return redirect('/projects');
        }

        $payload = $this->buildDashboardPayload($request, true);

        return Inertia::render('Crm/Dashboard/Index', $payload);
    }

    /**
     * Lightweight JSON endpoint for 30s auto-polling on /dashboard (and single-project Finance tab).
     */
    public function realtimeData(Request $request)
    {
        $user = Auth::guard('admin')->user();
        $projectId = $request->get('project_id', 'all');
        $isSingleProject = $projectId && $projectId !== 'all';

        $allowed = $user->hasPermission(Permissions::DASHBOARD_VIEW)
            || ($isSingleProject && (
                $user->hasPermission(Permissions::FINANCE_VIEW)
                || $user->hasPermission(Permissions::COST_VIEW)
                || $user->hasPermission(Permissions::REVENUE_VIEW)
                || $user->hasPermission(Permissions::PROJECT_VIEW)
            ));

        if (!$allowed) {
            return response()->json(['message' => 'Bạn không có quyền xem dữ liệu này.'], 403);
        }

        $payload = $this->buildDashboardPayload($request, false);
        $payload['updated_at'] = now()->toIso8601String();

        return response()->json($payload);
    }

    private function buildDashboardPayload(Request $request, bool $includeStaticLists = true): array
    {
        // ── Period Filter ──────────────────────────────────────
        $period = $request->get('period', 'month'); // month, quarter, year, custom
        $compare = $request->boolean('compare', false);
        $projectId = $request->get('project_id', 'all');
        $numericProjectId = ($projectId && $projectId !== 'all') ? (int) $projectId : null;

        $now = Carbon::now();
        [$periodStart, $periodEnd, $prevStart, $prevEnd] = $this->resolvePeriodRange($period, $now, $request);

        // ── Get centralized metrics from services ──────────────
        $metrics = $this->reportingService->getDashboardMetrics($projectId);
        $summary = $this->cashflowService->getFinancialSummary($numericProjectId);

        // ── Period-filtered stats ─────────────────────────────
        $periodStats = $this->getPeriodStats($periodStart, $periodEnd, $projectId);
        $prevStats = $compare ? $this->getPeriodStats($prevStart, $prevEnd, $projectId) : null;

        // ── Additional data points for CEO dashboard ──────────
        $pendingCostsQuery = Cost::whereIn('status', ['pending_management_approval', 'pending_accountant_approval']);
        if ($numericProjectId !== null) {
            $pendingCostsQuery->where('project_id', $numericProjectId);
        }
        $pendingCosts = (clone $pendingCostsQuery)->count();
        $pendingCostsAmount = (clone $pendingCostsQuery)->sum('amount');

        $equipmentQuery = Equipment::query();
        if ($numericProjectId !== null) {
            $equipmentQuery->where('project_id', $numericProjectId);
        }
        $totalEquipment = $equipmentQuery->count();
        $activeEquipment = (clone $equipmentQuery)->where('status', 'active')->count();

        $paidPayments = (float) $summary['paidPayments'];
        $totalApprovedCosts = (float) $summary['projectCosts'];
        $netCashFlow = (float) $summary['netCashFlow'];
        $liquidityRatio = $totalApprovedCosts > 0 ? (float) ($paidPayments / $totalApprovedCosts) : 0;

        $totalReceivables = (float) $summary['totalReceivables'];
        $totalSupplierDebt = (float) $summary['totalSupplierDebt'];
        $totalPayables = (float) $summary['totalPayables'];
        $expectedProfit = (float) $summary['expectedProfit'];
        $expectedProfitMargin = (float) $summary['expectedProfitMargin'];

        // Tồn quỹ tiền mặt thực tế từ sổ quỹ (Phiếu thu hoàn tất - Phiếu chi hoàn tất)
        $pettyCashQuery = \App\Models\PettyCashTransaction::where('status', 'completed');
        if ($numericProjectId !== null) {
            $pettyCashQuery->where('project_id', $numericProjectId);
        }
        $cashBalance = (float) ((clone $pettyCashQuery)->where('type', 'inflow')->sum('amount') ?: 0)
            - (float) ((clone $pettyCashQuery)->where('type', 'outflow')->sum('amount') ?: 0);

        // Gộp danh sách công nợ đối tác (NPP + Thầu phụ)
        $partnerDebts = collect($summary['supplierPayablesDetails'])
            ->concat($summary['subcontractorPayablesDetails'])
            ->sortByDesc('debt')
            ->take(8)
            ->values()
            ->toArray();

        // Project progress for active projects
        $projectProgress = $this->getActiveProjectProgress($projectId);

        // Pending costs list (top 5)
        $pendingCostsList = (clone $pendingCostsQuery)
            ->with(['project:id,name,code', 'creator:id,name', 'costGroup:id,name'])
            ->orderByDesc('amount')
            ->take(5)
            ->get()
            ->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'amount' => $c->amount,
                'status' => $c->status,
                'project' => $c->project?->name ?? 'Chi phí công ty',
                'project_id' => $c->project_id,
                'creator' => $c->creator?->name ?? '—',
                'group' => $c->costGroup?->name ?? '—',
                'created_at' => $c->created_at?->format('d/m/Y'),
            ]);

        // Monthly revenue vs cost comparison (stacked bar)
        $monthlyComparison = $this->getMonthlyRevenueVsCost(6, $projectId);

        // Actual Cash Flow Trend for 12 months
        $revenueChart = $this->getActualCashFlowTrend(12, $projectId);

        $periodCostGroups = $this->getCostGroupByPeriod($periodStart, $periodEnd, $projectId);

        // Biểu đồ 1 (Ảnh 2) & Biểu đồ 2 (Ảnh 3) từ CashflowAnalyticsService
        $projectCashflowDual = $this->cashflowService->getProjectCashflowDualChart($numericProjectId, 12);
        $perProjectOverview = $numericProjectId === null
            ? $this->cashflowService->getPerProjectOverviewChart(15)
            : ['projects' => [], 'totals' => ['collected' => 0.0, 'paid' => 0.0, 'payable' => 0.0, 'subcontractor_payable' => 0.0, 'supplier_payable' => 0.0]];

        $data = [
            'stats' => array_merge($metrics['stats'], [
                'unreadNotifications' => class_exists(Notification::class) ? Notification::where('status', 'unread')->count() : 0,
                'pendingCosts' => $pendingCosts,
                'pendingCostsAmount' => (float) $pendingCostsAmount,
                'totalEquipment' => $totalEquipment,
                'activeEquipment' => $activeEquipment,
                'paidPayments' => $paidPayments,
                'netCashFlow' => $netCashFlow,
                'companyNetCashFlow' => (float) $summary['companyNetCashFlow'],
                'totalCompanyActualOutflow' => (float) $summary['totalCompanyActualOutflow'],
                'operatingCosts' => (float) $summary['operatingCosts'],
                'payrollCosts' => (float) $summary['payrollCosts'],
                'assetPurchaseCosts' => (float) $summary['assetPurchaseCosts'],
                'warehouseInventoryCosts' => (float) $summary['warehouseInventoryCosts'],
                'warehouseBillsApproved' => (float) $summary['warehouseBillsApproved'],
                'liquidityRatio' => $liquidityRatio,
                'totalSupplierDebt' => $totalSupplierDebt,
                'totalReceivables' => $totalReceivables,
                'totalPayables' => $totalPayables,
                'cashBalance' => $cashBalance,
                'expectedProfit' => $expectedProfit,
                'expectedProfitMargin' => $expectedProfitMargin,
            ]),
            'charts' => array_merge($metrics['charts'], [
                'revenueChart' => $revenueChart,
                'costStatus' => $this->getCostStatusStats($projectId),
                'newProjects' => $this->getNewProjectsTrend(),
                'topProjectsCost' => $this->getTopProjectsByCost($projectId),
                'monthlyComparison' => $monthlyComparison,
                'periodCostGroups' => $periodCostGroups,
                'projectCashflowDual' => $projectCashflowDual,
                'perProjectOverview' => $perProjectOverview,
            ]),
            'periodStats' => $periodStats,
            'prevPeriodStats' => $prevStats,
            'projectProgress' => $projectProgress,
            'pendingCostsList' => $pendingCostsList,
            'subcontractorDebt' => $summary['subcontractorPayablesDetails'],
            'partnerDebts' => $partnerDebts,
            'filters' => [
                'period' => $period,
                'from' => $periodStart->format('Y-m-d'),
                'to' => $periodEnd->format('Y-m-d'),
                'compare' => $compare,
                'project_id' => $projectId,
                'periodLabel' => $this->getPeriodLabel($period, $periodStart, $periodEnd),
                'prevLabel' => $compare ? $this->getPeriodLabel($period, $prevStart, $prevEnd) : null,
            ],
        ];

        if ($includeStaticLists) {
            // Recent Projects
            $recentProjectsQuery = Project::with(['projectManager:id,name', 'contract:id,project_id,contract_value']);
            if ($numericProjectId !== null) {
                $recentProjectsQuery->where('id', $numericProjectId);
            }
            $data['recentProjects'] = $recentProjectsQuery->latest()
                ->take(6)
                ->get()
                ->map(fn ($p) => [
                    'id' => $p->id,
                    'name' => $p->name,
                    'code' => $p->code,
                    'status' => $p->status,
                    'manager' => $p->projectManager->name ?? '—',
                    'contract_value' => $p->contract->contract_value ?? 0,
                    'start_date' => $p->start_date?->format('d/m/Y'),
                    'end_date' => $p->end_date?->format('d/m/Y'),
                ]);

            // Project Dropdown List
            $data['projectsList'] = Project::orderBy('name')->get(['id', 'name', 'code']);

            // Recent Activities
            $data['recentActivities'] = $this->getRecentActivities($projectId);
        }

        return $data;
    }

    private function getCostGroupByPeriod(Carbon $start, Carbon $end, $projectId = null): array
    {
        $query = Cost::where('status', 'approved')
            ->whereBetween('cost_date', [$start, $end])
            ->whereNotNull('cost_group_id')
            ->select('cost_group_id', DB::raw('SUM(amount) as total'))
            ->groupBy('cost_group_id')
            ->orderByDesc('total')
            ->with('costGroup:id,name');

        if ($projectId && $projectId !== 'all') {
            $query->where('project_id', $projectId);
        } else {
            // Không bỏ sót chi phí công ty (project_id IS NULL) khi xem toàn công ty
            $query->where(fn ($q) => $q->whereNull('project_id')->orWhereHas('project', fn ($pq) => $pq->where('status', '!=', 'cancelled')));
        }

        $raw = $query->get();

        return [
            'labels' => $raw->pluck('costGroup.name')->filter()->values()->toArray(),
            'data' => $raw->pluck('total')->map(fn ($v) => (float) $v)->values()->toArray(),
        ];
    }

    // ══════════════════════════════════════════════════════════════
    // PERIOD RESOLUTION
    // ══════════════════════════════════════════════════════════════

    private function resolvePeriodRange(string $period, Carbon $now, Request $request): array
    {
        switch ($period) {
            case 'quarter':
                $start = $now->copy()->startOfQuarter();
                $end = $now->copy()->endOfQuarter();
                $prevStart = $start->copy()->subQuarter();
                $prevEnd = $end->copy()->subQuarter();
                break;
            case 'year':
                $start = $now->copy()->startOfYear();
                $end = $now->copy()->endOfYear();
                $prevStart = $start->copy()->subYear();
                $prevEnd = $end->copy()->subYear();
                break;
            case 'custom':
                $start = Carbon::parse($request->get('from', $now->copy()->startOfMonth()))->startOfDay();
                $end = Carbon::parse($request->get('to', $now))->endOfDay();
                $diff = max(0, $start->diffInDays($end));
                $prevStart = $start->copy()->subDays($diff + 1)->startOfDay();
                $prevEnd = $start->copy()->subDay()->endOfDay();
                break;
            default: // month
                $start = $now->copy()->startOfMonth();
                $end = $now->copy()->endOfMonth();
                $prevStart = $start->copy()->subMonth();
                $prevEnd = $end->copy()->subMonth();
                break;
        }
        return [$start, $end, $prevStart, $prevEnd];
    }

    private function getPeriodLabel(string $period, Carbon $start, Carbon $end): string
    {
        return match ($period) {
            'quarter' => 'Q' . $start->quarter . '/' . $start->year,
            'year' => 'Năm ' . $start->year,
            'custom' => $start->format('d/m/Y') . ' - ' . $end->format('d/m/Y'),
            default => 'T' . $start->format('m/Y'),
        };
    }

    // ══════════════════════════════════════════════════════════════
    // PERIOD-FILTERED STATS
    // ══════════════════════════════════════════════════════════════

    private function getPeriodStats(Carbon $start, Carbon $end, $projectId = null): array
    {
        $contractQuery = Contract::whereNotIn('status', ['rejected', 'cancelled']);
        $costQuery = Cost::where('status', 'approved')
            ->whereBetween('cost_date', [$start->toDateString(), $end->toDateString()]);
        $paymentQuery = ProjectPayment::whereIn('status', ['paid', 'confirmed'])
            ->whereBetween('paid_date', [$start->toDateString(), $end->toDateString()]);
        $confirmedAdditionalQuery = \App\Models\AdditionalCost::where('status', 'confirmed')
            ->whereBetween('paid_date', [$start->toDateString(), $end->toDateString()]);
        $projectQuery = Project::whereBetween('created_at', [$start, $end]);

        if ($projectId && $projectId !== 'all') {
            $contractQuery->where('project_id', $projectId);
            $costQuery->where('project_id', $projectId);
            $paymentQuery->where('project_id', $projectId);
            $confirmedAdditionalQuery->where('project_id', $projectId);
            $projectQuery->where('id', $projectId);
        } else {
            $contractQuery->whereHas('project', fn ($q) => $q->where('status', '!=', 'cancelled'));
            $costQuery->where(fn ($q) => $q->whereNull('project_id')->orWhereHas('project', fn ($pq) => $pq->where('status', '!=', 'cancelled')));
            $paymentQuery->whereHas('project', fn ($q) => $q->where('status', '!=', 'cancelled'));
            $confirmedAdditionalQuery->whereHas('project', fn ($q) => $q->where('status', '!=', 'cancelled'));
        }

        $additionalQuery = \App\Models\AdditionalCost::whereIn('status', ['approved', 'confirmed', 'customer_paid']);
        if ($projectId && $projectId !== 'all') {
            $additionalQuery->where('project_id', $projectId);
        } else {
            $additionalQuery->whereHas('project', fn ($q) => $q->where('status', '!=', 'cancelled'));
        }

        $revenue = ($contractQuery->sum('contract_value') ?: 0) + ($additionalQuery->sum('amount') ?: 0);
        $costs = (float) ($costQuery->sum('amount') ?: 0);
        $paidPayments = (float) ($paymentQuery->sum(DB::raw('COALESCE(NULLIF(actual_amount, 0), amount)')) ?: 0)
            + (float) ($confirmedAdditionalQuery->sum(DB::raw('COALESCE(NULLIF(actual_amount, 0), amount)')) ?: 0);
        $newProjects = $projectQuery->count();

        $completedQuery = Project::where('status', 'completed')
            ->whereBetween('updated_at', [$start, $end]);
        if ($projectId && $projectId !== 'all') {
            $completedQuery->where('id', $projectId);
        }
        $completedProjects = $completedQuery->count();

        return [
            'revenue' => (float) $revenue,
            'costs' => $costs,
            'profit' => (float) ($revenue - $costs),
            'profitMargin' => $revenue > 0 ? round(($revenue - $costs) / $revenue * 100, 1) : 0,
            'paidPayments' => $paidPayments,
            'netCashFlow' => (float) ($paidPayments - $costs),
            'newProjects' => $newProjects,
            'completedProjects' => $completedProjects,
        ];
    }

    // ══════════════════════════════════════════════════════════════
    // PAYABLES (CÔNG NỢ CÒN LẠI CHƯA THANH TOÁN: SỐ TẠO - SỐ ĐÃ TRẢ)
    // ══════════════════════════════════════════════════════════════

    private function getSupplierPayablesSummary($projectId = null): array
    {
        // Công nợ NPP = Tổng số tiền đã tạo (phiếu vật tư + nghiệm thu + chi phí) - Số đã thanh toán
        $excluded = ['draft', 'rejected', 'cancelled'];
        $scopeProject = fn($q) => ($projectId && $projectId !== 'all')
            ? $q->where('project_id', $projectId)
            : $q->where(fn($sq) => $sq->whereNull('project_id')->orWhereHas('project', fn($pq) => $pq->where('status', '!=', 'cancelled')));

        $bills = $scopeProject(\App\Models\MaterialBill::whereNotNull('supplier_id')->whereNotIn('status', $excluded))
            ->selectRaw('supplier_id, SUM(total_amount) as total')->groupBy('supplier_id')->pluck('total', 'supplier_id');
        $accepts = $scopeProject(\App\Models\SupplierAcceptance::whereNotNull('supplier_id')->whereNotIn('status', $excluded))
            ->selectRaw('supplier_id, SUM(accepted_amount) as total')->groupBy('supplier_id')->pluck('total', 'supplier_id');
        $costs = $scopeProject(Cost::whereNotNull('supplier_id')->whereNull('material_bill_id')->whereNotIn('status', $excluded))
            ->selectRaw('supplier_id, SUM(amount) as total')->groupBy('supplier_id')->pluck('total', 'supplier_id');

        $supplierIds = $bills->keys()->merge($accepts->keys())->merge($costs->keys())->unique();
        if ($supplierIds->isEmpty()) {
            return ['total' => 0.0, 'details' => []];
        }

        $paidBills = $scopeProject(\App\Models\MaterialBill::whereIn('supplier_id', $supplierIds)->where('status', 'approved'))
            ->selectRaw('supplier_id, SUM(total_amount) as total')->groupBy('supplier_id')->pluck('total', 'supplier_id');
        $paidCosts = $scopeProject(Cost::whereIn('supplier_id', $supplierIds)->whereNull('material_bill_id')->where('status', 'approved'))
            ->selectRaw('supplier_id, SUM(amount) as total')->groupBy('supplier_id')->pluck('total', 'supplier_id');
        $names = Supplier::whereIn('id', $supplierIds)->pluck('name', 'id');

        $details = $supplierIds->map(function ($id) use ($bills, $accepts, $costs, $paidBills, $paidCosts, $names) {
            $created = (float) ($bills[$id] ?? 0) + (float) ($accepts[$id] ?? 0) + (float) ($costs[$id] ?? 0);
            $paid = (float) ($paidBills[$id] ?? 0) + (float) ($paidCosts[$id] ?? 0);
            $totalQuote = max($created, $paid);
            $debt = max(0.0, $totalQuote - $paid);
            $name = $names[$id] ?? ('NCC #' . $id);
            return [
                'id' => 'ncc-' . $id, 'name' => mb_strlen($name) > 25 ? mb_substr($name, 0, 25) . '...' : $name,
                'type' => 'NCC', 'debt' => $debt, 'paid' => $paid, 'total_quote' => $totalQuote,
            ];
        })->filter(fn($item) => $item['debt'] > 0)->sortByDesc('debt')->values();

        return ['total' => (float) $details->sum('debt'), 'details' => $details->toArray()];
    }

    private function getSubcontractorDebtSummary($projectId = null): array
    {
        // Công nợ phải trả NTP = Giá trị HĐ/Quyết toán - Số đã thanh toán thực tế
        // Không tự động ghi đè total_quote khi chi vượt (để hiển thị công nợ âm ở màn NTP cho tới khi quyết toán)
        $query = Subcontractor::select('id', 'name', 'project_id', 'total_quote', 'total_paid')
            ->withSum(['payments as paid_sum' => fn($q) => $q->whereIn('status', ['paid', 'accountant_confirmed'])], 'amount');

        if ($projectId && $projectId !== 'all') {
            $query->where('project_id', $projectId);
        } else {
            $query->whereHas('project', fn($q) => $q->where('status', '!=', 'cancelled'));
        }

        $details = $query->get()->map(function ($s) {
            $quote = (float) $s->total_quote;
            $paid = (float) ($s->paid_sum ?? 0);
            $debt = max(0.0, $quote - $paid);
            return [
                'id' => 'ntp-' . $s->id,
                'name' => mb_strlen($s->name) > 25 ? mb_substr($s->name, 0, 25) . '...' : $s->name,
                'type' => 'NTP',
                'debt' => $debt,
                'paid' => $paid,
                'total_quote' => $quote,
            ];
        })->filter(fn($item) => $item['debt'] > 0)->sortByDesc('debt')->values();

        return ['total' => (float) $details->sum('debt'), 'details' => $details->toArray()];
    }

    // ══════════════════════════════════════════════════════════════
    // PROJECT PROGRESS
    // ══════════════════════════════════════════════════════════════

    private function getActiveProjectProgress($projectId = null): array
    {
        $query = Project::where('status', 'in_progress');
        if ($projectId && $projectId !== 'all') {
            $query->where('id', $projectId);
        }
        return $query->with([
                'progress:id,project_id,overall_percentage',
                'projectManager:id,name',
                'contract:id,project_id,contract_value'
            ])
            ->withSum(['costs' => fn($q) => $q->where('status', 'approved')], 'amount')
            ->take(8)
            ->get()
            ->map(function ($p) {
                $progress = (float) ($p->progress->overall_percentage ?? 0);
                $contractValue = (float) ($p->contract->contract_value ?? 0);
                $costSpent = (float) ($p->costs_sum_amount ?? 0);
                
                $costPercentage = $contractValue > 0 ? ($costSpent / $contractValue) * 100 : 0;
                
                $financialHealth = 'healthy';
                if ($costPercentage > $progress + 10) {
                    $financialHealth = 'danger';
                } elseif ($costPercentage > $progress) {
                    $financialHealth = 'warning';
                }

                return [
                    'id' => $p->id,
                    'name' => mb_strlen($p->name) > 28 ? mb_substr($p->name, 0, 28) . '...' : $p->name,
                    'code' => $p->code,
                    'progress' => $progress,
                    'cost_percentage' => round($costPercentage, 1),
                    'financial_health' => $financialHealth,
                    'manager' => $p->projectManager->name ?? '—',
                    'end_date' => $p->end_date?->format('d/m/Y'),
                    'is_overdue' => $p->end_date && $p->end_date->isPast(),
                ];
            })->toArray();
    }

    private function getActualCashFlowTrend(int $months = 12, $projectId = null): array
    {
        $now = Carbon::now();
        $labels = [];
        $revenue = [];
        $cost = [];
        $profit = [];

        $scopeProject = fn($q) => ($projectId && $projectId !== 'all')
            ? $q->where('project_id', $projectId)
            : $q->whereHas('project', fn($pq) => $pq->where('status', '!=', 'cancelled'));

        // Tính số dư dòng tiền ròng lũy kế trước kỳ 12 tháng để cộng dồn sang các tháng sau
        $firstMonthStart = $now->copy()->subMonths($months - 1)->startOfMonth();
        $openingRev = (float) ($scopeProject(ProjectPayment::whereIn('status', ['paid', 'confirmed']))
            ->where(fn($q) => $q->where('paid_date', '<', $firstMonthStart)->orWhereNull('paid_date'))
            ->sum(DB::raw('COALESCE(actual_amount, amount)')) ?: 0);
        $openingCost = (float) ($scopeProject(Cost::where('status', 'approved'))
            ->where(fn($q) => $q->where('cost_date', '<', $firstMonthStart)->orWhereNull('cost_date'))
            ->sum('amount') ?: 0);
        $runningNet = $openingRev - $openingCost;

        for ($i = $months - 1; $i >= 0; $i--) {
            $m = $now->copy()->subMonths($i);
            $labels[] = 'T' . $m->format('m/y');
            $monthStart = $m->copy()->startOfMonth();
            $monthEnd = $m->copy()->endOfMonth();

            $revVal = (float) ($scopeProject(ProjectPayment::whereIn('status', ['paid', 'confirmed'])
                ->whereBetween('paid_date', [$monthStart, $monthEnd]))
                ->sum(DB::raw('COALESCE(actual_amount, amount)')) ?: 0);
            $costVal = (float) ($scopeProject(Cost::where('status', 'approved')
                ->whereBetween('cost_date', [$monthStart, $monthEnd]))
                ->sum('amount') ?: 0);

            $runningNet += ($revVal - $costVal);
            $revenue[] = $revVal;
            $cost[] = $costVal;
            $profit[] = $runningNet; // Cộng dồn lũy kế riêng đường Dòng tiền ròng
        }

        return compact('labels', 'revenue', 'cost', 'profit');
    }

    // ══════════════════════════════════════════════════════════════
    // MONTHLY REVENUE VS COST (STACKED BAR)
    // ══════════════════════════════════════════════════════════════

    private function getMonthlyRevenueVsCost(int $months = 6, $projectId = null): array
    {
        $now = Carbon::now();
        $labels = [];
        $revenue = [];
        $cost = [];

        for ($i = $months - 1; $i >= 0; $i--) {
            $m = $now->copy()->subMonths($i);
            $labels[] = 'T' . $m->format('m');
            $monthStart = $m->copy()->startOfMonth();
            $monthEnd = $m->copy()->endOfMonth();

            $revenueQuery = ProjectPayment::whereIn('status', ['paid', 'confirmed'])
                ->whereBetween('paid_date', [$monthStart, $monthEnd]);
            
            $costQuery = Cost::where('status', 'approved')
                ->whereBetween('cost_date', [$monthStart, $monthEnd]);

            if ($projectId && $projectId !== 'all') {
                $revenueQuery->where('project_id', $projectId);
                $costQuery->where('project_id', $projectId);
            } else {
                $revenueQuery->whereHas('project', fn($q) => $q->where('status', '!=', 'cancelled'));
                $costQuery->whereHas('project', fn($q) => $q->where('status', '!=', 'cancelled'));
            }


            $revenue[] = (float) ($revenueQuery->sum('amount') ?: 0);
            $cost[] = (float) ($costQuery->sum('amount') ?: 0);
        }

        return compact('labels', 'revenue', 'cost');
    }

    // ══════════════════════════════════════════════════════════════
    // EXISTING HELPERS (kept)
    // ══════════════════════════════════════════════════════════════

    private function getCostStatusStats($projectId = null): array
    {
        $query = Cost::selectRaw('status, COUNT(*) as cnt');
        if ($projectId && $projectId !== 'all') {
            $query->where('project_id', $projectId);
        }
        $counts = $query->groupBy('status')->pluck('cnt', 'status')->toArray();
        $labels = [
            'draft' => 'Nháp',
            'pending_management_approval' => 'Chờ BĐH',
            'pending_accountant_approval' => 'Chờ KT',
            'approved' => 'Đã duyệt',
            'rejected' => 'Từ chối',
        ];
        $colors = [
            'draft' => '#9CA3AF',
            'pending_management_approval' => '#F59E0B',
            'pending_accountant_approval' => '#3B82F6',
            'approved' => '#10B981',
            'rejected' => '#EF4444',
        ];

        $chart = ['labels' => [], 'data' => [], 'colors' => []];
        foreach ($counts as $st => $cnt) {
            $chart['labels'][] = $labels[$st] ?? $st;
            $chart['data'][] = $cnt;
            $chart['colors'][] = $colors[$st] ?? '#9CA3AF';
        }
        return $chart;
    }

    private function getNewProjectsTrend(): array
    {
        $now = Carbon::now();
        $data = []; $labels = [];
        for ($i = 5; $i >= 0; $i--) {
            $m = $now->copy()->subMonths($i);
            $labels[] = 'T' . $m->format('m');
            $data[] = Project::whereBetween('created_at', [$m->copy()->startOfMonth(), $m->copy()->endOfMonth()])->count();
        }
        return ['labels' => $labels, 'data' => $data];
    }

    private function getTopProjectsByCost($projectId = null): array
    {
        $query = Project::select('id', 'name', 'code')
            ->withSum(['costs' => fn($q) => $q->where('status', 'approved')], 'amount');

        if ($projectId && $projectId !== 'all') {
            $query->where('id', $projectId);
        } else {
            $query->where('status', '!=', 'cancelled');
        }


        $top = $query->get()
            ->map(function ($p) {
                $p->costs_sum_amount = (float) ($p->costs_sum_amount ?? 0);
                return $p;
            })
            ->filter(fn($p) => $p->costs_sum_amount > 0)
            ->sortByDesc('costs_sum_amount')
            ->take(5);

        return [
            'labels' => $top->pluck('name')->map(fn($n) => mb_strlen($n) > 20 ? mb_substr($n, 0, 20) . '...' : $n)->toArray(),
            'data' => $top->pluck('costs_sum_amount')->toArray(),
        ];
    }

    /**
     * Get recent activities for CEO Activity Feed.
     */
    private function getRecentActivities($projectId = null): array
    {
        $activities = collect();

        // 1. Fetch recent costs
        $costsQuery = Cost::with(['project:id,name', 'creator:id,name'])->latest()->take(10);
        if ($projectId && $projectId !== 'all') {
            $costsQuery->where('project_id', $projectId);
        }
        $costs = $costsQuery->get();
        foreach ($costs as $c) {
            $statusStr = match($c->status) {
                'draft' => 'đã lưu nháp',
                'pending_management_approval' => 'đã gửi duyệt (chờ BĐH)',
                'pending_accountant_approval' => 'đã duyệt cấp BĐH (chờ Kế toán)',
                'approved' => 'đã được duyệt chi',
                'rejected' => 'bị từ chối duyệt chi',
                default => $c->status,
            };
            $userName = $c->creator?->name ?? 'Hệ thống';
            $projectName = $c->project?->name ? "Dự án: " . mb_substr($c->project->name, 0, 18) . "... • " : "";
            $costName = $c->name ? (mb_strlen($c->name) > 25 ? mb_substr($c->name, 0, 25) . '...' : $c->name) : 'Khoản chi';
            $activities->push([
                'type' => 'cost',
                'title' => "Khoản chi '" . $costName . "' " . $statusStr,
                'subtitle' => $projectName . "Số tiền: " . number_format($c->amount ?? 0) . " đ",
                'user' => $userName,
                'time' => $c->created_at,
                'avatar' => mb_substr($userName, 0, 1),
                'color' => '#1B4F72'
            ]);
        }

        // 2. Fetch recent project payments
        $paymentsQuery = ProjectPayment::where('status', 'paid')->with('project:id,name')->latest('paid_date')->take(10);
        if ($projectId && $projectId !== 'all') {
            $paymentsQuery->where('project_id', $projectId);
        }
        $payments = $paymentsQuery->get();
        foreach ($payments as $p) {
            $projectName = $p->project?->name ? "Dự án: " . mb_substr($p->project->name, 0, 18) . "... • " : "";
            $activities->push([
                'type' => 'payment',
                'title' => "Khách hàng thanh toán",
                'subtitle' => $projectName . "Số tiền: " . number_format($p->amount ?? 0) . " đ",
                'user' => 'Kế toán',
                'time' => $p->paid_date ? Carbon::parse($p->paid_date) : $p->updated_at,
                'avatar' => 'K',
                'color' => '#10B981'
            ]);
        }

        // 3. Fetch recent construction logs
        $logsQuery = ConstructionLog::with(['project:id,name', 'creator:id,name'])->latest('log_date')->take(10);
        if ($projectId && $projectId !== 'all') {
            $logsQuery->where('project_id', $projectId);
        }
        $logs = $logsQuery->get();
        foreach ($logs as $l) {
            $userName = $l->creator?->name ?? 'Giám sát';
            $projectName = $l->project?->name ? "Dự án: " . mb_substr($l->project->name, 0, 18) . "... • " : "";
            $activities->push([
                'type' => 'log',
                'title' => "Cập nhật nhật ký thi công",
                'subtitle' => $projectName . "Tiến độ đạt: {$l->completion_percentage}%",
                'user' => $userName,
                'time' => $l->log_date ? Carbon::parse($l->log_date) : $l->created_at,
                'avatar' => mb_substr($userName, 0, 1),
                'color' => '#F39C12'
            ]);
        }

        return $activities->sortByDesc('time')->take(10)->values()->map(function($act) {
            $act['time_label'] = Carbon::parse($act['time'])->diffForHumans();
            return $act;
        })->toArray();
    }

    /**
     * Global search API for the Spotlight search.
     */
    public function searchGlobal(Request $request)
    {
        $search = $request->get('q', '');
        
        if (strlen(trim($search)) < 2) {
            return response()->json([
                'success' => true,
                'results' => []
            ]);
        }

        $results = [];

        // 1. Projects
        $projects = Project::where('name', 'like', "%{$search}%")
            ->orWhere('code', 'like', "%{$search}%")
            ->limit(5)
            ->get(['id', 'name', 'code', 'status']);
        
        foreach ($projects as $project) {
            $results[] = [
                'id' => 'project-' . $project->id,
                'title' => $project->name,
                'subtitle' => 'Dự án • ' . $project->code,
                'url' => "/projects/{$project->id}",
                'type' => 'project',
                'status' => $project->status,
            ];
        }

        // 2. Employees (Users)
        $users = User::where(function($query) use ($search) {
                $query->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            })
            ->limit(5)
            ->get(['id', 'first_name', 'last_name', 'email', 'phone']);

        foreach ($users as $user) {
            $fullName = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));
            if (empty($fullName)) {
                $fullName = $user->email ?? 'N/A';
            }
            $results[] = [
                'id' => 'user-' . $user->id,
                'title' => $fullName,
                'subtitle' => 'Nhân viên • ' . ($user->email ?? $user->phone ?? ''),
                'url' => "/hr/employees/{$user->id}/detail",
                'type' => 'user',
            ];
        }

        // 3. Subcontractors
        $subcontractors = Subcontractor::where('name', 'like', "%{$search}%")
            ->orWhere('phone', 'like', "%{$search}%")
            ->limit(5)
            ->get(['id', 'name', 'phone']);

        foreach ($subcontractors as $sub) {
            $results[] = [
                'id' => 'subcontractor-' . $sub->id,
                'title' => $sub->name,
                'subtitle' => 'Nhà thầu phụ' . ($sub->phone ? ' • ' . $sub->phone : ''),
                'url' => "/subcontractors",
                'type' => 'subcontractor',
            ];
        }

        // 4. Suppliers
        $suppliers = Supplier::where('name', 'like', "%{$search}%")
            ->orWhere('phone', 'like', "%{$search}%")
            ->limit(5)
            ->get(['id', 'name', 'phone']);

        foreach ($suppliers as $sup) {
            $results[] = [
                'id' => 'supplier-' . $sup->id,
                'title' => $sup->name,
                'subtitle' => 'Nhà cung cấp' . ($sup->phone ? ' • ' . $sup->phone : ''),
                'url' => "/suppliers",
                'type' => 'supplier',
            ];
        }

        // 5. Global Equipment
        $equipments = GlobalEquipment::where('name', 'like', "%{$search}%")
            ->orWhere('code', 'like', "%{$search}%")
            ->limit(5)
            ->get(['id', 'name', 'code']);

        foreach ($equipments as $eq) {
            $results[] = [
                'id' => 'equipment-' . $eq->id,
                'title' => $eq->name,
                'subtitle' => 'Thiết bị mẫu • ' . $eq->code,
                'url' => "/equipment?tab=catalog",
                'type' => 'equipment',
            ];
        }

        return response()->json([
            'success' => true,
            'results' => $results
        ]);
    }
}
