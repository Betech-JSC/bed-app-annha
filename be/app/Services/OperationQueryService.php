<?php

namespace App\Services;

use App\Models\Shareholder;
use App\Models\Equipment;
use App\Models\MaterialInventory;
use App\Models\Material;
use App\Models\Cost;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class OperationQueryService
{
    protected CashflowAnalyticsService $cashflowService;

    public function __construct(?CashflowAnalyticsService $cashflowService = null)
    {
        $this->cashflowService = $cashflowService ?: app(CashflowAnalyticsService::class);
    }

    /**
     * Get operations dashboard data (synchronized with CashflowAnalyticsService — approved only).
     */
    public function getDashboardData(string $range = 'all', bool $includePayroll = false): array
    {
        $summary = $this->cashflowService->getFinancialSummary(null);

        // Total capital
        $totalCapital = (float) (Shareholder::where('status', 'active')->sum('contributed_amount') ?: 0);

        // Project revenue (completed projects - hợp đồng gốc + phụ lục phát sinh đã duyệt)
        $projectRevenue = (float) (\App\Models\Contract::whereHas('project', function ($query) {
                $query->where('status', 'completed');
            })
            ->where('status', 'approved')
            ->sum('contract_value') ?: 0)
            + (float) (\App\Models\AdditionalCost::whereHas('project', function ($query) {
                $query->where('status', 'completed');
            })
            ->whereIn('status', ['approved', 'confirmed', 'customer_paid'])
            ->sum('amount') ?: 0);

        // Asset stats
        $totalAssets = Equipment::count();
        $totalAssetValue = (float) (Equipment::sum('current_value') ?: 0);
        $totalPurchaseValue = (float) (Equipment::sum('purchase_price') ?: 0);
        $totalDepreciation = (float) (Equipment::sum('accumulated_depreciation') ?: 0);

        // Assets by status
        $assetsByStatus = Equipment::selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status');

        // Material stats
        $materialStats = [
            'total_items' => Material::count(),
            'total_value' => (float) (MaterialInventory::join('materials', 'material_inventory.material_id', '=', 'materials.id')
                ->selectRaw('SUM(material_inventory.current_stock * materials.unit_price) as total_value')
                ->value('total_value') ?: 0),
            'low_stock_count' => MaterialInventory::lowStock()->count(),
        ];

        // Monthly expense breakdown (last 6 months, approved only)
        $monthlyExpenses = $this->getMonthlyExpenseBreakdown(6);

        // Top 5 shareholders
        $topShareholders = Shareholder::where('status', 'active')
            ->orderBy('contributed_amount', 'desc')
            ->take(5)
            ->get(['id', 'name', 'contributed_amount', 'share_percentage']);

        return [
            'total_capital' => $totalCapital,
            'project_revenue' => $projectRevenue,
            'valid_contract_total' => $summary['validContractTotal'],
            'paid_payments' => $summary['paidPayments'],
            'total_receivables' => $summary['totalReceivables'],
            'project_costs' => $summary['projectCosts'],
            'total_supplier_debt' => $summary['totalSupplierDebt'],
            'total_subcontractor_debt' => $summary['totalSubcontractorDebt'],
            'total_payables' => $summary['totalPayables'],
            'expected_profit' => $summary['expectedProfit'],
            'expected_profit_margin' => $summary['expectedProfitMargin'],
            'operations_costs' => $summary['operatingCosts'],
            'payroll_costs' => $summary['payrollCosts'],
            'asset_purchase_costs' => $summary['assetPurchaseCosts'],
            'warehouse_inventory_costs' => $summary['warehouseInventoryCosts'],
            'company_net_cashflow' => $summary['companyNetCashFlow'],
            'costs_by_category' => $this->cashflowService->getOperatingCostsByCategory(),
            'operating_category_meta' => $this->cashflowService->getOperatingCategoryMeta(),
            'operating_cost_monthly_chart' => $this->cashflowService->getMonthlyOperatingCostsChart($includePayroll, 12),
            'daily_net_cashflow_chart' => $this->cashflowService->getDailyNetCashflowChart($range),
            'assets' => [
                'total' => $totalAssets,
                'total_value' => $totalAssetValue,
                'total_purchase' => $totalPurchaseValue,
                'total_depreciation' => $totalDepreciation,
                'by_status' => $assetsByStatus,
            ],
            'materials' => $materialStats,
            'monthly_expenses' => $monthlyExpenses,
            'top_shareholders' => $topShareholders,
        ];
    }

    /**
     * Get monthly expense breakdown for the company (approved only, payroll separated).
     */
    private function getMonthlyExpenseBreakdown(int $months = 6): array
    {
        $monthlyExpenses = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $month = Carbon::now()->subMonths($i);
            $start = $month->copy()->startOfMonth()->toDateString();
            $end = $month->copy()->endOfMonth()->toDateString();

            $capex = (float) (Cost::whereNull('project_id')
                ->where('status', 'approved')
                ->where('expense_category', 'capex')
                ->whereBetween('cost_date', [$start, $end])
                ->sum('amount') ?: 0);

            $opex = (float) (Cost::whereNull('project_id')
                ->where('status', 'approved')
                ->whereNull('payroll_id')
                ->whereNull('equipment_purchase_id')
                ->whereNull('equipment_id')
                ->where(function ($q) {
                    $q->whereNull('expense_category')
                        ->orWhereNotIn('expense_category', ['payroll', 'capex']);
                })
                ->whereBetween('cost_date', [$start, $end])
                ->sum('amount') ?: 0);

            $payroll = (float) (Cost::whereNull('project_id')
                ->where('status', 'approved')
                ->where(function ($q) {
                    $q->whereNotNull('payroll_id')
                        ->orWhere('expense_category', 'payroll');
                })
                ->whereBetween('cost_date', [$start, $end])
                ->sum('amount') ?: 0);

            $monthlyExpenses[] = [
                'month' => $month->format('m/Y'),
                'label' => 'T' . $month->format('m'),
                'capex' => $capex,
                'opex' => $opex,
                'payroll' => $payroll,
            ];
        }
        return $monthlyExpenses;
    }
}
