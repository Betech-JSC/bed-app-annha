<?php

declare(strict_types=1);

namespace App\Services\ZaloBot\Reports;

use App\Constants\Permissions;
use App\Models\Cost;
use App\Models\Kpi;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Power BI Report Builder: Báo cáo KPI (kpi), Chi phí vận hành công ty (vanhanh) & Phân tích Chi phí theo Nhóm (chiphi).
 */
class KpiCostBiReport
{
    private const KPI_STATUS_LABELS = [
        'completed' => 'Hoàn thành',
        'verified_success' => 'Đạt KPI',
        'verified_fail' => 'Không đạt',
        'in_progress' => 'Đang thực hiện',
        'pending' => 'Chờ thực hiện',
        'overdue' => 'Quá hạn',
        'cancelled' => 'Đã hủy',
    ];

    /**
     * Build Power BI dashboard spec for `/bc kpi`.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function buildKpi(User $user, array $params = []): array
    {
        $canViewGlobalKpi = BiFormattingHelper::can($user, Permissions::KPI_VIEW);

        if (! $canViewGlobalKpi && method_exists($user, 'isCustomer') && $user->isCustomer()) {
            return ['_error' => 'Tài khoản CRM của bạn chưa có quyền xem báo cáo KPI.'];
        }

        $query = Kpi::query()->with(['project:id,code,name', 'user:id,name']);

        if ($canViewGlobalKpi) {
            $query->where(fn ($q) => $q->whereNull('project_id')->orWhereHas('project'));
        } else {
            // Strict CRM RBAC: without KPI_VIEW, return ONLY KPIs assigned to this user (never company-wide or other staff).
            $query->where('user_id', $user->id)
                ->where(fn ($pq) => $pq->whereNull('project_id')->orWhereHas('project'));
        }

        $isGlobal = $canViewGlobalKpi;

        $kpis = $query->orderByDesc('updated_at')->get();

        $totalCount = $kpis->count();
        $completedCount = 0;
        $inProgressCount = 0;
        $pctValues = [];
        $items = [];

        foreach ($kpis as $kpi) {
            $target = (float) ($kpi->target_value ?? 0);
            $current = (float) ($kpi->current_value ?? 0);
            $pct = $target > 0 ? round(($current / $target) * 100, 1) : 0.0;
            $status = (string) ($kpi->status ?? 'pending');

            $isCompleted = in_array($status, ['completed', 'verified_success'], true)
                || ($target > 0 && $current >= $target);

            if ($isCompleted) {
                $completedCount++;
            } elseif (! in_array($status, ['cancelled', 'verified_fail'], true)) {
                $inProgressCount++;
            }

            $pctValues[] = min(100.0, max(0.0, $pct));

            $items[] = [
                'title' => (string) ($kpi->title ?: ('KPI #' . $kpi->id)),
                'target' => $target,
                'current' => $current,
                'unit' => (string) ($kpi->unit ?? ''),
                'pct' => $pct,
                'status_label' => self::KPI_STATUS_LABELS[$status] ?? ($isCompleted ? 'Hoàn thành' : 'Đang chạy'),
            ];
        }

        $avgPct = count($pctValues) > 0 ? round(array_sum($pctValues) / count($pctValues), 1) : 0.0;
        $completedRate = $totalCount > 0 ? round(($completedCount / $totalCount) * 100, 1) : 0.0;

        // Sort by completion % descending for visual clarity
        usort($items, static fn ($a, $b) => $b['pct'] <=> $a['pct']);

        $topItems = array_slice($items, 0, 8);
        $chartLabels = array_map(static fn ($i) => BiFormattingHelper::truncate($i['title'], 120), $topItems);
        $chartData = array_map(static fn ($i) => min(150.0, max(0.0, $i['pct'])), $topItems);

        if (empty($chartLabels)) {
            $chartLabels = ['Chưa có KPI'];
            $chartData = [0.0];
        }

        $tableRows = [];
        foreach ($topItems as $i) {
            $unitSuffix = $i['unit'] !== '' ? (' ' . $i['unit']) : '';
            $tableRows[] = [
                BiFormattingHelper::truncate($i['title'], 120),
                BiFormattingHelper::formatNumber($i['target']) . $unitSuffix,
                BiFormattingHelper::formatNumber($i['current']) . $unitSuffix,
                BiFormattingHelper::formatPercent($i['pct']),
                $i['status_label'],
            ];
        }

        if (empty($tableRows)) {
            $tableRows[] = ['Chưa có dữ liệu KPI', '0', '0', '0%', '—'];
        }

        $bulletItems = array_map(
            static fn ($i): array => [
                'label' => BiFormattingHelper::truncate($i['title'], 120),
                'actual' => min(150.0, max(0.0, $i['pct'])),
                'target' => 100.0,
                'max' => max(120.0, min(150.0, $i['pct'])),
                'unit' => '%',
                'thresholds' => [70, 90],
            ],
            $topItems
        );
        if (empty($bulletItems)) {
            $bulletItems = [
                ['label' => 'Chưa có KPI', 'actual' => 0.0, 'target' => 100.0, 'max' => 120.0, 'unit' => '%', 'thresholds' => [70, 90]],
            ];
        }

        $kpiCalloutTone = $avgPct >= 90 ? 'positive' : ($avgPct >= 70 ? 'warning' : 'negative');
        $kpiCalloutText = "Tỷ lệ đạt KPI trung bình đạt " . BiFormattingHelper::formatPercent($avgPct) . " ({$completedCount}/{$totalCount} hoàn thành, {$inProgressCount} đang thực hiện).";

        return [
            'title' => 'Báo cáo Hiệu suất KPI',
            'subtitle' => 'Theo dõi Mục tiêu vs Thực đạt & Tỷ lệ hoàn thành',
            'period_label' => 'Tính đến ' . Carbon::now()->format('d/m/Y'),
            'scope_badge' => $isGlobal ? 'Toàn công ty' : 'KPI cá nhân',
            'theme' => (string) config('zalo_bot.bi_renderer.theme', 'executive_light'),
            'layout' => 'mobile_portrait',
            'callout' => [
                'tone' => $kpiCalloutTone,
                'title' => 'Đánh giá hiệu suất KPI',
                'text' => $kpiCalloutText,
            ],
            'kpis' => [
                [
                    'label' => 'Tổng số KPI',
                    'value' => (string) $totalCount,
                    'unit' => $isGlobal ? 'Toàn hệ thống' : 'Phạm vi của bạn',
                    'delta' => "Đạt: {$completedCount}/{$totalCount}",
                    'delta_pct' => null,
                    'trend' => 'neutral',
                    'good_direction' => 'up',
                ],
                [
                    'label' => 'Đã hoàn thành',
                    'value' => (string) $completedCount,
                    'unit' => 'Tỷ lệ: ' . BiFormattingHelper::formatPercent($completedRate),
                    'delta' => BiFormattingHelper::formatPercent($completedRate),
                    'delta_pct' => $completedRate,
                    'trend' => $completedRate >= 70 ? 'up' : 'neutral',
                    'good_direction' => 'up',
                    'progress' => min(100.0, max(0.0, $completedRate)),
                    'target_label' => 'Mục tiêu 100%',
                ],
                [
                    'label' => 'Đang thực hiện',
                    'value' => (string) $inProgressCount,
                    'unit' => 'KPI đang theo dõi',
                    'delta' => ($totalCount - $completedCount - $inProgressCount) . ' khác',
                    'delta_pct' => null,
                    'trend' => 'neutral',
                    'good_direction' => 'up',
                ],
                [
                    'label' => 'Tỷ lệ đạt TB',
                    'value' => BiFormattingHelper::formatPercent($avgPct),
                    'unit' => 'Mục tiêu chuẩn: 100%',
                    'delta' => BiFormattingHelper::formatPercent($avgPct - 100.0, true),
                    'delta_pct' => round($avgPct - 100.0, 1),
                    'trend' => $avgPct >= 80 ? 'up' : 'down',
                    'good_direction' => 'up',
                    'highlight' => true,
                    'progress' => min(100.0, max(0.0, $avgPct)),
                    'status_label' => $avgPct >= 90 ? 'Đạt chuẩn' : ($avgPct >= 70 ? 'Cần đẩy nhanh' : 'Chậm mục tiêu'),
                    'status_tone' => $kpiCalloutTone,
                ],
            ],
            'charts' => [
                [
                    'title' => 'Tỷ lệ Hoàn thành KPI: Thực đạt vs Mục tiêu 100%',
                    'type' => 'bullet',
                    'unit' => '%',
                    'items' => $bulletItems,
                    'labels' => $chartLabels,
                    'series' => [
                        [
                            'name' => 'Thực đạt (%)',
                            'color' => '#2563EB',
                            'data' => $chartData,
                        ],
                    ],
                ],
                [
                    'title' => 'Độ lệch % KPI so với Mục tiêu 100%',
                    'subtitle' => 'Xanh: vượt mục tiêu • Đỏ: còn thiếu so với mốc 100%',
                    'type' => 'lollipop',
                    'unit' => '%',
                    'good_direction' => 'up',
                    'baseline' => 0,
                    'labels' => $chartLabels,
                    'series' => [
                        [
                            'name' => '% Lệch mục tiêu',
                            'data' => array_map(static fn ($pct) => round(((float) $pct) - 100.0, 1), $chartData),
                        ],
                    ],
                ],
            ],
            'table' => [
                'title' => 'Chi tiết KPI (Top 8)',
                'headers' => ['Chỉ tiêu KPI', 'Mục tiêu', 'Thực đạt', '% Đạt', 'Trạng thái'],
                'alignments' => ['left', 'right', 'right', 'right', 'left'],
                'rows' => $tableRows,
                'summary_row' => [
                    "Tổng hợp ({$totalCount} KPI)",
                    '100%',
                    "{$completedCount} đạt",
                    BiFormattingHelper::formatPercent($avgPct),
                    'TB hệ thống',
                ],
            ],
            'footer_note' => BiFormattingHelper::footerNote($isGlobal ? 'Toàn công ty' : 'KPI cá nhân của bạn'),
        ];
    }

    /**
     * Build Power BI dashboard spec for `/bc vanhanh [YYYY-MM | quy | nam]`.
     * Strictly queries company-level operating costs (`project_id IS NULL`, `status = 'approved'`),
     * excluding payroll by default and NEVER mixing project costs (`project_id IS NOT NULL`).
     *
     * @param  array{period?: string|null, expense_category?: string|null}  $params
     * @return array<string, mixed>
     */
    public function buildOperatingCost(User $user, array $params = []): array
    {
        $canViewOperating = BiFormattingHelper::canAny($user, [
            Permissions::COMPANY_COST_VIEW,
            Permissions::COMPANY_FINANCIAL_VIEW,
            Permissions::OPERATIONS_DASHBOARD_VIEW,
        ]);

        if (! $canViewOperating) {
            return ['_error' => 'Tài khoản CRM của bạn chưa có quyền xem báo cáo Chi phí vận hành công ty.'];
        }

        $period = BiFormattingHelper::resolvePeriod($params['period'] ?? null);
        $expenseCategory = isset($params['expense_category']) && is_string($params['expense_category']) && trim($params['expense_category']) !== ''
            ? trim($params['expense_category'])
            : null;

        $currentByCat = $this->aggregateOperatingCostsByCategory($period['start'], $period['end'], $expenseCategory);
        $prevByCat = $this->aggregateOperatingCostsByCategory($period['prev_start'], $period['prev_end'], $expenseCategory);

        $totalCurrent = array_sum(array_column($currentByCat, 'total'));
        $totalPrev = array_sum(array_column($prevByCat, 'total'));
        $totalDelta = BiFormattingHelper::computeDelta($totalCurrent, $totalPrev);

        // Separately compute approved company payroll in period (for transparent footnote without mixing into OPEX/CAPEX)
        $companyPayrollCurrent = 0.0;
        if ($expenseCategory === null) {
            $companyPayrollCurrent = (float) (Cost::companyCosts()
                ->where('status', 'approved')
                ->whereBetween('cost_date', [$period['start'], $period['end']])
                ->where(function ($q) {
                    $q->whereNotNull('payroll_id')
                        ->orWhere('expense_category', 'payroll');
                })
                ->sum('amount') ?: 0);
        }

        // Pending operating costs count & sum in current period
        $pendingQuery = $this->baseOperatingCostsQuery($expenseCategory, false)
            ->whereIn('status', ['draft', 'pending_management_approval', 'pending_accountant_approval', 'pending_management_revert'])
            ->whereBetween('cost_date', [$period['start'], $period['end']]);
        $pendingCount = (int) (clone $pendingQuery)->count();
        $pendingAmount = (float) ((clone $pendingQuery)->sum('amount') ?: 0);

        // Merge category breakdowns
        $mergedCats = [];
        foreach ($currentByCat as $catKey => $c) {
            $mergedCats[$catKey] = [
                'key' => $catKey,
                'label' => $c['label'],
                'color' => $c['color'],
                'current' => $c['total'],
                'previous' => 0.0,
                'count' => $c['count'],
            ];
        }
        foreach ($prevByCat as $catKey => $c) {
            if (! isset($mergedCats[$catKey])) {
                $mergedCats[$catKey] = [
                    'key' => $catKey,
                    'label' => $c['label'],
                    'color' => $c['color'],
                    'current' => 0.0,
                    'previous' => $c['total'],
                    'count' => 0,
                ];
            } else {
                $mergedCats[$catKey]['previous'] = $c['total'];
            }
        }

        $categoryList = array_values($mergedCats);
        usort($categoryList, static fn ($a, $b) => $b['current'] <=> $a['current'] ?: ($b['previous'] <=> $a['previous']));

        $topCat = $categoryList[0] ?? null;
        $topCatLabel = $topCat ? BiFormattingHelper::truncate($topCat['label'], 120) : 'Chưa có';
        $topCatVal = $topCat ? (float) $topCat['current'] : 0.0;
        $topCatShare = $totalCurrent > 0 ? round(($topCatVal / $totalCurrent) * 100, 1) : 0.0;

        // Chart 1: Donut breakdown by expense_category
        $donutLabels = [];
        $donutValues = [];
        $donutColors = [];
        foreach ($categoryList as $cat) {
            if ($cat['current'] <= 0) {
                continue;
            }
            $donutLabels[] = BiFormattingHelper::truncate($cat['label'], 120);
            $donutValues[] = $cat['current'];
            $donutColors[] = $cat['color'];
        }
        if (empty($donutLabels)) {
            $donutLabels = ['Chưa có chi phí vận hành'];
            $donutValues = [0.0];
            $donutColors = ['#94A3B8'];
        }
        $donutUnit = BiFormattingHelper::chooseChartUnit($donutValues);

        // Chart 2: 6-month trend of approved operating costs
        $anchor = $period['end']->copy()->min(Carbon::now())->startOfMonth();
        $trendLabels = [];
        $trendValues = [];
        for ($i = 5; $i >= 0; $i--) {
            $mStart = $anchor->copy()->subMonths($i)->startOfMonth();
            $mEnd = $mStart->copy()->endOfMonth();
            $mSum = (float) ($this->baseOperatingCostsQuery($expenseCategory, true)
                ->whereBetween('cost_date', [$mStart, $mEnd])
                ->sum('amount') ?: 0);

            $trendLabels[] = 'T' . $mStart->format('m/y');
            $trendValues[] = $mSum;
        }
        $trendUnit = BiFormattingHelper::chooseChartUnit($trendValues);

        // Table: Top 8 largest approved operating cost entries in current period
        $topItems = $this->baseOperatingCostsQuery($expenseCategory, true)
            ->whereBetween('cost_date', [$period['start'], $period['end']])
            ->orderByDesc('amount')
            ->orderByDesc('cost_date')
            ->limit(8)
            ->get(['id', 'name', 'expense_category', 'cost_date', 'amount']);

        $tableRows = [];
        foreach ($topItems as $item) {
            $meta = BiFormattingHelper::resolveOperatingCostCategoryMeta($item->expense_category);
            $amt = (float) $item->amount;
            $share = $totalCurrent > 0 ? round(($amt / $totalCurrent) * 100, 1) : 0.0;
            $tableRows[] = [
                BiFormattingHelper::truncate((string) ($item->name ?: ('Khoản chi #' . $item->id)), 120),
                $meta['label'],
                $item->cost_date ? $item->cost_date->format('d/m/Y') : '—',
                BiFormattingHelper::formatVndTable($amt),
                BiFormattingHelper::formatPercent($share),
            ];
        }
        if (empty($tableRows)) {
            $tableRows[] = ['Chưa có chi phí vận hành đã duyệt trong kỳ', '—', '—', '0 đ', '0%'];
        }

        $calloutTone = ($totalDelta['delta_pct'] ?? 0) > 15 ? 'warning' : ($totalDelta['trend'] === 'down' ? 'positive' : 'info');
        $calloutText = 'Chi phí vận hành công ty đã duyệt đạt ' . BiFormattingHelper::formatVnd($totalCurrent)
            . ' (' . $totalDelta['pct_label'] . ' so với kỳ trước). Danh mục lớn nhất: '
            . $topCatLabel . ' chiếm ' . BiFormattingHelper::formatPercent($topCatShare) . '.';
        if ($pendingCount > 0) {
            $calloutText .= " Ngoài ra còn {$pendingCount} phiếu chờ duyệt (" . BiFormattingHelper::formatVnd($pendingAmount) . ').';
        }

        $subtitle = 'Chỉ tính Chi phí công ty đã duyệt (project_id = NULL, không lẫn chi phí dự án)';
        if ($expenseCategory !== null) {
            $filterMeta = BiFormattingHelper::resolveOperatingCostCategoryMeta($expenseCategory);
            $subtitle .= " • Lọc danh mục: {$filterMeta['label']}";
        }
        if ($companyPayrollCurrent > 0) {
            $subtitle .= ' • Đã tách riêng Lương CT: ' . BiFormattingHelper::formatVnd($companyPayrollCurrent);
        }

        return [
            'title' => 'Báo cáo Chi phí Vận hành Công ty',
            'subtitle' => $subtitle,
            'caption' => "Báo cáo Chi phí vận hành công ty — {$period['comparison_label']}",
            'period_label' => $period['comparison_label'],
            'scope_badge' => 'Chi phí vận hành công ty',
            'theme' => (string) config('zalo_bot.bi_renderer.theme', 'executive_light'),
            'layout' => 'mobile_portrait',
            'callout' => [
                'tone' => $calloutTone,
                'title' => 'Tổng hợp chi phí vận hành (không gồm dự án)',
                'text' => $calloutText,
            ],
            'kpis' => [
                [
                    'label' => "CP Vận hành ({$period['label']})",
                    'value' => BiFormattingHelper::formatVnd($totalCurrent),
                    'unit' => 'Đã duyệt (project_id IS NULL)',
                    'delta' => $totalDelta['delta_label'],
                    'delta_pct' => $totalDelta['delta_pct'],
                    'trend' => $totalDelta['trend'],
                    'good_direction' => 'down',
                    'highlight' => true,
                    'status_label' => ($totalDelta['delta_pct'] ?? 0) > 15 ? 'Tăng mạnh' : ($totalDelta['trend'] === 'down' ? 'Tiết giảm' : 'Ổn định'),
                    'status_tone' => $calloutTone === 'info' ? 'neutral' : $calloutTone,
                ],
                [
                    'label' => "Kỳ trước ({$period['prev_label']})",
                    'value' => BiFormattingHelper::formatVnd($totalPrev),
                    'unit' => count($categoryList) . ' danh mục chi',
                    'delta' => $totalDelta['pct_label'],
                    'delta_pct' => $totalDelta['delta_pct'],
                    'trend' => $totalDelta['trend'],
                    'good_direction' => 'down',
                ],
                [
                    'label' => 'Danh mục lớn nhất',
                    'value' => BiFormattingHelper::formatVnd($topCatVal),
                    'unit' => $topCatLabel,
                    'delta' => 'Chiếm ' . BiFormattingHelper::formatPercent($topCatShare),
                    'delta_pct' => $topCatShare,
                    'trend' => 'neutral',
                    'good_direction' => 'down',
                    'progress' => min(100.0, max(0.0, $topCatShare)),
                ],
                [
                    'label' => 'Phiếu chờ duyệt',
                    'value' => BiFormattingHelper::formatVnd($pendingAmount),
                    'unit' => "{$pendingCount} phiếu chưa cộng tổng",
                    'delta' => $companyPayrollCurrent > 0
                        ? ('Lương CT tách riêng: ' . BiFormattingHelper::formatVnd($companyPayrollCurrent))
                        : 'Chỉ tính chứng từ đã duyệt',
                    'delta_pct' => null,
                    'trend' => 'neutral',
                    'good_direction' => 'down',
                ],
            ],
            'charts' => [
                [
                    'title' => "Cơ cấu Chi phí Vận hành theo Danh mục ({$period['label']})",
                    'type' => 'donut_kpi',
                    'unit' => $donutUnit['unit'],
                    'center_label' => 'Tổng vận hành',
                    'center_value' => BiFormattingHelper::formatVnd($totalCurrent),
                    'labels' => $donutLabels,
                    'colors' => $donutColors,
                    'series' => [
                        [
                            'name' => 'Chi phí vận hành',
                            'data' => BiFormattingHelper::scaleSeries($donutValues, $donutUnit),
                        ],
                    ],
                ],
                [
                    'title' => 'Xu hướng Chi phí Vận hành Công ty (6 tháng)',
                    'type' => 'bar',
                    'unit' => $trendUnit['unit'],
                    'labels' => $trendLabels,
                    'series' => [
                        [
                            'name' => 'CP vận hành đã duyệt',
                            'color' => '#2563EB',
                            'data' => BiFormattingHelper::scaleSeries($trendValues, $trendUnit),
                        ],
                    ],
                ],
            ],
            'table' => [
                'title' => "Top Khoản Chi phí Vận hành Lớn nhất ({$period['label']})",
                'headers' => ['Khoản chi', 'Danh mục', 'Ngày chi', 'Số tiền', 'Tỷ trọng'],
                'alignments' => ['left', 'left', 'left', 'right', 'right'],
                'rows' => $tableRows,
                'summary_row' => [
                    "Tổng CP vận hành ({$period['label']})",
                    count($categoryList) . ' danh mục',
                    'Đã duyệt',
                    BiFormattingHelper::formatVndTable($totalCurrent),
                    '100%',
                ],
            ],
            'footer_note' => BiFormattingHelper::footerNote('Chi phí vận hành công ty (project_id IS NULL, không lẫn dự án)'),
        ];
    }

