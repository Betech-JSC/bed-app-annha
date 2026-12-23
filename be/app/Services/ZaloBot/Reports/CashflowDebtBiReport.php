<?php

declare(strict_types=1);

namespace App\Services\ZaloBot\Reports;

use App\Models\AdditionalCost;
use App\Models\Contract;
use App\Models\Cost;
use App\Models\MaterialBill;
use App\Models\PettyCashTransaction;
use App\Models\Project;
use App\Models\ProjectPayment;
use App\Models\Subcontractor;
use App\Models\Supplier;
use App\Models\SupplierAcceptance;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Power BI Report Builder: Dòng tiền (dongtien) & Công nợ Phải thu / Phải trả (congno).
 *
 * Reuses exact BED CRM formulas from CrmDashboardController & ProjectReportingService
 * in strict read-only mode (zero DB mutations).
 */
class CashflowDebtBiReport
{
    /**
     * Build Power BI dashboard spec for `/bc dongtien [thang | YYYY-MM | quy | nam]`.
     *
     * @param  array{period?: string|null}  $params
     * @return array<string, mixed>
     */
    public function buildCashflow(User $user, array $params = []): array
    {
        $period = BiFormattingHelper::resolvePeriod($params['period'] ?? null);
        $isGlobal = BiFormattingHelper::hasGlobalFinanceAccess($user);
        $projectIds = BiFormattingHelper::getVisibleProjectIds($user, true);

        $current = $this->computeCashflowInRange($period['start'], $period['end'], $isGlobal, $projectIds);
        $previous = $this->computeCashflowInRange($period['prev_start'], $period['prev_end'], $isGlobal, $projectIds);

        // Cash balance (Tồn quỹ sổ quỹ hoặc dòng tiền ròng lũy kế)
        $pettyCashBalance = $this->computePettyCashBalance($isGlobal, $projectIds);
        $cumulativeNet = $this->computeCumulativeNetCashflow($isGlobal, $projectIds);
        $cashBalance = abs($pettyCashBalance) > 0.01 ? $pettyCashBalance : $cumulativeNet;
        $cashBalanceLabel = abs($pettyCashBalance) > 0.01 ? 'Sổ quỹ tiền mặt' : 'Dòng tiền lũy kế';

        $inflowDelta = BiFormattingHelper::computeDelta($current['inflow'], $previous['inflow']);
        $outflowDelta = BiFormattingHelper::computeDelta($current['outflow'], $previous['outflow']);
        $netDelta = BiFormattingHelper::computeDelta($current['net'], $previous['net']);

        // 6-month trend + running cumulative net
        $anchor = $period['end']->copy()->min(Carbon::now())->startOfMonth();
        $firstMonthStart = $anchor->copy()->subMonths(5)->startOfMonth();
        $runningNet = $this->computeOpeningNetBefore($firstMonthStart, $isGlobal, $projectIds);

        $labels = [];
        $inflows = [];
        $outflows = [];
        $nets = [];
        $tableRows = [];
        $sumIn = 0.0;
        $sumOut = 0.0;

        for ($i = 5; $i >= 0; $i--) {
            $mStart = $anchor->copy()->subMonths($i)->startOfMonth();
            $mEnd = $mStart->copy()->endOfMonth();
            $m = $this->computeCashflowInRange($mStart, $mEnd, $isGlobal, $projectIds);

            $runningNet += $m['net'];
            $sumIn += $m['inflow'];
            $sumOut += $m['outflow'];

            $mLabel = 'T' . $mStart->format('m/y');
            $labels[] = $mLabel;
            $inflows[] = $m['inflow'];
            $outflows[] = $m['outflow'];
            $nets[] = $m['net'];

            $tableRows[] = [
                $mLabel,
                BiFormattingHelper::formatVndTable($m['inflow']),
                BiFormattingHelper::formatVndTable($m['outflow']),
                BiFormattingHelper::formatVndTable($m['net'], true),
                BiFormattingHelper::formatVndTable($runningNet, true),
            ];
        }

        $chartUnit = BiFormattingHelper::chooseChartUnit(array_merge($inflows, $outflows, $nets));

        $cfCalloutTone = $current['net'] < 0 ? 'negative' : ($cashBalance < 0 ? 'warning' : 'positive');
        $cfCalloutText = $current['net'] < 0
            ? 'Dòng tiền ròng kỳ này âm ' . BiFormattingHelper::formatVnd($current['net'], true) . ' (Thu ' . BiFormattingHelper::formatVnd($current['inflow']) . ' vs Chi ' . BiFormattingHelper::formatVnd($current['outflow']) . '). Tồn quỹ hiện tại: ' . BiFormattingHelper::formatVnd($cashBalance) . '.'
            : 'Dòng tiền ròng kỳ này dương ' . BiFormattingHelper::formatVnd($current['net'], true) . ', số dư/tồn quỹ hiện đạt ' . BiFormattingHelper::formatVnd($cashBalance) . '.';

        return [
            'title' => 'Báo cáo Dòng tiền (Cash Flow)',
            'subtitle' => 'Thực thu Khách hàng vs Thực chi & Tồn quỹ 6 tháng',
            'period_label' => $period['comparison_label'],
            'scope_badge' => $isGlobal ? 'Toàn công ty' : count($projectIds) . ' dự án',
            'theme' => (string) config('zalo_bot.bi_renderer.theme', 'executive_light'),
            'layout' => 'mobile_portrait',
            'callout' => [
                'tone' => $cfCalloutTone,
                'title' => 'Tình trạng dòng tiền',
                'text' => $cfCalloutText,
            ],
            'kpis' => [
                [
                    'label' => 'Tổng Thu kỳ',
                    'value' => BiFormattingHelper::formatVnd($current['inflow']),
                    'unit' => 'Tiền vào thực tế',
                    'delta' => $inflowDelta['delta_label'],
                    'delta_pct' => $inflowDelta['delta_pct'],
                    'trend' => $inflowDelta['trend'],
                    'good_direction' => 'up',
                ],
                [
                    'label' => 'Tổng Chi kỳ',
                    'value' => BiFormattingHelper::formatVnd($current['outflow']),
                    'unit' => 'Tiền ra đã duyệt',
                    'delta' => $outflowDelta['delta_label'],
                    'delta_pct' => $outflowDelta['delta_pct'],
                    'trend' => $outflowDelta['trend'],
                    'good_direction' => 'down',
                ],
                [
                    'label' => 'Dòng tiền ròng',
                    'value' => BiFormattingHelper::formatVnd($current['net'], true),
                    'unit' => 'Thu - Chi trong kỳ',
                    'delta' => $netDelta['delta_label'],
                    'delta_pct' => $netDelta['delta_pct'],
                    'trend' => $netDelta['trend'],
                    'good_direction' => 'up',
                    'highlight' => true,
                    'status_label' => $current['net'] >= 0 ? 'Dương dòng tiền' : 'Thâm hụt kỳ',
                    'status_tone' => $current['net'] >= 0 ? 'positive' : 'negative',
                ],
                [
                    'label' => 'Số dư / Tồn quỹ',
                    'value' => BiFormattingHelper::formatVnd($cashBalance),
                    'unit' => $cashBalanceLabel,
                    'delta' => 'Lũy kế: ' . BiFormattingHelper::formatVnd($cumulativeNet),
                    'delta_pct' => null,
                    'trend' => $cashBalance >= 0 ? 'up' : 'down',
                    'good_direction' => 'up',
                ],
            ],
            'charts' => [
                [
                    'title' => 'Xu hướng Dòng tiền 6 tháng gần nhất',
                    'type' => 'combo',
                    'unit' => $chartUnit['unit'],
                    'labels' => $labels,
                    'series' => [
                        [
                            'name' => 'Tiền vào',
                            'type' => 'bar',
                            'color' => '#10B981',
                            'data' => BiFormattingHelper::scaleSeries($inflows, $chartUnit),
                        ],
                        [
                            'name' => 'Tiền ra',
                            'type' => 'bar',
                            'color' => '#EF4444',
                            'data' => BiFormattingHelper::scaleSeries($outflows, $chartUnit),
                        ],
                        [
                            'name' => 'Dòng tiền ròng',
                            'type' => 'line',
                            'color' => '#2563EB',
                            'data' => BiFormattingHelper::scaleSeries($nets, $chartUnit),
                        ],
                    ],
                ],
            ],
            'table' => [
                'title' => 'Bảng Dòng tiền theo Tháng (6 tháng)',
                'headers' => ['Tháng', 'Tiền vào', 'Tiền ra', 'Ròng', 'Lũy kế'],
                'alignments' => ['left', 'right', 'right', 'right', 'right'],
                'rows' => $tableRows,
                'summary_row' => [
                    'Tổng 6 tháng',
                    BiFormattingHelper::formatVndTable($sumIn),
                    BiFormattingHelper::formatVndTable($sumOut),
                    BiFormattingHelper::formatVndTable($sumIn - $sumOut, true),
                    BiFormattingHelper::formatVndTable($runningNet, true),
                ],
            ],
            'footer_note' => BiFormattingHelper::footerNote(
                $isGlobal ? 'Toàn công ty' : ('Phạm vi: ' . count($projectIds) . ' dự án')
            ),
        ];
    }

