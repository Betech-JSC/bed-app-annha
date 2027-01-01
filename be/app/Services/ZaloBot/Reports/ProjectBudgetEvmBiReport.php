<?php

declare(strict_types=1);

namespace App\Services\ZaloBot\Reports;

use App\Constants\Permissions;
use App\Models\AdditionalCost;
use App\Models\Cost;
use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectPayment;
use App\Models\User;
use App\Services\AggregateProjectReportService;
use App\Services\BudgetComparisonService;
use App\Services\EvmCalculationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Power BI Report Builder: Tổng quan Dự án & Chi tiết Dự toán / EVM (duan).
 *
 * - Without project_code: Portfolio overview (RBAC via AggregateProjectReportService).
 * - With project_code/id: Single project Budget vs Actual (BudgetComparisonService) + EVM (PV/EV/AC/CPI/SPI).
 */
class ProjectBudgetEvmBiReport
{
    private const STATUS_LABELS = [
        'planning' => 'Kế hoạch',
        'in_progress' => 'Đang thi công',
        'completed' => 'Hoàn thành',
        'cancelled' => 'Đã hủy',
    ];

    public function __construct(
        private readonly AggregateProjectReportService $aggregateProjectReportService,
        private readonly BudgetComparisonService $budgetComparisonService,
        private readonly EvmCalculationService $evmCalculationService
    ) {}

    /**
     * Build Power BI dashboard spec for `/bc duan [project_code]`.
     *
     * @param  array{project_code?: string|null, project_id?: int|string|null}  $params
     * @return array<string, mixed>
     */
    public function build(User $user, array $params = []): array
    {
        $target = trim((string) ($params['project_code'] ?? $params['project_id'] ?? ''));

        if ($target !== '') {
            return $this->buildSingleProject($user, $target);
        }

        return $this->buildPortfolioOverview($user);
    }