    /**
     * Build Power BI dashboard spec for `/bc chiphi [YYYY-MM | quy | nam]`.
     *
     * Supports `scope` (`project` | `company` | `all`) and `expense_category` to cleanly separate
     * project costs from company operating costs while respecting strict 1:1 CRM RBAC.
     *
     * @param  array{period?: string|null, scope?: string|null, expense_category?: string|null}  $params
     * @return array<string, mixed>
     */
    public function buildCost(User $user, array $params = []): array
    {
        $period = BiFormattingHelper::resolvePeriod($params['period'] ?? null);
        $visibleProjectIds = BiFormattingHelper::getVisibleProjectIds($user, true);
        $authorizedProjectIds = BiFormattingHelper::filterProjectIdsByPermissions($user, $visibleProjectIds, [
            Permissions::COST_VIEW,
            Permissions::FINANCE_VIEW,
        ]);

        $canGlobalProjectCost = BiFormattingHelper::isAdminBypass($user)
            || BiFormattingHelper::canAny($user, [Permissions::COST_VIEW, Permissions::FINANCE_VIEW], null);
        $canProjectCost = $canGlobalProjectCost || ! empty($authorizedProjectIds);
        $canCompanyCost = BiFormattingHelper::hasCompanyCostAccess($user);

        $requestedScope = strtolower(trim((string) ($params['scope'] ?? '')));
        if (! in_array($requestedScope, ['project', 'company', 'all'], true)) {
            $requestedScope = '';
        }

        if ($requestedScope === 'company' && ! $canCompanyCost) {
            return ['_error' => 'Tài khoản CRM của bạn chưa có quyền xem chi phí công ty.'];
        }
        if ($requestedScope === 'project' && ! $canProjectCost) {
            return ['_error' => 'Tài khoản CRM của bạn chưa có quyền xem chi phí dự án.'];
        }
        if ($requestedScope === '' || $requestedScope === 'all') {
            if (! $canProjectCost && ! $canCompanyCost) {
                return ['_error' => 'Tài khoản CRM của bạn chưa có quyền xem báo cáo chi phí.'];
            }
        }

        $includeProjectCosts = match ($requestedScope) {
            'company' => false,
            'project' => $canProjectCost,
            default => $canProjectCost,
        };
        $includeCompanyCosts = match ($requestedScope) {
            'project' => false,
            'company' => $canCompanyCost,
            default => $canCompanyCost,
        };

        $expenseCategory = isset($params['expense_category']) && is_string($params['expense_category']) && trim($params['expense_category']) !== ''
            ? trim($params['expense_category'])
            : null;

        $currentGroups = $this->aggregateCostsByGroup(
            $period['start'],
            $period['end'],
            $includeProjectCosts,
            $includeCompanyCosts,
            $canGlobalProjectCost,
            $authorizedProjectIds,
            $expenseCategory
        );
        $prevGroups = $this->aggregateCostsByGroup(
            $period['prev_start'],
            $period['prev_end'],
            $includeProjectCosts,
            $includeCompanyCosts,
            $canGlobalProjectCost,
            $authorizedProjectIds,
            $expenseCategory
        );

        $scopeBadge = match (true) {
            $includeProjectCosts && $includeCompanyCosts => 'Dự án + Công ty',
            $includeCompanyCosts => 'Chi phí công ty',
            $canGlobalProjectCost => 'Chi phí dự án (Toàn công ty)',
            default => count($authorizedProjectIds) . ' dự án',
        };
        $footerScope = match (true) {
            $includeProjectCosts && $includeCompanyCosts => 'Dự án + Chi phí công ty',
            $includeCompanyCosts => 'Chỉ chi phí công ty (project_id IS NULL)',
            default => 'Chỉ chi phí dự án (' . ($canGlobalProjectCost ? 'toàn bộ DA' : (count($authorizedProjectIds) . ' dự án')) . ')',
        };

        $totalCurrent = array_sum(array_column($currentGroups, 'total'));
        $totalPrev = array_sum(array_column($prevGroups, 'total'));
        $totalDelta = BiFormattingHelper::computeDelta($totalCurrent, $totalPrev);

        // Merge all cost groups across current & previous period
        $merged = [];
        foreach ($currentGroups as $gid => $g) {
            $merged[$gid] = [
                'name' => $g['name'],
                'current' => $g['total'],
                'previous' => 0.0,
            ];
        }
        foreach ($prevGroups as $gid => $g) {
            if (! isset($merged[$gid])) {
                $merged[$gid] = [
                    'name' => $g['name'],
                    'current' => 0.0,
                    'previous' => $g['total'],
                ];
            } else {
                $merged[$gid]['previous'] = $g['total'];
            }
        }

        $groupList = array_values($merged);
        usort($groupList, static fn ($a, $b) => $b['current'] <=> $a['current'] ?: ($b['previous'] <=> $a['previous']));

        $topGroup = $groupList[0] ?? null;
        $topGroupName = $topGroup ? BiFormattingHelper::truncate($topGroup['name'], 120) : 'Chưa có';
        $topGroupVal = $topGroup ? (float) $topGroup['current'] : 0.0;
        $topGroupShare = $totalCurrent > 0 ? round(($topGroupVal / $totalCurrent) * 100, 1) : 0.0;

        // Chart 1: Donut breakdown of current period by CostGroup (top 6 + Khác)
        $donutLabels = [];
        $donutValues = [];
        $otherSum = 0.0;
        foreach ($groupList as $idx => $g) {
            if ($g['current'] <= 0) {
                continue;
            }
            if (count($donutLabels) < 6) {
                $donutLabels[] = BiFormattingHelper::truncate($g['name'], 120);
                $donutValues[] = $g['current'];
            } else {
                $otherSum += $g['current'];
            }
        }
        if ($otherSum > 0) {
            $donutLabels[] = 'Nhóm khác';
            $donutValues[] = $otherSum;
        }
        if (empty($donutLabels)) {
            $donutLabels = ['Chưa có chi phí'];
            $donutValues = [0.0];
        }
        $donutUnit = BiFormattingHelper::chooseChartUnit($donutValues);

        // Chart 2: Grouped bar comparison Current vs Previous (top 6 groups) + Lollipop % variance
        $topCompare = array_slice($groupList, 0, 6);
        $cmpLabels = array_map(static fn ($g) => BiFormattingHelper::truncate($g['name'], 120), $topCompare);
        $cmpCurrent = array_column($topCompare, 'current');
        $cmpPrev = array_column($topCompare, 'previous');
        $cmpVariancePct = array_map(static function (array $g): float {
            $cur = (float) ($g['current'] ?? 0);
            $prev = (float) ($g['previous'] ?? 0);
            if (abs($prev) < 0.0001) {
                return $cur > 0 ? 100.0 : 0.0;
            }

            return round((($cur - $prev) / abs($prev)) * 100, 1);
        }, $topCompare);
        if (empty($cmpLabels)) {
            $cmpLabels = ['Chưa có dữ liệu'];
            $cmpCurrent = [0.0];
            $cmpPrev = [0.0];
            $cmpVariancePct = [0.0];
        }
        $cmpUnit = BiFormattingHelper::chooseChartUnit(array_merge($cmpCurrent, $cmpPrev));

        // Table rows (top 8 groups)
        $tableRows = [];
        foreach (array_slice($groupList, 0, 8) as $g) {
            $d = BiFormattingHelper::computeDelta($g['current'], $g['previous']);
            $tableRows[] = [
                BiFormattingHelper::truncate($g['name'], 120),
                BiFormattingHelper::formatVndTable($g['current']),
                BiFormattingHelper::formatVndTable($g['previous']),
                $d['delta_label'],
                $d['pct_label'],
            ];
        }
        if (empty($tableRows)) {
            $tableRows[] = ['Chưa có chi phí đã duyệt trong kỳ', '0', '0', '0', '0%'];
        }

        $costCalloutTone = ($totalDelta['delta_pct'] ?? 0) > 15 ? 'warning' : ($totalDelta['trend'] === 'down' ? 'positive' : 'info');
        $costCalloutText = 'Tổng chi phí ' . BiFormattingHelper::formatVnd($totalCurrent) . ' (' . $totalDelta['pct_label'] . ' so với kỳ trước). Nhóm lớn nhất: ' . $topGroupName . ' chiếm ' . BiFormattingHelper::formatPercent($topGroupShare) . '.';

        return [
            'title' => 'Báo cáo Cơ cấu & Biến động Chi phí',
            'subtitle' => 'Phân bổ theo Nhóm chi phí (Cost Group) & So sánh cùng kỳ',
            'period_label' => $period['comparison_label'],
            'scope_badge' => $scopeBadge,
            'theme' => (string) config('zalo_bot.bi_renderer.theme', 'executive_light'),
            'layout' => 'mobile_portrait',
            'callout' => [
                'tone' => $costCalloutTone,
                'title' => 'Cơ cấu & biến động chi phí',
                'text' => $costCalloutText,
            ],
            'kpis' => [
                [
                    'label' => "Tổng chi phí ({$period['label']})",
                    'value' => BiFormattingHelper::formatVnd($totalCurrent),
                    'unit' => 'Chi phí đã duyệt',
                    'delta' => $totalDelta['delta_label'],
                    'delta_pct' => $totalDelta['delta_pct'],
                    'trend' => $totalDelta['trend'],
                    'good_direction' => 'down',
                    'highlight' => true,
                    'status_label' => ($totalDelta['delta_pct'] ?? 0) > 15 ? 'Tăng mạnh' : ($totalDelta['trend'] === 'down' ? 'Tiết giảm' : 'Ổn định'),
                    'status_tone' => $costCalloutTone === 'info' ? 'neutral' : $costCalloutTone,
                ],
                [
                    'label' => "Kỳ trước ({$period['prev_label']})",
                    'value' => BiFormattingHelper::formatVnd($totalPrev),
                    'unit' => 'Mốc so sánh',
                    'delta' => count($groupList) . ' nhóm chi phí',
                    'delta_pct' => null,
                    'trend' => 'neutral',
                    'good_direction' => 'down',
                ],
                [
                    'label' => 'Biến động kỳ',
                    'value' => $totalDelta['pct_label'],
                    'unit' => $totalDelta['delta_label'],
                    'delta' => $totalDelta['trend'] === 'up' ? 'Tăng chi phí' : ($totalDelta['trend'] === 'down' ? 'Giảm chi phí' : 'Ổn định'),
                    'delta_pct' => $totalDelta['delta_pct'],
                    'trend' => $totalDelta['trend'],
                    'good_direction' => 'down',
                ],
                [
                    'label' => 'Nhóm chi lớn nhất',
                    'value' => BiFormattingHelper::formatVnd($topGroupVal),
                    'unit' => $topGroupName,
                    'delta' => 'Chiếm ' . BiFormattingHelper::formatPercent($topGroupShare),
                    'delta_pct' => $topGroupShare,
                    'trend' => 'neutral',
                    'good_direction' => 'down',
                    'progress' => min(100.0, max(0.0, $topGroupShare)),
                ],
            ],
            'charts' => [
                [
                    'title' => "Cơ cấu Chi phí theo Nhóm ({$period['label']})",
                    'type' => 'donut_kpi',
                    'unit' => $donutUnit['unit'],
                    'center_label' => 'Tổng chi phí',
                    'center_value' => BiFormattingHelper::formatVnd($totalCurrent),
                    'labels' => $donutLabels,
                    'series' => [
                        [
                            'name' => 'Chi phí',
                            'data' => BiFormattingHelper::scaleSeries($donutValues, $donutUnit),
                        ],
                    ],
                ],
                [
                    'title' => "Biến động % Chi phí theo Nhóm ({$period['label']} vs {$period['prev_label']})",
                    'subtitle' => 'Xanh: tiết giảm chi phí • Đỏ: chi phí tăng so với kỳ trước',
                    'type' => 'lollipop',
                    'unit' => '%',
                    'good_direction' => 'down',
                    'baseline' => 0,
                    'labels' => $cmpLabels,
                    'series' => [
                        [
                            'name' => '% Biến động kỳ',
                            'data' => $cmpVariancePct,
                        ],
                    ],
                ],
                [
                    'title' => "So sánh Nhóm chi phí ({$period['comparison_label']})",
                    'type' => 'grouped_bar',
                    'unit' => $cmpUnit['unit'],
                    'labels' => $cmpLabels,
                    'series' => [
                        [
                            'name' => $period['label'],
                            'color' => '#2563EB',
                            'data' => BiFormattingHelper::scaleSeries($cmpCurrent, $cmpUnit),
                        ],
                        [
                            'name' => $period['prev_label'],
                            'color' => '#94A3B8',
                            'data' => BiFormattingHelper::scaleSeries($cmpPrev, $cmpUnit),
                        ],
                    ],
                ],
            ],
            'table' => [
                'title' => "Bảng Chi tiết Chi phí theo Nhóm ({$period['comparison_label']})",
                'headers' => ['Nhóm chi phí', $period['label'], $period['prev_label'], 'Chênh lệch', '%'],
                'alignments' => ['left', 'right', 'right', 'right', 'right'],
                'rows' => $tableRows,
                'summary_row' => [
                    'Tổng cộng',
                    BiFormattingHelper::formatVndTable($totalCurrent),
                    BiFormattingHelper::formatVndTable($totalPrev),
                    $totalDelta['delta_label'],
                    $totalDelta['pct_label'],
                ],
            ],
            'footer_note' => BiFormattingHelper::footerNote($footerScope),
        ];
    }