    /**
     * Build Power BI dashboard spec for `/bc congno`.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function buildDebt(User $user, array $params = []): array
    {
        $isGlobal = BiFormattingHelper::hasGlobalFinanceAccess($user);
        $projectIds = BiFormattingHelper::getVisibleProjectIds($user, true);

        // 1. Customer Receivables by project (Contract + AdditionalCost - Paid ProjectPayment)
        $receivableRows = $this->computeCustomerReceivables($projectIds);
        $totalContractValue = array_sum(array_column($receivableRows, 'total_value'));
        $totalCollected = array_sum(array_column($receivableRows, 'paid'));
        $totalReceivables = array_sum(array_column($receivableRows, 'remaining'));
        $collectedPct = $totalContractValue > 0
            ? round(($totalCollected / $totalContractValue) * 100, 1)
            : 0.0;

        // 2. Payables: Subcontractors + Suppliers (strict read-only)
        $subPayables = $this->computeSubcontractorPayables($projectIds);
        $supPayables = $this->computeSupplierPayables($projectIds, $isGlobal);
        $allPayables = array_merge($subPayables['details'], $supPayables['details']);
        usort($allPayables, static fn ($a, $b) => $b['debt'] <=> $a['debt']);

        $totalPayables = (float) $subPayables['total'] + (float) $supPayables['total'];
        $netDebt = $totalReceivables - $totalPayables;

        // Chart 1: Top 6 projects (Đã thu vs Còn phải thu)
        $topReceivables = array_slice($receivableRows, 0, 6);
        $recChartUnit = BiFormattingHelper::chooseChartUnit(array_merge(
            array_column($topReceivables, 'paid'),
            array_column($topReceivables, 'remaining')
        ));

        // Chart 2: Top 6 partners payables (Horizontal bar)
        $topPayables = array_slice($allPayables, 0, 6);
        $payChartUnit = BiFormattingHelper::chooseChartUnit(array_column($topPayables, 'debt'));

        $charts = [];
        if (! empty($topReceivables)) {
            $charts[] = [
                'title' => 'Công nợ Phải thu Khách hàng theo Dự án (Top 6)',
                'type' => 'horizontal_bar',
                'unit' => $recChartUnit['unit'],
                'labels' => array_map(
                    static function ($r): string {
                        $code = trim((string) ($r['code'] ?? ''));
                        $name = trim((string) ($r['name'] ?? ''));
                        $full = ($code !== '' && $name !== '' && $code !== $name) ? "{$code} — {$name}" : ($name ?: $code);

                        return BiFormattingHelper::truncate($full, 120);
                    },
                    $topReceivables
                ),
                'series' => [
                    [
                        'name' => 'Đã thu',
                        'color' => '#10B981',
                        'data' => BiFormattingHelper::scaleSeries(array_column($topReceivables, 'paid'), $recChartUnit),
                    ],
                    [
                        'name' => 'Còn phải thu',
                        'color' => '#F59E0B',
                        'data' => BiFormattingHelper::scaleSeries(array_column($topReceivables, 'remaining'), $recChartUnit),
                    ],
                ],
            ];
        } else {
            $charts[] = [
                'title' => 'Tổng hợp Công nợ Phải thu vs Phải trả',
                'type' => 'bar',
                'unit' => 'VNĐ',
                'labels' => ['Phải thu KH', 'Đã thu KH', 'Phải trả ĐT'],
                'series' => [
                    [
                        'name' => 'Giá trị',
                        'color' => '#2563EB',
                        'data' => [0, 0, 0],
                    ],
                ],
            ];
        }

        if (! empty($topPayables)) {
            $charts[] = [
                'title' => 'Top Phải trả Nhà thầu phụ & Nhà cung cấp',
                'type' => 'horizontal_bar',
                'unit' => $payChartUnit['unit'],
                'labels' => array_map(
                    static fn ($p) => BiFormattingHelper::truncate("[{$p['type']}] {$p['name']}", 120),
                    $topPayables
                ),
                'series' => [
                    [
                        'name' => 'Còn phải trả',
                        'color' => '#EF4444',
                        'data' => BiFormattingHelper::scaleSeries(array_column($topPayables, 'debt'), $payChartUnit),
                    ],
                ],
            ];
        }

        // Combined comparison table: top 5 receivables + top 5 payables
        $tableRows = [];
        foreach (array_slice($receivableRows, 0, 5) as $r) {
            $pct = $r['total_value'] > 0 ? round(($r['paid'] / $r['total_value']) * 100, 1) : 0.0;
            $code = trim((string) ($r['code'] ?? ''));
            $name = trim((string) ($r['name'] ?? ''));
            $fullName = ($code !== '' && $name !== '' && $code !== $name) ? "{$code} — {$name}" : ($name ?: $code);
            $tableRows[] = [
                BiFormattingHelper::truncate($fullName, 120),
                'Phải thu',
                BiFormattingHelper::formatVndTable($r['total_value']),
                BiFormattingHelper::formatVndTable($r['paid']),
                BiFormattingHelper::formatVndTable($r['remaining']),
                BiFormattingHelper::formatPercent($pct),
            ];
        }
        foreach (array_slice($allPayables, 0, 5) as $p) {
            $pct = $p['total_quote'] > 0 ? round(($p['paid'] / $p['total_quote']) * 100, 1) : 0.0;
            $tableRows[] = [
                BiFormattingHelper::truncate($p['name'], 120),
                'Trả ' . $p['type'],
                BiFormattingHelper::formatVndTable($p['total_quote']),
                BiFormattingHelper::formatVndTable($p['paid']),
                BiFormattingHelper::formatVndTable($p['debt']),
                BiFormattingHelper::formatPercent($pct),
            ];
        }

        if (empty($tableRows)) {
            $tableRows[] = ['Chưa có dữ liệu công nợ', '—', '0', '0', '0', '0%'];
        }

        $debtCalloutTone = $netDebt < 0 ? 'negative' : ($collectedPct < 50 ? 'warning' : 'positive');
        $debtCalloutText = 'Công nợ ròng ' . BiFormattingHelper::formatVnd($netDebt, true) . ' (Phải thu KH ' . BiFormattingHelper::formatVnd($totalReceivables) . ' vs Phải trả NTP/NCC ' . BiFormattingHelper::formatVnd($totalPayables) . ', tỷ lệ thu đạt ' . BiFormattingHelper::formatPercent($collectedPct) . ').';

        return [
            'title' => 'Báo cáo Công nợ Phải thu & Phải trả',
            'subtitle' => 'Đối chiếu Công nợ Khách hàng vs Nhà thầu phụ & NCC',
            'period_label' => 'Tính đến ' . Carbon::now()->format('d/m/Y'),
            'scope_badge' => $isGlobal ? 'Toàn công ty' : count($projectIds) . ' dự án',
            'theme' => (string) config('zalo_bot.bi_renderer.theme', 'executive_light'),
            'layout' => 'mobile_portrait',
            'callout' => [
                'tone' => $debtCalloutTone,
                'title' => 'Cân đối công nợ',
                'text' => $debtCalloutText,
            ],
            'kpis' => [
                [
                    'label' => 'Phải thu Khách hàng',
                    'value' => BiFormattingHelper::formatVnd($totalReceivables),
                    'unit' => 'Tổng HĐ: ' . BiFormattingHelper::formatVnd($totalContractValue),
                    'delta' => count($receivableRows) . ' dự án',
                    'delta_pct' => null,
                    'trend' => 'neutral',
                    'good_direction' => 'down',
                ],
                [
                    'label' => 'Đã thu Khách hàng',
                    'value' => BiFormattingHelper::formatVnd($totalCollected),
                    'unit' => 'Tỷ lệ thu: ' . BiFormattingHelper::formatPercent($collectedPct),
                    'delta' => BiFormattingHelper::formatPercent($collectedPct),
                    'delta_pct' => $collectedPct,
                    'trend' => $collectedPct >= 50 ? 'up' : 'neutral',
                    'good_direction' => 'up',
                    'progress' => min(100.0, max(0.0, $collectedPct)),
                    'target_label' => 'Tiến độ thu KH',
                ],
                [
                    'label' => 'Phải trả Thầu phụ/NCC',
                    'value' => BiFormattingHelper::formatVnd($totalPayables),
                    'unit' => 'NTP: ' . BiFormattingHelper::formatVnd($subPayables['total']) . ' | NCC: ' . BiFormattingHelper::formatVnd($supPayables['total']),
                    'delta' => count($allPayables) . ' đối tác',
                    'delta_pct' => null,
                    'trend' => $totalPayables > 0 ? 'down' : 'neutral',
                    'good_direction' => 'down',
                ],
                [
                    'label' => 'Công nợ ròng',
                    'value' => BiFormattingHelper::formatVnd($netDebt, true),
                    'unit' => 'Phải thu - Phải trả',
                    'delta' => $netDebt >= 0 ? 'Dương (Thu > Trả)' : 'Âm (Trả > Thu)',
                    'delta_pct' => null,
                    'trend' => $netDebt >= 0 ? 'up' : 'down',
                    'good_direction' => 'up',
                    'highlight' => true,
                    'status_label' => $netDebt >= 0 ? 'Thu lớn hơn Trả' : 'Áp lực chi trả',
                    'status_tone' => $netDebt >= 0 ? 'positive' : 'negative',
                ],
            ],
            'charts' => $charts,
            'table' => [
                'title' => 'Chi tiết Công nợ Trọng yếu',
                'headers' => ['Dự án / Đối tác', 'Loại', 'Giá trị', 'Đã TT', 'Còn nợ', '% Đã TT'],
                'alignments' => ['left', 'left', 'right', 'right', 'right', 'right'],
                'rows' => $tableRows,
                'summary_row' => [
                    'Công nợ ròng',
                    'Thu - Trả',
                    BiFormattingHelper::formatVndTable($totalContractValue),
                    BiFormattingHelper::formatVndTable($totalCollected),
                    BiFormattingHelper::formatVndTable($netDebt, true),
                    BiFormattingHelper::formatPercent($collectedPct),
                ],
            ],
            'footer_note' => BiFormattingHelper::footerNote(
                $isGlobal ? 'Toàn công ty' : ('Phạm vi: ' . count($projectIds) . ' dự án')
            ),
        ];
    }

    /**
     * @param  array<int, int>  $projectIds
     * @return array{inflow: float, outflow: float, net: float}
     */
    private function computeCashflowInRange(Carbon $start, Carbon $end, bool $isGlobal, array $projectIds): array
    {
        $inflow = 0.0;
        $outflow = 0.0;

        if ($isGlobal || ! empty($projectIds)) {
            $payQuery = ProjectPayment::whereIn('status', ['paid', 'confirmed'])
                ->whereBetween('paid_date', [$start, $end]);

            $costQuery = Cost::where('status', 'approved')
                ->whereBetween('cost_date', [$start, $end]);

            if ($isGlobal) {
                $payQuery->whereHas('project', fn ($q) => $q->where('status', '!=', 'cancelled'));
                $costQuery->where(function ($q) {
                    $q->whereNull('project_id')
                        ->orWhereHas('project', fn ($pq) => $pq->where('status', '!=', 'cancelled'));
                });
            } else {
                $payQuery->whereIn('project_id', $projectIds);
                $costQuery->whereIn('project_id', $projectIds);
            }

            $inflow = (float) ($payQuery->sum(DB::raw('COALESCE(actual_amount, amount)')) ?: 0);
            $outflow = (float) ($costQuery->sum('amount') ?: 0);
        }

        return [
            'inflow' => $inflow,
            'outflow' => $outflow,
            'net' => $inflow - $outflow,
        ];
    }