    /**
     * Portfolio overview across all RBAC-visible projects.
     *
     * @return array<string, mixed>
     */
    private function buildPortfolioOverview(User $user): array
    {
        if (! BiFormattingHelper::canAccessBiReport($user, 'duan')) {
            return ['_error' => 'Tài khoản CRM của bạn chưa có quyền xem Báo cáo Tổng quan Dự án.'];
        }

        $overview = $this->aggregateProjectReportService->buildCompanyOverview($user, [
            'limit' => 50,
        ]);

        $portfolio = $overview['portfolio'] ?? [];
        $totals = $overview['finance_totals'] ?? [];
        $projects = $overview['projects'] ?? [];

        $statusBreakdown = $portfolio['status_breakdown'] ?? [];
        $inProgressCount = (int) ($statusBreakdown['in_progress'] ?? 0);
        $totalProjects = (int) ($portfolio['total_projects'] ?? 0);
        $avgProgress = (float) ($portfolio['average_progress'] ?? 0);

        $hasAnyFinanceAccess = ((int) ($totals['included_projects_count'] ?? 0)) > 0;
        $totalContract = $hasAnyFinanceAccess ? (float) ($totals['total_revenue'] ?? 0) : 0.0;
        $totalActualCost = $hasAnyFinanceAccess ? (float) ($totals['total_costs'] ?? 0) : 0.0;
        $costRatio = ($hasAnyFinanceAccess && $totalContract > 0) ? round(($totalActualCost / $totalContract) * 100, 1) : 0.0;

        // Fetch latest approved budget ONLY for projects where user has budget/finance/cost/EVM view permission
        $projectIds = array_values(array_filter(array_map(static fn ($p) => (int) ($p['id'] ?? 0), $projects)));
        $budgetAllowedProjectIds = BiFormattingHelper::filterProjectIdsByPermissions($user, $projectIds, [
            Permissions::FINANCE_VIEW,
            Permissions::COST_VIEW,
            Permissions::BUDGET_VIEW,
            Permissions::EVM_VIEW,
        ]);
        $budgetsByProject = [];
        if (! empty($budgetAllowedProjectIds)) {
            $budgetRows = ProjectBudget::whereIn('project_id', $budgetAllowedProjectIds)
                ->where('status', 'approved')
                ->orderByDesc('budget_date')
                ->orderByDesc('id')
                ->get(['project_id', 'total_budget']);

            foreach ($budgetRows as $b) {
                $pid = (int) $b->project_id;
                if (! isset($budgetsByProject[$pid])) {
                    $budgetsByProject[$pid] = (float) $b->total_budget;
                }
            }
        }

        // Prioritize active projects, then highest contract/cost
        usort($projects, static function (array $a, array $b): int {
            $aActive = ($a['status'] ?? '') === 'in_progress' ? 1 : 0;
            $bActive = ($b['status'] ?? '') === 'in_progress' ? 1 : 0;
            if ($aActive !== $bActive) {
                return $bActive <=> $aActive;
            }
            $aRev = (float) ($a['finance']['total_revenue'] ?? 0);
            $bRev = (float) ($b['finance']['total_revenue'] ?? 0);

            return $bRev <=> $aRev;
        });

        $topProjects = array_slice($projects, 0, 8);

        $chartLabels = [];
        $budgetSeries = [];
        $actualSeries = [];
        $progressSeries = [];
        $tableRows = [];
        $sumBudgetOrContract = 0.0;
        $sumActualTop = 0.0;

        foreach ($topProjects as $p) {
            $pid = (int) ($p['id'] ?? 0);
            $code = (string) ($p['code'] ?? ('DA' . $pid));
            $name = (string) ($p['name'] ?? $code);
            $fin = $p['finance'] ?? null;
            $rev = (float) ($fin['total_revenue'] ?? 0);
            $cost = (float) ($fin['total_costs'] ?? 0);
            $budget = $fin !== null ? ($budgetsByProject[$pid] ?? $rev) : 0.0;
            $progress = $p['progress_percentage'] !== null ? (float) $p['progress_percentage'] : 0.0;
            $statusLabel = self::STATUS_LABELS[(string) ($p['status'] ?? '')] ?? (string) ($p['status'] ?? '—');

            $fullProjectLabel = ($code !== '' && $name !== '' && $code !== $name)
                ? "{$code} — {$name}"
                : ($name ?: $code);

            $chartLabels[] = BiFormattingHelper::truncate($fullProjectLabel, 120);
            $budgetSeries[] = $budget;
            $actualSeries[] = $cost;
            $progressSeries[] = $progress;

            if ($fin !== null) {
                $sumBudgetOrContract += $budget;
                $sumActualTop += $cost;
            }

            $tableRows[] = [
                trim($code),
                BiFormattingHelper::truncate($name, 120),
                $fin !== null ? BiFormattingHelper::formatVndTable($budget) : 'Ẩn',
                $fin !== null ? BiFormattingHelper::formatVndTable($cost) : 'Ẩn',
                BiFormattingHelper::formatPercent($progress),
                $statusLabel,
            ];
        }

        if (empty($tableRows)) {
            $tableRows[] = ['—', 'Chưa có dự án nào', '0', '0', '0%', '—'];
            $chartLabels = ['Chưa có dữ liệu'];
            $budgetSeries = [0.0];
            $actualSeries = [0.0];
            $progressSeries = [0.0];
        }

        $chartUnit = BiFormattingHelper::chooseChartUnit(array_merge($budgetSeries, $actualSeries));

        $portfolioCalloutTone = ! $hasAnyFinanceAccess
            ? 'info'
            : ($costRatio > 90 ? 'negative' : ($costRatio > 80 ? 'warning' : 'positive'));
        $portfolioCalloutText = $hasAnyFinanceAccess
            ? "{$inProgressCount}/{$totalProjects} dự án đang thi công (tiến độ TB " . BiFormattingHelper::formatPercent($avgProgress) . '), tỷ lệ thực chi/HĐ ' . BiFormattingHelper::formatPercent($costRatio) . '.'
            : "{$inProgressCount}/{$totalProjects} dự án đang thi công (tiến độ TB " . BiFormattingHelper::formatPercent($avgProgress) . '). Số liệu tài chính/ngân sách được ẩn theo quyền CRM.';

        $portfolioChart = $hasAnyFinanceAccess
            ? [
                'title' => 'Đối chiếu Ngân sách / HĐ vs Thực chi theo Dự án (Top 8)',
                'type' => 'dumbbell',
                'orientation' => 'horizontal',
                'unit' => $chartUnit['unit'],
                'labels' => $chartLabels,
                'series' => [
                    [
                        'name' => 'Ngân sách / HĐ',
                        'color' => '#1D4ED8',
                        'data' => BiFormattingHelper::scaleSeries($budgetSeries, $chartUnit),
                    ],
                    [
                        'name' => 'Thực chi',
                        'color' => '#D97706',
                        'data' => BiFormattingHelper::scaleSeries($actualSeries, $chartUnit),
                    ],
                ],
            ]
            : [
                'title' => 'Tiến độ thi công theo Dự án (Top 8)',
                'type' => 'horizontal_bar',
                'unit' => '%',
                'labels' => $chartLabels,
                'series' => [
                    [
                        'name' => 'Tiến độ (%)',
                        'color' => '#2563EB',
                        'data' => $progressSeries,
                    ],
                ],
            ];

        $heatmapChart = $this->buildProjectHealthHeatmap($topProjects, $budgetsByProject, $hasAnyFinanceAccess);
        $portfolioCharts = ! empty($heatmapChart['rows'])
            ? [$heatmapChart, $portfolioChart]
            : [$portfolioChart];

        return [
            'title' => 'Báo cáo Tổng quan Dự án',
            'subtitle' => $hasAnyFinanceAccess
                ? 'Ngân sách / Hợp đồng vs Thực chi & Tiến độ thi công'
                : 'Tiến độ thi công & Trạng thái dự án (Ẩn tài chính theo quyền CRM)',
            'period_label' => 'Tính đến ' . Carbon::now()->format('d/m/Y'),
            'scope_badge' => "Danh mục {$totalProjects} dự án",
            'theme' => (string) config('zalo_bot.bi_renderer.theme', 'executive_light'),
            'layout' => 'mobile_portrait',
            'callout' => [
                'tone' => $portfolioCalloutTone,
                'title' => 'Sức khỏe danh mục dự án',
                'text' => $portfolioCalloutText,
            ],
            'kpis' => [
                [
                    'label' => 'Dự án đang chạy',
                    'value' => (string) $inProgressCount,
                    'unit' => "Tổng {$totalProjects} dự án",
                    'delta' => 'Hoàn thành: ' . (int) ($statusBreakdown['completed'] ?? 0),
                    'delta_pct' => null,
                    'trend' => $inProgressCount > 0 ? 'up' : 'neutral',
                    'good_direction' => 'up',
                ],
                [
                    'label' => 'Tổng Giá trị HĐ',
                    'value' => $hasAnyFinanceAccess ? BiFormattingHelper::formatVnd($totalContract) : 'Ẩn (thiếu quyền)',
                    'unit' => $hasAnyFinanceAccess ? 'HĐ + Phát sinh đã duyệt' : 'Cần quyền Tài chính/Chi phí',
                    'delta' => $hasAnyFinanceAccess ? ('Đã thu: ' . BiFormattingHelper::formatVnd((float) ($totals['total_paid'] ?? 0))) : 'Đã ẩn theo RBAC',
                    'delta_pct' => null,
                    'trend' => 'neutral',
                    'good_direction' => 'up',
                ],
                [
                    'label' => 'Tổng Thực chi',
                    'value' => $hasAnyFinanceAccess ? BiFormattingHelper::formatVnd($totalActualCost) : 'Ẩn (thiếu quyền)',
                    'unit' => $hasAnyFinanceAccess ? 'Chi phí đã duyệt' : 'Đã ẩn theo RBAC',
                    'delta' => $hasAnyFinanceAccess ? (BiFormattingHelper::formatPercent($costRatio) . ' giá trị HĐ') : '—',
                    'delta_pct' => $hasAnyFinanceAccess ? $costRatio : null,
                    'trend' => ($hasAnyFinanceAccess && $costRatio > 85) ? 'up' : 'neutral',
                    'good_direction' => 'down',
                    'highlight' => $hasAnyFinanceAccess,
                    'progress' => $hasAnyFinanceAccess ? min(100.0, max(0.0, $costRatio)) : null,
                    'status_label' => $hasAnyFinanceAccess
                        ? ($costRatio > 90 ? 'Sát trần HĐ' : ($costRatio > 80 ? 'Theo dõi sát' : 'Trong tầm kiểm soát'))
                        : 'Ẩn tài chính',
                    'status_tone' => $portfolioCalloutTone === 'info' ? 'neutral' : $portfolioCalloutTone,
                ],
                [
                    'label' => 'Tiến độ trung bình',
                    'value' => BiFormattingHelper::formatPercent($avgProgress),
                    'unit' => 'Toàn danh mục dự án',
                    'delta' => 'Rủi ro: ' . (int) ($portfolio['active_risks_count'] ?? 0) . ' • Lỗi: ' . (int) ($portfolio['open_defects_count'] ?? 0),
                    'delta_pct' => null,
                    'trend' => $avgProgress >= 50 ? 'up' : 'neutral',
                    'good_direction' => 'up',
                    'highlight' => ! $hasAnyFinanceAccess,
                    'progress' => min(100.0, max(0.0, $avgProgress)),
                ],
            ],
            'charts' => $portfolioCharts,
            'table' => [
                'title' => 'Danh sách Dự án Trọng điểm (Top 8)',
                'headers' => ['Mã DA', 'Tên dự án', 'Ngân sách/HĐ', 'Thực chi', 'Tiến độ', 'Trạng thái'],
                'alignments' => ['left', 'left', 'right', 'right', 'right', 'left'],
                'rows' => $tableRows,
                'summary_row' => [
                    'Tổng',
                    count($topProjects) . ' dự án',
                    $hasAnyFinanceAccess ? BiFormattingHelper::formatVndTable($sumBudgetOrContract) : 'Ẩn',
                    $hasAnyFinanceAccess ? BiFormattingHelper::formatVndTable($sumActualTop) : 'Ẩn',
                    BiFormattingHelper::formatPercent($avgProgress),
                    '—',
                ],
            ],
            'footer_note' => BiFormattingHelper::footerNote('Gõ /bc duan <mã_dự_án> để xem chi tiết dự án'),
        ];
    }

