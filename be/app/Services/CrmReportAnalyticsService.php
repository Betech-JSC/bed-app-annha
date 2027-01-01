<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AdditionalCost;
use App\Models\Contract;
use App\Models\Cost;
use App\Models\Equipment;
use App\Models\Material;
use App\Models\MaterialBill;
use App\Models\MaterialBillItem;
use App\Models\MaterialInventory;
use App\Models\MaterialQuota;
use App\Models\MaterialTransaction;
use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectPayment;
use App\Models\Shareholder;
use App\Models\Subcontractor;
use App\Models\SubcontractorPayment;
use App\Models\Supplier;
use App\Models\SupplierAcceptance;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Strictly READ-ONLY analytics service for the 5 CRM Overview Reports:
 *  1. Báo cáo tổng quan dự án      (/reports/projects)
 *  2. Báo cáo tổng quan dòng tiền  (/reports/cashflow)
 *  3. Báo cáo tổng quan vật tư     (/reports/materials)
 *  4. Báo cáo tổng quan nhà thầu phụ (/reports/subcontractors)
 *  5. Báo cáo tổng quan nhà cung cấp (/reports/suppliers)
 *
 * Reuses CashflowAnalyticsService as Single Source of Truth (SSOT) and NEVER mutates DB state.
 */
class CrmReportAnalyticsService
{
    public function __construct(
        private readonly CashflowAnalyticsService $cashflowService
    ) {}