    /**
     * @param  array<int, int>  $projectIds
     */
    private function computeOpeningNetBefore(Carbon $beforeDate, bool $isGlobal, array $projectIds): float
    {
        if (! $isGlobal && empty($projectIds)) {
            return 0.0;
        }

        $payQuery = ProjectPayment::whereIn('status', ['paid', 'confirmed'])
            ->where(fn ($q) => $q->where('paid_date', '<', $beforeDate)->orWhereNull('paid_date'));

        $costQuery = Cost::where('status', 'approved')
            ->where(fn ($q) => $q->where('cost_date', '<', $beforeDate)->orWhereNull('cost_date'));

        if ($isGlobal) {
            $payQuery->whereHas('project', fn ($q) => $q->where('status', '!=', 'cancelled'));
            $costQuery->where(function ($q) {
                $q->whereNull('project_id')
                    ->orWhereHas('project', fn ($pq) => $pq->where('status', '!=', 'cancelled'));
            });
        } else {
            $payQuery->whereIn('project_id', $projectIds);
            $costQuery->whereIn('project_id', $projectIds);
        }

        $in = (float) ($payQuery->sum(DB::raw('COALESCE(actual_amount, amount)')) ?: 0);
        $out = (float) ($costQuery->sum('amount') ?: 0);

        return $in - $out;
    }

