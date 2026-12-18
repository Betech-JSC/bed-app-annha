<?php

declare(strict_types=1);

namespace App\Services\ZaloBot\Reports;

use App\Models\Cost;
use App\Models\ProjectPayment;
use App\Models\User;
use App\Services\CompanyFinancialReportService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Power BI Report Builder: Báo cáo Tài chính Công ty (taichinh).
 *
 * Metrics: Doanh thu (Thực thu kỳ), Chi phí (Dự án + Công ty), Lợi nhuận ròng, Biên lợi nhuận
 * with current-vs-previous period delta comparison + 6-month financial trend.
 */
class CompanyFinanceBiReport
{
    public function __construct(
        private readonly CompanyFinancialReportService $companyFinancialReportService
    ) {}

    /**
     * Build Power BI dashboard spec for `/bc taichinh [YYYY-MM | quy | nam]`.
     *
     * @param  array{period?: string|null}  $params
     * @return array<string, mixed>
     */
    public function build(User $user, array $params = []): array
    {
        $period = BiFormattingHelper::resolvePeriod($params['period'] ?? null);
        $isGlobal = BiFormattingHelper::hasGlobalFinanceAccess($user);
        $projectIds = BiFormattingHelper::getVisibleProjectIds($user, true);

        $current = $this->computePeriodMetrics($period['start'], $period['end'], $isGlobal, $projectIds);
        $previous = $this->computePeriodMetrics($period['prev_start'], $period['prev_end'], $isGlobal, $projectIds);

        // Contract portfolio context via existing CompanyFinancialReportService (when global)
        $portfolioNote = null;
        if ($isGlobal) {
            $summary = $this->companyFinancialReportService->getCompanyFinancialSummary($period['start'], $period['end']);
            $totalContractRev = (float) ($summary['revenue']['total_revenue'] ?? 0);
            if ($totalContractRev > 0) {
                $portfolioNote = 'Tổng giá trị HĐ tích lũy: ' . BiFormattingHelper::formatVnd($totalContractRev);
            }
        } else {
            $portfolioNote = 'Phạm vi: ' . count($projectIds) . ' dự án được phân quyền';
        }

        // Deltas
        $revDelta = BiFormattingHelper::computeDelta($current['revenue'], $previous['revenue']);
        $costDelta = BiFormattingHelper::computeDelta($current['total_costs'], $previous['total_costs']);
        $projCostDelta = BiFormattingHelper::computeDelta($current['project_costs'], $previous['project_costs']);
        $compCostDelta = BiFormattingHelper::computeDelta($current['company_costs'], $previous['company_costs']);
        $profitDelta = BiFormattingHelper::computeDelta($current['net_profit'], $previous['net_profit']);
        $marginDiff = round($current['net_margin'] - $previous['net_margin'], 1);

        // 6-month trend ending at current period end
        $trend = $this->computeSixMonthTrend($period['end'], $isGlobal, $projectIds);

        // Choose crisp chart units
        $trendUnit = BiFormattingHelper::chooseChartUnit(array_merge(
            $trend['revenue'],
            $trend['costs'],
            $trend['profit']
        ));

        $compareUnit = BiFormattingHelper::chooseChartUnit([
            $current['revenue'],
            $previous['revenue'],
            $current['project_costs'],
            $previous['project_costs'],
            $current['company_costs'],
            $previous['company_costs'],
            $current['net_profit'],
            $previous['net_profit'],
        ]);

        return [
            'title' => 'Báo cáo Tài chính Công ty',
            'subtitle' => $isGlobal
                ? 'Doanh thu thực thu, Chi phí & Lợi nhuận ròng'
                : 'Tài chính theo các dự án được phân quyền',
            'period_label' => $period['comparison_label'],
            'layout' => 'mobile_portrait',
            'kpis' => [
                [
                    'label' => 'Doanh thu kỳ',
                    'value' => BiFormattingHelper::formatVnd($current['revenue']),
                    'unit' => 'Thực thu KH',
                    'delta' => $revDelta['delta_label'],
                    'delta_pct' => $revDelta['delta_pct'],
                    'trend' => $revDelta['trend'],
                    'good_direction' => 'up',
                ],
                [
                    'label' => 'Tổng chi phí',
                    'value' => BiFormattingHelper::formatVnd($current['total_costs']),
                    'unit' => $isGlobal ? 'Dự án + Công ty' : 'Chi phí dự án',
                    'delta' => $costDelta['delta_label'],
                    'delta_pct' => $costDelta['delta_pct'],
                    'trend' => $costDelta['trend'],
                    'good_direction' => 'down',
                ],
                [
                    'label' => 'Lợi nhuận ròng',
                    'value' => BiFormattingHelper::formatVnd($current['net_profit']),
                    'unit' => 'Doanh thu - Chi phí',
                    'delta' => $profitDelta['delta_label'],
                    'delta_pct' => $profitDelta['delta_pct'],
                    'trend' => $profitDelta['trend'],
                    'good_direction' => 'up',
                ],
                [
                    'label' => 'Biên lợi nhuận',
                    'value' => BiFormattingHelper::formatPercent($current['net_margin']),
                    'unit' => 'Kỳ trước: ' . BiFormattingHelper::formatPercent($previous['net_margin']),
                    'delta' => ($marginDiff > 0 ? '+' : '') . number_format($marginDiff, 1, ',', '.') . ' đ%',
                    'delta_pct' => $marginDiff,
                    'trend' => abs($marginDiff) < 0.05 ? 'neutral' : ($marginDiff > 0 ? 'up' : 'down'),
                    'good_direction' => 'up',
                ],
            ],
            'charts' => [
                [
                    'title' => 'Xu hướng Doanh thu, Chi phí & Lợi nhuận (6 tháng)',
                    'type' => 'combo',
                    'unit' => $trendUnit['unit'],
                    'labels' => $trend['labels'],
                    'series' => [
                        [
                            'name' => 'Doanh thu',
                            'type' => 'bar',
                            'color' => '#2563EB',
                            'data' => BiFormattingHelper::scaleSeries($trend['revenue'], $trendUnit),
                        ],
                        [
                            'name' => 'Chi phí',
                            'type' => 'bar',
                            'color' => '#F59E0B',
                            'data' => BiFormattingHelper::scaleSeries($trend['costs'], $trendUnit),
                        ],
                        [
                            'name' => 'Lợi nhuận',
                            'type' => 'line',
                            'color' => '#10B981',
                            'data' => BiFormattingHelper::scaleSeries($trend['profit'], $trendUnit),
                        ],
                    ],
                ],
                [
                    'title' => "So sánh {$period['label']} vs {$period['prev_label']}",
                    'type' => 'grouped_bar',
                    'unit' => $compareUnit['unit'],
                    'labels' => ['Doanh thu', 'CP Dự án', 'CP Công ty', 'Lợi nhuận'],
                    'series' => [
                        [
                            'name' => $period['label'],
                            'color' => '#2563EB',
                            'data' => BiFormattingHelper::scaleSeries([
                                $current['revenue'],
                                $current['project_costs'],
                                $current['company_costs'],
                                $current['net_profit'],
                            ], $compareUnit),
                        ],
                        [
                            'name' => $period['prev_label'],
                            'color' => '#94A3B8',
                            'data' => BiFormattingHelper::scaleSeries([
                                $previous['revenue'],
                                $previous['project_costs'],
                                $previous['company_costs'],
                                $previous['net_profit'],
                            ], $compareUnit),
                        ],
                    ],
                ],
            ],
            'table' => [
                'title' => "So sánh Chi tiết ({$period['comparison_label']})",
                'headers' => ['Chỉ tiêu', $period['label'], $period['prev_label'], 'Chênh lệch', '%'],
                'alignments' => ['left', 'right', 'right', 'right', 'right'],
                'rows' => [
                    [
                        'Doanh thu thực thu',
                        BiFormattingHelper::formatVndTable($current['revenue']),
                        BiFormattingHelper::formatVndTable($previous['revenue']),
                        $revDelta['delta_label'],
                        $revDelta['pct_label'],
                    ],
                    [
                        'Chi phí dự án',
                        BiFormattingHelper::formatVndTable($current['project_costs']),
                        BiFormattingHelper::formatVndTable($previous['project_costs']),
                        $projCostDelta['delta_label'],
                        $projCostDelta['pct_label'],
                    ],
                    [
                        'Chi phí vận hành CT',
                        BiFormattingHelper::formatVndTable($current['company_costs']),
                        BiFormattingHelper::formatVndTable($previous['company_costs']),
                        $compCostDelta['delta_label'],
                        $compCostDelta['pct_label'],
                    ],
                    [
                        'Tổng chi phí',
                        BiFormattingHelper::formatVndTable($current['total_costs']),
                        BiFormattingHelper::formatVndTable($previous['total_costs']),
                        $costDelta['delta_label'],
                        $costDelta['pct_label'],
                    ],
                    [
                        'Biên lợi nhuận (%)',
                        BiFormattingHelper::formatPercent($current['net_margin']),
                        BiFormattingHelper::formatPercent($previous['net_margin']),
                        ($marginDiff > 0 ? '+' : '') . number_format($marginDiff, 1, ',', '.') . ' đ%',
                        '—',
                    ],
                ],
                'summary_row' => [
                    'Lợi nhuận ròng',
                    BiFormattingHelper::formatVndTable($current['net_profit']),
                    BiFormattingHelper::formatVndTable($previous['net_profit']),
                    $profitDelta['delta_label'],
                    $profitDelta['pct_label'],
                ],
            ],
            'footer_note' => BiFormattingHelper::footerNote($portfolioNote),
        ];
    }

