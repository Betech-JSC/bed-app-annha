<?php

declare(strict_types=1);

namespace App\Services\ZaloBot\Reports;

use App\Models\Cost;
use App\Models\Kpi;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Power BI Report Builder: Báo cáo KPI (kpi) & Phân tích Chi phí theo Nhóm (chiphi).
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
        $isGlobal = BiFormattingHelper::hasGlobalFinanceAccess($user);
        $projectIds = BiFormattingHelper::getVisibleProjectIds($user, false);

        $query = Kpi::query()->with(['project:id,code,name', 'user:id,name']);

        if ($isGlobal) {
            $query->where(fn ($q) => $q->whereNull('project_id')->orWhereHas('project'));
        } else {
            $query->where(function ($q) use ($user, $projectIds) {
                $q->where(function ($personal) use ($user) {
                    $personal->where(function ($ownerQ) use ($user) {
                        $ownerQ->where('user_id', $user->id)
                            ->orWhere('created_by', $user->id);
                    })->where(fn ($pq) => $pq->whereNull('project_id')->orWhereHas('project'));
                });
                if (! empty($projectIds)) {
                    $q->orWhereIn('project_id', $projectIds);
                }
            });
        }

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
            'scope_badge' => $isGlobal ? 'Toàn công ty' : 'Phạm vi của bạn',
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
            'footer_note' => BiFormattingHelper::footerNote($isGlobal ? 'Toàn công ty' : 'KPI cá nhân & dự án'),
        ];
    }

    /**
     * Build Power BI dashboard spec for `/bc chiphi [YYYY-MM | quy | nam]`.
     *
     * @param  array{period?: string|null}  $params
     * @return array<string, mixed>
     */
    public function buildCost(User $user, array $params = []): array
    {
        $period = BiFormattingHelper::resolvePeriod($params['period'] ?? null);
        $isGlobal = BiFormattingHelper::hasGlobalFinanceAccess($user);
        $projectIds = BiFormattingHelper::getVisibleProjectIds($user, true);

        $currentGroups = $this->aggregateCostsByGroup($period['start'], $period['end'], $isGlobal, $projectIds);
        $prevGroups = $this->aggregateCostsByGroup($period['prev_start'], $period['prev_end'], $isGlobal, $projectIds);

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

        // Chart 2: Grouped bar comparison Current vs Previous (top 6 groups)
        $topCompare = array_slice($groupList, 0, 6);
        $cmpLabels = array_map(static fn ($g) => BiFormattingHelper::truncate($g['name'], 120), $topCompare);
        $cmpCurrent = array_column($topCompare, 'current');
        $cmpPrev = array_column($topCompare, 'previous');
        if (empty($cmpLabels)) {
            $cmpLabels = ['Chưa có dữ liệu'];
            $cmpCurrent = [0.0];
            $cmpPrev = [0.0];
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
            'scope_badge' => $isGlobal ? 'Toàn công ty' : count($projectIds) . ' dự án',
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
            'footer_note' => BiFormattingHelper::footerNote(
                $isGlobal ? 'Dự án + Chi phí công ty' : ('Phạm vi: ' . count($projectIds) . ' dự án')
            ),
        ];
    }

    /**
     * Aggregate approved costs by cost_group_id for a date range.
     *
     * @param  array<int, int>  $projectIds
     * @return array<int, array{name: string, total: float}>
     */
    private function aggregateCostsByGroup(Carbon $start, Carbon $end, bool $isGlobal, array $projectIds): array
    {
        if (! $isGlobal && empty($projectIds)) {
            return [];
        }

        $query = Cost::where('status', 'approved')
            ->whereBetween('cost_date', [$start, $end])
            ->select('cost_group_id', DB::raw('SUM(amount) as total'))
            ->groupBy('cost_group_id')
            ->with('costGroup:id,name');

        if ($isGlobal) {
            $query->where(function ($q) {
                $q->whereNull('project_id')
                    ->orWhereHas('project', fn ($pq) => $pq->where('status', '!=', 'cancelled'));
            });
        } else {
            $query->whereIn('project_id', $projectIds);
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