    /**
     * @param  array<int, int>  $projectIds
     */
    private function computePettyCashBalance(bool $isGlobal, array $projectIds): float
    {
        if (! $isGlobal && empty($projectIds)) {
            return 0.0;
        }

        $query = PettyCashTransaction::where('status', 'completed');
        if ($isGlobal) {
            $query->where(fn ($q) => $q->whereNull('project_id')->orWhereHas('project'));
        } else {
            $query->whereIn('project_id', $projectIds);
        }

        $in = (float) ((clone $query)->where('type', 'inflow')->sum('amount') ?: 0);
        $out = (float) ((clone $query)->where('type', 'outflow')->sum('amount') ?: 0);

        return $in - $out;
    }

    /**
     * @param  array<int, int>  $projectIds
     */
    private function computeCumulativeNetCashflow(bool $isGlobal, array $projectIds): float
    {
        if (! $isGlobal && empty($projectIds)) {
            return 0.0;
        }

        $payQuery = ProjectPayment::whereIn('status', ['paid', 'confirmed']);
        $costQuery = Cost::where('status', 'approved');

        if ($isGlobal) {
            $payQuery->whereHas('project', fn ($q) => $q->where('status', '!=', 'cancelled'));
            $costQuery->where(function ($q) {
                $q->whereNull('project_id')
                    ->orWhereHas('project', fn ($pq) => $pq->where('status', '!=', 'cancelled'));
            });
        } else {
            $payQuery->whereIn('project_id', $projectIds);
            $costQuery->whereIn('project_id', $projectIds);
        }

        $in = (float) ($payQuery->sum(DB::raw('COALESCE(actual_amount, amount)')) ?: 0);
        $out = (float) ($costQuery->sum('amount') ?: 0);

        return $in - $out;
    }