    /**
     * Single project deep-dive: Budget vs Actual + Progress + EVM (PV/EV/AC/CPI/SPI).
     *
     * @return array<string, mixed>
     */
    private function buildSingleProject(User $user, string $target): array
    {
        $visibleIds = BiFormattingHelper::getVisibleProjectIds($user, false);
        if (empty($visibleIds)) {
            return ['_error' => "Bạn không có quyền truy cập dự án '{$target}'."];
        }

        $project = $this->findProject($target, $visibleIds);
        if (! $project) {
            return ['_error' => "Không tìm thấy dự án '{$target}' trong phạm vi quyền của bạn."];
        }

        if (! BiFormattingHelper::can($user, Permissions::PROJECT_VIEW, $project)) {
            return ['_error' => "Tài khoản CRM của bạn chưa có quyền xem dự án '{$project->code}'."];
        }

        $project->loadMissing(['contract', 'progress']);

        $progress = $project->progress && $project->progress->overall_percentage !== null
            ? max(0.0, min(100.0, (float) $project->progress->overall_percentage))
            : 0.0;
        $statusLabel = self::STATUS_LABELS[(string) $project->status] ?? (string) $project->status;

        $canViewFinancials = BiFormattingHelper::canAny($user, [
            Permissions::FINANCE_VIEW,
            Permissions::COST_VIEW,
            Permissions::BUDGET_VIEW,
            Permissions::EVM_VIEW,
        ], $project);

        if (! $canViewFinancials) {
            $startStr = $project->start_date ? $project->start_date->format('d/m/Y') : 'Chưa đặt';
            $endStr = $project->end_date ? $project->end_date->format('d/m/Y') : 'Chưa đặt';

            return [
                'title' => 'Dự án: ' . BiFormattingHelper::truncate((string) ($project->name ?: $project->code), 120),
                'subtitle' => "Mã: {$project->code} • Trạng thái: {$statusLabel} • Tiến độ thi công (Ẩn tài chính theo quyền CRM)",
                'period_label' => 'Tính đến ' . Carbon::now()->format('d/m/Y'),
                'scope_badge' => "Dự án {$project->code}",
                'theme' => (string) config('zalo_bot.bi_renderer.theme', 'executive_light'),
                'layout' => 'mobile_portrait',
                'callout' => [
                    'tone' => 'info',
                    'title' => 'Thông tin tiến độ dự án',
                    'text' => "Dự án {$project->code} đang ở trạng thái {$statusLabel}, tiến độ đạt " . BiFormattingHelper::formatPercent($progress) . '. Số liệu hợp đồng, chi phí, ngân sách và EVM được ẩn do tài khoản chưa có quyền Tài chính/Chi phí/Ngân sách/EVM.',
                ],
                'kpis' => [
                    [
                        'label' => 'Tiến độ thi công',
                        'value' => BiFormattingHelper::formatPercent($progress),
                        'unit' => "Trạng thái: {$statusLabel}",
                        'delta' => "Bắt đầu: {$startStr}",
                        'delta_pct' => null,
                        'trend' => $progress >= 50 ? 'up' : 'neutral',
                        'good_direction' => 'up',
                        'highlight' => true,
                        'progress' => $progress,
                    ],
                    [
                        'label' => 'Thời hạn dự án',
                        'value' => $endStr,
                        'unit' => "Khởi công: {$startStr}",
                        'delta' => $statusLabel,
                        'delta_pct' => null,
                        'trend' => 'neutral',
                        'good_direction' => 'up',
                    ],
                    [
                        'label' => 'Ngân sách / Thực chi',
                        'value' => 'Ẩn (thiếu quyền)',
                        'unit' => 'Cần quyền Tài chính/Chi phí/Ngân sách',
                        'delta' => 'Đã ẩn theo RBAC CRM',
                        'delta_pct' => null,
                        'trend' => 'neutral',
                        'good_direction' => 'down',
                    ],
                    [
                        'label' => 'Chỉ số EVM',
                        'value' => 'Ẩn (thiếu quyền)',
                        'unit' => 'Cần quyền EVM/Ngân sách',
                        'delta' => 'Đã ẩn theo RBAC CRM',
                        'delta_pct' => null,
                        'trend' => 'neutral',
                        'good_direction' => 'up',
                    ],
                ],
                'charts' => [
                    [
                        'title' => "Tiến độ hoàn thành dự án {$project->code}",
                        'type' => 'bullet',
                        'unit' => '%',
                        'items' => [
                            [
                                'label' => BiFormattingHelper::truncate((string) ($project->name ?: $project->code), 120),
                                'actual' => $progress,
                                'target' => 100.0,
                                'max' => 100.0,
                                'unit' => '%',
                                'thresholds' => [50, 80],
                            ],
                        ],
                        'labels' => [BiFormattingHelper::truncate((string) ($project->name ?: $project->code), 120)],
                        'series' => [
                            [
                                'name' => 'Tiến độ (%)',
                                'color' => '#2563EB',
                                'data' => [$progress],
                            ],
                        ],
                    ],
                ],
                'table' => [
                    'title' => "Tóm tắt Dự án {$project->code}",
                    'headers' => ['Thông tin', 'Giá trị'],
                    'alignments' => ['left', 'right'],
                    'rows' => [
                        ['Mã dự án', (string) $project->code],
                        ['Trạng thái', $statusLabel],
                        ['Tiến độ hoàn thành', BiFormattingHelper::formatPercent($progress)],
                        ['Ngày khởi công', $startStr],
                        ['Hạn hoàn thành', $endStr],
                        ['Tài chính / Ngân sách / EVM', 'Ẩn (chưa cấp quyền)'],
                    ],
                ],
                'footer_note' => BiFormattingHelper::footerNote("Mã DA: {$project->code} • Ẩn số liệu tài chính theo quyền CRM"),
            ];
        }

        // Contract + Additional approved revenue
        $contractValue = ($project->contract && ! in_array($project->contract->status, ['rejected', 'cancelled'], true))
            ? (float) $project->contract->contract_value
            : 0.0;
        $additionalRevenue = (float) (AdditionalCost::where('project_id', $project->id)
            ->whereIn('status', ['approved', 'confirmed', 'customer_paid'])
            ->sum('amount') ?: 0);
        $totalContract = $contractValue + $additionalRevenue;

        $totalPaid = (float) (ProjectPayment::where('project_id', $project->id)
            ->whereIn('status', ['paid', 'confirmed'])
            ->sum(DB::raw('COALESCE(actual_amount, amount)')) ?: 0);
        $paidPct = $totalContract > 0 ? round(($totalPaid / $totalContract) * 100, 1) : 0.0;

        $totalActualCost = (float) (Cost::where('project_id', $project->id)
            ->where('status', 'approved')
            ->sum('amount') ?: 0);

        // Approved Budget (or latest budget fallback) + CostGroup breakdown
        $budget = $project->budgets()
            ->where('status', 'approved')
            ->orderByDesc('budget_date')
            ->orderByDesc('id')
            ->first()
            ?? $project->budgets()->orderByDesc('budget_date')->orderByDesc('id')->first();

        $totalBudget = $budget ? (float) $budget->total_budget : 0.0;
        $groupRows = $this->buildCostGroupComparison($project, $budget);

        $budgetRef = $totalBudget > 0 ? $totalBudget : $totalContract;
        $utilizationPct = $budgetRef > 0 ? round(($totalActualCost / $budgetRef) * 100, 1) : 0.0;

        // EVM metrics (read-only: latest saved metric, or in-memory calculation matching EvmCalculationService)
        $evm = $this->resolveEvmReadOnly($project, $totalBudget, $totalContract, $totalActualCost, $progress);

        $cpiText = $evm['cpi'] !== null ? number_format($evm['cpi'], 2, ',', '.') : 'N/A';
        $spiText = $evm['spi'] !== null ? number_format($evm['spi'], 2, ',', '.') : 'N/A';

        // Chart 1: Budget vs Actual by CostGroup (top 6)
        $topGroups = array_slice($groupRows, 0, 6);
        $groupLabels = [];
        $groupEstimated = [];
        $groupActual = [];
        foreach ($topGroups as $g) {
            $groupLabels[] = BiFormattingHelper::truncate($g['name'], 120);
            $groupEstimated[] = $g['estimated'];
            $groupActual[] = $g['actual'];
        }
        if (empty($groupLabels)) {
            $groupLabels = ['Tổng dự án'];
            $groupEstimated = [$budgetRef];
            $groupActual = [$totalActualCost];
        }
        $groupUnit = BiFormattingHelper::chooseChartUnit(array_merge($groupEstimated, $groupActual));

        // Chart 2: EVM Bar (PV, EV, AC, BAC)
        $evmRaw = [$evm['pv'], $evm['ev'], $evm['ac'], $evm['bac']];
        $evmUnit = BiFormattingHelper::chooseChartUnit($evmRaw);

        // Table rows
        $tableRows = [];
        $sumEst = 0.0;
        $sumAct = 0.0;
        foreach (array_slice($groupRows, 0, 8) as $g) {
            $sumEst += $g['estimated'];
            $sumAct += $g['actual'];
            $var = $g['actual'] - $g['estimated'];
            $usedPct = $g['estimated'] > 0 ? round(($g['actual'] / $g['estimated']) * 100, 1) : null;

            $tableRows[] = [
                BiFormattingHelper::truncate($g['name'], 120),
                BiFormattingHelper::formatVndTable($g['estimated']),
                BiFormattingHelper::formatVndTable($g['actual']),
                BiFormattingHelper::formatVndTable($var, true),
                BiFormattingHelper::formatPercent($usedPct),
            ];
        }

        if (empty($tableRows)) {
            $tableRows[] = ['Chưa có hạng mục dự toán / chi phí', '0', '0', '0', '—'];
        }

        $totalVar = $sumAct - $sumEst;
        $totalUsedPct = $sumEst > 0 ? round(($sumAct / $sumEst) * 100, 1) : $utilizationPct;
        $statusLabel = self::STATUS_LABELS[(string) $project->status] ?? (string) $project->status;

        $singleCalloutTone = ($utilizationPct > 100 || ($evm['cpi'] !== null && $evm['cpi'] < 0.9))
            ? 'negative'
            : (($utilizationPct > 85 || ($evm['spi'] !== null && $evm['spi'] < 0.95)) ? 'warning' : 'positive');
        $singleCalloutText = "Dự án {$project->code} đã sử dụng " . BiFormattingHelper::formatPercent($utilizationPct) . ' dự toán (tiến độ ' . BiFormattingHelper::formatPercent($progress) . ", CPI {$cpiText}, SPI {$spiText}, đã thu " . BiFormattingHelper::formatPercent($paidPct) . ' HĐ).';

        return [
            'title' => 'Dự án: ' . BiFormattingHelper::truncate((string) ($project->name ?: $project->code), 120),
            'subtitle' => "Mã: {$project->code} • Trạng thái: {$statusLabel} • Ngân sách vs Thực chi & EVM",
            'period_label' => 'Tính đến ' . Carbon::now()->format('d/m/Y'),
            'scope_badge' => "Dự án {$project->code}",
            'theme' => (string) config('zalo_bot.bi_renderer.theme', 'executive_light'),
            'layout' => 'mobile_portrait',
            'callout' => [
                'tone' => $singleCalloutTone,
                'title' => 'Đánh giá EVM & Ngân sách',
                'text' => $singleCalloutText,
            ],
            'kpis' => [
                [
                    'label' => 'Giá trị Hợp đồng',
                    'value' => BiFormattingHelper::formatVnd($totalContract),
                    'unit' => 'Đã thu: ' . BiFormattingHelper::formatVnd($totalPaid),
                    'delta' => 'Thu ' . BiFormattingHelper::formatPercent($paidPct),
                    'delta_pct' => $paidPct,
                    'trend' => $paidPct >= 50 ? 'up' : 'neutral',
                    'good_direction' => 'up',
                    'progress' => min(100.0, max(0.0, $paidPct)),
                    'target_label' => 'Thu hồi HĐ',
                ],
                [
                    'label' => 'Thực chi / Dự toán',
                    'value' => BiFormattingHelper::formatVnd($totalActualCost),
                    'unit' => 'Dự toán: ' . BiFormattingHelper::formatVnd($budgetRef),
                    'delta' => 'Sử dụng ' . BiFormattingHelper::formatPercent($utilizationPct),
                    'delta_pct' => $utilizationPct,
                    'trend' => $utilizationPct > 100 ? 'up' : 'down',
                    'good_direction' => 'down',
                    'highlight' => true,
                    'progress' => min(100.0, max(0.0, $utilizationPct)),
                    'status_label' => $utilizationPct > 100 ? 'Vượt dự toán' : ($utilizationPct > 85 ? 'Sát dự toán' : 'Trong ngân sách'),
                    'status_tone' => $utilizationPct > 100 ? 'negative' : ($utilizationPct > 85 ? 'warning' : 'positive'),
                ],
                [
                    'label' => 'Tiến độ thi công',
                    'value' => BiFormattingHelper::formatPercent($progress),
                    'unit' => $project->end_date ? ('Hạn: ' . $project->end_date->format('d/m/Y')) : 'Chưa đặt hạn',
                    'delta' => "SPI: {$spiText}",
                    'delta_pct' => $evm['spi'] !== null ? round(($evm['spi'] - 1.0) * 100, 1) : null,
                    'trend' => $evm['spi'] === null ? 'neutral' : ($evm['spi'] >= 1.0 ? 'up' : 'down'),
                    'good_direction' => 'up',
                    'progress' => min(100.0, max(0.0, $progress)),
                ],
                [
                    'label' => 'Chỉ số EVM (CPI / SPI)',
                    'value' => "{$cpiText} / {$spiText}",
                    'unit' => 'CPI ≥ 1: Tiết kiệm • SPI ≥ 1: Đúng tiến độ',
                    'delta' => 'CV: ' . BiFormattingHelper::formatVnd($evm['ev'] - $evm['ac'], true),
                    'delta_pct' => $evm['cpi'] !== null ? round(($evm['cpi'] - 1.0) * 100, 1) : null,
                    'trend' => $evm['cpi'] === null ? 'neutral' : ($evm['cpi'] >= 1.0 ? 'up' : 'down'),
                    'good_direction' => 'up',
                    'status_label' => ($evm['cpi'] !== null && $evm['cpi'] < 1.0) ? 'Chi vượt tiến độ' : 'Hiệu suất ổn',
                    'status_tone' => ($evm['cpi'] !== null && $evm['cpi'] < 1.0) ? 'warning' : 'positive',
                ],
            ],
            'charts' => [
                [
                    'title' => 'Đối chiếu Dự toán vs Thực chi theo Nhóm chi phí',
                    'type' => 'dumbbell',
                    'orientation' => 'horizontal',
                    'unit' => $groupUnit['unit'],
                    'labels' => $groupLabels,
                    'series' => [
                        [
                            'name' => 'Dự toán',
                            'color' => '#1D4ED8',
                            'data' => BiFormattingHelper::scaleSeries($groupEstimated, $groupUnit),
                        ],
                        [
                            'name' => 'Thực chi',
                            'color' => '#D97706',
                            'data' => BiFormattingHelper::scaleSeries($groupActual, $groupUnit),
                        ],
                    ],
                ],
                [
                    'title' => 'Phân tích Giá trị Đạt được (EVM: PV / EV / AC / BAC)',
                    'type' => 'bar',
                    'unit' => $evmUnit['unit'],
                    'labels' => ['Kế hoạch (PV)', 'Đạt được (EV)', 'Thực chi (AC)', 'Tổng NS (BAC)'],
                    'series' => [
                        [
                            'name' => 'Giá trị EVM',
                            'color' => '#6366F1',
                            'data' => BiFormattingHelper::scaleSeries($evmRaw, $evmUnit),
                        ],
                    ],
                ],
            ],
            'table' => [
                'title' => 'So sánh Dự toán vs Thực chi theo Nhóm',
                'headers' => ['Nhóm chi phí', 'Dự toán', 'Thực chi', 'Chênh lệch', '% SD'],
                'alignments' => ['left', 'right', 'right', 'right', 'right'],
                'rows' => $tableRows,
                'summary_row' => [
                    'Tổng cộng',
                    BiFormattingHelper::formatVndTable($sumEst > 0 ? $sumEst : $budgetRef),
                    BiFormattingHelper::formatVndTable($sumAct > 0 ? $sumAct : $totalActualCost),
                    BiFormattingHelper::formatVndTable($sumEst > 0 ? $totalVar : ($totalActualCost - $budgetRef), true),
                    BiFormattingHelper::formatPercent($totalUsedPct),
                ],
            ],
            'footer_note' => BiFormattingHelper::footerNote("Mã DA: {$project->code}"),
        ];
    }