    // =========================================================================
    // 1. BÁO CÁO TỔNG QUAN DỰ ÁN (/reports/projects)
    // =========================================================================

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getProjectsOverviewReport(array $filters = []): array
    {
        $statusFilter = trim((string) ($filters['status'] ?? ''));
        $searchFilter = trim((string) ($filters['search'] ?? ''));
        $months = max(3, min(36, (int) ($filters['months'] ?? 12)));

        $summary = $this->cashflowService->getFinancialSummary(null);
        $projectCashflowDual = $this->cashflowService->getProjectCashflowDualChart(null, $months);
        $perProjectOverview = $this->cashflowService->getPerProjectOverviewChart(15);

        $allProjects = Project::query()
            ->with([
                'customer:id,name',
                'projectManager:id,name',
                'contract:id,project_id,contract_value,status',
                'progress:id,project_id,overall_percentage',
            ])
            ->orderByDesc('created_at')
            ->get();

        $projectIds = $allProjects->pluck('id')->all();

        // Pre-aggregate per-project financial metrics in bulk (zero N+1, strictly read-only)
        $additionalApprovedByProject = empty($projectIds) ? [] : AdditionalCost::query()
            ->whereIn('project_id', $projectIds)
            ->whereIn('status', ['approved', 'confirmed', 'customer_paid'])
            ->selectRaw('project_id, COALESCE(SUM(amount), 0) as total')
            ->groupBy('project_id')
            ->pluck('total', 'project_id')
            ->map(fn ($v) => (float) $v)
            ->all();

        $paymentsCollectedByProject = empty($projectIds) ? [] : ProjectPayment::query()
            ->whereIn('project_id', $projectIds)
            ->whereIn('status', ['paid', 'confirmed'])
            ->selectRaw('project_id, COALESCE(SUM(COALESCE(NULLIF(actual_amount, 0), amount)), 0) as total')
            ->groupBy('project_id')
            ->pluck('total', 'project_id')
            ->map(fn ($v) => (float) $v)
            ->all();

        $additionalCollectedByProject = empty($projectIds) ? [] : AdditionalCost::query()
            ->whereIn('project_id', $projectIds)
            ->where('status', 'confirmed')
            ->selectRaw('project_id, COALESCE(SUM(COALESCE(NULLIF(actual_amount, 0), amount)), 0) as total')
            ->groupBy('project_id')
            ->pluck('total', 'project_id')
            ->map(fn ($v) => (float) $v)
            ->all();

        $costsApprovedByProject = empty($projectIds) ? [] : Cost::query()
            ->whereIn('project_id', $projectIds)
            ->where('status', 'approved')
            ->selectRaw('project_id, COALESCE(SUM(amount), 0) as total')
            ->groupBy('project_id')
            ->pluck('total', 'project_id')
            ->map(fn ($v) => (float) $v)
            ->all();

        // Latest approved budget per project
        $budgetsByProject = [];
        if (! empty($projectIds)) {
            $budgetRows = ProjectBudget::query()
                ->whereIn('project_id', $projectIds)
                ->whereIn('status', ['approved', 'active'])
                ->orderByDesc('budget_date')
                ->orderByDesc('id')
                ->get(['project_id', 'total_budget']);

            foreach ($budgetRows as $b) {
                $pid = (int) $b->project_id;
                if (! isset($budgetsByProject[$pid])) {
                    $budgetsByProject[$pid] = (float) ($b->total_budget ?? 0);
                }
            }
        }

        // Map SSOT per-project payables (from CashflowAnalyticsService perProjectOverview + fallback calculation)
        $overviewByProject = [];
        foreach (($perProjectOverview['projects'] ?? []) as $row) {
            $overviewByProject[(int) $row['project_id']] = $row;
        }

        // Status counts across all projects
        $statusCounts = [
            'planning' => 0,
            'in_progress' => 0,
            'completed' => 0,
            'cancelled' => 0,
        ];

        $progressSum = 0.0;
        $nonCancelledCount = 0;
        $rows = [];

        foreach ($allProjects as $project) {
            $pid = (int) $project->id;
            $st = (string) ($project->status ?? 'planning');
            if (array_key_exists($st, $statusCounts)) {
                $statusCounts[$st]++;
            }

            $progress = round((float) ($project->progress?->overall_percentage ?? 0), 1);
            if ($st !== 'cancelled') {
                $progressSum += $progress;
                $nonCancelledCount++;
            }

            $baseContract = ($project->contract && ! in_array($project->contract->status, ['rejected', 'cancelled'], true))
                ? (float) ($project->contract->contract_value ?? 0)
                : 0.0;
            $contractTotal = round($baseContract + ($additionalApprovedByProject[$pid] ?? 0.0), 2);
            $collected = round(($paymentsCollectedByProject[$pid] ?? 0.0) + ($additionalCollectedByProject[$pid] ?? 0.0), 2);
            $paidCosts = round($costsApprovedByProject[$pid] ?? 0.0, 2);
            $receivable = round(max(0.0, $contractTotal - $collected), 2);

            if (isset($overviewByProject[$pid])) {
                $subPayable = round((float) ($overviewByProject[$pid]['subcontractor_payable'] ?? 0), 2);
                $supPayable = round((float) ($overviewByProject[$pid]['supplier_payable'] ?? 0), 2);
            } else {
                $subPayable = round($this->computeSingleProjectSubcontractorDebt($pid), 2);
                $supPayable = round($this->computeSingleProjectSupplierDebt($pid), 2);
            }
            $payable = round($subPayable + $supPayable, 2);

            $revBase = round($collected + $receivable, 2);
            $expectedProfit = round($revBase - $paidCosts - $payable, 2);
            $expectedMargin = $revBase > 0 ? round(($expectedProfit / $revBase) * 100, 1) : 0.0;

            $budgetTotal = round($budgetsByProject[$pid] ?? 0.0, 2);
            $costBasis = $budgetTotal > 0 ? $budgetTotal : $contractTotal;
            $budgetUsagePct = $costBasis > 0 ? round(($paidCosts / $costBasis) * 100, 1) : 0.0;

            $health = 'healthy';
            if ($budgetUsagePct > 100 || ($contractTotal > 0 && $budgetUsagePct > $progress + 10)) {
                $health = 'danger';
            } elseif ($budgetUsagePct > 85 || ($contractTotal > 0 && $budgetUsagePct > $progress)) {
                $health = 'warning';
            }

            $rows[] = [
                'id' => $pid,
                'code' => (string) ($project->code ?? ''),
                'name' => (string) ($project->name ?? ''),
                'status' => $st,
                'customer_name' => (string) ($project->customer?->name ?? '—'),
                'manager_name' => (string) ($project->projectManager?->name ?? '—'),
                'start_date' => $project->start_date?->format('d/m/Y'),
                'end_date' => $project->end_date?->format('d/m/Y'),
                'progress' => $progress,
                'contract_value' => $contractTotal,
                'collected' => $collected,
                'paid_costs' => $paidCosts,
                'receivable' => $receivable,
                'payable' => $payable,
                'subcontractor_payable' => $subPayable,
                'supplier_payable' => $supPayable,
                'expected_profit' => $expectedProfit,
                'expected_margin' => $expectedMargin,
                'budget_total' => $budgetTotal,
                'budget_usage_pct' => $budgetUsagePct,
                'financial_health' => $health,
            ];
        }

        // Overview charts matching ProjectOverviewCharts.vue shape
        $statusMeta = [
            'planning' => ['label' => 'Lập kế hoạch', 'color' => '#F59E0B'],
            'in_progress' => ['label' => 'Đang thi công', 'color' => '#3B82F6'],
            'completed' => ['label' => 'Hoàn thành', 'color' => '#10B981'],
            'cancelled' => ['label' => 'Đã hủy', 'color' => '#9CA3AF'],
        ];
        $byStatusKeys = [];
        $byStatusLabels = [];
        $byStatusData = [];
        $byStatusColors = [];
        foreach ($statusMeta as $key => $meta) {
            if (($statusCounts[$key] ?? 0) > 0) {
                $byStatusKeys[] = $key;
                $byStatusLabels[] = $meta['label'];
                $byStatusData[] = $statusCounts[$key];
                $byStatusColors[] = $meta['color'];
            }
        }

        $nonCancelledRows = array_values(array_filter($rows, fn ($r) => $r['status'] !== 'cancelled'));
        usort($nonCancelledRows, fn ($a, $b) => $b['contract_value'] <=> $a['contract_value']);

        $byValue = array_map(fn ($r) => [
            'id' => $r['id'],
            'label' => $r['name'],
            'quote' => $r['contract_value'],
            'paid' => $r['collected'],
        ], array_slice(array_values(array_filter($nonCancelledRows, fn ($r) => $r['contract_value'] > 0 || $r['collected'] > 0)), 0, 8));

        $inProgressRows = array_values(array_filter($rows, fn ($r) => $r['status'] === 'in_progress'));
        usort($inProgressRows, fn ($a, $b) => $b['progress'] <=> $a['progress']);
        $byProgress = array_map(fn ($r) => [
            'id' => $r['id'],
            'label' => $r['name'],
            'percent' => $r['progress'],
        ], array_slice($inProgressRows, 0, 8));

        // Apply table filters
        $filteredRows = array_values(array_filter($rows, function ($r) use ($statusFilter, $searchFilter) {
            if ($statusFilter !== '' && $r['status'] !== $statusFilter) {
                return false;
            }
            if ($searchFilter !== '') {
                $needle = mb_strtolower($searchFilter);
                $haystack = mb_strtolower($r['name'] . ' ' . $r['code'] . ' ' . $r['customer_name'] . ' ' . $r['manager_name']);
                if (! str_contains($haystack, $needle)) {
                    return false;
                }
            }
            return true;
        }));
        usort($filteredRows, fn ($a, $b) => $b['contract_value'] <=> $a['contract_value']);

        return [
            'stats' => [
                'totalProjects' => count($rows),
                'activeProjects' => $statusCounts['in_progress'],
                'completedProjects' => $statusCounts['completed'],
                'planningProjects' => $statusCounts['planning'],
                'cancelledProjects' => $statusCounts['cancelled'],
                'validContractTotal' => (float) $summary['validContractTotal'],
                'paidPayments' => (float) $summary['paidPayments'],
                'totalCosts' => (float) $summary['projectCosts'],
                'totalReceivables' => (float) $summary['totalReceivables'],
                'totalPayables' => (float) $summary['totalPayables'],
                'expectedProfit' => (float) $summary['expectedProfit'],
                'expectedProfitMargin' => (float) $summary['expectedProfitMargin'],
                'netCashFlow' => (float) $summary['netCashFlow'],
                'companyNetCashFlow' => (float) $summary['companyNetCashFlow'],
                'averageProgress' => $nonCancelledCount > 0 ? round($progressSum / $nonCancelledCount, 1) : 0.0,
            ],
            'projectCashflowDual' => $projectCashflowDual,
            'perProjectOverview' => $perProjectOverview,
            'overviewCharts' => [
                'byStatus' => [
                    'keys' => $byStatusKeys,
                    'labels' => $byStatusLabels,
                    'data' => $byStatusData,
                    'colors' => $byStatusColors,
                ],
                'byValue' => $byValue,
                'byProgress' => $byProgress,
            ],
            'projects' => $filteredRows,
            'filters' => [
                'status' => $statusFilter,
                'search' => $searchFilter,
                'months' => $months,
            ],
        ];
    }

    // =========================================================================
    // 2. BÁO CÁO TỔNG QUAN DÒNG TIỀN (/reports/cashflow)
    // =========================================================================