    /**
     * @param  array<int, int>  $projectIds
     * @return array<int, array{id: int, code: string, name: string, total_value: float, paid: float, remaining: float}>
     */
    private function computeCustomerReceivables(array $projectIds): array
    {
        if (empty($projectIds)) {
            return [];
        }

        $projects = Project::whereIn('id', $projectIds)->get(['id', 'code', 'name']);

        $contracts = Contract::whereIn('project_id', $projectIds)
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->selectRaw('project_id, SUM(contract_value) as total')
            ->groupBy('project_id')
            ->pluck('total', 'project_id');

        $additionals = AdditionalCost::whereIn('project_id', $projectIds)
            ->whereIn('status', ['approved', 'confirmed', 'customer_paid'])
            ->selectRaw('project_id, SUM(amount) as total')
            ->groupBy('project_id')
            ->pluck('total', 'project_id');

        $paids = ProjectPayment::whereIn('project_id', $projectIds)
            ->whereIn('status', ['paid', 'confirmed'])
            ->selectRaw('project_id, SUM(COALESCE(actual_amount, amount)) as total')
            ->groupBy('project_id')
            ->pluck('total', 'project_id');

        $rows = [];
        foreach ($projects as $p) {
            $totalValue = (float) ($contracts[$p->id] ?? 0) + (float) ($additionals[$p->id] ?? 0);
            $paid = (float) ($paids[$p->id] ?? 0);
            $remaining = max(0.0, $totalValue - $paid);

            if ($totalValue <= 0 && $paid <= 0) {
                continue;
            }

            $rows[] = [
                'id' => (int) $p->id,
                'code' => (string) ($p->code ?? ''),
                'name' => (string) ($p->name ?: $p->code ?: ('DA #' . $p->id)),
                'total_value' => $totalValue,
                'paid' => $paid,
                'remaining' => $remaining,
            ];
        }

        usort($rows, static fn ($a, $b) => $b['remaining'] <=> $a['remaining']);

        return $rows;
    }

