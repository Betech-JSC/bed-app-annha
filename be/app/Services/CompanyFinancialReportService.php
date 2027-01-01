<?php

namespace App\Services;

use App\Models\AdditionalCost;
use App\Models\MaterialBill;
use App\Models\Project;
use App\Models\Cost;
use App\Models\ProjectPayment;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class CompanyFinancialReportService
{
    /**
     * Lấy báo cáo tài chính tổng hợp của công ty (đồng bộ quy tắc chống cộng trùng kho & thực thu với CashflowAnalyticsService).
     * 
     * @param Carbon|null $startDate
     * @param Carbon|null $endDate
     * @return array
     */
    public function getCompanyFinancialSummary(?Carbon $startDate = null, ?Carbon $endDate = null): array
    {
        // Default: Tháng hiện tại
        if (!$startDate) {
            $startDate = Carbon::now()->startOfMonth();
        }
        if (!$endDate) {
            $endDate = Carbon::now()->endOfMonth();
        }

        // 1. DOANH THU
        $revenueData = $this->calculateTotalRevenue($startDate, $endDate);

        // 2. CHI PHÍ DỰ ÁN
        $projectCostsData = $this->calculateProjectCosts($startDate, $endDate);

        // 3. CHI PHÍ CÔNG TY (gồm chi phí công ty + hóa đơn vật tư kho công ty đã duyệt)
        $companyCostsData = $this->calculateCompanyCosts($startDate, $endDate);

        // 4. CHỐNG CỘNG TRÙNG VẬT TƯ XUẤT KHO SANG DỰ ÁN (đồng bộ CashflowAnalyticsService)
        $exportedWarehouseCostIds = app(CashflowAnalyticsService::class)->getExportedWarehouseCostIds();
        $exportedWarehouseCostsInPeriod = empty($exportedWarehouseCostIds)
            ? 0.0
            : (float) (Cost::whereNotNull('project_id')
                ->whereHas('project')
                ->where('status', 'approved')
                ->whereIn('id', $exportedWarehouseCostIds)
                ->whereBetween('cost_date', [$startDate, $endDate])
                ->sum('amount') ?: 0);

        $totalCapital = \App\Models\Shareholder::sum('contributed_amount');

        // 5. TÍNH TOÁN LỢI NHUẬN (khấu trừ phần xuất kho đã tính ở MaterialBill kho để không cộng trùng)
        $totalAllCosts = round(max(0.0, $projectCostsData['total'] + $companyCostsData['total'] - $exportedWarehouseCostsInPeriod), 2);
        $grossProfit = $revenueData['total_revenue'] - $projectCostsData['total'];
        $netProfit = $revenueData['total_revenue'] - $totalAllCosts;

        $grossMargin = $revenueData['total_revenue'] > 0 
            ? ($grossProfit / $revenueData['total_revenue']) * 100 
            : 0;

        $netMargin = $revenueData['total_revenue'] > 0 
            ? ($netProfit / $revenueData['total_revenue']) * 100 
            : 0;

        return [
            'period' => [
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
            ],
            'revenue' => $revenueData,
            'project_costs' => $projectCostsData,
            'company_costs' => $companyCostsData,
            'equity' => [
                'total_capital' => (float) $totalCapital,
            ],
            'summary' => [
                'total_revenue' => $revenueData['total_revenue'],
                'total_project_costs' => $projectCostsData['total'],
                'total_company_costs' => $companyCostsData['total'],
                'exported_warehouse_costs_deducted' => $exportedWarehouseCostsInPeriod,
                'total_all_costs' => $totalAllCosts,
                'total_capital' => (float) $totalCapital,
                'gross_profit' => $grossProfit,
                'gross_margin' => round($grossMargin, 2),
                'net_profit' => $netProfit,
                'net_margin' => round($netMargin, 2),
            ],
        ];
    }

    /**
     * Tính tổng doanh thu từ tất cả dự án
     */
    private function calculateTotalRevenue(Carbon $startDate, Carbon $endDate): array
    {
        // Doanh thu từ hợp đồng đã approved
        $totalContractValue = Project::whereHas('contract', function ($query) {
                $query->where('status', 'approved');
            })
            ->with('contract')
            ->get()
            ->sum(fn($project) => $project->contract?->contract_value ?? 0);

        // Thanh toán đã nhận trong kỳ (ProjectPayment paid/confirmed + AdditionalCost confirmed, dùng actual_amount/amount)
        $paidPayments = (float) (ProjectPayment::whereIn('status', ['paid', 'confirmed'])
            ->whereHas('project', fn ($q) => $q->where('status', '!=', 'cancelled'))
            ->whereBetween('paid_date', [$startDate, $endDate])
            ->sum(DB::raw('COALESCE(NULLIF(actual_amount, 0), amount)')) ?: 0)
            + (float) (AdditionalCost::where('status', 'confirmed')
                ->whereHas('project', fn ($q) => $q->where('status', '!=', 'cancelled'))
                ->where(function ($q) use ($startDate, $endDate) {
                    $q->whereBetween('paid_date', [$startDate, $endDate])
                        ->orWhere(function ($sq) use ($startDate, $endDate) {
                            $sq->whereNull('paid_date')->whereBetween('confirmed_at', [$startDate, $endDate]);
                        });
                })
                ->sum(DB::raw('COALESCE(NULLIF(actual_amount, 0), amount)')) ?: 0);

        // Doanh thu phát sinh hợp đồng đã duyệt
        $totalAdditionalRevenue = AdditionalCost::whereIn('status', ['approved', 'confirmed', 'customer_paid'])
            ->whereHas('project', fn($q) => $q->where('status', '!=', 'cancelled'))
            ->sum('amount');
        $totalRevenue = (float) $totalContractValue + (float) $totalAdditionalRevenue;

        // Thanh toán đã nhận tổng cộng (ProjectPayment paid/confirmed + AdditionalCost confirmed)
        $totalPaidPayments = (float) (ProjectPayment::whereIn('status', ['paid', 'confirmed'])
            ->whereHas('project', fn ($q) => $q->where('status', '!=', 'cancelled'))
            ->sum(DB::raw('COALESCE(NULLIF(actual_amount, 0), amount)')) ?: 0)
            + (float) (AdditionalCost::where('status', 'confirmed')
                ->whereHas('project', fn ($q) => $q->where('status', '!=', 'cancelled'))
                ->sum(DB::raw('COALESCE(NULLIF(actual_amount, 0), amount)')) ?: 0);

        return [
            'total_contract_value' => (float) $totalContractValue,
            'additional_revenue' => (float) $totalAdditionalRevenue,
            'paid_in_period' => (float) $paidPayments,
            'total_paid' => (float) $totalPaidPayments,
            'total_revenue' => $totalRevenue,
            'outstanding' => (float) ($totalRevenue - $totalPaidPayments),
        ];
    }

    /**
     * Tính tổng chi phí dự án
     */
    private function calculateProjectCosts(Carbon $startDate, Carbon $endDate): array
    {
        // Chi phí dự án đã approved trong kỳ
        $costsQuery = Cost::whereNotNull('project_id')
            ->whereHas('project')
            ->where('status', 'approved')
            ->whereBetween('cost_date', [$startDate, $endDate]);

        // Phân loại theo cost group
        $costsByGroup = $costsQuery->clone()
            ->select('cost_group_id', DB::raw('SUM(amount) as total'))
            ->groupBy('cost_group_id')
            ->with('costGroup')
            ->get()
            ->map(function ($item) {
                return [
                    'cost_group_id' => $item->cost_group_id,
                    'cost_group_name' => $item->costGroup?->name ?? 'N/A',
                    'total' => (float) $item->total,
                ];
            });

        // Tổng chi phí dự án
        $totalProjectCosts = $costsQuery->sum('amount');

        // Chi phí theo loại
        $materialCosts = Cost::whereNotNull('project_id')
            ->whereHas('project')
            ->whereNotNull('material_id')
            ->where('status', 'approved')
            ->whereBetween('cost_date', [$startDate, $endDate])
            ->sum('amount');

        $equipmentCosts = Cost::whereNotNull('project_id')
            ->whereHas('project')
            ->whereNotNull('equipment_allocation_id')
            ->where('status', 'approved')
            ->whereBetween('cost_date', [$startDate, $endDate])
            ->sum('amount');

        $subcontractorCosts = Cost::whereNotNull('project_id')
            ->whereHas('project')
            ->whereNotNull('subcontractor_payment_id') // CHỈ tính các khoản thực chi
            ->where('status', 'approved')
            ->whereBetween('cost_date', [$startDate, $endDate])
            ->sum('amount');

        $otherCosts = Cost::whereNotNull('project_id')
            ->whereHas('project')
            ->whereNull('material_id')
            ->whereNull('equipment_allocation_id')
            ->whereNull('subcontractor_payment_id') // Loại trừ payment thầu phụ (đã tính ở trên)
            ->where('status', 'approved')
            ->whereBetween('cost_date', [$startDate, $endDate])
            ->sum('amount');

        return [
            'total' => (float) $totalProjectCosts,
            'by_type' => [
                'material' => (float) $materialCosts,
                'equipment' => (float) $equipmentCosts,
                'subcontractor' => (float) $subcontractorCosts,
                'other' => (float) $otherCosts,
            ],
            'by_cost_group' => $costsByGroup->toArray(),
        ];
    }

    /**
     * Tính tổng chi phí công ty
     */
    private function calculateCompanyCosts(Carbon $startDate, Carbon $endDate): array
    {
        // Chi phí công ty đã approved trong kỳ
        $costsQuery = Cost::whereNull('project_id')
            ->where('status', 'approved')
            ->whereBetween('cost_date', [$startDate, $endDate]);

        // Phân loại theo cost group
        $costsByGroup = $costsQuery->clone()
            ->select('cost_group_id', DB::raw('SUM(amount) as total'))
            ->groupBy('cost_group_id')
            ->with('costGroup')
            ->get()
            ->map(function ($item) {
                return [
                    'cost_group_id' => $item->cost_group_id,
                    'cost_group_name' => $item->costGroup?->name ?? 'N/A',
                    'total' => (float) $item->total,
                ];
            });

        // Tổng chi phí công ty (costs công ty + hóa đơn vật tư kho công ty đã duyệt trong kỳ)
        $directCompanyCosts = (float) ($costsQuery->sum('amount') ?: 0);
        $warehouseBillsApproved = (float) (MaterialBill::whereNull('project_id')
            ->where('status', 'approved')
            ->whereBetween('bill_date', [$startDate, $endDate])
            ->sum('total_amount') ?: 0);
        $totalCompanyCosts = round($directCompanyCosts + $warehouseBillsApproved, 2);

        // Số lượng chi phí theo status
        $statusBreakdown = Cost::whereNull('project_id')
            ->whereBetween('cost_date', [$startDate, $endDate])
            ->select('status', DB::raw('COUNT(*) as count'), DB::raw('SUM(amount) as total'))
            ->groupBy('status')
            ->get()
            ->mapWithKeys(function ($item) {
                return [
                    $item->status => [
                        'count' => $item->count,
                        'total' => (float) $item->total,
                    ]
                ];
            });

        return [
            'total' => (float) $totalCompanyCosts,
            'direct_costs' => $directCompanyCosts,
            'warehouse_bills' => $warehouseBillsApproved,
            'by_cost_group' => $costsByGroup->toArray(),
            'by_status' => $statusBreakdown->toArray(),
        ];
    }

    /**
     * Lấy báo cáo P&L (Profit & Loss) chi tiết
     */
    public function getProfitLossStatement(?Carbon $startDate = null, ?Carbon $endDate = null): array
    {
        $summary = $this->getCompanyFinancialSummary($startDate, $endDate);

        // Format theo chuẩn P&L
        return [
            'period' => $summary['period'],
            'income' => [
                'revenue' => $summary['revenue']['total_revenue'],
                'total_income' => $summary['revenue']['total_revenue'],
            ],
            'cost_of_goods_sold' => [
                'project_costs' => $summary['project_costs']['total'],
                'total_cogs' => $summary['project_costs']['total'],
            ],
            'gross_profit' => $summary['summary']['gross_profit'],
            'operating_expenses' => [
                'company_costs' => $summary['company_costs']['total'],
                'total_operating_expenses' => $summary['company_costs']['total'],
            ],
            'net_profit' => $summary['summary']['net_profit'],
            'margins' => [
                'gross_margin' => $summary['summary']['gross_margin'],
                'net_margin' => $summary['summary']['net_margin'],
            ],
        ];
    }

    /**
     * Lấy xu hướng tài chính theo tháng
     */
    public function getFinancialTrend(int $months = 6): array
    {
        $trends = [];
        $endDate = Carbon::now();

        for ($i = $months - 1; $i >= 0; $i--) {
            $monthStart = Carbon::now()->subMonths($i)->startOfMonth();
            $monthEnd = Carbon::now()->subMonths($i)->endOfMonth();

            $summary = $this->getCompanyFinancialSummary($monthStart, $monthEnd);

            $trends[] = [
                'month' => $monthStart->format('Y-m'),
                'month_name' => $monthStart->format('M Y'),
                'revenue' => $summary['summary']['total_revenue'],
                'project_costs' => $summary['summary']['total_project_costs'],
                'company_costs' => $summary['summary']['total_company_costs'],
                'gross_profit' => $summary['summary']['gross_profit'],
                'net_profit' => $summary['summary']['net_profit'],
                'gross_margin' => $summary['summary']['gross_margin'],
                'net_margin' => $summary['summary']['net_margin'],
            ];
        }

        return $trends;
    }

    /**
     * So sánh hiệu suất giữa các kỳ
     */
    public function comparePerformance(Carbon $period1Start, Carbon $period1End, Carbon $period2Start, Carbon $period2End): array
    {
        $period1 = $this->getCompanyFinancialSummary($period1Start, $period1End);
        $period2 = $this->getCompanyFinancialSummary($period2Start, $period2End);

        $calculateChange = function ($old, $new) {
            if ($old == 0) return $new > 0 ? 100 : 0;
            return (($new - $old) / $old) * 100;
        };

        return [
            'period_1' => [
                'period' => $period1['period'],
                'summary' => $period1['summary'],
            ],
            'period_2' => [
                'period' => $period2['period'],
                'summary' => $period2['summary'],
            ],
            'changes' => [
                'revenue_change' => $calculateChange(
                    $period1['summary']['total_revenue'],
                    $period2['summary']['total_revenue']
                ),
                'project_costs_change' => $calculateChange(
                    $period1['summary']['total_project_costs'],
                    $period2['summary']['total_project_costs']
                ),
                'company_costs_change' => $calculateChange(
                    $period1['summary']['total_company_costs'],
                    $period2['summary']['total_company_costs']
                ),
                'net_profit_change' => $calculateChange(
                    $period1['summary']['net_profit'],
                    $period2['summary']['net_profit']
                ),
            ],
        ];
    }
}