    /**
     * Base query for company operating costs (`project_id IS NULL`), excluding payroll by default.
     */
    private function baseOperatingCostsQuery(?string $expenseCategory = null, bool $approvedOnly = true)
    {
        $query = Cost::companyCosts();

        if ($approvedOnly) {
            $query->where('status', 'approved');
        }

        if ($expenseCategory !== null) {
            $query->where('expense_category', $expenseCategory);
        } else {
            $query->whereNull('payroll_id')
                ->where(function ($q) {
                    $q->whereNull('expense_category')
                        ->orWhere('expense_category', '!=', 'payroll');
                });
        }

        return $query;
    }

    /**
     * Aggregate approved company operating costs by `expense_category`.
     *
     * @return array<string, array{key: string, label: string, color: string, total: float, count: int}>
     */
    private function aggregateOperatingCostsByCategory(Carbon $start, Carbon $end, ?string $expenseCategory = null): array
    {
        $rows = $this->baseOperatingCostsQuery($expenseCategory, true)
            ->whereBetween('cost_date', [$start, $end])
            ->selectRaw("COALESCE(NULLIF(expense_category, ''), 'uncategorized') as cat_key, SUM(amount) as total, COUNT(*) as cnt")
            ->groupBy('cat_key')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $meta = BiFormattingHelper::resolveOperatingCostCategoryMeta((string) $row->cat_key);
            $result[$meta['key']] = [
                'key' => $meta['key'],
                'label' => $meta['label'],
                'color' => $meta['color'],
                'total' => (float) $row->total,
                'count' => (int) $row->cnt,
            ];
        }