    /**
     * Exact SSOT payload matching CrmOperationsController@index & /operations/realtime-data.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getCashflowOverviewReport(array $filters = [], bool $includeStaticLists = true): array
    {
        $rawRange = (string) ($filters['range'] ?? 'all');
        $range = in_array($rawRange, ['1m', '3m', 'all'], true) ? $rawRange : 'all';
        $includePayroll = filter_var($filters['include_payroll'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $summary = $this->cashflowService->getFinancialSummary(null);

        $totalCapital = (float) (Shareholder::active()->sum('contributed_amount') ?: 0);
        $shareholderCount = Shareholder::active()->count();

        $totalContractValue = (float) (Contract::whereNotIn('status', ['rejected', 'cancelled'])->sum('contract_value') ?: 0);
        $completedProjectsValue = (float) (Contract::whereNotIn('status', ['rejected', 'cancelled'])
            ->whereHas('project', fn ($q) => $q->where('status', 'completed'))
            ->sum('contract_value') ?: 0);

        $costsByCategory = $this->cashflowService->getOperatingCostsByCategory();
        $operatingCategoryMeta = $this->cashflowService->getOperatingCategoryMeta();

        $totalAssetValue = (float) (Equipment::active()->sum('current_value') ?: 0);
        $assetCount = Equipment::active()->count();
        $totalDepreciation = (float) (Equipment::sum('accumulated_depreciation') ?: 0);

        $monthlyTrend = [];
        $now = Carbon::now();
        for ($i = 5; $i >= 0; $i--) {
            $month = $now->copy()->subMonths($i);
            $start = $month->copy()->startOfMonth()->toDateString();
            $end = $month->copy()->endOfMonth()->toDateString();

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

        $operatingCostMonthly = $this->cashflowService->getMonthlyOperatingCostsChart($includePayroll, 12);
        $dailyNetCashflow = $this->cashflowService->getDailyNetCashflowChart($range);
        $projectCashflowDual = $this->cashflowService->getProjectCashflowDualChart(null, 12);

        $data = [
            'stats' => [
                'totalCapital' => $totalCapital,
                'shareholderCount' => $shareholderCount,
                'totalContractValue' => $totalContractValue,
                'validContractTotal' => (float) $summary['validContractTotal'],
                'completedProjectsValue' => $completedProjectsValue,
                'paidPayments' => (float) $summary['paidPayments'],
                'totalReceivables' => (float) $summary['totalReceivables'],
                'totalPayables' => (float) $summary['totalPayables'],
                'expectedProfit' => (float) $summary['expectedProfit'],
                'expectedProfitMargin' => (float) $summary['expectedProfitMargin'],
                'totalProjectCosts' => (float) $summary['projectCosts'],
                'totalOperatingCosts' => (float) $summary['operatingCosts'],
                'payrollCosts' => (float) $summary['payrollCosts'],
                'assetPurchaseCosts' => (float) $summary['assetPurchaseCosts'],
                'warehouseInventoryCosts' => (float) $summary['warehouseInventoryCosts'],
                'companyNetCashFlow' => (float) $summary['companyNetCashFlow'],
                'totalAssetValue' => $totalAssetValue,
                'assetCount' => $assetCount,
                'totalDepreciation' => $totalDepreciation,
                'costsByCategory' => $costsByCategory,
            ],
            'monthlyTrend' => $monthlyTrend,
            'operatingCostMonthly' => $operatingCostMonthly,
            'dailyNetCashflow' => $dailyNetCashflow,
            'projectCashflowDual' => $projectCashflowDual,
            'operatingCategoryMeta' => $operatingCategoryMeta,
            'filters' => [
                'range' => $range,
                'include_payroll' => $includePayroll,
            ],
            'realtimeUrl' => '/reports/cashflow/realtime-data',
        ];

        if ($includeStaticLists) {
            $data['shareholders'] = Shareholder::active()
                ->orderByDesc('contributed_amount')
                ->get();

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

    // =========================================================================
    // 3. BÁO CÁO TỔNG QUAN VẬT TƯ (/reports/materials)
    // =========================================================================

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getMaterialsOverviewReport(array $filters = []): array
    {
        $rawProjectId = $filters['project_id'] ?? null;
        $projectId = ($rawProjectId !== null && $rawProjectId !== '' && $rawProjectId !== 'all')
            ? (int) $rawProjectId
            : null;
        $search = trim((string) ($filters['search'] ?? ''));
        $months = max(3, min(24, (int) ($filters['months'] ?? 12)));

        $summary = $this->cashflowService->getFinancialSummary(null);
        $validProjectIds = $this->cashflowService->resolveProjectIds($projectId);

        // Approved material bills (project bills + warehouse bills — NO double counting warehouse exports!)
        $projectBillsQuery = MaterialBill::query()
            ->where('status', 'approved')
            ->whereNotNull('project_id');
        if (! empty($validProjectIds)) {
            $projectBillsQuery->whereIn('project_id', $validProjectIds);
        } else {
            $projectBillsQuery->whereRaw('1 = 0');
        }
        $projectBillsApproved = round((float) ($projectBillsQuery->sum('total_amount') ?: 0), 2);

        $warehouseBillsApproved = $projectId === null
            ? round((float) $summary['warehouseBillsApproved'], 2)
            : 0.0;

        $warehouseExportsToScope = round((float) (MaterialTransaction::query()
            ->where('type', 'export')
            ->whereNull('project_id')
            ->where('status', 'approved')
            ->when($projectId !== null, fn ($q) => $q->where('target_project_id', $projectId))
            ->sum('total_amount') ?: 0), 2);

        // Total material spend:
        //  - Global: project bills + warehouse bills (excludes warehouse exports to avoid double-counting)
        //  - Single project: project bills + approved warehouse exports to that project
        $totalMaterialSpend = $projectId === null
            ? round($projectBillsApproved + $warehouseBillsApproved, 2)
            : round($projectBillsApproved + $warehouseExportsToScope, 2);

        $projectMaterialSpend = round($projectBillsApproved + $warehouseExportsToScope, 2);

        // Company warehouse stock valuation (strictly read-only join)
        $warehouseInventoryValue = round((float) (DB::table('material_inventory')
            ->join('materials', 'materials.id', '=', 'material_inventory.material_id')
            ->whereNull('material_inventory.project_id')
            ->where('material_inventory.current_stock', '>', 0)
            ->selectRaw('COALESCE(SUM(material_inventory.current_stock * COALESCE(materials.unit_price, 0)), 0) as total')
            ->value('total') ?: 0), 2);

        $warehouseInventoryCosts = round((float) $summary['warehouseInventoryCosts'], 2);

        // Bill counts
        $billsCountBase = MaterialBill::query()
            ->when($projectId !== null, fn ($q) => $q->where('project_id', $projectId));
        $approvedBillsCount = (clone $billsCountBase)->where('status', 'approved')->count();
        $pendingBillsCount = (clone $billsCountBase)
            ->whereIn('status', ['pending_management', 'pending_accountant', 'pending_management_revert'])
            ->count();

        $totalMaterialTypes = Material::count();

        // Quotas (exceeded & warning)
        $quotasBase = MaterialQuota::query()
            ->with(['project:id,code,name', 'material:id,code,name,unit'])
            ->when($projectId !== null, fn ($q) => $q->where('project_id', $projectId));

        $allQuotas = $quotasBase->get();
        $exceededQuotasCount = 0;
        $warningQuotasCount = 0;
        $quotaAlerts = [];

        foreach ($allQuotas as $quota) {
            $planned = (float) ($quota->planned_quantity ?? 0);
            $actual = (float) ($quota->actual_quantity ?? 0);
            $usagePct = $planned > 0 ? round(($actual / $planned) * 100, 1) : 0.0;
            $variancePct = $planned > 0 ? round((($actual - $planned) / $planned) * 100, 1) : 0.0;
            $isExceeded = $planned > 0 && $actual > $planned;
            $isWarning = ! $isExceeded && $planned > 0 && $actual >= ($planned * 0.8);

            if ($isExceeded) {
                $exceededQuotasCount++;
            } elseif ($isWarning) {
                $warningQuotasCount++;
            }

            if ($isExceeded || $isWarning) {
                $matName = (string) ($quota->material?->name ?? 'Vật tư #' . $quota->material_id);
                $matCode = (string) ($quota->material?->code ?? '');
                $projName = (string) ($quota->project?->name ?? '');
                $projCode = (string) ($quota->project?->code ?? '');

                if ($search !== '') {
                    $needle = mb_strtolower($search);
                    if (! str_contains(mb_strtolower($matName . ' ' . $matCode . ' ' . $projName . ' ' . $projCode), $needle)) {
                        continue;
                    }
                }

                $quotaAlerts[] = [
                    'id' => (int) $quota->id,
                    'project_id' => (int) $quota->project_id,
                    'project_code' => $projCode,
                    'project_name' => $projName,
                    'material_id' => (int) $quota->material_id,
                    'material_code' => $matCode,
                    'material_name' => $matName,
                    'unit' => (string) ($quota->unit ?: ($quota->material?->unit ?? '')),
                    'planned_quantity' => round($planned, 2),
                    'actual_quantity' => round($actual, 2),
                    'variance_percentage' => $variancePct,
                    'usage_percentage' => $usagePct,
                    'is_exceeded' => $isExceeded,
                ];
            }
        }
        usort($quotaAlerts, fn ($a, $b) => $b['usage_percentage'] <=> $a['usage_percentage']);

        // Chart 1 & Chart 4: Monthly Spend & Company Warehouse Flow (last N months)
        $now = Carbon::now();
        $monthLabels = [];
        $monthlyProjectBills = [];
        $monthlyWarehouseBills = [];
        $monthlyTotalSpend = [];
        $monthlyWarehouseImports = [];
        $monthlyWarehouseExports = [];

        for ($i = $months - 1; $i >= 0; $i--) {
            $m = $now->copy()->subMonths($i);
            $start = $m->copy()->startOfMonth()->toDateString();
            $end = $m->copy()->endOfMonth()->toDateString();
            $monthLabels[] = 'T' . $m->format('m/y');

            $pBill = (float) (MaterialBill::query()
                ->where('status', 'approved')
                ->whereNotNull('project_id')
                ->when($projectId !== null, fn ($q) => $q->where('project_id', $projectId))
                ->when($projectId === null && ! empty($validProjectIds), fn ($q) => $q->whereIn('project_id', $validProjectIds))
                ->whereBetween(DB::raw('COALESCE(bill_date, DATE(accountant_approved_at), DATE(created_at))'), [$start, $end])
                ->sum('total_amount') ?: 0);

            $wBill = $projectId === null ? (float) (MaterialBill::query()
                ->where('status', 'approved')
                ->whereNull('project_id')
                ->whereBetween(DB::raw('COALESCE(bill_date, DATE(accountant_approved_at), DATE(created_at))'), [$start, $end])
                ->sum('total_amount') ?: 0) : 0.0;

            $wExport = (float) (MaterialTransaction::query()
                ->where('type', 'export')
                ->whereNull('project_id')
                ->where('status', 'approved')
                ->when($projectId !== null, fn ($q) => $q->where('target_project_id', $projectId))
                ->whereBetween(DB::raw('COALESCE(transaction_date, DATE(approved_at), DATE(created_at))'), [$start, $end])
                ->sum('total_amount') ?: 0);

            $monthlyProjectBills[] = round($pBill, 2);
            $monthlyWarehouseBills[] = round($wBill, 2);
            $monthlyTotalSpend[] = $projectId === null
                ? round($pBill + $wBill, 2)
                : round($pBill + $wExport, 2);
            $monthlyWarehouseImports[] = round($wBill, 2);
            $monthlyWarehouseExports[] = round($wExport, 2);
        }

        // Chart 2: Top 10 Materials by approved purchase value
        $topMaterialsRows = DB::table('material_bill_items')
            ->join('material_bills', 'material_bills.id', '=', 'material_bill_items.material_bill_id')
            ->join('materials', 'materials.id', '=', 'material_bill_items.material_id')
            ->where('material_bills.status', 'approved')
            ->whereNull('material_bills.deleted_at')
            ->when($projectId !== null, fn ($q) => $q->where('material_bills.project_id', $projectId))
            ->selectRaw('materials.id as material_id, materials.code, materials.name, materials.unit, COALESCE(SUM(material_bill_items.quantity), 0) as total_qty, COALESCE(SUM(material_bill_items.total_price), 0) as total_value, COUNT(DISTINCT material_bills.id) as bills_count')
            ->groupBy('materials.id', 'materials.code', 'materials.name', 'materials.unit')
            ->orderByDesc('total_value')
            ->limit(10)
            ->get();

        // Chart 3: Material spend allocation by project (approved project bills + approved warehouse exports)
        $projectBillSums = DB::table('material_bills')
            ->where('status', 'approved')
            ->whereNull('deleted_at')
            ->whereNotNull('project_id')
            ->when($projectId !== null, fn ($q) => $q->where('project_id', $projectId))
            ->when($projectId === null && ! empty($validProjectIds), fn ($q) => $q->whereIn('project_id', $validProjectIds))
            ->selectRaw('project_id, COALESCE(SUM(total_amount), 0) as total')
            ->groupBy('project_id')
            ->pluck('total', 'project_id');

        $projectExportSums = DB::table('material_transactions')
            ->where('type', 'export')
            ->whereNull('project_id')
            ->whereNotNull('target_project_id')
            ->where('status', 'approved')
            ->when($projectId !== null, fn ($q) => $q->where('target_project_id', $projectId))
            ->selectRaw('target_project_id as project_id, COALESCE(SUM(total_amount), 0) as total')
            ->groupBy('target_project_id')
            ->pluck('total', 'project_id');

        $byProjectMap = [];
        foreach ($projectBillSums as $pid => $amt) {
            $byProjectMap[(int) $pid] = ($byProjectMap[(int) $pid] ?? 0.0) + (float) $amt;
        }
        foreach ($projectExportSums as $pid => $amt) {
            $byProjectMap[(int) $pid] = ($byProjectMap[(int) $pid] ?? 0.0) + (float) $amt;
        }
        arsort($byProjectMap);
        $topProjectIds = array_slice(array_keys($byProjectMap), 0, 10);
        $projectNames = empty($topProjectIds)
            ? []
            : Project::whereIn('id', $topProjectIds)->pluck('name', 'id')->all();

        $byProjectLabels = [];
        $byProjectIds = [];
        $byProjectValues = [];
        foreach ($topProjectIds as $pid) {
            $val = round($byProjectMap[$pid], 2);
            if ($val <= 0) {
                continue;
            }
            $byProjectIds[] = $pid;
            $byProjectLabels[] = (string) ($projectNames[$pid] ?? ('Dự án #' . $pid));
            $byProjectValues[] = $val;
        }

        // Materials Summary Table (strictly read-only)
        $stockByMaterial = MaterialInventory::query()
            ->whereNull('project_id')
            ->pluck('current_stock', 'material_id')
            ->map(fn ($v) => (float) $v)
            ->all();

        $billStatsByMaterial = DB::table('material_bill_items')
            ->join('material_bills', 'material_bills.id', '=', 'material_bill_items.material_bill_id')
            ->where('material_bills.status', 'approved')
            ->whereNull('material_bills.deleted_at')
            ->when($projectId !== null, fn ($q) => $q->where('material_bills.project_id', $projectId))
            ->selectRaw('material_bill_items.material_id, COALESCE(SUM(material_bill_items.quantity), 0) as total_qty, COALESCE(SUM(material_bill_items.total_price), 0) as total_spend, COUNT(DISTINCT material_bills.id) as bills_count')
            ->groupBy('material_bill_items.material_id')
            ->get()
            ->keyBy('material_id');

        $materialsQuery = Material::query()->select(['id', 'code', 'name', 'unit', 'unit_price']);
        if ($search !== '') {
            $materialsQuery->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            });
        }
        $materialsSummary = $materialsQuery->get()
            ->map(function (Material $m) use ($billStatsByMaterial, $stockByMaterial) {
                $agg = $billStatsByMaterial->get($m->id);
                $stock = round($stockByMaterial[$m->id] ?? 0.0, 2);
                $unitPrice = (float) ($m->unit_price ?? 0);

                return [
                    'material_id' => (int) $m->id,
                    'code' => (string) ($m->code ?? ''),
                    'name' => (string) $m->name,
                    'unit' => (string) ($m->unit ?? ''),
                    'unit_price' => $unitPrice,
                    'total_quantity' => round((float) ($agg->total_qty ?? 0), 2),
                    'total_spend' => round((float) ($agg->total_spend ?? 0), 2),
                    'warehouse_stock' => $stock,
                    'warehouse_value' => round($stock * $unitPrice, 2),
                    'bills_count' => (int) ($agg->bills_count ?? 0),
                ];
            })
            ->filter(fn ($row) => $projectId === null || $row['total_spend'] > 0 || $row['total_quantity'] > 0)
            ->sortByDesc('total_spend')
            ->take(100)
            ->values()
            ->all();

        $projects = Project::orderBy('name')->get(['id', 'code', 'name']);

        return [
            'stats' => [
                'totalMaterialSpend' => $totalMaterialSpend,
                'projectMaterialSpend' => $projectMaterialSpend,
                'warehouseBillsApproved' => $warehouseBillsApproved,
                'warehouseInventoryValue' => $warehouseInventoryValue,
                'warehouseInventoryCosts' => $warehouseInventoryCosts,
                'approvedBillsCount' => $approvedBillsCount,
                'pendingBillsCount' => $pendingBillsCount,
                'totalMaterialTypes' => $totalMaterialTypes,
                'exceededQuotasCount' => $exceededQuotasCount,
                'warningQuotasCount' => $warningQuotasCount,
            ],
            'charts' => [
                'monthlySpend' => [
                    'labels' => $monthLabels,
                    'project_bills' => $monthlyProjectBills,
                    'warehouse_bills' => $monthlyWarehouseBills,
                    'total' => $monthlyTotalSpend,
                ],
                'topMaterials' => [
                    'labels' => $topMaterialsRows->pluck('name')->all(),
                    'values' => $topMaterialsRows->pluck('total_value')->map(fn ($v) => round((float) $v, 2))->all(),
                    'quantities' => $topMaterialsRows->pluck('total_qty')->map(fn ($v) => round((float) $v, 2))->all(),
                    'units' => $topMaterialsRows->pluck('unit')->all(),
                ],
                'byProject' => [
                    'labels' => $byProjectLabels,
                    'project_ids' => $byProjectIds,
                    'values' => $byProjectValues,
                ],
                'warehouseFlow' => [
                    'labels' => $monthLabels,
                    'imports' => $monthlyWarehouseImports,
                    'exports' => $monthlyWarehouseExports,
                ],
            ],
            'materialsSummary' => $materialsSummary,
            'quotaAlerts' => $quotaAlerts,
            'projects' => $projects,
            'filters' => [
                'project_id' => $projectId !== null ? (string) $projectId : '',
                'search' => $search,
                'months' => $months,
            ],
        ];
    }

    // =========================================================================
    // 4. BÁO CÁO TỔNG QUAN NHÀ THẦU PHỤ (/reports/subcontractors)
    // =========================================================================

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getSubcontractorsOverviewReport(array $filters = []): array
    {
        $rawProjectId = $filters['project_id'] ?? null;
        $projectId = ($rawProjectId !== null && $rawProjectId !== '' && $rawProjectId !== 'all')
            ? (int) $rawProjectId
            : null;
        $progressStatus = trim((string) ($filters['progress_status'] ?? ''));
        $paymentStatus = trim((string) ($filters['payment_status'] ?? ''));
        $search = trim((string) ($filters['search'] ?? ''));

        $baseQuery = Subcontractor::query()
            ->when($projectId !== null, fn ($q) => $q->where('project_id', $projectId));

        // Stats matching CrmSubcontractorController@index (scoped to project filter if selected)
        $totalSubs = (int) (clone $baseQuery)->selectRaw('COUNT(DISTINCT LOWER(TRIM(name))) as cnt')->value('cnt');
        $totalQuote = round((float) ((clone $baseQuery)->sum('total_quote') ?: 0), 2);
        $totalPaid = round((float) ((clone $baseQuery)->sum('total_paid') ?: 0), 2);
        $totalRemainingDebt = round(max(0.0, $totalQuote - $totalPaid), 2);
        $paymentRate = $totalQuote > 0 ? round(($totalPaid / $totalQuote) * 100, 1) : 0.0;
        $inProgress = (clone $baseQuery)->where('progress_status', 'in_progress')->count();
        $completed = (clone $baseQuery)->where('progress_status', 'completed')->count();
        $delayed = (clone $baseQuery)->where('progress_status', 'delayed')->count();
        $notStarted = (clone $baseQuery)->where('progress_status', 'not_started')->count();

        // Chart 1: By Progress Status
        $byProgress = (clone $baseQuery)
            ->selectRaw('progress_status, COUNT(*) as cnt')
            ->groupBy('progress_status')
            ->get();

        $progressLabels = [
            'not_started' => 'Chưa bắt đầu',
            'in_progress' => 'Đang thi công',
            'completed' => 'Hoàn thành',
            'delayed' => 'Chậm tiến độ',
        ];
        $progressColors = [
            'not_started' => '#9CA3AF',
            'in_progress' => '#3B82F6',
            'completed' => '#10B981',
            'delayed' => '#EF4444',
        ];

        // Chart 2: By Project (Total subcontractor quote vs paid vs debt)
        $byProject = (clone $baseQuery)
            ->with('project:id,name,code')
            ->selectRaw('project_id, COALESCE(SUM(total_quote), 0) as total_quote, COALESCE(SUM(total_paid), 0) as total_paid')
            ->groupBy('project_id')
            ->orderByDesc('total_quote')
            ->limit(10)
            ->get();

        // Grouped subcontractors (strictly read-only, matches CrmSubcontractorController)
        $groupedAll = DB::table('subcontractors')
            ->when($projectId !== null, fn ($q) => $q->where('project_id', $projectId))
            ->when($progressStatus !== '', fn ($q) => $q->where('progress_status', $progressStatus))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sq) use ($search) {
                    $sq->where('name', 'like', "%{$search}%")
                        ->orWhere('category', 'like', "%{$search}%");
                });
            })
            ->selectRaw("LOWER(TRIM(name)) as group_key, MAX(name) as name, MAX(category) as category, COUNT(*) as projects_count, COALESCE(SUM(total_quote), 0) as total_quote, COALESCE(SUM(total_paid), 0) as total_paid, COALESCE(SUM(advance_payment), 0) as advance_payment, SUM(CASE WHEN progress_status = 'delayed' THEN 1 ELSE 0 END) as delayed_count")
            ->groupByRaw('LOWER(TRIM(name))')
            ->get()
            ->map(function ($row) {
                $quote = round((float) $row->total_quote, 2);
                $paid = round((float) $row->total_paid, 2);
                $remaining = round(max(0.0, $quote - $paid), 2);
                $pct = $quote > 0 ? round(min(100.0, ($paid / $quote) * 100), 1) : 0.0;
                $pStatus = ($quote > 0 && $paid >= $quote) ? 'completed' : ($paid > 0 ? 'partial' : 'pending');

                return [
                    'group_key' => (string) $row->group_key,
                    'name' => (string) $row->name,
                    'category' => (string) ($row->category ?? ''),
                    'projects_count' => (int) $row->projects_count,
                    'total_quote' => $quote,
                    'total_paid' => $paid,
                    'advance_payment' => round((float) $row->advance_payment, 2),
                    'remaining_amount' => $remaining,
                    'payment_pct' => $pct,
                    'payment_status' => $pStatus,
                    'delayed_count' => (int) $row->delayed_count,
                ];
            });

        if ($paymentStatus !== '') {
            $groupedAll = $groupedAll->filter(fn ($r) => $r['payment_status'] === $paymentStatus);
        }

        // Chart 3: Top 10 Subcontractors by Contract Value
        $topByValue = $groupedAll->sortByDesc('total_quote')->take(10)->values();

        // Chart 4: Top 10 Subcontractors by Remaining Debt (> 0)
        $topByDebt = $groupedAll
            ->filter(fn ($r) => $r['remaining_amount'] > 0)
            ->sortByDesc('remaining_amount')
            ->take(10)
            ->values();

        $tableRows = $groupedAll
            ->sort(function ($a, $b) {
                $debtCmp = $b['remaining_amount'] <=> $a['remaining_amount'];
                return $debtCmp !== 0 ? $debtCmp : ($b['total_quote'] <=> $a['total_quote']);
            })
            ->values()
            ->all();

        $projects = Project::orderBy('name')->get(['id', 'code', 'name']);

        return [
            'stats' => [
                'totalSubs' => $totalSubs,
                'totalQuote' => $totalQuote,
                'totalPaid' => $totalPaid,
                'totalRemainingDebt' => $totalRemainingDebt,
                'paymentRate' => $paymentRate,
                'inProgress' => $inProgress,
                'completed' => $completed,
                'delayed' => $delayed,
                'notStarted' => $notStarted,
            ],
            'charts' => [
                'byProgress' => [
                    'labels' => $byProgress->map(fn ($s) => $progressLabels[$s->progress_status] ?? (string) $s->progress_status)->all(),
                    'data' => $byProgress->pluck('cnt')->map(fn ($v) => (int) $v)->all(),
                    'colors' => $byProgress->map(fn ($s) => $progressColors[$s->progress_status] ?? '#9CA3AF')->all(),
                ],
                'byProject' => [
                    'labels' => $byProject->map(fn ($s) => $s->project ? ($s->project->name ?: $s->project->code) : 'Khác')->all(),
                    'project_ids' => $byProject->pluck('project_id')->map(fn ($v) => (int) $v)->all(),
                    'quotes' => $byProject->pluck('total_quote')->map(fn ($v) => round((float) $v, 2))->all(),
                    'paid' => $byProject->pluck('total_paid')->map(fn ($v) => round((float) $v, 2))->all(),
                    'debt' => $byProject->map(fn ($s) => round(max(0.0, (float) $s->total_quote - (float) $s->total_paid), 2))->all(),
                ],
                'topByValue' => [
                    'labels' => $topByValue->pluck('name')->all(),
                    'quotes' => $topByValue->pluck('total_quote')->all(),
                    'paid' => $topByValue->pluck('total_paid')->all(),
                ],
                'topByDebt' => [
                    'labels' => $topByDebt->pluck('name')->all(),
                    'debt' => $topByDebt->pluck('remaining_amount')->all(),
                    'quotes' => $topByDebt->pluck('total_quote')->all(),
                    'paid' => $topByDebt->pluck('total_paid')->all(),
                ],
            ],
            'subcontractors' => $tableRows,
            'projects' => $projects,
            'filters' => [
                'project_id' => $projectId !== null ? (string) $projectId : '',
                'progress_status' => $progressStatus,
                'payment_status' => $paymentStatus,
                'search' => $search,
            ],
        ];
    }

    // =========================================================================
    // 5. BÁO CÁO TỔNG QUAN NHÀ CUNG CẤP (/reports/suppliers) — STRICTLY READ-ONLY
    // =========================================================================

    /**
     * Strictly READ-ONLY: NEVER calls syncToCost() or recalculateFinancials() on GET!
     * Aggregates directly from suppliers, material_bills, supplier_acceptances, and costs.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getSuppliersOverviewReport(array $filters = []): array
    {
        $categoryFilter = trim((string) ($filters['category'] ?? ''));
        $searchFilter = trim((string) ($filters['search'] ?? ''));
        $statusFilter = trim((string) ($filters['status'] ?? ''));
        $debtOnly = filter_var($filters['debt_only'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $months = max(3, min(24, (int) ($filters['months'] ?? 12)));

        $excluded = ['draft', 'rejected', 'cancelled'];

        // Pure read-only bulk aggregates per supplier_id (same formula as Supplier::recalculateFinancials)
        $billsBySupplier = DB::table('material_bills')
            ->whereNull('deleted_at')
            ->whereNotNull('supplier_id')
            ->whereNotIn('status', $excluded)
            ->selectRaw("supplier_id, COALESCE(SUM(total_amount), 0) as total_amount, COALESCE(SUM(CASE WHEN status = 'approved' THEN total_amount ELSE 0 END), 0) as paid_amount, COUNT(*) as bills_count")
            ->groupBy('supplier_id')
            ->get()
            ->keyBy('supplier_id');

        $acceptancesBySupplier = DB::table('supplier_acceptances')
            ->whereNull('deleted_at')
            ->whereNotNull('supplier_id')
            ->whereNotIn('status', $excluded)
            ->selectRaw('supplier_id, COALESCE(SUM(accepted_amount), 0) as total_amount')
            ->groupBy('supplier_id')
            ->pluck('total_amount', 'supplier_id')
            ->map(fn ($v) => (float) $v)
            ->all();

        $directCostsBySupplier = DB::table('costs')
            ->whereNotNull('supplier_id')
            ->whereNull('material_bill_id')
            ->whereNotIn('status', $excluded)
            ->selectRaw("supplier_id, COALESCE(SUM(amount), 0) as total_amount, COALESCE(SUM(CASE WHEN status = 'approved' THEN amount ELSE 0 END), 0) as paid_amount")
            ->groupBy('supplier_id')
            ->get()
            ->keyBy('supplier_id');

        $allSuppliers = Supplier::query()
            ->select(['id', 'code', 'name', 'category', 'status', 'contact_person', 'phone', 'total_debt', 'total_paid'])
            ->orderBy('name')
            ->get();

        $categories = $allSuppliers
            ->pluck('category')
            ->filter(fn ($c) => is_string($c) && trim($c) !== '')
            ->unique()
            ->sort()
            ->values()
            ->all();

        $enriched = $allSuppliers->map(function (Supplier $s) use ($billsBySupplier, $acceptancesBySupplier, $directCostsBySupplier) {
            $sid = (int) $s->id;
            $billRow = $billsBySupplier->get($sid);
            $costRow = $directCostsBySupplier->get($sid);

            $billsTotal = (float) ($billRow->total_amount ?? 0);
            $billsPaid = (float) ($billRow->paid_amount ?? 0);
            $billsCount = (int) ($billRow->bills_count ?? 0);
            $acceptancesTotal = (float) ($acceptancesBySupplier[$sid] ?? 0);
            $directTotal = (float) ($costRow->total_amount ?? 0);
            $directPaid = (float) ($costRow->paid_amount ?? 0);

            $hasLiveTx = ($billsCount > 0 || $acceptancesTotal > 0 || $directTotal > 0);
            if ($hasLiveTx) {
                $totalPaid = round($billsPaid + $directPaid, 2);
                $totalPayable = round(max($billsTotal + $acceptancesTotal + $directTotal, $totalPaid), 2);
            } else {
                // Pure read-only fallback when supplier has opening/seeded totals without bill rows
                $totalPayable = round((float) ($s->total_debt ?? 0), 2);
                $totalPaid = round((float) ($s->total_paid ?? 0), 2);
            }

            $remainingDebt = round(max(0.0, $totalPayable - $totalPaid), 2);
            $paymentPct = $totalPayable > 0 ? round(min(100.0, ($totalPaid / $totalPayable) * 100), 1) : 0.0;
            $pStatus = $remainingDebt <= 0 ? 'paid' : ($totalPaid > 0 ? 'partial' : 'unpaid');

            return [
                'id' => $sid,
                'code' => (string) ($s->code ?? ''),
                'name' => (string) $s->name,
                'category' => (string) ($s->category ?? ''),
                'status' => (string) ($s->status ?? 'active'),
                'contact_person' => (string) ($s->contact_person ?? ''),
                'phone' => (string) ($s->phone ?? ''),
                'total_payable' => $totalPayable,
                'total_paid' => $totalPaid,
                'remaining_debt' => $remainingDebt,
                'payment_pct' => $paymentPct,
                'bills_count' => $billsCount,
                'payment_status' => $pStatus,
            ];
        });

        // Global KPIs across all suppliers
        $totalSuppliers = $enriched->count();
        $activeSuppliers = $enriched->where('status', 'active')->count();
        $totalPayable = round((float) $enriched->sum('total_payable'), 2);
        $totalPaid = round((float) $enriched->sum('total_paid'), 2);
        $remainingDebt = round((float) $enriched->sum('remaining_debt'), 2);
        $paymentRate = $totalPayable > 0 ? round(($totalPaid / $totalPayable) * 100, 1) : 0.0;
        $suppliersWithDebt = $enriched->filter(fn ($r) => $r['remaining_debt'] > 0)->count();

        // Filtered collection for table
        $filtered = $enriched->filter(function ($r) use ($categoryFilter, $searchFilter, $statusFilter, $debtOnly) {
            if ($statusFilter !== '' && $r['status'] !== $statusFilter) {
                return false;
            }
            if ($categoryFilter !== '' && $r['category'] !== $categoryFilter) {
                return false;
            }
            if ($debtOnly && $r['remaining_debt'] <= 0) {
                return false;
            }
            if ($searchFilter !== '') {
                $needle = mb_strtolower($searchFilter);
                $haystack = mb_strtolower($r['name'] . ' ' . $r['code'] . ' ' . $r['category'] . ' ' . $r['contact_person'] . ' ' . $r['phone']);
                if (! str_contains($haystack, $needle)) {
                    return false;
                }
            }
            return true;
        });

        // Chart 1: Top 10 Suppliers by Purchase Volume (total_payable vs total_paid)
        $topByVolume = $enriched
            ->filter(fn ($r) => $r['total_payable'] > 0)
            ->sortByDesc('total_payable')
            ->take(10)
            ->values();

        // Chart 2: Top 10 Suppliers by Remaining Debt
        $topByDebt = $enriched
            ->filter(fn ($r) => $r['remaining_debt'] > 0)
            ->sortByDesc('remaining_debt')
            ->take(10)
            ->values();

        // Chart 3: Purchase Volume by Category
        $byCategoryMap = [];
        $byCategoryCounts = [];
        foreach ($enriched as $r) {
            $cat = $r['category'] !== '' ? $r['category'] : 'Chưa phân loại';
            $byCategoryMap[$cat] = ($byCategoryMap[$cat] ?? 0.0) + $r['total_payable'];
            $byCategoryCounts[$cat] = ($byCategoryCounts[$cat] ?? 0) + 1;
        }
        arsort($byCategoryMap);
        $byCategoryLabels = [];
        $byCategoryData = [];
        $byCategoryCountList = [];
        foreach ($byCategoryMap as $cat => $val) {
            if ($val <= 0 && count($byCategoryMap) > 1) {
                continue;
            }
            $byCategoryLabels[] = $cat;
            $byCategoryData[] = round($val, 2);
            $byCategoryCountList[] = $byCategoryCounts[$cat];
        }

        // Chart 4: Monthly Supplier Purchases (last N months, read-only)
        $now = Carbon::now();
        $monthLabels = [];
        $monthlyAmounts = [];
        $monthlyApprovedAmounts = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $m = $now->copy()->subMonths($i);
            $start = $m->copy()->startOfMonth()->toDateString();
            $end = $m->copy()->endOfMonth()->toDateString();
            $monthLabels[] = 'T' . $m->format('m/y');

            $row = DB::table('material_bills')
                ->whereNull('deleted_at')
                ->whereNotNull('supplier_id')
                ->whereNotIn('status', $excluded)
                ->whereBetween(DB::raw('COALESCE(bill_date, DATE(accountant_approved_at), DATE(created_at))'), [$start, $end])
                ->selectRaw("COALESCE(SUM(total_amount), 0) as total_amount, COALESCE(SUM(CASE WHEN status = 'approved' THEN total_amount ELSE 0 END), 0) as approved_amount")
                ->first();

            $monthlyAmounts[] = round((float) ($row->total_amount ?? 0), 2);
            $monthlyApprovedAmounts[] = round((float) ($row->approved_amount ?? 0), 2);
        }

        $tableRows = $filtered
            ->sort(function ($a, $b) {
                $debtCmp = $b['remaining_debt'] <=> $a['remaining_debt'];
                return $debtCmp !== 0 ? $debtCmp : ($b['total_payable'] <=> $a['total_payable']);
            })
            ->values()
            ->all();

        return [
            'stats' => [
                'totalSuppliers' => $totalSuppliers,
                'activeSuppliers' => $activeSuppliers,
                'totalPayable' => $totalPayable,
                'totalPaid' => $totalPaid,
                'remainingDebt' => $remainingDebt,
                'paymentRate' => $paymentRate,
                'suppliersWithDebt' => $suppliersWithDebt,
            ],
            'charts' => [
                'topByVolume' => [
                    'labels' => $topByVolume->pluck('name')->all(),
                    'payable' => $topByVolume->pluck('total_payable')->all(),
                    'paid' => $topByVolume->pluck('total_paid')->all(),
                    'debt' => $topByVolume->pluck('remaining_debt')->all(),
                ],
                'topByDebt' => [
                    'labels' => $topByDebt->pluck('name')->all(),
                    'debt' => $topByDebt->pluck('remaining_debt')->all(),
                    'payable' => $topByDebt->pluck('total_payable')->all(),
                    'paid' => $topByDebt->pluck('total_paid')->all(),
                ],
                'byCategory' => [
                    'labels' => $byCategoryLabels,
                    'data' => $byCategoryData,
                    'counts' => $byCategoryCountList,
                ],
                'monthlyPurchases' => [
                    'labels' => $monthLabels,
                    'amounts' => $monthlyAmounts,
                    'approved_amounts' => $monthlyApprovedAmounts,
                ],
            ],
            'suppliers' => $tableRows,
            'categories' => $categories,
            'filters' => [
                'category' => $categoryFilter,
                'search' => $searchFilter,
                'debt_only' => $debtOnly,
                'status' => $statusFilter,
                'months' => $months,
            ],
        ];
    }

    // =========================================================================
    // PRIVATE READ-ONLY HELPERS
    // =========================================================================

    private function computeSingleProjectSubcontractorDebt(int $projectId): float
    {
        $subs = Subcontractor::query()
            ->where('project_id', $projectId)
            ->get(['id', 'total_quote']);

        if ($subs->isEmpty()) {
            return 0.0;
        }

        $paidBySub = SubcontractorPayment::query()
            ->whereIn('subcontractor_id', $subs->pluck('id')->all())
            ->whereIn('status', ['paid', 'accountant_confirmed'])
            ->selectRaw('subcontractor_id, COALESCE(SUM(amount), 0) as total')
            ->groupBy('subcontractor_id')
            ->pluck('total', 'subcontractor_id');

        $debt = 0.0;
        foreach ($subs as $sub) {
            $quote = (float) ($sub->total_quote ?? 0);
            $paid = (float) ($paidBySub[$sub->id] ?? 0);
            $debt += max(0.0, $quote - $paid);
        }

        return $debt;
    }

    private function computeSingleProjectSupplierDebt(int $projectId): float
    {
        $excluded = ['draft', 'rejected', 'cancelled'];
        $bills = (float) (MaterialBill::query()
            ->where('project_id', $projectId)
            ->whereNotNull('supplier_id')
            ->whereNotIn('status', $excluded)
            ->sum('total_amount') ?: 0);

        $paidBills = (float) (MaterialBill::query()
            ->where('project_id', $projectId)
            ->whereNotNull('supplier_id')
            ->where('status', 'approved')
            ->sum('total_amount') ?: 0);

        $acceptances = (float) (SupplierAcceptance::query()
            ->where('project_id', $projectId)
            ->whereNotIn('status', $excluded)
            ->sum('accepted_amount') ?: 0);

        return max(0.0, ($bills + $acceptances) - $paidBills);
    }
}