    /**
     * Strict read-only Subcontractor payables summary (matching CrmDashboardController formula).
     *
     * @param  array<int, int>  $projectIds
     * @return array{total: float, details: array<int, array{name: string, type: string, debt: float, paid: float, total_quote: float}>}
     */
    private function computeSubcontractorPayables(array $projectIds): array
    {
        if (empty($projectIds)) {
            return ['total' => 0.0, 'details' => []];
        }

        $excluded = ['draft', 'rejected', 'cancelled'];
        $subs = Subcontractor::select('id', 'name', 'project_id', 'total_quote', 'total_paid')
            ->whereIn('project_id', $projectIds)
            ->withSum(['payments as paid_sum' => fn ($q) => $q->whereIn('status', ['paid', 'accountant_confirmed'])], 'amount')
            ->withSum(['payments as valid_pay_sum' => fn ($q) => $q->whereNotIn('status', $excluded)], 'amount')
            ->withSum(['acceptances as accepted_sum' => fn ($q) => $q->whereNotIn('status', $excluded)], 'accepted_amount')
            ->get();

        $details = [];
        $total = 0.0;

        foreach ($subs as $s) {
            $paid = (float) ($s->paid_sum ?? 0);
            $effectiveQuote = max(
                (float) ($s->total_quote ?? 0),
                (float) ($s->valid_pay_sum ?? 0),
                (float) ($s->accepted_sum ?? 0),
                $paid
            );
            $debt = max(0.0, $effectiveQuote - $paid);
            if ($debt <= 0) {
                continue;
            }

            $total += $debt;
            $details[] = [
                'name' => (string) ($s->name ?: ('NTP #' . $s->id)),
                'type' => 'NTP',
                'debt' => $debt,
                'paid' => $paid,
                'total_quote' => $effectiveQuote,
            ];
        }

        usort($details, static fn ($a, $b) => $b['debt'] <=> $a['debt']);

        return ['total' => $total, 'details' => $details];
    }

