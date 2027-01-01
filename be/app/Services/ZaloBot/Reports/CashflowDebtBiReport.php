<?php

declare(strict_types=1);

namespace App\Services\ZaloBot\Reports;

use App\Constants\Permissions;
use App\Models\AdditionalCost;
use App\Models\Contract;
use App\Models\Cost;
use App\Models\MaterialBill;
use App\Models\PettyCashTransaction;
use App\Models\Project;
use App\Models\ProjectPayment;
use App\Models\Subcontractor;
use App\Models\SubcontractorPayment;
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
        $canCashflow = BiFormattingHelper::canAny($user, [
            Permissions::OPERATIONS_DASHBOARD_VIEW,
            Permissions::FINANCE_VIEW,
            Permissions::COMPANY_FINANCIAL_VIEW,
        ]);

        if (! $canCashflow) {
            return ['_error' => 'Tài khoản CRM của bạn chưa có quyền xem Báo cáo Dòng tiền.'];
        }

        $period = BiFormattingHelper::resolvePeriod($params['period'] ?? null);
        $canPettyCash = BiFormattingHelper::can($user, Permissions::OPERATIONS_DASHBOARD_VIEW);
        $canCompanyCosts = BiFormattingHelper::canAny($user, [
            Permissions::COMPANY_COST_VIEW,
            Permissions::OPERATIONS_DASHBOARD_VIEW,
            Permissions::COMPANY_FINANCIAL_VIEW,
        ]);
        $isGlobal = BiFormattingHelper::hasGlobalFinanceAccess($user) || $canPettyCash;
        $projectIds = BiFormattingHelper::getVisibleProjectIds($user, true);

        $current = $this->computeCashflowInRange($period['start'], $period['end'], $isGlobal, $projectIds, $canCompanyCosts);
        $previous = $this->computeCashflowInRange($period['prev_start'], $period['prev_end'], $isGlobal, $projectIds, $canCompanyCosts);

        // Cash balance: Petty cash ONLY when user holds OPERATIONS_DASHBOARD_VIEW; otherwise cumulative net cashflow
        $pettyCashBalance = $canPettyCash ? $this->computePettyCashBalance($isGlobal, $projectIds) : 0.0;
        $cumulativeNet = $this->computeCumulativeNetCashflow($isGlobal, $projectIds, $canCompanyCosts);
        $cashBalance = ($canPettyCash && abs($pettyCashBalance) > 0.01) ? $pettyCashBalance : $cumulativeNet;
        $cashBalanceLabel = ($canPettyCash && abs($pettyCashBalance) > 0.01) ? 'Sổ quỹ tiền mặt' : 'Dòng tiền lũy kế';

        $inflowDelta = BiFormattingHelper::computeDelta($current['inflow'], $previous['inflow']);
        $outflowDelta = BiFormattingHelper::computeDelta($current['outflow'], $previous['outflow']);
        $netDelta = BiFormattingHelper::computeDelta($current['net'], $previous['net']);

        // 6-month trend + running cumulative net
        $anchor = $period['end']->copy()->min(Carbon::now())->startOfMonth();
        $firstMonthStart = $anchor->copy()->subMonths(5)->startOfMonth();
        $runningNet = $this->computeOpeningNetBefore($firstMonthStart, $isGlobal, $projectIds, $canCompanyCosts);

        $labels = [];
        $inflows = [];
        $outflows = [];
        $nets = [];
        $liquidityRatios = [];
        $tableRows = [];
        $sumIn = 0.0;
        $sumOut = 0.0;

        for ($i = 5; $i >= 0; $i--) {
            $mStart = $anchor->copy()->subMonths($i)->startOfMonth();
            $mEnd = $mStart->copy()->endOfMonth();
            $m = $this->computeCashflowInRange($mStart, $mEnd, $isGlobal, $projectIds, $canCompanyCosts);

            $runningNet += $m['net'];
            $sumIn += $m['inflow'];
            $sumOut += $m['outflow'];

            $mLabel = 'T' . $mStart->format('m/y');
            $labels[] = $mLabel;
            $inflows[] = $m['inflow'];
            $outflows[] = $m['outflow'];
            $nets[] = $m['net'];
            $liquidityRatios[] = $m['outflow'] > 0
                ? round($m['inflow'] / $m['outflow'], 2)
                : ($m['inflow'] > 0 ? 2.0 : 0.0);

            $tableRows[] = [
                $mLabel,
                BiFormattingHelper::formatVndTable($m['inflow']),
                BiFormattingHelper::formatVndTable($m['outflow']),
                BiFormattingHelper::formatVndTable($m['net'], true),
                BiFormattingHelper::formatVndTable($runningNet, true),
            ];
        }

        $chartUnit = BiFormattingHelper::chooseChartUnit(array_merge($inflows, $outflows, $nets));
        $currentLiquidityRatio = $current['outflow'] > 0
            ? round($current['inflow'] / $current['outflow'], 2)
            : ($current['inflow'] > 0 ? 2.0 : 0.0);
        $sankeyChart = $this->buildCashflowSankey(
            $period['start'],
            $period['end'],
            $current['inflow'],
            $isGlobal,
            $projectIds,
            $canCompanyCosts,
            $period['label']
        );

        $cfCharts = [
            [
                'title' => 'Hệ số Thanh khoản (Thu / Chi) & Xu hướng 6 tháng',
                'subtitle' => 'Ngưỡng an toàn 1,0x (Thu ≥ Chi trong kỳ)',
                'type' => 'gauge_trend',
                'name' => 'Hệ số Thu / Chi',
                'value' => $currentLiquidityRatio,
                'max' => max(2.0, round(max($currentLiquidityRatio, ...$liquidityRatios) * 1.25, 1)),
                'unit' => 'x',
                'threshold' => 1.0,
                'threshold_label' => 'Ngưỡng 1,0x',
                'trend_title' => 'Diễn biến hệ số thanh khoản 6 tháng',
                'trend_labels' => $labels,
                'trend_values' => $liquidityRatios,
            ],
        ];
        if (! empty($sankeyChart['links'])) {
            $cfCharts[] = $sankeyChart;
        }
        $cfCharts[] = [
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
        ];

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
            'charts' => $cfCharts,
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
        $projectIds = BiFormattingHelper::getVisibleProjectIds($user, true);

        $canReceivables = BiFormattingHelper::canAnyOnAnyVisibleProject($user, [
            Permissions::FINANCE_VIEW,
            Permissions::PAYMENT_VIEW,
        ], $projectIds);
        $canSubPayables = BiFormattingHelper::canAnyOnAnyVisibleProject($user, [
            Permissions::FINANCE_VIEW,
            Permissions::SUBCONTRACTOR_PAYMENT_VIEW,
            Permissions::SUBCONTRACTOR_VIEW,
        ], $projectIds);
        $canSupPayables = BiFormattingHelper::canAnyOnAnyVisibleProject($user, [
            Permissions::FINANCE_VIEW,
            Permissions::SUPPLIER_VIEW,
            Permissions::SUPPLIER_CONTRACT_VIEW,
        ], $projectIds);

        if (! $canReceivables && ! $canSubPayables && ! $canSupPayables) {
            return ['_error' => 'Tài khoản CRM của bạn chưa có quyền xem Báo cáo Công nợ.'];
        }

        $isGlobal = BiFormattingHelper::hasGlobalFinanceAccess($user);
        $receivableProjectIds = $canReceivables
            ? BiFormattingHelper::filterProjectIdsByPermissions($user, $projectIds, [Permissions::FINANCE_VIEW, Permissions::PAYMENT_VIEW])
            : [];
        $subProjectIds = $canSubPayables
            ? BiFormattingHelper::filterProjectIdsByPermissions($user, $projectIds, [Permissions::FINANCE_VIEW, Permissions::SUBCONTRACTOR_PAYMENT_VIEW, Permissions::SUBCONTRACTOR_VIEW])
            : [];
        $supProjectIds = $canSupPayables
            ? BiFormattingHelper::filterProjectIdsByPermissions($user, $projectIds, [Permissions::FINANCE_VIEW, Permissions::SUPPLIER_VIEW, Permissions::SUPPLIER_CONTRACT_VIEW])
            : [];
        $canGlobalSupplier = $canSupPayables && BiFormattingHelper::canAny($user, [
            Permissions::FINANCE_VIEW,
            Permissions::SUPPLIER_VIEW,
            Permissions::SUPPLIER_CONTRACT_VIEW,
        ], null);

        // 1. Customer Receivables by project (only if authorized)
        $receivableRows = $canReceivables ? $this->computeCustomerReceivables($receivableProjectIds) : [];
        $totalContractValue = array_sum(array_column($receivableRows, 'total_value'));
        $totalCollected = array_sum(array_column($receivableRows, 'paid'));
        $totalReceivables = array_sum(array_column($receivableRows, 'remaining'));
        $collectedPct = $totalContractValue > 0
            ? round(($totalCollected / $totalContractValue) * 100, 1)
            : 0.0;

        // 2. Payables: Subcontractors + Suppliers (strict read-only, per-block RBAC)
        $subPayables = $canSubPayables
            ? $this->computeSubcontractorPayables($subProjectIds)
            : ['total' => 0.0, 'details' => []];
        $supPayables = $canSupPayables
            ? $this->computeSupplierPayables($supProjectIds, $canGlobalSupplier)
            : ['total' => 0.0, 'details' => []];
        $allPayables = array_merge($subPayables['details'], $supPayables['details']);
        usort($allPayables, static fn ($a, $b) => $b['debt'] <=> $a['debt']);

        $canAnyPayables = $canSubPayables || $canSupPayables;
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
        $agingChart = $this->buildDebtAgingMatrix(
            $canReceivables,
            $receivableProjectIds,
            $canSubPayables,
            $subProjectIds,
            $canSupPayables,
            $supProjectIds,
            $canGlobalSupplier
        );
        if (! empty($agingChart['rows'])) {
            $charts[] = $agingChart;
        }

        if ($canReceivables && ! empty($topReceivables)) {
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
        }

        if ($canAnyPayables && ! empty($topPayables)) {
            $payChartTitle = match (true) {
                $canSubPayables && $canSupPayables => 'Top Phải trả Nhà thầu phụ & Nhà cung cấp',
                $canSubPayables => 'Top Phải trả Nhà thầu phụ',
                default => 'Top Phải trả Nhà cung cấp',
            };
            $charts[] = [
                'title' => $payChartTitle,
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

        if ($charts === []) {
            $charts[] = [
                'title' => 'Tổng hợp Công nợ trong phạm vi quyền',
                'type' => 'bar',
                'unit' => 'VNĐ',
                'labels' => ['Phải thu KH', 'Phải trả ĐT'],
                'series' => [
                    [
                        'name' => 'Giá trị',
                        'color' => '#2563EB',
                        'data' => [$canReceivables ? $totalReceivables : 0, $canAnyPayables ? $totalPayables : 0],
                    ],
                ],
            ];
        }

        // Combined comparison table: top 5 receivables + top 5 payables (only authorized blocks)
        $tableRows = [];
        if ($canReceivables) {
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
        }
        if ($canAnyPayables) {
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
        }

        if (empty($tableRows)) {
            $tableRows[] = ['Chưa có dữ liệu công nợ trong phạm vi quyền', '—', '0', '0', '0', '0%'];
        }

        $payablesUnitParts = [];
        if ($canSubPayables) {
            $payablesUnitParts[] = 'NTP: ' . BiFormattingHelper::formatVnd($subPayables['total']);
        }
        if ($canSupPayables) {
            $payablesUnitParts[] = 'NCC: ' . BiFormattingHelper::formatVnd($supPayables['total']);
        }
        $payablesUnit = $payablesUnitParts !== [] ? implode(' | ', $payablesUnitParts) : 'Ẩn theo quyền CRM';

        $canShowNetDebt = $canReceivables && $canSubPayables && $canSupPayables;
        $debtCalloutTone = $canShowNetDebt
            ? ($netDebt < 0 ? 'negative' : ($collectedPct < 50 ? 'warning' : 'positive'))
            : 'info';
        $calloutParts = [];
        if ($canReceivables) {
            $calloutParts[] = 'Phải thu KH ' . BiFormattingHelper::formatVnd($totalReceivables) . ' (tỷ lệ thu ' . BiFormattingHelper::formatPercent($collectedPct) . ')';
        }
        if ($canAnyPayables) {
            $calloutParts[] = 'Phải trả ' . ($canSubPayables && $canSupPayables ? 'NTP/NCC' : ($canSubPayables ? 'NTP' : 'NCC')) . ' ' . BiFormattingHelper::formatVnd($totalPayables);
        }
        $debtCalloutText = $canShowNetDebt
            ? 'Công nợ ròng ' . BiFormattingHelper::formatVnd($netDebt, true) . ' (' . implode(' vs ', $calloutParts) . ').'
            : 'Công nợ trong phạm vi quyền: ' . implode(' • ', $calloutParts) . '.';

        return [
            'title' => 'Báo cáo Công nợ Phải thu & Phải trả',
            'subtitle' => 'Đối chiếu Công nợ theo phạm vi phân quyền CRM',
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
                    'value' => $canReceivables ? BiFormattingHelper::formatVnd($totalReceivables) : 'Ẩn (thiếu quyền)',
                    'unit' => $canReceivables ? ('Tổng HĐ: ' . BiFormattingHelper::formatVnd($totalContractValue)) : 'Cần quyền xem Thanh toán/Tài chính',
                    'delta' => $canReceivables ? (count($receivableRows) . ' dự án') : 'Đã ẩn theo RBAC',
                    'delta_pct' => null,
                    'trend' => 'neutral',
                    'good_direction' => 'down',
                ],
                [
                    'label' => 'Đã thu Khách hàng',
                    'value' => $canReceivables ? BiFormattingHelper::formatVnd($totalCollected) : 'Ẩn (thiếu quyền)',
                    'unit' => $canReceivables ? ('Tỷ lệ thu: ' . BiFormattingHelper::formatPercent($collectedPct)) : 'Đã ẩn theo RBAC',
                    'delta' => $canReceivables ? BiFormattingHelper::formatPercent($collectedPct) : '—',
                    'delta_pct' => $canReceivables ? $collectedPct : null,
                    'trend' => ($canReceivables && $collectedPct >= 50) ? 'up' : 'neutral',
                    'good_direction' => 'up',
                    'progress' => $canReceivables ? min(100.0, max(0.0, $collectedPct)) : null,
                    'target_label' => $canReceivables ? 'Tiến độ thu KH' : null,
                ],
                [
                    'label' => 'Phải trả Thầu phụ/NCC',
                    'value' => $canAnyPayables ? BiFormattingHelper::formatVnd($totalPayables) : 'Ẩn (thiếu quyền)',
                    'unit' => $payablesUnit,
                    'delta' => $canAnyPayables ? (count($allPayables) . ' đối tác') : 'Cần quyền xem NTP/NCC',
                    'delta_pct' => null,
                    'trend' => ($canAnyPayables && $totalPayables > 0) ? 'down' : 'neutral',
                    'good_direction' => 'down',
                ],
                [
                    'label' => 'Công nợ ròng',
                    'value' => $canShowNetDebt ? BiFormattingHelper::formatVnd($netDebt, true) : 'Giới hạn quyền',
                    'unit' => $canShowNetDebt ? 'Phải thu - Phải trả' : 'Một số khối công nợ đang bị ẩn',
                    'delta' => $canShowNetDebt ? ($netDebt >= 0 ? 'Dương (Thu > Trả)' : 'Âm (Trả > Thu)') : 'Xem các khối được cấp quyền',
                    'delta_pct' => null,
                    'trend' => $canShowNetDebt ? ($netDebt >= 0 ? 'up' : 'down') : 'neutral',
                    'good_direction' => 'up',
                    'highlight' => true,
                    'status_label' => $canShowNetDebt ? ($netDebt >= 0 ? 'Thu lớn hơn Trả' : 'Áp lực chi trả') : 'Phạm vi giới hạn',
                    'status_tone' => $canShowNetDebt ? ($netDebt >= 0 ? 'positive' : 'negative') : 'neutral',
                ],
            ],
            'charts' => $charts,
            'table' => [
                'title' => 'Chi tiết Công nợ Trọng yếu',
                'headers' => ['Dự án / Đối tác', 'Loại', 'Giá trị', 'Đã TT', 'Còn nợ', '% Đã TT'],
                'alignments' => ['left', 'left', 'right', 'right', 'right', 'right'],
                'rows' => $tableRows,
                'summary_row' => [
                    $canShowNetDebt ? 'Công nợ ròng' : 'Tổng trong phạm vi quyền',
                    $canShowNetDebt ? 'Thu - Trả' : 'Đã lọc RBAC',
                    $canReceivables ? BiFormattingHelper::formatVndTable($totalContractValue) : '—',
                    $canReceivables ? BiFormattingHelper::formatVndTable($totalCollected) : '—',
                    $canShowNetDebt ? BiFormattingHelper::formatVndTable($netDebt, true) : ($canReceivables ? BiFormattingHelper::formatVndTable($totalReceivables) : BiFormattingHelper::formatVndTable($totalPayables)),
                    $canReceivables ? BiFormattingHelper::formatPercent($collectedPct) : '—',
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
    private function computeCashflowInRange(Carbon $start, Carbon $end, bool $isGlobal, array $projectIds, bool $includeCompanyCosts = false): array
    {
        $inflow = 0.0;
        $outflow = 0.0;

        if ($isGlobal || ! empty($projectIds) || $includeCompanyCosts) {
            $payQuery = ProjectPayment::whereIn('status', ['paid', 'confirmed'])
                ->whereBetween('paid_date', [$start, $end]);

            $costQuery = Cost::where('status', 'approved')
                ->whereBetween('cost_date', [$start, $end]);

            if ($isGlobal) {
                $payQuery->whereHas('project', fn ($q) => $q->where('status', '!=', 'cancelled'));
                if ($includeCompanyCosts) {
                    $costQuery->where(function ($q) {
                        $q->whereNull('project_id')
                            ->orWhereHas('project', fn ($pq) => $pq->where('status', '!=', 'cancelled'));
                    });
                } else {
                    $costQuery->whereNotNull('project_id')
                        ->whereHas('project', fn ($pq) => $pq->where('status', '!=', 'cancelled'));
                }
            } else {
                $payQuery->whereIn('project_id', $projectIds);
                if ($includeCompanyCosts) {
                    $costQuery->where(function ($q) use ($projectIds) {
                        $q->whereNull('project_id');
                        if (! empty($projectIds)) {
                            $q->orWhereIn('project_id', $projectIds);
                        }
                    });
                } else {
                    $costQuery->whereIn('project_id', $projectIds);
                }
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
    private function computeOpeningNetBefore(Carbon $beforeDate, bool $isGlobal, array $projectIds, bool $includeCompanyCosts = false): float
    {
        if (! $isGlobal && empty($projectIds) && ! $includeCompanyCosts) {
            return 0.0;
        }

        $payQuery = ProjectPayment::whereIn('status', ['paid', 'confirmed'])
            ->where(fn ($q) => $q->where('paid_date', '<', $beforeDate)->orWhereNull('paid_date'));

        $costQuery = Cost::where('status', 'approved')
            ->where(fn ($q) => $q->where('cost_date', '<', $beforeDate)->orWhereNull('cost_date'));

        if ($isGlobal) {
            $payQuery->whereHas('project', fn ($q) => $q->where('status', '!=', 'cancelled'));
            if ($includeCompanyCosts) {
                $costQuery->where(function ($q) {
                    $q->whereNull('project_id')
                        ->orWhereHas('project', fn ($pq) => $pq->where('status', '!=', 'cancelled'));
                });
            } else {
                $costQuery->whereNotNull('project_id')
                    ->whereHas('project', fn ($pq) => $pq->where('status', '!=', 'cancelled'));
            }
        } else {
            $payQuery->whereIn('project_id', $projectIds);
            if ($includeCompanyCosts) {
                $costQuery->where(function ($q) use ($projectIds) {
                    $q->whereNull('project_id');
                    if (! empty($projectIds)) {
                        $q->orWhereIn('project_id', $projectIds);
                    }
                });
            } else {
                $costQuery->whereIn('project_id', $projectIds);
            }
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
    private function computeCumulativeNetCashflow(bool $isGlobal, array $projectIds, bool $includeCompanyCosts = false): float
    {
        if (! $isGlobal && empty($projectIds) && ! $includeCompanyCosts) {
            return 0.0;
        }

        $payQuery = ProjectPayment::whereIn('status', ['paid', 'confirmed']);
        $costQuery = Cost::where('status', 'approved');

        if ($isGlobal) {
            $payQuery->whereHas('project', fn ($q) => $q->where('status', '!=', 'cancelled'));
            if ($includeCompanyCosts) {
                $costQuery->where(function ($q) {
                    $q->whereNull('project_id')
                        ->orWhereHas('project', fn ($pq) => $pq->where('status', '!=', 'cancelled'));
                });
            } else {
                $costQuery->whereNotNull('project_id')
                    ->whereHas('project', fn ($pq) => $pq->where('status', '!=', 'cancelled'));
            }
        } else {
            $payQuery->whereIn('project_id', $projectIds);
            if ($includeCompanyCosts) {
                $costQuery->where(function ($q) use ($projectIds) {
                    $q->whereNull('project_id');
                    if (! empty($projectIds)) {
                        $q->orWhereIn('project_id', $projectIds);
                    }
                });
            } else {
                $costQuery->whereIn('project_id', $projectIds);
            }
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

    /**
     * Build Power BI Sankey chart breaking down period cash inflow into real ERP outflow buckets
     * (Vật tư, Nhà thầu phụ, Nhân công/Lương, Vận hành OPEX, Chi phí DA khác, Dư quỹ).
     *
     * @param  array<int, int>  $projectIds
     * @return array<string, mixed>
     */
    private function buildCashflowSankey(
        Carbon $start,
        Carbon $end,
        float $inflow,
        bool $isGlobal,
        array $projectIds,
        bool $includeCompanyCosts,
        string $periodLabel
    ): array {
        $costQuery = Cost::where('status', 'approved')
            ->whereBetween('cost_date', [$start, $end]);

        if ($isGlobal) {
            if ($includeCompanyCosts) {
                $costQuery->where(function ($q) {
                    $q->whereNull('project_id')
                        ->orWhereHas('project', fn ($pq) => $pq->where('status', '!=', 'cancelled'));
                });
            } else {
                $costQuery->whereNotNull('project_id')
                    ->whereHas('project', fn ($pq) => $pq->where('status', '!=', 'cancelled'));
            }
        } else {
            if ($includeCompanyCosts) {
                $costQuery->where(function ($q) use ($projectIds) {
                    $q->whereNull('project_id');
                    if (! empty($projectIds)) {
                        $q->orWhereIn('project_id', $projectIds);
                    }
                });
            } elseif (! empty($projectIds)) {
                $costQuery->whereIn('project_id', $projectIds);
            } else {
                $costQuery->whereRaw('1 = 0');
            }
        }

        $row = $costQuery
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN project_id IS NOT NULL AND (material_bill_id IS NOT NULL OR material_id IS NOT NULL) THEN amount ELSE 0 END), 0) as material_cost, '
                . 'COALESCE(SUM(CASE WHEN project_id IS NOT NULL AND material_bill_id IS NULL AND material_id IS NULL AND (subcontractor_payment_id IS NOT NULL OR subcontractor_id IS NOT NULL) THEN amount ELSE 0 END), 0) as sub_cost, '
                . 'COALESCE(SUM(CASE WHEN payroll_id IS NOT NULL OR expense_category = ? THEN amount ELSE 0 END), 0) as payroll_cost, '
                . 'COALESCE(SUM(CASE WHEN project_id IS NULL AND payroll_id IS NULL AND (expense_category IS NULL OR expense_category != ?) THEN amount ELSE 0 END), 0) as opex_cost, '
                . 'COALESCE(SUM(amount), 0) as total_cost',
                ['payroll', 'payroll']
            )
            ->toBase()
            ->first();

        $matCost = max(0.0, (float) ($row->material_cost ?? 0));
        $subCost = max(0.0, (float) ($row->sub_cost ?? 0));
        $payCost = max(0.0, (float) ($row->payroll_cost ?? 0));
        $opexCost = $includeCompanyCosts ? max(0.0, (float) ($row->opex_cost ?? 0)) : 0.0;
        $totalCost = max(0.0, (float) ($row->total_cost ?? 0));
        $otherCost = max(0.0, $totalCost - $matCost - $subCost - $payCost - $opexCost);

        $nodes = [];
        $links = [];
        $hub = 'Tổng dòng tiền';
        $in = max(0.0, $inflow);
        $surplus = max(0.0, $in - $totalCost);
        $deficit = max(0.0, $totalCost - $in);

        if ($in > 0) {
            $nodes[] = ['name' => 'Thực thu KH', 'itemStyle' => ['color' => '#059669']];
            $links[] = ['source' => 'Thực thu KH', 'target' => $hub, 'value' => round($in)];
        }
        if ($deficit > 0) {
            $nodes[] = ['name' => 'Bù quỹ / Thâm hụt', 'itemStyle' => ['color' => '#DC2626']];
            $links[] = ['source' => 'Bù quỹ / Thâm hụt', 'target' => $hub, 'value' => round($deficit)];
        }

        if ($links !== []) {
            $nodes[] = ['name' => $hub, 'itemStyle' => ['color' => '#1D4ED8']];
            $buckets = [
                ['Vật tư', $matCost, '#D97706'],
                ['Nhà thầu phụ', $subCost, '#EA580C'],
                ['Nhân công / Lương', $payCost, '#4F46E5'],
                ['Vận hành (OPEX)', $opexCost, '#0284C7'],
                ['Chi phí DA khác', $otherCost, '#64748B'],
                ['Tiền dư ròng', $surplus, '#10B981'],
            ];
            foreach ($buckets as [$name, $val, $color]) {
                if ($val > 0) {
                    $nodes[] = ['name' => $name, 'itemStyle' => ['color' => $color]];
                    $links[] = ['source' => $hub, 'target' => $name, 'value' => round($val)];
                }
            }
        }

        return [
            'title' => "Dòng chảy Thu → Hạng mục Chi & Dư quỹ ({$periodLabel})",
            'type' => 'sankey',
            'unit' => 'VNĐ',
            'nodes' => $nodes,
            'links' => $links,
        ];
    }

    /**
     * Build Power BI `aging_matrix` (1-30 ngày, 31-90 ngày, >90 ngày) for overdue AR & AP,
     * strictly gated per RBAC block so unauthorized debt categories are NEVER queried or exposed.
     *
     * @param  array<int, int>  $receivableProjectIds
     * @param  array<int, int>  $subProjectIds
     * @param  array<int, int>  $supProjectIds
     * @return array<string, mixed>
     */
    private function buildDebtAgingMatrix(
        bool $canReceivables,
        array $receivableProjectIds,
        bool $canSubPayables,
        array $subProjectIds,
        bool $canSupPayables,
        array $supProjectIds,
        bool $canGlobalSupplier
    ): array {
        $today = Carbon::now()->startOfDay();
        $columns = ['1–30 ngày', '31–90 ngày', '>90 ngày'];
        $rows = [];
        $cells = [];

        $bucketize = static function (iterable $records, callable $dateExtractor, callable $amountExtractor) use ($today): array {
            $sums = [0.0, 0.0, 0.0];
            $counts = [0, 0, 0];

            foreach ($records as $rec) {
                $rawDate = $dateExtractor($rec);
                if (! $rawDate) {
                    continue;
                }
                $dt = Carbon::parse($rawDate)->startOfDay();
                if ($dt->gte($today)) {
                    continue;
                }
                $days = (int) $dt->diffInDays($today);
                $amt = max(0.0, (float) $amountExtractor($rec));
                if ($amt <= 0) {
                    continue;
                }

                $bucket = $days <= 30 ? 0 : ($days <= 90 ? 1 : 2);
                $sums[$bucket] += $amt;
                $counts[$bucket]++;
            }

            return [$sums, $counts];
        };

        if ($canReceivables) {
            $rowIdx = count($rows);
            $rows[] = 'Phải thu KH';
            $arRecords = empty($receivableProjectIds)
                ? []
                : ProjectPayment::whereIn('project_id', $receivableProjectIds)
                    ->whereNotIn('status', ['paid', 'confirmed', 'cancelled', 'rejected'])
                    ->whereNotNull('due_date')
                    ->whereDate('due_date', '<', $today)
                    ->get(['due_date', 'amount', 'actual_amount']);
            [$sums, $counts] = $bucketize(
                $arRecords,
                static fn ($r) => $r->due_date,
                static fn ($r) => (float) ($r->amount ?? 0)
            );
            for ($c = 0; $c < 3; $c++) {
                $cells[] = [$c, $rowIdx, round($sums[$c]), $counts[$c]];
            }
        }

        if ($canSubPayables) {
            $rowIdx = count($rows);
            $rows[] = 'Phải trả NTP';
            $ntpRecords = empty($subProjectIds)
                ? []
                : SubcontractorPayment::whereIn('project_id', $subProjectIds)
                    ->whereNotIn('status', ['paid', 'accountant_confirmed', 'draft', 'rejected', 'cancelled'])
                    ->get(['payment_date', 'created_at', 'amount']);
            [$sums, $counts] = $bucketize(
                $ntpRecords,
                static fn ($r) => $r->payment_date ?? $r->created_at,
                static fn ($r) => (float) ($r->amount ?? 0)
            );
            for ($c = 0; $c < 3; $c++) {
                $cells[] = [$c, $rowIdx, round($sums[$c]), $counts[$c]];
            }
        }

        if ($canSupPayables) {
            $rowIdx = count($rows);
            $rows[] = 'Phải trả NCC';
            $nccRecords = (! $canGlobalSupplier && empty($supProjectIds))
                ? []
                : MaterialBill::whereNotNull('supplier_id')
                    ->whereHas('supplier')
                    ->whereNotIn('status', ['approved', 'draft', 'rejected', 'cancelled'])
                    ->when(
                        $canGlobalSupplier,
                        fn ($q) => $q->where(fn ($sq) => $sq->whereNull('project_id')->orWhereIn('project_id', $supProjectIds)),
                        fn ($q) => $q->whereIn('project_id', $supProjectIds)
                    )
                    ->get(['bill_date', 'created_at', 'total_amount']);
            [$sums, $counts] = $bucketize(
                $nccRecords,
                static fn ($r) => $r->bill_date ?? $r->created_at,
                static fn ($r) => (float) ($r->total_amount ?? 0)
            );
            for ($c = 0; $c < 3; $c++) {
                $cells[] = [$c, $rowIdx, round($sums[$c]), $counts[$c]];
            }
        }

        return [
            'title' => 'Ma trận Tuổi nợ Quá hạn (AR / AP)',
            'subtitle' => 'Phân bổ giá trị & số chứng từ quá hạn theo nhóm 1–30 / 31–90 / >90 ngày',
            'type' => 'aging_matrix',
            'unit' => 'VNĐ',
            'rows' => $rows,
            'columns' => $columns,
            'cells' => $cells,
        ];
    }
}
