<?php

declare(strict_types=1);

namespace App\Services\ZaloBot\Reports;

use App\Models\Cost;
use App\Models\MaterialBill;
use App\Models\Project;
use App\Models\ProjectPayment;
use App\Models\Subcontractor;
use App\Models\SupplierAcceptance;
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
     * Supports optional `project_code` (strict single-project scope; returns `_error` if not found or unauthorized)
     * and `include_payables` (includes supplier & subcontractor debt and projected profit).
     *
     * @param  array{period?: string|null, project_code?: string|null, project_id?: int|string|null, include_payables?: bool|int|string|null}  $params
     * @return array<string, mixed>
     */
    public function build(User $user, array $params = []): array
    {
        $period = BiFormattingHelper::resolvePeriod($params['period'] ?? null);
        $targetProject = trim((string) ($params['project_code'] ?? $params['project_id'] ?? ''));
        $includePayables = filter_var($params['include_payables'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $project = null;
        if ($targetProject !== '') {
            $visibleIds = BiFormattingHelper::getVisibleProjectIds($user, false);
            if (empty($visibleIds)) {
                return ['_error' => "Bạn không có quyền truy cập dự án '{$targetProject}'."];
            }

            $project = $this->findProject($targetProject, $visibleIds);
            if (! $project) {
                return ['_error' => "Không tìm thấy dự án '{$targetProject}' trong phạm vi quyền của bạn."];
            }

            $isGlobal = false;
            $projectIds = [(int) $project->id];
        } else {
            $isGlobal = BiFormattingHelper::hasGlobalFinanceAccess($user);
            $projectIds = BiFormattingHelper::getVisibleProjectIds($user, true);
        }

        $current = $this->computePeriodMetrics($period['start'], $period['end'], $isGlobal, $projectIds);
        $previous = $this->computePeriodMetrics($period['prev_start'], $period['prev_end'], $isGlobal, $projectIds);

        // Contract portfolio context via existing CompanyFinancialReportService (when global)
        $portfolioNote = null;
        if ($project !== null) {
            $portfolioNote = "Dự án: {$project->code} — {$project->name}";
        } elseif ($isGlobal) {
            $summary = $this->companyFinancialReportService->getCompanyFinancialSummary($period['start'], $period['end']);
            $totalContractRev = (float) ($summary['revenue']['total_revenue'] ?? 0);
            if ($totalContractRev > 0) {
                $portfolioNote = 'Tổng giá trị HĐ tích lũy: ' . BiFormattingHelper::formatVnd($totalContractRev);
            }
        } else {
            $portfolioNote = 'Phạm vi: ' . count($projectIds) . ' dự án được phân quyền';
        }

        // Optional payables (Supplier + Subcontractor debt)
        $supplierDebt = 0.0;
        $subcontractorDebt = 0.0;
        $totalPayables = 0.0;
        $projectedProfit = $current['net_profit'];

        if ($includePayables) {
            $supplierDebt = $this->computeSupplierPayablesTotal($projectIds, $isGlobal);
            $subcontractorDebt = $this->computeSubcontractorPayablesTotal($projectIds);
            $totalPayables = $supplierDebt + $subcontractorDebt;
            $projectedProfit = $current['net_profit'] - $totalPayables;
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

        // Title, subtitle & caption
        if ($project !== null) {
            $title = "Báo cáo Tài chính — {$project->code}";
            $subtitle = "{$project->name} • Doanh thu thực thu, Chi phí & Lợi nhuận ròng";
            $caption = "Báo cáo tài chính — {$project->code} ({$project->name})";
        } else {
            $title = 'Báo cáo Tài chính Công ty';
            $subtitle = $isGlobal
                ? 'Doanh thu thực thu, Chi phí & Lợi nhuận ròng'
                : 'Tài chính theo các dự án được phân quyền';
            $caption = "{$title} — {$period['comparison_label']}";
        }

        if ($includePayables) {
            $subtitle .= ' (đã tính công nợ NCC & NTP)';
            $caption .= ' (đã tính công nợ NCC & NTP)';
        }

        // KPI cards
        $kpis = [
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
                'highlight' => ! $includePayables,
                'status_label' => $current['net_profit'] < 0 ? 'Lỗ ròng' : ($current['net_margin'] >= 15 ? 'Hiệu quả tốt' : ($current['net_margin'] >= 8 ? 'Cần tối ưu' : 'Biên mỏng')),
                'status_tone' => $current['net_profit'] < 0 ? 'negative' : ($current['net_margin'] >= 15 ? 'positive' : 'warning'),
            ],
        ];

        if ($includePayables) {
            $projectedMargin = $current['revenue'] > 0 ? round(($projectedProfit / $current['revenue']) * 100, 1) : 0.0;
            $kpis[] = [
                'label' => 'Nợ phải trả NCC',
                'value' => BiFormattingHelper::formatVnd($supplierDebt),
                'unit' => 'Công nợ nhà cung cấp',
                'delta' => 'Tổng nợ: ' . BiFormattingHelper::formatVnd($totalPayables),
                'delta_pct' => null,
                'trend' => $supplierDebt > 0 ? 'down' : 'neutral',
                'good_direction' => 'down',
            ];
            $kpis[] = [
                'label' => 'Nợ phải trả NTP',
                'value' => BiFormattingHelper::formatVnd($subcontractorDebt),
                'unit' => 'Công nợ nhà thầu phụ',
                'delta' => 'NCC + NTP: ' . BiFormattingHelper::formatVnd($totalPayables),
                'delta_pct' => null,
                'trend' => $subcontractorDebt > 0 ? 'down' : 'neutral',
                'good_direction' => 'down',
            ];
            $kpis[] = [
                'label' => 'Lợi nhuận dự kiến',
                'value' => BiFormattingHelper::formatVnd($projectedProfit),
                'unit' => 'Biên dự kiến: ' . BiFormattingHelper::formatPercent($projectedMargin),
                'subvalue' => 'Sau trừ nợ NCC & NTP: ' . BiFormattingHelper::formatVnd($totalPayables),
                'delta' => 'Nợ phải chi: ' . BiFormattingHelper::formatVnd($totalPayables),
                'delta_pct' => $projectedMargin,
                'trend' => $projectedProfit >= 0 ? 'up' : 'down',
                'good_direction' => 'up',
                'highlight' => true,
                'status_label' => $projectedProfit < 0 ? 'Âm sau công nợ' : ($projectedMargin >= 12 ? 'An toàn' : 'Biên mỏng'),
                'status_tone' => $projectedProfit < 0 ? 'negative' : ($projectedMargin >= 12 ? 'positive' : 'warning'),
            ];
        } else {
            $kpis[] = [
                'label' => 'Biên lợi nhuận',
                'value' => BiFormattingHelper::formatPercent($current['net_margin']),
                'unit' => 'Kỳ trước: ' . BiFormattingHelper::formatPercent($previous['net_margin']),
                'delta' => ($marginDiff > 0 ? '+' : '') . number_format($marginDiff, 1, ',', '.') . ' đ%',
                'delta_pct' => $marginDiff,
                'trend' => abs($marginDiff) < 0.05 ? 'neutral' : ($marginDiff > 0 ? 'up' : 'down'),
                'good_direction' => 'up',
                'status_label' => $current['net_margin'] >= 15 ? 'Tốt' : ($current['net_margin'] >= 8 ? 'Ổn định' : 'Biên mỏng'),
                'status_tone' => $current['net_margin'] >= 15 ? 'positive' : ($current['net_margin'] >= 8 ? 'neutral' : 'warning'),
            ];
        }

        // Charts
        $charts = [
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
        ];

        if ($includePayables) {
            $payablesRaw = [
                $current['revenue'],
                $current['total_costs'],
                $supplierDebt,
                $subcontractorDebt,
                $projectedProfit,
            ];
            $payablesUnit = BiFormattingHelper::chooseChartUnit($payablesRaw);
            $waterfallChart = [
                'title' => 'Cầu Lợi nhuận dự kiến sau công nợ NCC & NTP',
                'type' => 'waterfall',
                'unit' => $payablesUnit['unit'],
                'labels' => ['Doanh thu', 'Chi phí', 'Nợ NCC', 'Nợ NTP', 'LN dự kiến'],
                'items' => [
                    ['label' => 'Doanh thu', 'value' => $current['revenue'], 'kind' => 'start'],
                    ['label' => 'Chi phí', 'value' => -$current['total_costs'], 'kind' => 'decrease'],
                    ['label' => 'Nợ NCC', 'value' => -$supplierDebt, 'kind' => 'decrease'],
                    ['label' => 'Nợ NTP', 'value' => -$subcontractorDebt, 'kind' => 'decrease'],
                    ['label' => 'LN dự kiến', 'value' => $projectedProfit, 'kind' => 'total'],
                ],
                'series' => [
                    [
                        'name' => 'Giá trị',
                        'color' => '#0EA5E9',
                        'data' => BiFormattingHelper::scaleSeries($payablesRaw, $payablesUnit),
                    ],
                ],
            ];
            array_unshift($charts, $waterfallChart);
        }

        // Table rows
        $tableRows = [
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
        ];

        if ($includePayables) {
            $tableRows[] = [
                'Lợi nhuận ròng',
                BiFormattingHelper::formatVndTable($current['net_profit']),
                BiFormattingHelper::formatVndTable($previous['net_profit']),
                $profitDelta['delta_label'],
                $profitDelta['pct_label'],
            ];
            $tableRows[] = [
                'Nợ phải trả NCC',
                BiFormattingHelper::formatVndTable($supplierDebt),
                '—',
                '—',
                '—',
            ];
            $tableRows[] = [
                'Nợ phải trả NTP',
                BiFormattingHelper::formatVndTable($subcontractorDebt),
                '—',
                '—',
                '—',
            ];
            $tableRows[] = [
                'Tổng nợ phải chi',
                BiFormattingHelper::formatVndTable($totalPayables),
                '—',
                '—',
                '—',
            ];

            $summaryRow = [
                'Lợi nhuận dự kiến (sau nợ NCC & NTP)',
                BiFormattingHelper::formatVndTable($projectedProfit),
                '—',
                '—',
                '—',
            ];
        } else {
            $summaryRow = [
                'Lợi nhuận ròng',
                BiFormattingHelper::formatVndTable($current['net_profit']),
                BiFormattingHelper::formatVndTable($previous['net_profit']),
                $profitDelta['delta_label'],
                $profitDelta['pct_label'],
            ];
        }

        // Executive callout banner
        if ($includePayables) {
            $projMargin = $current['revenue'] > 0 ? round(($projectedProfit / $current['revenue']) * 100, 1) : 0.0;
            $calloutTone = $projectedProfit < 0 ? 'negative' : ($projMargin >= 12 ? 'positive' : 'warning');
            $calloutText = $projectedProfit < 0
                ? 'Lợi nhuận dự kiến âm ' . BiFormattingHelper::formatVnd($projectedProfit) . ' sau khi trừ công nợ NCC & NTP (' . BiFormattingHelper::formatVnd($totalPayables) . '). Cần rà soát thu hồi công nợ và chi phí ngay.'
                : 'Lợi nhuận dự kiến đạt ' . BiFormattingHelper::formatVnd($projectedProfit) . ' (biên ' . BiFormattingHelper::formatPercent($projMargin) . ') sau khi trừ ' . BiFormattingHelper::formatVnd($totalPayables) . ' nợ NCC & NTP.';
        } else {
            $calloutTone = $current['net_profit'] < 0 ? 'negative' : ($current['net_margin'] >= 15 ? 'positive' : 'warning');
            $calloutText = $current['net_profit'] < 0
                ? 'Lợi nhuận ròng kỳ này âm ' . BiFormattingHelper::formatVnd($current['net_profit']) . ' (Doanh thu ' . BiFormattingHelper::formatVnd($current['revenue']) . ' vs Chi phí ' . BiFormattingHelper::formatVnd($current['total_costs']) . ').'
                : 'Lợi nhuận ròng đạt ' . BiFormattingHelper::formatVnd($current['net_profit']) . ' với biên ' . BiFormattingHelper::formatPercent($current['net_margin']) . ' (' . $profitDelta['pct_label'] . ' so với kỳ trước).';
        }

        return [
            'title' => $title,
            'subtitle' => $subtitle,
            'caption' => $caption,
            'period_label' => $period['comparison_label'],
            'scope_badge' => $project !== null ? "Dự án {$project->code}" : ($isGlobal ? 'Toàn công ty' : count($projectIds) . ' dự án'),
            'theme' => (string) config('zalo_bot.bi_renderer.theme', 'executive_light'),
            'layout' => 'mobile_portrait',
            'callout' => [
                'tone' => $calloutTone,
                'title' => 'Tóm tắt điều hành',
                'text' => $calloutText,
            ],
            'kpis' => $kpis,
            'charts' => $charts,
            'table' => [
                'title' => "So sánh Chi tiết ({$period['comparison_label']})",
                'headers' => ['Chỉ tiêu', $period['label'], $period['prev_label'], 'Chênh lệch', '%'],
                'alignments' => ['left', 'right', 'right', 'right', 'right'],
                'rows' => $tableRows,
                'summary_row' => $summaryRow,
            ],
            'footer_note' => BiFormattingHelper::footerNote($portfolioNote),
        ];
    }

    /**
     * Find project by exact code (case-insensitive), numeric ID, or partial code/name within visible IDs.
     *
     * @param  array<int, int>  $visibleIds
     */
    private function findProject(string $target, array $visibleIds): ?Project
    {
        $query = Project::whereIn('id', $visibleIds);

        // 1. Exact code match (case-insensitive)
        $byCode = (clone $query)->whereRaw('LOWER(code) = ?', [mb_strtolower($target)])->first();
        if ($byCode) {
            return $byCode;
        }

        // 2. Numeric ID
        if (ctype_digit($target)) {
            $byId = (clone $query)->where('id', (int) $target)->first();
            if ($byId) {
                return $byId;
            }
        }

        // 3. Partial match on code or name
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $target) . '%';

        return (clone $query)
            ->where(function ($q) use ($like) {
                $q->where('code', 'like', $like)
                    ->orWhere('name', 'like', $like);
            })
            ->orderByDesc('updated_at')
            ->first();
    }

    /**
     * Strict read-only Subcontractor payables total for the given active project IDs.
     *
     * @param  array<int, int>  $projectIds
     */
    private function computeSubcontractorPayablesTotal(array $projectIds): float
    {
        if (empty($projectIds)) {
            return 0.0;
        }

        $excluded = ['draft', 'rejected', 'cancelled'];
        $subs = Subcontractor::select('id', 'project_id', 'total_quote', 'total_paid')
            ->whereIn('project_id', $projectIds)
            ->withSum(['payments as paid_sum' => fn ($q) => $q->whereIn('status', ['paid', 'accountant_confirmed'])], 'amount')
            ->withSum(['payments as valid_pay_sum' => fn ($q) => $q->whereNotIn('status', $excluded)], 'amount')
            ->withSum(['acceptances as accepted_sum' => fn ($q) => $q->whereNotIn('status', $excluded)], 'accepted_amount')
            ->get();

        $total = 0.0;
        foreach ($subs as $s) {
            $paid = (float) ($s->paid_sum ?? 0);
            $effectiveQuote = max(
                (float) ($s->total_quote ?? 0),
                (float) ($s->valid_pay_sum ?? 0),
                (float) ($s->accepted_sum ?? 0),
                $paid
            );
            $total += max(0.0, $effectiveQuote - $paid);
        }

        return $total;
    }

    /**
     * Strict read-only Supplier payables total (filters out soft-deleted Suppliers and Projects).
     *
     * @param  array<int, int>  $projectIds
     */
    private function computeSupplierPayablesTotal(array $projectIds, bool $isGlobal): float
    {
        if (! $isGlobal && empty($projectIds)) {
            return 0.0;
        }

        $excluded = ['draft', 'rejected', 'cancelled'];
        $scope = static function ($q) use ($projectIds, $isGlobal) {
            if ($isGlobal) {
                return $q->where(fn ($sq) => $sq->whereNull('project_id')->orWhereIn('project_id', $projectIds));
            }

            return $q->whereIn('project_id', $projectIds);
        };

        $bills = $scope(MaterialBill::whereNotNull('supplier_id')->whereHas('supplier')->whereNotIn('status', $excluded))
            ->selectRaw('supplier_id, SUM(total_amount) as total')
            ->groupBy('supplier_id')
            ->pluck('total', 'supplier_id');

        $accepts = $scope(SupplierAcceptance::whereNotNull('supplier_id')->whereHas('supplier')->whereNotIn('status', $excluded))
            ->selectRaw('supplier_id, SUM(accepted_amount) as total')
            ->groupBy('supplier_id')
            ->pluck('total', 'supplier_id');

        $costs = $scope(Cost::whereNotNull('supplier_id')->whereHas('supplier')->whereNull('material_bill_id')->whereNotIn('status', $excluded))
            ->selectRaw('supplier_id, SUM(amount) as total')
            ->groupBy('supplier_id')
            ->pluck('total', 'supplier_id');

        $supplierIds = $bills->keys()->merge($accepts->keys())->merge($costs->keys())->unique()->values();
        if ($supplierIds->isEmpty()) {
            return 0.0;
        }

        $paidBills = $scope(MaterialBill::whereIn('supplier_id', $supplierIds)->where('status', 'approved'))
            ->selectRaw('supplier_id, SUM(total_amount) as total')
            ->groupBy('supplier_id')
            ->pluck('total', 'supplier_id');

        $paidCosts = $scope(Cost::whereIn('supplier_id', $supplierIds)->whereNull('material_bill_id')->where('status', 'approved'))
            ->selectRaw('supplier_id, SUM(amount) as total')
            ->groupBy('supplier_id')
            ->pluck('total', 'supplier_id');

        $total = 0.0;
        foreach ($supplierIds as $id) {
            $created = (float) ($bills[$id] ?? 0) + (float) ($accepts[$id] ?? 0) + (float) ($costs[$id] ?? 0);
            $paid = (float) ($paidBills[$id] ?? 0) + (float) ($paidCosts[$id] ?? 0);
            $total += max(0.0, max($created, $paid) - $paid);
        }

        return $total;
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