    /**
     * Strict read-only Supplier payables summary (matching CrmDashboardController formula).
     *
     * @param  array<int, int>  $projectIds
     * @return array{total: float, details: array<int, array{name: string, type: string, debt: float, paid: float, total_quote: float}>}
     */
    private function computeSupplierPayables(array $projectIds, bool $isGlobal): array
    {
        if (! $isGlobal && empty($projectIds)) {
            return ['total' => 0.0, 'details' => []];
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
            return ['total' => 0.0, 'details' => []];
        }

        $paidBills = $scope(MaterialBill::whereIn('supplier_id', $supplierIds)->where('status', 'approved'))
            ->selectRaw('supplier_id, SUM(total_amount) as total')
            ->groupBy('supplier_id')
            ->pluck('total', 'supplier_id');

        $paidCosts = $scope(Cost::whereIn('supplier_id', $supplierIds)->whereNull('material_bill_id')->where('status', 'approved'))
            ->selectRaw('supplier_id, SUM(amount) as total')
            ->groupBy('supplier_id')
            ->pluck('total', 'supplier_id');

        $names = Supplier::whereIn('id', $supplierIds)->pluck('name', 'id');

        $details = [];
        $total = 0.0;

        foreach ($supplierIds as $id) {
            $created = (float) ($bills[$id] ?? 0) + (float) ($accepts[$id] ?? 0) + (float) ($costs[$id] ?? 0);
            $paid = (float) ($paidBills[$id] ?? 0) + (float) ($paidCosts[$id] ?? 0);
            $totalQuote = max($created, $paid);
            $debt = max(0.0, $totalQuote - $paid);
            if ($debt <= 0) {
                continue;
            }

            $total += $debt;
            $details[] = [
                'name' => (string) ($names[$id] ?? ('NCC #' . $id)),
                'type' => 'NCC',
                'debt' => $debt,
                'paid' => $paid,
                'total_quote' => $totalQuote,
            ];
        }

        usort($details, static fn ($a, $b) => $b['debt'] <=> $a['debt']);

        return ['total' => $total, 'details' => $details];
    }
}