    /**
     * Compute revenue, project costs, company costs, net profit & margin for a period.
     *
     * @param  array<int, int>  $projectIds
     * @return array{revenue: float, project_costs: float, company_costs: float, total_costs: float, net_profit: float, net_margin: float}
     */
    private function computePeriodMetrics(Carbon $start, Carbon $end, bool $isGlobal, array $projectIds): array
    {
        $revenue = 0.0;
        $projectCosts = 0.0;
        $companyCosts = 0.0;

        if ($isGlobal || ! empty($projectIds)) {
            $paymentQuery = ProjectPayment::whereIn('status', ['paid', 'confirmed'])
                ->whereBetween('paid_date', [$start, $end]);

            $projCostQuery = Cost::whereNotNull('project_id')
                ->where('status', 'approved')
                ->whereBetween('cost_date', [$start, $end]);

            if ($isGlobal) {
                $paymentQuery->whereHas('project', fn ($q) => $q->where('status', '!=', 'cancelled'));
                $projCostQuery->whereHas('project', fn ($q) => $q->where('status', '!=', 'cancelled'));
            } else {
                $paymentQuery->whereIn('project_id', $projectIds);
                $projCostQuery->whereIn('project_id', $projectIds);
            }

            $revenue = (float) ($paymentQuery->sum(DB::raw('COALESCE(actual_amount, amount)')) ?: 0);
            $projectCosts = (float) ($projCostQuery->sum('amount') ?: 0);
        }

        if ($isGlobal) {
            $companyCosts = (float) (Cost::whereNull('project_id')
                ->where('status', 'approved')
                ->whereBetween('cost_date', [$start, $end])
                ->sum('amount') ?: 0);
        }

        $totalCosts = $projectCosts + $companyCosts;
        $netProfit = $revenue - $totalCosts;
        $netMargin = $revenue > 0 ? round(($netProfit / $revenue) * 100, 1) : 0.0;

        return [
            'revenue' => $revenue,
            'project_costs' => $projectCosts,
            'company_costs' => $companyCosts,
            'total_costs' => $totalCosts,
            'net_profit' => $netProfit,
            'net_margin' => $netMargin,
        ];
    }

    /**
     * Build 6-month trend ending at the month of $anchorEnd.
     *
     * @param  array<int, int>  $projectIds
     * @return array{labels: array<int, string>, revenue: array<int, float>, costs: array<int, float>, profit: array<int, float>}
     */
    private function computeSixMonthTrend(Carbon $anchorEnd, bool $isGlobal, array $projectIds): array
    {
        $anchor = $anchorEnd->copy()->min(Carbon::now())->startOfMonth();
        $labels = [];
        $revenue = [];
        $costs = [];
        $profit = [];

        for ($i = 5; $i >= 0; $i--) {
            $mStart = $anchor->copy()->subMonths($i)->startOfMonth();
            $mEnd = $mStart->copy()->endOfMonth();
            $metrics = $this->computePeriodMetrics($mStart, $mEnd, $isGlobal, $projectIds);

            $labels[] = 'T' . $mStart->format('m/y');
            $revenue[] = $metrics['revenue'];
            $costs[] = $metrics['total_costs'];
            $profit[] = $metrics['net_profit'];
        }

        return [
            'labels' => $labels,
            'revenue' => $revenue,
            'costs' => $costs,
            'profit' => $profit,
        ];
    }
}