    /**
     * Find project by exact code, numeric ID, or partial code/name within visible IDs.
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
     * Compare Budget vs Actual by CostGroup (reusing BudgetComparisonService when budget exists).
     *
     * @return array<int, array{name: string, estimated: float, actual: float}>
     */
    private function buildCostGroupComparison(Project $project, ?ProjectBudget $budget): array
    {
        if ($budget) {
            $budget->loadMissing(['items.costGroup', 'project']);
            $groups = $this->budgetComparisonService->compareByCostGroup($budget);
            $rows = array_map(static fn ($g) => [
                'name' => (string) ($g['name'] ?? 'Chưa phân nhóm'),
                'estimated' => (float) ($g['estimated'] ?? 0),
                'actual' => (float) ($g['actual'] ?? 0),
            ], $groups);

            usort($rows, static fn ($a, $b) => max($b['estimated'], $b['actual']) <=> max($a['estimated'], $a['actual']));

            return $rows;
        }

        // Fallback when project has no ProjectBudget yet: group approved Costs by CostGroup
        $costs = Cost::where('project_id', $project->id)
            ->where('status', 'approved')
            ->select('cost_group_id', DB::raw('SUM(amount) as total'))
            ->groupBy('cost_group_id')
            ->with('costGroup:id,name')
            ->orderByDesc('total')
            ->get();

        return $costs->map(static fn ($item) => [
            'name' => (string) ($item->costGroup?->name ?? 'Chưa phân nhóm'),
            'estimated' => 0.0,
            'actual' => (float) $item->total,
        ])->values()->all();
    }

