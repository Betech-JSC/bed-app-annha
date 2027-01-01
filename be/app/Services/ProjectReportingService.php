<?php

namespace App\Services;

use App\Models\Project;
use App\Models\User;
use App\Constants\Permissions;
use App\Models\ConstructionLog;
use App\Models\SubcontractorProgress;
use App\Models\MaterialTransaction;
use App\Models\Cost;
use App\Models\ProjectPayment;
use App\Models\SupplierAcceptance;
use App\Models\Kpi;
use App\Models\ProjectTask;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class ProjectReportingService
{
    /**
     * Get high-level global project statistics for CRM Index.
     */
    public function getGlobalProjectStats(?User $user = null): array
    {
        $query = Project::query();

        if ($user) {
            $isGlobalAdmin = false;
            if (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) {
                $isGlobalAdmin = true;
            } elseif ($user instanceof User) {
                $isGlobalAdmin = (bool) $user->owner;
            }

            $canViewAll = $isGlobalAdmin || (
                $user->hasPermission(Permissions::PROJECT_MANAGE)
                || $user->hasPermission(Permissions::PROJECT_VIEW)
                || $user->hasPermission(Permissions::FINANCE_VIEW)
            );

            if (!$canViewAll) {
                $query->where(function ($q) use ($user) {
                    $q->where('customer_id', $user->id)
                      ->orWhere('project_manager_id', $user->id)
                      ->orWhere('supervisor_id', $user->id)
                      ->orWhereHas('personnel', function ($p) use ($user) {
                          $p->where('user_id', $user->id);
                      });
                });
            }
        }

        $projectIds = (clone $query)->select('id');

        return [
            'total' => (clone $query)->count(),
            'in_progress' => (clone $query)->where('status', 'in_progress')->count(),
            'planning' => (clone $query)->where('status', 'planning')->count(),
            'completed' => (clone $query)->where('status', 'completed')->count(),
            'total_contract_value' => (float) \App\Models\Contract::where('status', 'approved')
                ->whereIn('project_id', $projectIds)
                ->sum('contract_value')
                + (float) \App\Models\AdditionalCost::whereIn('status', ['approved', 'confirmed', 'customer_paid'])
                    ->whereIn('project_id', $projectIds)
                    ->sum('amount'),
            'total_revenue_collected' => (float) (ProjectPayment::whereIn('status', ['paid', 'confirmed'])
                ->whereIn('project_id', $projectIds)
                ->sum(DB::raw('COALESCE(NULLIF(actual_amount, 0), amount)')) ?: 0)
                + (float) (\App\Models\AdditionalCost::where('status', 'confirmed')
                    ->whereIn('project_id', $projectIds)
                    ->sum(DB::raw('COALESCE(NULLIF(actual_amount, 0), amount)')) ?: 0),
            'total_costs' => (float) Cost::where('status', 'approved')
                ->whereIn('project_id', $projectIds)
                ->sum('amount'),
            'charts' => $this->buildIndexCharts($query),
        ];
    }

    /**
     * Dữ liệu 3 biểu đồ trang danh sách dự án (đã lọc theo quyền xem qua $query).
     * Mỗi chỉ số dùng 1 truy vấn GROUP BY project_id để tránh N+1.
     */
    private function buildIndexCharts($query): array
    {
        $projects = (clone $query)->get(['id', 'name', 'code', 'status']);
        $ids = $projects->pluck('id');

        $statusLabels = ['planning' => 'Lên kế hoạch', 'in_progress' => 'Đang thi công', 'completed' => 'Hoàn thành', 'cancelled' => 'Đã hủy'];
        $statusColors = ['planning' => '#F59E0B', 'in_progress' => '#3B82F6', 'completed' => '#10B981', 'cancelled' => '#9CA3AF'];
        $byStatus = $projects->countBy('status')->filter(fn($c, $s) => isset($statusLabels[$s]));

        // Giá trị HĐ = hợp đồng đã duyệt + phát sinh đã duyệt (cùng công thức với thẻ tổng giá trị)
        $contracts = \App\Models\Contract::where('status', 'approved')->whereIn('project_id', $ids)
            ->groupBy('project_id')->selectRaw('project_id, SUM(contract_value) as total')->pluck('total', 'project_id');
        $additional = \App\Models\AdditionalCost::whereIn('status', ['approved', 'confirmed', 'customer_paid'])->whereIn('project_id', $ids)
            ->groupBy('project_id')->selectRaw('project_id, SUM(amount) as total')->pluck('total', 'project_id');
        $paid = ProjectPayment::whereIn('status', ['paid', 'confirmed'])->whereIn('project_id', $ids)
            ->groupBy('project_id')->selectRaw('project_id, SUM(COALESCE(NULLIF(actual_amount, 0), amount)) as total')->pluck('total', 'project_id');
        $paidAdditional = \App\Models\AdditionalCost::where('status', 'confirmed')->whereIn('project_id', $ids)
            ->groupBy('project_id')->selectRaw('project_id, SUM(COALESCE(NULLIF(actual_amount, 0), amount)) as total')->pluck('total', 'project_id');
        $progress = \App\Models\ProjectProgress::whereIn('project_id', $ids)->pluck('overall_percentage', 'project_id');

        $label = fn($p) => $p->name ?: $p->code;
        $byValue = $projects->map(fn($p) => [
            'id' => $p->id, 'label' => $label($p),
            'quote' => (float) ($contracts[$p->id] ?? 0) + (float) ($additional[$p->id] ?? 0),
            'paid' => (float) ($paid[$p->id] ?? 0) + (float) ($paidAdditional[$p->id] ?? 0),
        ])->filter(fn($r) => $r['quote'] > 0 || $r['paid'] > 0)->sortByDesc('quote')->take(8)->values();
        $byProgress = $projects->where('status', 'in_progress')->map(fn($p) => [
            'id' => $p->id, 'label' => $label($p), 'percent' => round((float) ($progress[$p->id] ?? 0), 1),
        ])->sortByDesc('percent')->take(8)->values();

        return [
            'byStatus' => [
                'keys' => $byStatus->keys()->values(),
                'labels' => $byStatus->keys()->map(fn($s) => $statusLabels[$s])->values(),
                'data' => $byStatus->values(),
                'colors' => $byStatus->keys()->map(fn($s) => $statusColors[$s])->values(),
            ],
            'byValue' => $byValue,
            'byProgress' => $byProgress,
        ];
    }

    /**
     * Get overall project progress percentage.
     * Delegates to ProjectProgress model — single source of truth.
     * Priority: Acceptance → Tasks → Logs → Subcontractors
     */
    public function calculateOverallProgress(Project $project): float
    {
        $progress = $project->progress;

        if (!$progress) {
            $progress = $project->progress()->create([
                'overall_percentage' => 0,
                'calculated_from'    => 'manual',
            ]);
        }

        return (float) $progress->calculateOverall();
    }

    /**
     * Get weekly construction statistics.
     */
    public function getWeeklyConstructionStats(string $projectId, string $fromDate, string $toDate): array
    {
        $logs = ConstructionLog::where('project_id', $projectId)
            ->whereBetween('log_date', [$fromDate, $toDate])
            ->get();

        $weeklyStats = [];
        $startDate = Carbon::parse($fromDate);
        $endDate = Carbon::parse($toDate);

        while ($startDate <= $endDate) {
            $weekStart = $startDate->copy()->startOfWeek();
            $weekEnd = $startDate->copy()->endOfWeek();

            $weekLogs = $logs->filter(fn($log) => Carbon::parse($log->log_date)->between($weekStart, $weekEnd));

            $weeklyStats[] = [
                'week' => $weekStart->format('Y-m-d') . ' - ' . $weekEnd->format('Y-m-d'),
                'week_start' => $weekStart->toDateString(),
                'week_end' => $weekEnd->toDateString(),
                'average_progress' => round($weekLogs->avg('completion_percentage') ?? 0, 2),
                'average_personnel' => round($weekLogs->avg('personnel_count') ?? 0, 0),
                'log_count' => $weekLogs->count(),
            ];

            $startDate->addWeek();
        }

        return $weeklyStats;
    }

    /**
     * Get material procurement summary (Inbound).
     */
    public function getMaterialProcurementSummary(string $projectId, string $fromDate, string $toDate): array
    {
        $query = MaterialTransaction::where('project_id', $projectId)
            ->where('type', 'in')
            ->whereBetween('transaction_date', [$fromDate, $toDate]);

        $transactions = (clone $query)->with(['material', 'supplier', 'creator'])->orderBy('transaction_date', 'desc')->get();

        $materialStats = (clone $query)
            ->select('material_id', DB::raw('SUM(quantity) as total_quantity'), DB::raw('SUM(total_amount) as total_amount'))
            ->groupBy('material_id')
            ->with('material')
            ->get()
            ->map(fn($item) => [
                'material' => [
                    'id' => $item->material ? $item->material->id : $item->material_id,
                    'name' => $item->material ? $item->material->name : 'N/A',
                    'code' => $item->material ? $item->material->code : '',
                    'unit' => $item->material ? $item->material->unit : '',
                ],
                'total_quantity' => (float) $item->total_quantity,
                'total_amount' => (float) $item->total_amount,
            ]);

        $supplierStats = (clone $query)
            ->whereNotNull('supplier_id')
            ->select('supplier_id', DB::raw('COUNT(*) as transaction_count'), DB::raw('SUM(quantity) as total_quantity'), DB::raw('SUM(total_amount) as total_amount'))
            ->groupBy('supplier_id')
            ->with('supplier')
            ->get()
            ->map(fn($item) => [
                'supplier' => [
                    'id' => $item->supplier ? $item->supplier->id : $item->supplier_id,
                    'name' => $item->supplier ? $item->supplier->name : 'N/A',
                ],
                'transaction_count' => (int) $item->transaction_count,
                'total_quantity' => (float) $item->total_quantity,
                'total_amount' => (float) $item->total_amount,
            ]);

        $dailyStats = (clone $query)
            ->select('transaction_date', DB::raw('COUNT(*) as transaction_count'), DB::raw('SUM(quantity) as total_quantity'), DB::raw('SUM(total_amount) as total_amount'))
            ->groupBy('transaction_date')
            ->orderBy('transaction_date', 'desc')
            ->get()
            ->map(fn($item) => [
                'transaction_date' => $item->transaction_date ? Carbon::parse($item->transaction_date)->toDateString() : '',
                'transaction_count' => (int) $item->transaction_count,
                'total_quantity' => (float) $item->total_quantity,
                'total_amount' => (float) $item->total_amount,
            ]);

        return [
            'summary' => [
                'total_transactions' => $transactions->count(),
                'total_quantity' => (float) $transactions->sum('quantity'),
                'total_amount' => (float) $transactions->sum('total_amount'),
            ],
            'transactions' => $transactions,
            'material_statistics' => $materialStats,
            'supplier_statistics' => $supplierStats,
            'daily_statistics' => $dailyStats,
        ];
    }

    /**
     * Get debt and payment report.
     */
    public function getDebtAndPaymentReport(Project $project): array
    {
        // 1. Subcontractor Debts
        $subcontractorDebts = $project->subcontractors->map(function ($sub) {
            $totalPaid = $sub->payments()->whereIn('status', ['paid', 'accountant_confirmed'])->sum('amount');
            return [
                'subcontractor' => [
                    'id' => $sub->id,
                    'name' => $sub->name,
                    'category' => $sub->category,
                ],
                'contract_value' => (float) $sub->total_quote,
                'total_paid' => (float) $totalPaid,
                'remaining_debt' => (float) ($sub->total_quote - $totalPaid),
                'payment_percentage' => $sub->total_quote > 0 ? round(($totalPaid / $sub->total_quote) * 100, 2) : 0,
            ];
        });

        // 2. Supplier Debts (from Approved Acceptances)
        $supplierAcceptances = SupplierAcceptance::whereHas('supplier.contracts', fn($q) => $q->where('project_id', $project->id))
            ->with(['supplier'])
            ->where('status', 'approved')
            ->get();

        $supplierDebts = $supplierAcceptances->groupBy('supplier_id')->map(function ($group, $supplierId) {
            $supplier = $group->first()->supplier;
            $totalAccepted = $group->sum('accepted_amount');
            $totalPaid = (float) $supplier->total_paid;

            return [
                'supplier' => [
                    'id' => $supplier->id,
                    'name' => $supplier->name,
                ],
                'total_accepted' => (float)$totalAccepted,
                'total_paid' => $totalPaid,
                'remaining_debt' => max(0, (float)$totalAccepted - $totalPaid),
            ];
        })->values();

        $totalSubcontractorDebt = $subcontractorDebts->sum('remaining_debt');
        $totalSupplierDebt = $supplierDebts->sum('remaining_debt');

        return [
            'summary' => [
                'total_subcontractor_debt' => (float) $totalSubcontractorDebt,
                'total_supplier_debt' => (float) $totalSupplierDebt,
                'total_debt' => (float) ($totalSubcontractorDebt + $totalSupplierDebt),
            ],
            'subcontractor_debts' => $subcontractorDebts,
            'supplier_debts' => $supplierDebts,
            'project_payments' => ProjectPayment::where('project_id', $project->id)->orderByRaw('COALESCE(paid_date, due_date) DESC')->get(),
        ];
    }

    /**
     * Get hierarchical progress report.
     */
    public function getProgressReport(Project $project): array
    {
        $taskProgressService = app(TaskProgressService::class);

        $tasks = ProjectTask::where('project_id', $project->id)
            ->whereNull('deleted_at')
            ->with(['parent', 'children'])
            ->orderBy('order')
            ->get();

        $rootTasks = $tasks->whereNull('parent_id');
        $columns = [];

        foreach ($rootTasks as $parentTask) {
            $columnTasks = [];
            $columnTasks[] = $this->buildTaskRecursiveData($parentTask, $tasks, $taskProgressService);
            
            $childTasks = $tasks->where('parent_id', $parentTask->id);
            foreach ($childTasks as $childTask) {
                $columnTasks[] = $this->buildTaskRecursiveData($childTask, $tasks, $taskProgressService);
            }

            $columns[] = [
                'parent_task' => [
                    'id' => $parentTask->id,
                    'name' => $parentTask->name,
                    'order' => $parentTask->order,
                ],
                'tasks' => $columnTasks,
            ];
        }

        $overallProgress = $this->calculateOverallProgress($project);

        return [
            'overall_progress' => $overallProgress,
            'columns' => $columns,
            'statistics' => [
                'total_tasks' => $tasks->count(),
                'tasks_by_status' => [
                    'not_started' => $tasks->where('status', 'not_started')->count(),
                    'in_progress' => $tasks->where('status', 'in_progress')->count(),
                    'delayed' => $tasks->where('status', 'delayed')->count(),
                    'completed' => $tasks->where('status', 'completed')->count(),
                ],
            ],
        ];
    }

    private function buildTaskRecursiveData(ProjectTask $task, $allTasks, TaskProgressService $service): array
    {
        $children = $allTasks->where('parent_id', $task->id);
        $childData = [];
        
        foreach ($children as $child) {
            $childData[] = $this->buildTaskRecursiveData($child, $allTasks, $service);
        }

        return [
            'id' => $task->id,
            'name' => $task->name,
            'start_date' => $task->start_date?->toDateString(),
            'end_date' => $task->end_date?->toDateString(),
            'progress_percentage' => (float) ($task->progress_percentage ?? 0),
            'status' => $task->status,
            'priority' => $task->priority,
            'has_children' => $children->isNotEmpty(),
            'children' => $childData,
        ];
    }

    /**
     * Detailed Multi-dimensional Revenue and Expense Report
     */
    public function getProjectRevenueExpenseDetailed(Project $project, ?string $fromDate = null, ?string $toDate = null): array
    {
        $financialService = app(FinancialCalculationService::class);
        
        $revenue = $financialService->calculateRevenue($project);
        $costs = $financialService->calculateTotalCosts($project);
        $profit = $financialService->calculateProfit($project);

        // Group by Cost Group
        $costsByGroup = Cost::where('project_id', $project->id)
            ->where('status', 'approved')
            ->with('costGroup')
            ->select('cost_group_id', DB::raw('SUM(amount) as total'))
            ->groupBy('cost_group_id')
            ->get()
            ->map(fn($item) => [
                'id' => $item->cost_group_id,
                'name' => $item->costGroup ? $item->costGroup->name : 'Chưa phân loại',
                'amount' => (float) $item->total,
            ]);

        // Monthly Stats
        $monthlyStats = [];
        $startDate = $fromDate ? Carbon::parse($fromDate) : Carbon::parse($project->start_date ?? now()->subMonths(6));
        $endDate = $toDate ? Carbon::parse($toDate) : now();

        $current = $startDate->copy()->startOfMonth();
        while ($current <= $endDate) {
            $monthStart = $current->copy()->startOfMonth();
            $monthEnd = $current->copy()->endOfMonth();

            $monthRevenue = (float) (ProjectPayment::where('project_id', $project->id)
                ->whereBetween('paid_date', [$monthStart, $monthEnd])
                ->whereIn('status', ['paid', 'confirmed'])
                ->sum(DB::raw('COALESCE(NULLIF(actual_amount, 0), amount)')) ?: 0)
                + (float) (\App\Models\AdditionalCost::where('project_id', $project->id)
                    ->whereBetween('paid_date', [$monthStart, $monthEnd])
                    ->where('status', 'confirmed')
                    ->sum(DB::raw('COALESCE(NULLIF(actual_amount, 0), amount)')) ?: 0);

            $monthExpenses = Cost::where('project_id', $project->id)
                ->where('status', 'approved')
                ->whereBetween('cost_date', [$monthStart, $monthEnd])
                ->sum('amount');

            $monthlyStats[] = [
                'month' => $current->format('Y-m'),
                'month_label' => $current->format('m/Y'),
                'revenue' => (float) $monthRevenue,
                'expenses' => (float) $monthExpenses,
                'profit' => (float) $monthRevenue - (float) $monthExpenses,
            ];

            $current->addMonth();
        }

        return [
            'summary' => [
                'total_revenue' => $revenue['total_revenue'] ?? 0,
                'total_expenses' => $costs['total_costs'] ?? 0,
                'total_profit' => $profit['profit'] ?? 0,
                'profit_margin' => $profit['profit_margin'] ?? 0,
            ],
            'revenue_breakdown' => $revenue,
            'costs_breakdown' => [
                'by_group' => $costsByGroup,
                'total_costs' => (float) ($costs['total_costs'] ?? 0),
            ],
            'monthly_statistics' => $monthlyStats,
        ];
    }

    /**
     * Material usage statistics and comparison.
     */
    public function getMaterialUsageStats(string $projectId, string $fromDate, string $toDate): array
    {
        $outTransactions = MaterialTransaction::where('project_id', $projectId)
            ->where('type', 'out')
            ->whereBetween('transaction_date', [$fromDate, $toDate])
            ->with(['material', 'creator'])
            ->orderBy('transaction_date', 'desc')
            ->get();

        $materialStats = MaterialTransaction::where('project_id', $projectId)
            ->where('type', 'out')
            ->whereBetween('transaction_date', [$fromDate, $toDate])
            ->select('material_id', DB::raw('SUM(quantity) as total_quantity'), DB::raw('SUM(total_amount) as total_amount'))
            ->groupBy('material_id')
            ->with('material')
            ->get()
            ->map(fn($item) => [
                'material' => [
                    'id' => $item->material->id,
                    'name' => $item->material->name,
                    'code' => $item->material->code,
                    'unit' => $item->material->unit,
                ],
                'total_quantity' => (float) $item->total_quantity,
                'total_amount' => (float) $item->total_amount,
            ]);

        return [
            'summary' => [
                'total_transactions' => $outTransactions->count(),
                'total_quantity' => (float) $outTransactions->sum('quantity'),
                'total_amount' => (float) $outTransactions->sum('total_amount'),
            ],
            'transactions' => $outTransactions,
            'material_statistics' => $materialStats,
        ];
    }

    /**
     * Construction logs summary and analysis.
     */
    public function getConstructionLogsSummary(string $projectId, string $fromDate, string $toDate): array
    {
        $logs = ConstructionLog::where('project_id', $projectId)
            ->whereBetween('log_date', [$fromDate, $toDate])
            ->with(['creator'])
            ->orderBy('log_date', 'desc')
            ->get();

        $weatherStats = $logs->groupBy('weather')
            ->map(fn($group, $weather) => [
                'weather' => $weather !== '' ? $weather : 'Không xác định',
                'count' => $group->count(),
                'avg_progress' => round($group->avg('completion_percentage') ?? 0, 2),
            ])
            ->values();

        return [
            'summary' => [
                'total_logs' => $logs->count(),
                'average_progress' => round($logs->avg('completion_percentage') ?? 0, 2),
                'average_personnel' => round($logs->avg('personnel_count') ?? 0, 0),
            ],
            'logs' => $logs,
            'weather_statistics' => $weatherStats,
        ];
    }

    /**
     * Get comprehensive dashboard metrics for CRM Home.
     */
    public function getDashboardMetrics($projectId = null): array
    {
        $now = Carbon::now();
        $startOfMonth = $now->copy()->startOfMonth();
        $numericProjectId = ($projectId && $projectId !== 'all') ? (int) $projectId : null;

        /** @var CashflowAnalyticsService $cashflow */
        $cashflow = app(CashflowAnalyticsService::class);
        $summary = $cashflow->getFinancialSummary($numericProjectId);

        // 1. Core Summary Stats
        $projectQuery = Project::query();
        $contractQuery = \App\Models\Contract::whereNotIn('status', ['rejected', 'cancelled']);
        $projectCostQuery = Cost::query();
        $allScopeCostQuery = Cost::query();

        if ($numericProjectId !== null) {
            $projectQuery->where('id', $numericProjectId);
            $contractQuery->where('project_id', $numericProjectId);
            $projectCostQuery->where('project_id', $numericProjectId);
            $allScopeCostQuery->where('project_id', $numericProjectId);
        } else {
            $contractQuery->whereHas('project', function ($q) {
                $q->where('status', '!=', 'cancelled');
            });
            $projectCostQuery->whereHas('project', function ($q) {
                $q->where('status', '!=', 'cancelled');
            });
            // Không dùng whereHas('project') ở tầng toàn công ty để giữ cả chi phí công ty (project_id IS NULL)
            $allScopeCostQuery->where(function ($q) {
                $q->whereNull('project_id')
                    ->orWhereHas('project', fn ($pq) => $pq->where('status', '!=', 'cancelled'));
            });
        }

        $totalProjects = (clone $projectQuery)->count();
        $activeProjects = (clone $projectQuery)->where('status', 'in_progress')->count();
        $completedProjects = (clone $projectQuery)->where('status', 'completed')->count();
        $planningProjects = (clone $projectQuery)->where('status', 'planning')->count();

        if ($numericProjectId !== null) {
            $totalEmployees = \App\Models\ProjectPersonnel::where('project_id', $numericProjectId)->count();
        } else {
            $totalEmployees = \App\Models\User::count();
        }

        // Revenue (Hợp đồng gốc + Phát sinh hợp đồng đã duyệt)
        $additionalQuery = \App\Models\AdditionalCost::whereIn('status', ['approved', 'confirmed', 'customer_paid']);
        if ($numericProjectId !== null) {
            $additionalQuery->where('project_id', $numericProjectId);
        } else {
            $additionalQuery->whereHas('project', fn ($q) => $q->where('status', '!=', 'cancelled'));
        }
        $totalRevenue = $summary['validContractTotal'];

        $monthRevenueQuery = (clone $contractQuery);
        if ($numericProjectId !== null) {
            $monthRevenueQuery->where('created_at', '>=', $startOfMonth);
        } else {
            $monthRevenueQuery->whereHas('project', function ($q) use ($startOfMonth) {
                $q->where('created_at', '>=', $startOfMonth);
            });
        }
        $monthAdditional = (clone $additionalQuery)->where('created_at', '>=', $startOfMonth)->sum('amount') ?: 0;
        $monthRevenue = ($monthRevenueQuery->sum('contract_value') ?: 0) + $monthAdditional;

        // Costs (project-level totalCosts for project P&L + company-wide breakdown)
        $totalCosts = $summary['projectCosts'];
        $monthCosts = (float) ((clone $projectCostQuery)->where('status', 'approved')
            ->where(function ($q) use ($startOfMonth) {
                $q->where('cost_date', '>=', $startOfMonth->toDateString())
                    ->orWhere(function ($sq) use ($startOfMonth) {
                        $sq->whereNull('cost_date')->where('created_at', '>=', $startOfMonth);
                    });
            })
            ->sum('amount') ?: 0);

        $profit = $totalRevenue - $totalCosts;
        $profitMargin = $totalRevenue > 0 ? round(($profit / $totalRevenue) * 100, 1) : 0;

        // 2. 12-month Trends
        $revenueByMonth = [];
        $costByMonth = [];
        $profitByMonth = [];
        $labels12m = [];

        for ($i = 11; $i >= 0; $i--) {
            $month = $now->copy()->subMonths($i);
            $labels12m[] = 'T' . $month->format('m');
            $monthStart = $month->copy()->startOfMonth();
            $monthEnd = $month->copy()->endOfMonth();

            $revQuery = (clone $contractQuery);
            if ($numericProjectId !== null) {
                $revQuery->whereBetween('created_at', [$monthStart, $monthEnd]);
            } else {
                $revQuery->whereHas('project', function ($q) use ($monthStart, $monthEnd) {
                    $q->whereBetween('created_at', [$monthStart, $monthEnd]);
                });
            }
            $rev = ($revQuery->sum('contract_value') ?: 0)
                + ((clone $additionalQuery)->whereBetween('created_at', [$monthStart, $monthEnd])->sum('amount') ?: 0);

            $cost = (clone $allScopeCostQuery)->where('status', 'approved')
                ->whereBetween('cost_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
                ->sum('amount') ?: 0;

            $revenueByMonth[] = (float) $rev;
            $costByMonth[] = (float) $cost;
            $profitByMonth[] = (float) ($rev - $cost);
        }

        // 3. Distributions
        $statusQuery = (clone $projectQuery)->selectRaw('status, COUNT(*) as count')->groupBy('status');
        $projectStatuses = $statusQuery->pluck('count', 'status')->toArray();
        $statusLabels = ['planning' => 'Lập kế hoạch', 'in_progress' => 'Đang thi công', 'completed' => 'Hoàn thành', 'suspended' => 'Tạm dừng', 'cancelled' => 'Hủy bỏ'];

        $projectStatusChart = ['labels' => [], 'data' => []];
        foreach ($projectStatuses as $status => $count) {
            $projectStatusChart['labels'][] = $statusLabels[$status] ?? $status;
            $projectStatusChart['data'][] = $count;
        }

        $costByGroupRawQuery = (clone $allScopeCostQuery)->select('cost_group_id', DB::raw('SUM(amount) as total'))
            ->where('status', 'approved')
            ->whereNotNull('cost_group_id')
            ->groupBy('cost_group_id')
            ->orderByDesc('total')
            ->limit(8)
            ->with('costGroup:id,name');
        $costByGroupRaw = $costByGroupRawQuery->get();

        $costGroupChart = [
            'labels' => $costByGroupRaw->pluck('costGroup.name')->filter()->values()->toArray(),
            'data' => $costByGroupRaw->pluck('total')->map(fn ($v) => (float) $v)->values()->toArray(),
        ];

        // 4. Budget Utilization
        $budgetUtilQuery = (clone $projectQuery)->whereHas('contract');
        if ($numericProjectId === null) {
            $budgetUtilQuery->where('status', '!=', 'cancelled');
        }

        $budgetUtilQuery->with('contract:id,project_id,contract_value')
            ->withSum(['costs' => fn ($q) => $q->where('status', 'approved')], 'amount')
            ->limit(6);
        $budgetUtilization = $budgetUtilQuery->get()->filter(fn ($p) => $p->contract && $p->contract->contract_value > 0)
            ->map(fn ($p) => [
                'name' => mb_strlen($p->name) > 18 ? mb_substr($p->name, 0, 18) . '...' : $p->name,
                'spent' => (float) ($p->costs_sum_amount ?? 0),
                'budget' => (float) $p->contract->contract_value,
                'pct' => round(($p->costs_sum_amount ?? 0) / $p->contract->contract_value * 100, 1),
            ]);

        return [
            'stats' => [
                'totalProjects' => $totalProjects,
                'activeProjects' => $activeProjects,
                'completedProjects' => $completedProjects,
                'planningProjects' => $planningProjects,
                'totalEmployees' => $totalEmployees,
                'totalRevenue' => (float) $totalRevenue,
                'monthRevenue' => (float) $monthRevenue,
                'totalCosts' => (float) $totalCosts,
                'monthCosts' => (float) $monthCosts,
                'profit' => (float) $profit,
                'profitMargin' => $profitMargin,
                'operatingCosts' => $summary['operatingCosts'],
                'payrollCosts' => $summary['payrollCosts'],
                'assetPurchaseCosts' => $summary['assetPurchaseCosts'],
                'warehouseInventoryCosts' => $summary['warehouseInventoryCosts'],
                'warehouseBillsApproved' => $summary['warehouseBillsApproved'],
                'totalCompanyActualOutflow' => $summary['totalCompanyActualOutflow'],
                'companyNetCashFlow' => $summary['companyNetCashFlow'],
            ],
            'charts' => [
                'revenueChart' => [
                    'labels' => $labels12m,
                    'revenue' => $revenueByMonth,
                    'cost' => $costByMonth,
                    'profit' => $profitByMonth,
                ],
                'projectStatus' => $projectStatusChart,
                'costByType' => $costGroupChart,
                'budgetUtilization' => [
                    'labels' => $budgetUtilization->pluck('name')->values()->toArray(),
                    'spent' => $budgetUtilization->pluck('spent')->values()->toArray(),
                    'budget' => $budgetUtilization->pluck('budget')->values()->toArray(),
                    'pct' => $budgetUtilization->pluck('pct')->values()->toArray(),
                ],
            ],
        ];
    }
}