        return $result;
    }

    /**
     * Aggregate approved costs by cost_group_id for a date range with explicit scope & expense_category separation.
     *
     * @param  array<int, int>  $projectIds
     * @return array<int, array{name: string, total: float}>
     */
    private function aggregateCostsByGroup(
        Carbon $start,
        Carbon $end,
        bool $includeProjectCosts,
        bool $includeCompanyCosts,
        bool $hasGlobalProjectCostAccess,
        array $projectIds,
        ?string $expenseCategory = null
    ): array {
        if (! $includeProjectCosts && ! $includeCompanyCosts) {
            return [];
        }
        if ($includeProjectCosts && ! $includeCompanyCosts && ! $hasGlobalProjectCostAccess && empty($projectIds)) {
            return [];
        }

        $query = Cost::where('status', 'approved')
            ->whereBetween('cost_date', [$start, $end])
            ->select('cost_group_id', DB::raw('SUM(amount) as total'))
            ->groupBy('cost_group_id')
            ->with('costGroup:id,name');

        if ($expenseCategory !== null) {
            $query->where('expense_category', $expenseCategory);
        }

        if ($includeProjectCosts && $includeCompanyCosts) {
            $query->where(function ($q) use ($hasGlobalProjectCostAccess, $projectIds) {
                $q->whereNull('project_id');
                if ($hasGlobalProjectCostAccess) {
                    $q->orWhereHas('project', fn ($pq) => $pq->where('status', '!=', 'cancelled'));
                } elseif (! empty($projectIds)) {
                    $q->orWhereIn('project_id', $projectIds);
                }
            });
        } elseif ($includeCompanyCosts) {
            $query->whereNull('project_id');
        } else {
            $query->whereNotNull('project_id');
            if ($hasGlobalProjectCostAccess) {
                $query->whereHas('project', fn ($pq) => $pq->where('status', '!=', 'cancelled'));
            } else {
                $query->whereIn('project_id', $projectIds);
            }
        }

        $result = [];
        foreach ($query->get() as $row) {
            $gid = (int) ($row->cost_group_id ?? 0);
            $result[$gid] = [
                'name' => (string) ($row->costGroup?->name ?? 'Chưa phân nhóm'),
                'total' => (float) $row->total,
            ];
        }

        return $result;
    }
}