    /**
     * Resolve EVM metrics strictly read-only (uses latest ProjectEvmMetric or computes in-memory).
     *
     * @return array{bac: float, pv: float, ev: float, ac: float, cpi: ?float, spi: ?float}
     */
    private function resolveEvmReadOnly(
        Project $project,
        float $totalBudget,
        float $totalContract,
        float $totalActualCost,
        float $progress
    ): array {
        $latest = $this->evmCalculationService->getLatestMetrics($project);
        if ($latest) {
            return [
                'bac' => (float) ($latest->budget_at_completion ?? ($totalBudget > 0 ? $totalBudget : $totalContract)),
                'pv' => (float) ($latest->planned_value ?? 0),
                'ev' => (float) ($latest->earned_value ?? 0),
                'ac' => (float) ($latest->actual_cost ?? $totalActualCost),
                'cpi' => $latest->cost_performance_index !== null ? (float) $latest->cost_performance_index : null,
                'spi' => $latest->schedule_performance_index !== null ? (float) $latest->schedule_performance_index : null,
            ];
        }

        // Exact formulas from EvmCalculationService (in-memory, no DB write)
        $bac = $totalBudget > 0 ? $totalBudget : $totalContract;
        $pv = 0.0;
        if ($project->start_date && $project->end_date && $bac > 0) {
            $start = Carbon::parse($project->start_date);
            $end = Carbon::parse($project->end_date);
            $now = Carbon::now();
            if ($now >= $end) {
                $pv = $bac;
            } elseif ($now > $start) {
                $totalDays = max(1, $start->diffInDays($end));
                $elapsedDays = $start->diffInDays($now);
                $pv = $bac * min(1.0, $elapsedDays / $totalDays);
            }
        }

        $ev = $bac > 0 ? $bac * ($progress / 100.0) : 0.0;
        $ac = $totalActualCost;
        $cpi = $ac > 0 ? ($ev > 0 ? $ev / $ac : 0.0) : null;
        $spi = $pv > 0 ? ($ev > 0 ? $ev / $pv : 0.0) : null;

        return [
            'bac' => $bac,
            'pv' => $pv,
            'ev' => $ev,
            'ac' => $ac,
            'cpi' => $cpi,
            'spi' => $spi,
        ];
    }

    /**
     * Build Power BI `kpi_heatmap` Project Portfolio Health Matrix strictly from real ERP overview rows
     * (respects finance redaction when user lacks financial view permissions).
     *
     * @param  array<int, array<string, mixed>>  $topProjects
     * @param  array<int, float>  $budgetsByProject
     * @return array<string, mixed>
     */
    private function buildProjectHealthHeatmap(array $topProjects, array $budgetsByProject, bool $hasAnyFinanceAccess): array
    {
        $rows = [];
        $cells = [];
        $columns = $hasAnyFinanceAccess
            ? ['Tiến độ', 'Ngân sách', 'Dòng tiền', 'Thu KH', 'Lỗi mở']
            : ['Tiến độ', 'Lỗi mở', 'Rủi ro'];

        foreach ($topProjects as $rowIdx => $p) {
            $pid = (int) ($p['id'] ?? 0);
            $code = trim((string) ($p['code'] ?? ('DA' . $pid)));
            $name = trim((string) ($p['name'] ?? $code));
            $rows[] = BiFormattingHelper::truncate(
                ($code !== '' && $name !== '' && $code !== $name) ? "{$code} — {$name}" : ($name ?: $code),
                120
            );

            $progress = $p['progress_percentage'] !== null ? (float) $p['progress_percentage'] : 0.0;
            $status = (string) ($p['status'] ?? '');
            $progCode = ($status === 'completed' || $progress >= 70.0) ? 2 : ($progress >= 40.0 ? 1 : 0);
            $openDefects = (int) ($p['open_defects'] ?? 0);
            $defectCode = $openDefects === 0 ? 2 : ($openDefects <= 3 ? 1 : 0);

            if (! $hasAnyFinanceAccess) {
                $activeRisks = (int) ($p['active_risks'] ?? 0);
                $riskCode = $activeRisks === 0 ? 2 : ($activeRisks <= 2 ? 1 : 0);

                $cells[] = [0, $rowIdx, $progCode, BiFormattingHelper::formatPercent($progress)];
                $cells[] = [1, $rowIdx, $defectCode, $openDefects . ' lỗi'];
                $cells[] = [2, $rowIdx, $riskCode, $activeRisks . ' rủi ro'];
                continue;
            }

            $fin = $p['finance'] ?? null;
            $cells[] = [0, $rowIdx, $progCode, BiFormattingHelper::formatPercent($progress)];

            if (! is_array($fin)) {
                $cells[] = [1, $rowIdx, -1, 'Ẩn'];
                $cells[] = [2, $rowIdx, -1, 'Ẩn'];
                $cells[] = [3, $rowIdx, -1, 'Ẩn'];
                $cells[] = [4, $rowIdx, $defectCode, $openDefects . ' lỗi'];
                continue;
            }

            $rev = (float) ($fin['total_revenue'] ?? 0);
            $cost = (float) ($fin['total_costs'] ?? 0);
            $paid = (float) ($fin['total_paid'] ?? 0);
            $budgetRef = ($budgetsByProject[$pid] ?? 0.0) > 0 ? $budgetsByProject[$pid] : $rev;

            // Ngân sách (% sử dụng dự toán/HĐ)
            if ($budgetRef > 0) {
                $spendPct = round(($cost / $budgetRef) * 100, 1);
                $budgetCode = $spendPct <= 85.0 ? 2 : ($spendPct <= 100.0 ? 1 : 0);
                $budgetLabel = BiFormattingHelper::formatPercent($spendPct);
            } else {
                $budgetCode = $cost > 0 ? 1 : 2;
                $budgetLabel = $cost > 0 ? 'Chưa DT' : '0%';
            }

            // Dòng tiền (Thực thu - Thực chi)
            $netCash = $paid - $cost;
            $cfCode = $netCash >= 0 ? 2 : (($rev > 0 && abs($netCash) <= $rev * 0.15) ? 1 : 0);
            $cfLabel = $netCash >= 0 ? 'Dương' : 'Âm quỹ';

            // Thu tiền KH (% đã thu / HĐ+PS)
            $collectPct = $rev > 0 ? round(($paid / $rev) * 100, 1) : 0.0;
            $collectCode = $collectPct >= 70.0 ? 2 : ($collectPct >= 40.0 ? 1 : 0);
            $collectLabel = BiFormattingHelper::formatPercent($collectPct);

            $cells[] = [1, $rowIdx, $budgetCode, $budgetLabel];
            $cells[] = [2, $rowIdx, $cfCode, $cfLabel];
            $cells[] = [3, $rowIdx, $collectCode, $collectLabel];
            $cells[] = [4, $rowIdx, $defectCode, $openDefects . ' lỗi'];
        }

        return [
            'title' => 'Ma trận Sức khỏe Danh mục Dự án',
            'subtitle' => 'Đánh giá nhanh 0=Báo động • 1=Theo dõi • 2=Đạt chuẩn trên dữ liệu ERP live',
            'type' => 'kpi_heatmap',
            'rows' => $rows,
            'columns' => $columns,
            'cells' => $cells,
        ];
    }
}
