<?php

declare(strict_types=1);

namespace App\Services;

use App\Constants\Permissions;
use App\Models\AdditionalCost;
use App\Models\Approval;
use App\Models\Contract;
use App\Models\Cost;
use App\Models\Defect;
use App\Models\MaterialBill;
use App\Models\Project;
use App\Models\ProjectPayment;
use App\Models\ProjectPersonnel;
use App\Models\ProjectRisk;
use App\Models\Subcontractor;
use App\Models\SupplierAcceptance;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * O(1)-query aggregate reporting service for company-wide project & financial overviews.
 *
 * Guarantees:
 * - Respects Eloquent SoftDeletes and Cost's global scope (`exclude_additional_costs`).
 * - Matches FinancialCalculationService revenue, cost breakdown, profit, and receivable formulas.
 * - Enforces strict project-scoped RBAC matching AuthorizationService::can() in O(1) queries.
 */
class AggregateProjectReportService
{
    public const SORT_OPTIONS = [
        'revenue_desc',
        'profit_desc',
        'profit_asc',
        'cost_desc',
        'receivable_desc',
    ];

    private const PROJECT_ID_CHUNK_SIZE = 500;

    /**
     * Build company-wide overview report (portfolio metrics, financial totals, and compact project list).
     *
     * @param  array{
     *     status?: string|null,
     *     from_date?: string|null,
     *     to_date?: string|null,
     *     limit?: int
     * }  $filters
     * @return array<string, mixed>
     */
    public function buildCompanyOverview(User $user, array $filters = []): array
    {
        $status = $this->normalizeStatus($filters['status'] ?? null);
        [$fromDate, $toDate, $startCarbon, $endCarbon] = $this->parseDateRange(
            $filters['from_date'] ?? null,
            $filters['to_date'] ?? null
        );
        $limit = $this->clampLimit((int) ($filters['limit'] ?? 20));

        $rbac = $this->resolveUserRbac($user);
        $visibleProjects = $this->fetchVisibleProjects($user, $rbac, $status);

        $visibleProjectIds = $visibleProjects->pluck('id')->all();
        $financeProjectIds = $this->resolveFinanceAuthorizedProjectIds($user, $visibleProjects, $rbac);
        $financeProjectIdMap = array_flip($financeProjectIds);

        $financialMap = $this->aggregateProjectFinancials($financeProjectIds, $startCarbon, $endCarbon, true);
        $supplierPayables = $this->aggregateSupplierPayables($financeProjectIds, $this->hasGlobalFinanceAccess($rbac));
        $opsMap = $this->aggregateOperationalCounts($visibleProjectIds);

        $statusBreakdown = [];
        $progressValues = [];
        $totalOpenDefects = 0;
        $totalActiveRisks = 0;
        $totalPendingApprovals = 0;

        $sumContractValue = 0.0;
        $sumAdditionalCosts = 0.0;
        $sumRevenue = 0.0;
        $sumCosts = 0.0;
        $sumPaid = 0.0;
        $sumRemainingSubcontractorCosts = 0.0;

        $projectRows = [];

        foreach ($visibleProjects as $project) {
            $pid = (int) $project->id;
            $projectStatus = (string) ($project->status ?: 'unknown');
            $statusBreakdown[$projectStatus] = ($statusBreakdown[$projectStatus] ?? 0) + 1;

            $progressPct = $project->progress_percentage !== null
                ? round((float) $project->progress_percentage, 2)
                : null;
            if ($progressPct !== null) {
                $progressValues[] = $progressPct;
            }

            $openDefects = (int) ($opsMap['open_defects'][$pid] ?? 0);
            $activeRisks = (int) ($opsMap['active_risks'][$pid] ?? 0);
            $pendingApprovals = (int) ($opsMap['pending_approvals'][$pid] ?? 0);

            $totalOpenDefects += $openDefects;
            $totalActiveRisks += $activeRisks;
            $totalPendingApprovals += $pendingApprovals;

            $canViewFinance = isset($financeProjectIdMap[$pid]);

            $row = [
                'id' => $pid,
                'code' => $project->code,
                'name' => $project->name,
                'status' => $project->status,
                'start_date' => $project->start_date?->toDateString(),
                'end_date' => $project->end_date?->toDateString(),
                'progress_percentage' => $progressPct,
                'open_defects' => $openDefects,
                'active_risks' => $activeRisks,
                'pending_approvals' => $pendingApprovals,
                'finance_redacted' => ! $canViewFinance,
            ];

            if ($canViewFinance) {
                $fin = $financialMap[$pid] ?? $this->emptyProjectFinance(true);
                $sumContractValue += $fin['contract_value'];
                $sumAdditionalCosts += $fin['additional_costs'];
                $sumRevenue += $fin['total_revenue'];
                $sumCosts += $fin['total_costs'];
                $sumPaid += $fin['total_paid'];
                $sumRemainingSubcontractorCosts += (float) ($fin['cost_breakdown']['remaining_subcontractor_costs'] ?? 0.0);

                $row['finance'] = [
                    'total_revenue' => $fin['total_revenue'],
                    'total_costs' => $fin['total_costs'],
                    'profit' => $fin['profit'],
                    'profit_margin' => $fin['profit_margin'],
                    'total_paid' => $fin['total_paid'],
                    'receivable' => $fin['receivable'],
                ];
            }

            $projectRows[] = $row;
        }

        $totalProjects = $visibleProjects->count();
        $returnedProjects = array_slice($projectRows, 0, $limit);
        $averageProgress = count($progressValues) > 0
            ? round(array_sum($progressValues) / count($progressValues), 2)
            : 0.0;

        $sumProfit = $sumRevenue - $sumCosts;
        $sumReceivable = $sumRevenue - $sumPaid;
        $sumProfitMargin = $sumRevenue > 0 ? round(($sumProfit / $sumRevenue) * 100, 2) : 0.0;
        $sumRemainingSupplierCosts = $supplierPayables['total'];
        $totalPayables = $sumRemainingSupplierCosts + $sumRemainingSubcontractorCosts;
        $projectedProfit = $sumProfit - $totalPayables;

        return [
            'filters' => [
                'status' => $status,
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'limit' => $limit,
            ],
            'portfolio' => [
                'total_projects' => $totalProjects,
                'returned_projects' => count($returnedProjects),
                'status_breakdown' => $statusBreakdown,
                'average_progress' => $averageProgress,
                'open_defects_count' => $totalOpenDefects,
                'active_risks_count' => $totalActiveRisks,
                'pending_approvals_count' => $totalPendingApprovals,
            ],
            'finance_totals' => [
                'included_projects_count' => count($financeProjectIds),
                'redacted_projects_count' => $totalProjects - count($financeProjectIds),
                'contract_value' => round($sumContractValue, 2),
                'additional_costs' => round($sumAdditionalCosts, 2),
                'total_revenue' => round($sumRevenue, 2),
                'total_costs' => round($sumCosts, 2),
                'profit' => round($sumProfit, 2),
                'profit_margin' => $sumProfitMargin,
                'total_paid' => round($sumPaid, 2),
                'receivable' => round($sumReceivable, 2),
                'remaining_supplier_costs' => round($sumRemainingSupplierCosts, 2),
                'remaining_subcontractor_costs' => round($sumRemainingSubcontractorCosts, 2),
                'total_payables' => round($totalPayables, 2),
                'projected_profit' => round($projectedProfit, 2),
            ],
            'projects' => $returnedProjects,
        ];
    }

    /**
     * Build sorted financial summary across all authorized projects with optional company overhead costs.
     *
     * @param  array{
     *     status?: string|null,
     *     from_date?: string|null,
     *     to_date?: string|null,
     *     sort_by?: string|null,
     *     include_company_costs?: bool,
     *     limit?: int
     * }  $filters
     * @return array<string, mixed>
     */
    public function buildFinanceAllProjectsSummary(User $user, array $filters = []): array
    {
        $status = $this->normalizeStatus($filters['status'] ?? null);
        [$fromDate, $toDate, $startCarbon, $endCarbon] = $this->parseDateRange(
            $filters['from_date'] ?? null,
            $filters['to_date'] ?? null
        );
        $sortBy = $this->normalizeSortBy($filters['sort_by'] ?? 'revenue_desc');
        $includeCompanyCosts = array_key_exists('include_company_costs', $filters)
            ? (bool) $filters['include_company_costs']
            : true;
        $limit = $this->clampLimit((int) ($filters['limit'] ?? 20));

        $rbac = $this->resolveUserRbac($user);
        $visibleProjects = $this->fetchVisibleProjects($user, $rbac, $status);

        $financeProjectIds = $this->resolveFinanceAuthorizedProjectIds($user, $visibleProjects, $rbac);
        $financeProjectIdMap = array_flip($financeProjectIds);

        $financialMap = $this->aggregateProjectFinancials($financeProjectIds, $startCarbon, $endCarbon, true);

        $canViewCompanyCosts = $this->hasCompanyCostAccess($rbac);
        $supplierPayables = $this->aggregateSupplierPayables($financeProjectIds, $includeCompanyCosts && $this->hasGlobalFinanceAccess($rbac));
        $companyOverhead = [
            'included' => false,
            'redacted' => false,
        ];

        if ($includeCompanyCosts) {
            if ($canViewCompanyCosts) {
                $overheadQuery = Cost::query()
                    ->whereNull('project_id')
                    ->where('status', 'approved');
                $this->applyDateFilter($overheadQuery, 'cost_date', $startCarbon, $endCarbon, true);

                $overheadRow = $overheadQuery
                    ->selectRaw('COALESCE(SUM(amount), 0) as total_amount, COUNT(*) as total_count')
                    ->toBase()
                    ->first();

                $companyOverhead = [
                    'included' => true,
                    'redacted' => false,
                    'total_amount' => round((float) ($overheadRow->total_amount ?? 0), 2),
                    'count' => (int) ($overheadRow->total_count ?? 0),
                ];
            } else {
                $companyOverhead = [
                    'included' => false,
                    'redacted' => true,
                ];
            }
        }

        $sumContractValue = 0.0;
        $sumAdditionalCosts = 0.0;
        $sumRevenue = 0.0;
        $sumSubcontractorCosts = 0.0;
        $sumCommittedSubcontractorCosts = 0.0;
        $sumRemainingSubcontractorCosts = 0.0;
        $sumPayrollCosts = 0.0;
        $sumOtherCosts = 0.0;
        $sumCosts = 0.0;
        $sumPaid = 0.0;

        $projectRows = [];

        foreach ($visibleProjects as $project) {
            $pid = (int) $project->id;
            $canViewFinance = isset($financeProjectIdMap[$pid]);

            if (! $canViewFinance) {
                $projectRows[] = [
                    'id' => $pid,
                    'code' => $project->code,
                    'name' => $project->name,
                    'status' => $project->status,
                    'finance_redacted' => true,
                ];

                continue;
            }

            $fin = $financialMap[$pid] ?? $this->emptyProjectFinance(true);

            $sumContractValue += $fin['contract_value'];
            $sumAdditionalCosts += $fin['additional_costs'];
            $sumRevenue += $fin['total_revenue'];
            $sumSubcontractorCosts += $fin['cost_breakdown']['subcontractor_costs'];
            $sumCommittedSubcontractorCosts += $fin['cost_breakdown']['committed_subcontractor_costs'];
            $sumRemainingSubcontractorCosts += $fin['cost_breakdown']['remaining_subcontractor_costs'];
            $sumPayrollCosts += $fin['cost_breakdown']['payroll_costs'];
            $sumOtherCosts += $fin['cost_breakdown']['other_costs'];
            $sumCosts += $fin['total_costs'];
            $sumPaid += $fin['total_paid'];

            $projectBreakdown = $fin['cost_breakdown'];
            $projectBreakdown['remaining_supplier_costs'] = round((float) ($supplierPayables['by_project'][$pid] ?? 0.0), 2);

            $projectRows[] = [
                'id' => $pid,
                'code' => $project->code,
                'name' => $project->name,
                'status' => $project->status,
                'finance_redacted' => false,
                'contract_value' => $fin['contract_value'],
                'additional_costs' => $fin['additional_costs'],
                'total_revenue' => $fin['total_revenue'],
                'total_costs' => $fin['total_costs'],
                'cost_breakdown' => $projectBreakdown,
                'profit' => $fin['profit'],
                'profit_margin' => $fin['profit_margin'],
                'total_paid' => $fin['total_paid'],
                'receivable' => $fin['receivable'],
            ];
        }

        usort($projectRows, function (array $a, array $b) use ($sortBy): int {
            if ($a['finance_redacted'] !== $b['finance_redacted']) {
                return $a['finance_redacted'] ? 1 : -1;
            }

            if ($a['finance_redacted'] && $b['finance_redacted']) {
                return $b['id'] <=> $a['id'];
            }

            $cmp = match ($sortBy) {
                'profit_desc' => $b['profit'] <=> $a['profit'],
                'profit_asc' => $a['profit'] <=> $b['profit'],
                'cost_desc' => $b['total_costs'] <=> $a['total_costs'],
                'receivable_desc' => $b['receivable'] <=> $a['receivable'],
                default => $b['total_revenue'] <=> $a['total_revenue'],
            };

            return $cmp !== 0 ? $cmp : ($b['id'] <=> $a['id']);
        });

        $totalProjects = $visibleProjects->count();
        $returnedProjects = array_slice($projectRows, 0, $limit);

        $sumProfit = $sumRevenue - $sumCosts;
        $sumReceivable = $sumRevenue - $sumPaid;
        $sumProfitMargin = $sumRevenue > 0 ? round(($sumProfit / $sumRevenue) * 100, 2) : 0.0;
        $sumRemainingSupplierCosts = $supplierPayables['total'];
        $totalPayables = $sumRemainingSupplierCosts + $sumRemainingSubcontractorCosts;
        $projectedProfit = $sumProfit - $totalPayables;
        $overheadAmount = ($companyOverhead['included'] ?? false)
            ? (float) ($companyOverhead['total_amount'] ?? 0.0)
            : 0.0;
        $projectedProfitAfterOverhead = $projectedProfit - $overheadAmount;

        return [
            'filters' => [
                'status' => $status,
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'sort_by' => $sortBy,
                'include_company_costs' => $includeCompanyCosts,
                'limit' => $limit,
            ],
            'totals' => [
                'total_projects' => $totalProjects,
                'included_projects_count' => count($financeProjectIds),
                'redacted_projects_count' => $totalProjects - count($financeProjectIds),
                'returned_projects' => count($returnedProjects),
                'contract_value' => round($sumContractValue, 2),
                'additional_costs' => round($sumAdditionalCosts, 2),
                'total_revenue' => round($sumRevenue, 2),
                'total_costs' => round($sumCosts, 2),
                'cost_breakdown' => [
                    'subcontractor_costs' => round($sumSubcontractorCosts, 2),
                    'committed_subcontractor_costs' => round($sumCommittedSubcontractorCosts, 2),
                    'remaining_subcontractor_costs' => round($sumRemainingSubcontractorCosts, 2),
                    'remaining_supplier_costs' => round($sumRemainingSupplierCosts, 2),
                    'payroll_costs' => round($sumPayrollCosts, 2),
                    'other_costs' => round($sumOtherCosts, 2),
                ],
                'profit' => round($sumProfit, 2),
                'profit_margin' => $sumProfitMargin,
                'total_paid' => round($sumPaid, 2),
                'receivable' => round($sumReceivable, 2),
                'remaining_supplier_costs' => round($sumRemainingSupplierCosts, 2),
                'remaining_subcontractor_costs' => round($sumRemainingSubcontractorCosts, 2),
                'total_payables' => round($totalPayables, 2),
                'projected_profit' => round($projectedProfit, 2),
                'projected_profit_after_overhead' => round($projectedProfitAfterOverhead, 2),
            ],
            'company_overhead_costs' => $companyOverhead,
            'projects' => $returnedProjects,
        ];
    }

    /**
     * Resolve user's global permissions and project personnel assignments in O(1) queries.
     *
     * @return array{
     *     is_global_admin: bool,
     *     global_permissions: array<string, bool>,
     *     personnel_by_project: array<int, array<int, string>>
     * }
     */
    protected function resolveUserRbac(User $user): array
    {
        if ((bool) ($user->owner ?? false)) {
            return [
                'is_global_admin' => true,
                'global_permissions' => [],
                'personnel_by_project' => [],
            ];
        }

        $roleRows = DB::table('role_user')
            ->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->leftJoin('permission_role', 'permission_role.role_id', '=', 'roles.id')
            ->leftJoin('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('role_user.user_id', $user->id)
            ->select(['roles.name as role_name', 'permissions.name as permission_name'])
            ->get();

        $isSuperAdmin = false;
        $globalPermSet = [];

        foreach ($roleRows as $row) {
            if ($row->role_name === 'super_admin') {
                $isSuperAdmin = true;
            }
            if (is_string($row->permission_name) && $row->permission_name !== '') {
                $globalPermSet[$row->permission_name] = true;
            }
        }

        if ($isSuperAdmin
            || isset($globalPermSet[Permissions::PROJECT_MANAGE])
            || isset($globalPermSet[Permissions::SETTINGS_MANAGE])) {
            return [
                'is_global_admin' => true,
                'global_permissions' => $globalPermSet,
                'personnel_by_project' => [],
            ];
        }

        $directPermNames = DB::table('permission_user')
            ->join('permissions', 'permissions.id', '=', 'permission_user.permission_id')
            ->where('permission_user.user_id', $user->id)
            ->pluck('permissions.name')
            ->all();

        foreach ($directPermNames as $permName) {
            if (is_string($permName) && $permName !== '') {
                $globalPermSet[$permName] = true;
            }
        }

        if (isset($globalPermSet[Permissions::PROJECT_MANAGE])
            || isset($globalPermSet[Permissions::SETTINGS_MANAGE])) {
            return [
                'is_global_admin' => true,
                'global_permissions' => $globalPermSet,
                'personnel_by_project' => [],
            ];
        }

        $personnelRows = ProjectPersonnel::query()
            ->where('user_id', $user->id)
            ->get(['project_id', 'permissions']);

        $personnelByProject = [];
        foreach ($personnelRows as $row) {
            $pid = (int) $row->project_id;
            $perms = is_array($row->permissions) ? array_values($row->permissions) : [];
            $personnelByProject[$pid] = $perms;
        }

        return [
            'is_global_admin' => false,
            'global_permissions' => $globalPermSet,
            'personnel_by_project' => $personnelByProject,
        ];
    }

    /**
     * Fetch projects visible to the user (PROJECT_VIEW), pre-filtered in SQL and verified against RBAC.
     *
     * @param  array{is_global_admin: bool, global_permissions: array<string, bool>, personnel_by_project: array<int, array<int, string>>}  $rbac
     * @return Collection<int, Project>
     */
    protected function fetchVisibleProjects(User $user, array $rbac, ?string $status): Collection
    {
        $query = Project::query()
            ->leftJoin('project_progress', 'project_progress.project_id', '=', 'projects.id')
            ->select([
                'projects.id',
                'projects.uuid',
                'projects.code',
                'projects.name',
                'projects.status',
                'projects.start_date',
                'projects.end_date',
                'projects.customer_id',
                'projects.project_manager_id',
                'projects.supervisor_id',
                'project_progress.overall_percentage as progress_percentage',
            ])
            ->orderByDesc('projects.id');

        if ($status !== null) {
            $query->where('projects.status', $status);
        }

        $hasGlobalProjectView = $rbac['is_global_admin']
            || isset($rbac['global_permissions'][Permissions::PROJECT_VIEW]);

        if (! $hasGlobalProjectView) {
            $userId = $user->id;
            $personnelProjectIds = array_keys($rbac['personnel_by_project']);

            $query->where(function ($q) use ($userId, $personnelProjectIds) {
                $q->where('projects.customer_id', $userId)
                    ->orWhere('projects.project_manager_id', $userId)
                    ->orWhere('projects.supervisor_id', $userId);

                foreach (array_chunk($personnelProjectIds, self::PROJECT_ID_CHUNK_SIZE) as $chunkIds) {
                    $q->orWhereIn('projects.id', $chunkIds);
                }
            });
        }

        return $query->get()
            ->filter(fn (Project $project): bool => $this->canOnProject($user, Permissions::PROJECT_VIEW, $project, $rbac))
            ->values();
    }

    /**
     * Resolve IDs of visible projects where the user has FINANCE_VIEW or COST_VIEW.
     *
     * @param  Collection<int, Project>  $projects
     * @param  array{is_global_admin: bool, global_permissions: array<string, bool>, personnel_by_project: array<int, array<int, string>>}  $rbac
     * @return array<int, int>
     */
    protected function resolveFinanceAuthorizedProjectIds(User $user, Collection $projects, array $rbac): array
    {
        $ids = [];

        foreach ($projects as $project) {
            $canFinance = $this->canOnProject($user, Permissions::FINANCE_VIEW, $project, $rbac)
                || $this->canOnProject($user, Permissions::COST_VIEW, $project, $rbac);

            if ($canFinance) {
                $ids[] = (int) $project->id;
            }
        }

        return $ids;
    }

    /**
     * Exact in-memory equivalent of AuthorizationService::can($user, $permission, $project)
     * for global-capable project permissions (PROJECT_VIEW, FINANCE_VIEW, COST_VIEW).
     *
     * @param  array{is_global_admin: bool, global_permissions: array<string, bool>, personnel_by_project: array<int, array<int, string>>}  $rbac
     */
    protected function canOnProject(User $user, string $permission, Project $project, array $rbac): bool
    {
        if ($rbac['is_global_admin']) {
            return true;
        }

        $pid = (int) $project->id;
        $userId = (int) $user->id;
        $hasPersonnelRecord = array_key_exists($pid, $rbac['personnel_by_project']);
        $isDirectlyAssigned = ($project->customer_id !== null && (int) $project->customer_id === $userId)
            || ($project->project_manager_id !== null && (int) $project->project_manager_id === $userId)
            || ($project->supervisor_id !== null && (int) $project->supervisor_id === $userId);

        if ($hasPersonnelRecord || $isDirectlyAssigned) {
            $projectPerms = $hasPersonnelRecord ? $rbac['personnel_by_project'][$pid] : [];
            if ($projectPerms !== [] && (in_array('*', $projectPerms, true) || in_array($permission, $projectPerms, true))) {
                return true;
            }

            return isset($rbac['global_permissions'][$permission]);
        }

        // PROJECT_VIEW, FINANCE_VIEW, and COST_VIEW are all in AuthorizationService::$globalProjectPermissions
        return isset($rbac['global_permissions'][$permission]);
    }

    /**
     * Check global (null project scope) FINANCE_VIEW or COMPANY_FINANCIAL_VIEW permission (strict CRM parity; never COST_VIEW).
     *
     * @param  array{is_global_admin: bool, global_permissions: array<string, bool>, personnel_by_project: array<int, array<int, string>>}  $rbac
     */
    protected function hasGlobalFinanceAccess(array $rbac): bool
    {
        return $rbac['is_global_admin']
            || isset($rbac['global_permissions'][Permissions::FINANCE_VIEW])
            || isset($rbac['global_permissions'][Permissions::COMPANY_FINANCIAL_VIEW]);
    }

    /**
     * Check global permission to view company overhead / operating costs (`project_id IS NULL`).
     *
     * @param  array{is_global_admin: bool, global_permissions: array<string, bool>, personnel_by_project: array<int, array<int, string>>}  $rbac
     */
    protected function hasCompanyCostAccess(array $rbac): bool
    {
        return $rbac['is_global_admin']
            || isset($rbac['global_permissions'][Permissions::COMPANY_COST_VIEW])
            || isset($rbac['global_permissions'][Permissions::COMPANY_FINANCIAL_VIEW]);
    }

    /**
     * Aggregate financial figures for authorized project IDs using O(1) grouped Eloquent queries.
     *
     * @param  array<int, int>  $projectIds
     * @return array<int, array<string, mixed>>
     */
    protected function aggregateProjectFinancials(
        array $projectIds,
        ?Carbon $startCarbon,
        ?Carbon $endCarbon,
        bool $includeCommittedSubcontractor
    ): array {
        if ($projectIds === []) {
            return [];
        }

        $contractsByProject = [];
        $additionalByProject = [];
        $paymentsByProject = [];
        $costsByProject = [];
        $committedSubByProject = [];

        foreach (array_chunk($projectIds, self::PROJECT_ID_CHUNK_SIZE) as $chunkIds) {
            // 1. Approved contract values (SoftDeletes respected via Contract Eloquent model)
            foreach (
                Contract::query()
                    ->whereIn('project_id', $chunkIds)
                    ->where('status', 'approved')
                    ->selectRaw('project_id, COALESCE(SUM(contract_value), 0) as total_contract_value')
                    ->groupBy('project_id')
                    ->pluck('total_contract_value', 'project_id') as $pid => $val
            ) {
                $contractsByProject[(int) $pid] = (float) $val;
            }

            // 2. Approved/confirmed/customer_paid additional revenue (SoftDeletes respected; created_at is TIMESTAMP)
            $additionalQuery = AdditionalCost::query()
                ->whereIn('project_id', $chunkIds)
                ->whereIn('status', ['approved', 'confirmed', 'customer_paid']);
            $this->applyDateFilter($additionalQuery, 'created_at', $startCarbon, $endCarbon, false);
            foreach (
                $additionalQuery
                    ->selectRaw('project_id, COALESCE(SUM(amount), 0) as total_additional')
                    ->groupBy('project_id')
                    ->pluck('total_additional', 'project_id') as $pid => $val
            ) {
                $additionalByProject[(int) $pid] = (float) $val;
            }

            // 3. Paid/confirmed/customer_paid payments (paid_date is DATE)
            $paymentsQuery = ProjectPayment::query()
                ->whereIn('project_id', $chunkIds)
                ->whereIn('status', ['paid', 'confirmed', 'customer_paid']);
            $this->applyDateFilter($paymentsQuery, 'paid_date', $startCarbon, $endCarbon, true);
            foreach (
                $paymentsQuery
                    ->selectRaw('project_id, COALESCE(SUM(COALESCE(actual_amount, amount)), 0) as total_paid')
                    ->groupBy('project_id')
                    ->pluck('total_paid', 'project_id') as $pid => $val
            ) {
                $paymentsByProject[(int) $pid] = (float) $val;
            }

            // 4. Approved costs broken down identically to FinancialCalculationService::calculateTotalCosts()
            // Uses Cost Eloquent query builder ->toBase() -> applies SoftDeletes + global scope `exclude_additional_costs` without model hydration (cost_date is DATE).
            $costsQuery = Cost::query()
                ->whereIn('project_id', $chunkIds)
                ->where('status', 'approved');
            $this->applyDateFilter($costsQuery, 'cost_date', $startCarbon, $endCarbon, true);
            foreach (
                $costsQuery
                    ->selectRaw(
                        'project_id, '
                        . 'COALESCE(SUM(CASE WHEN subcontractor_id IS NOT NULL AND subcontractor_payment_id IS NOT NULL THEN amount ELSE 0 END), 0) as subcontractor_costs, '
                        . 'COALESCE(SUM(CASE WHEN payroll_id IS NOT NULL THEN amount ELSE 0 END), 0) as payroll_costs, '
                        . 'COALESCE(SUM(CASE WHEN payroll_id IS NULL AND subcontractor_id IS NULL THEN amount ELSE 0 END), 0) as other_costs'
                    )
                    ->groupBy('project_id')
                    ->toBase()
                    ->get() as $row
            ) {
                $costsByProject[(int) $row->project_id] = $row;
            }

            // 5. Optional committed subcontractor quotes
            if ($includeCommittedSubcontractor) {
                foreach (
                    Subcontractor::query()
                        ->whereIn('project_id', $chunkIds)
                        ->selectRaw('project_id, COALESCE(SUM(total_quote), 0) as total_committed')
                        ->groupBy('project_id')
                        ->pluck('total_committed', 'project_id') as $pid => $val
                ) {
                    $committedSubByProject[(int) $pid] = (float) $val;
                }
            }
        }

        $result = [];

        foreach ($projectIds as $pid) {
            $contractValue = (float) ($contractsByProject[$pid] ?? 0.0);
            $additionalRevenue = (float) ($additionalByProject[$pid] ?? 0.0);
            $totalRevenue = $contractValue + $additionalRevenue;
            $totalPaid = (float) ($paymentsByProject[$pid] ?? 0.0);
            $receivable = $totalRevenue - $totalPaid;

            $costRow = $costsByProject[$pid] ?? null;
            $subcontractorCosts = (float) ($costRow->subcontractor_costs ?? 0.0);
            $payrollCosts = (float) ($costRow->payroll_costs ?? 0.0);
            $otherCosts = (float) ($costRow->other_costs ?? 0.0);
            $totalCosts = $subcontractorCosts + $payrollCosts + $otherCosts;

            $profit = $totalRevenue - $totalCosts;
            $profitMargin = $totalRevenue > 0 ? round(($profit / $totalRevenue) * 100, 2) : 0.0;

            $costBreakdown = [
                'subcontractor_costs' => round($subcontractorCosts, 2),
                'payroll_costs' => round($payrollCosts, 2),
                'other_costs' => round($otherCosts, 2),
            ];

            if ($includeCommittedSubcontractor) {
                $committedSub = (float) ($committedSubByProject[$pid] ?? 0.0);
                $costBreakdown['committed_subcontractor_costs'] = round($committedSub, 2);
                $costBreakdown['remaining_subcontractor_costs'] = round(max(0.0, $committedSub - $subcontractorCosts), 2);
            }

            $result[$pid] = [
                'contract_value' => round($contractValue, 2),
                'additional_costs' => round($additionalRevenue, 2),
                'total_revenue' => round($totalRevenue, 2),
                'total_costs' => round($totalCosts, 2),
                'cost_breakdown' => $costBreakdown,
                'profit' => round($profit, 2),
                'profit_margin' => $profitMargin,
                'total_paid' => round($totalPaid, 2),
                'receivable' => round($receivable, 2),
            ];
        }

        return $result;
    }

    /**
     * Aggregate remaining supplier payables across authorized projects (and optionally company-level)
     * in 3 grouped queries per chunk, excluding soft-deleted Suppliers and excluded document statuses.
     *
     * @param  array<int, int>  $projectIds
     * @return array{by_project: array<int, float>, company_level: float, total: float}
     */
    protected function aggregateSupplierPayables(array $projectIds, bool $includeCompanyLevel = false): array
    {
        if ($projectIds === [] && ! $includeCompanyLevel) {
            return ['by_project' => [], 'company_level' => 0.0, 'total' => 0.0];
        }

        $excluded = ['draft', 'rejected', 'cancelled'];
        $chunks = $projectIds !== [] ? array_chunk($projectIds, self::PROJECT_ID_CHUNK_SIZE) : [[]];
        $byProject = [];
        $companyLevel = 0.0;
        $total = 0.0;

        foreach ($chunks as $chunkIndex => $chunkIds) {
            $includeNullInChunk = $includeCompanyLevel && $chunkIndex === 0;
            $applyProjectScope = static function ($query) use ($chunkIds, $includeNullInChunk): void {
                if ($chunkIds !== [] && $includeNullInChunk) {
                    $query->where(fn ($q) => $q->whereNull('project_id')->orWhereIn('project_id', $chunkIds));
                } elseif ($chunkIds !== []) {
                    $query->whereIn('project_id', $chunkIds);
                } else {
                    $query->whereNull('project_id');
                }
            };

            $createdByKey = [];
            $paidByKey = [];

            $billQuery = MaterialBill::query()
                ->whereNotNull('supplier_id')
                ->whereHas('supplier')
                ->whereNotIn('status', $excluded);
            $applyProjectScope($billQuery);

            foreach (
                $billQuery
                    ->selectRaw(
                        "project_id, supplier_id, "
                        . "COALESCE(SUM(total_amount), 0) as created_total, "
                        . "COALESCE(SUM(CASE WHEN status = 'approved' THEN total_amount ELSE 0 END), 0) as paid_total"
                    )
                    ->groupBy('project_id', 'supplier_id')
                    ->toBase()
                    ->get() as $row
            ) {
                $key = ($row->project_id === null ? 'null' : (string) ((int) $row->project_id)) . ':' . ((int) $row->supplier_id);
                $createdByKey[$key] = ($createdByKey[$key] ?? 0.0) + (float) $row->created_total;
                $paidByKey[$key] = ($paidByKey[$key] ?? 0.0) + (float) $row->paid_total;
            }

            $acceptQuery = SupplierAcceptance::query()
                ->whereNotNull('supplier_id')
                ->whereHas('supplier')
                ->whereNotIn('status', $excluded);
            $applyProjectScope($acceptQuery);

            foreach (
                $acceptQuery
                    ->selectRaw('project_id, supplier_id, COALESCE(SUM(accepted_amount), 0) as created_total')
                    ->groupBy('project_id', 'supplier_id')
                    ->toBase()
                    ->get() as $row
            ) {
                $key = ($row->project_id === null ? 'null' : (string) ((int) $row->project_id)) . ':' . ((int) $row->supplier_id);
                $createdByKey[$key] = ($createdByKey[$key] ?? 0.0) + (float) $row->created_total;
            }

            $costQuery = Cost::query()
                ->whereNotNull('supplier_id')
                ->whereHas('supplier')
                ->whereNull('material_bill_id')
                ->whereNotIn('status', $excluded);
            $applyProjectScope($costQuery);

            foreach (
                $costQuery
                    ->selectRaw(
                        "project_id, supplier_id, "
                        . "COALESCE(SUM(amount), 0) as created_total, "
                        . "COALESCE(SUM(CASE WHEN status = 'approved' THEN amount ELSE 0 END), 0) as paid_total"
                    )
                    ->groupBy('project_id', 'supplier_id')
                    ->toBase()
                    ->get() as $row
            ) {
                $key = ($row->project_id === null ? 'null' : (string) ((int) $row->project_id)) . ':' . ((int) $row->supplier_id);
                $createdByKey[$key] = ($createdByKey[$key] ?? 0.0) + (float) $row->created_total;
                $paidByKey[$key] = ($paidByKey[$key] ?? 0.0) + (float) $row->paid_total;
            }

            foreach ($createdByKey as $key => $created) {
                $debt = max(0.0, $created - ($paidByKey[$key] ?? 0.0));
                if ($debt <= 0.0) {
                    continue;
                }
                [$pidStr] = explode(':', $key, 2);
                if ($pidStr === 'null') {
                    $companyLevel += $debt;
                } else {
                    $pidInt = (int) $pidStr;
                    $byProject[$pidInt] = ($byProject[$pidInt] ?? 0.0) + $debt;
                }
                $total += $debt;
            }
        }

        return [
            'by_project' => $byProject,
            'company_level' => round($companyLevel, 2),
            'total' => round($total, 2),
        ];
    }

    /**
     * Aggregate open defects, active risks, and pending approvals per project in 3 grouped queries.
     *
     * @param  array<int, int>  $projectIds
     * @return array{
     *     open_defects: array<int, int>,
     *     active_risks: array<int, int>,
     *     pending_approvals: array<int, int>
     * }
     */
    protected function aggregateOperationalCounts(array $projectIds): array
    {
        if ($projectIds === []) {
            return [
                'open_defects' => [],
                'active_risks' => [],
                'pending_approvals' => [],
            ];
        }

        $openDefects = [];
        $activeRisks = [];
        $pendingApprovals = [];

        foreach (array_chunk($projectIds, self::PROJECT_ID_CHUNK_SIZE) as $chunkIds) {
            foreach (
                Defect::query()
                    ->whereIn('project_id', $chunkIds)
                    ->whereIn('status', ['open', 'in_progress'])
                    ->selectRaw('project_id, COUNT(*) as total_count')
                    ->groupBy('project_id')
                    ->pluck('total_count', 'project_id') as $pid => $count
            ) {
                $openDefects[(int) $pid] = (int) $count;
            }

            foreach (
                ProjectRisk::query()
                    ->whereIn('project_id', $chunkIds)
                    ->whereIn('status', ['identified', 'analyzed', 'mitigated', 'monitored'])
                    ->selectRaw('project_id, COUNT(*) as total_count')
                    ->groupBy('project_id')
                    ->pluck('total_count', 'project_id') as $pid => $count
            ) {
                $activeRisks[(int) $pid] = (int) $count;
            }

            foreach (
                Approval::query()
                    ->whereIn('project_id', $chunkIds)
                    ->where(function ($q) {
                        $q->where('status', 'like', 'pending%')
                            ->orWhereIn('status', ['submitted', 'under_review']);
                    })
                    ->selectRaw('project_id, COUNT(*) as total_count')
                    ->groupBy('project_id')
                    ->pluck('total_count', 'project_id') as $pid => $count
            ) {
                $pendingApprovals[(int) $pid] = (int) $count;
            }
        }

        return [
            'open_defects' => $openDefects,
            'active_risks' => $activeRisks,
            'pending_approvals' => $pendingApprovals,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function emptyProjectFinance(bool $includeCommittedSubcontractor): array
    {
        $breakdown = [
            'subcontractor_costs' => 0.0,
            'payroll_costs' => 0.0,
            'other_costs' => 0.0,
        ];

        if ($includeCommittedSubcontractor) {
            $breakdown['committed_subcontractor_costs'] = 0.0;
            $breakdown['remaining_subcontractor_costs'] = 0.0;
        }

        return [
            'contract_value' => 0.0,
            'additional_costs' => 0.0,
            'total_revenue' => 0.0,
            'total_costs' => 0.0,
            'cost_breakdown' => $breakdown,
            'profit' => 0.0,
            'profit_margin' => 0.0,
            'total_paid' => 0.0,
            'receivable' => 0.0,
        ];
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    protected function applyDateFilter(
        $query,
        string $column,
        ?Carbon $startCarbon,
        ?Carbon $endCarbon,
        bool $dateOnly = false
    ): void {
        $start = $startCarbon !== null
            ? ($dateOnly ? $startCarbon->toDateString() : $startCarbon)
            : null;
        $end = $endCarbon !== null
            ? ($dateOnly ? $endCarbon->toDateString() : $endCarbon)
            : null;

        if ($start !== null && $end !== null) {
            $query->whereBetween($column, [$start, $end]);
        } elseif ($start !== null) {
            $query->where($column, '>=', $start);
        } elseif ($end !== null) {
            $query->where($column, '<=', $end);
        }
    }

    protected function normalizeStatus(mixed $status): ?string
    {
        if (! is_string($status)) {
            return null;
        }

        $trimmed = trim($status);

        return $trimmed !== '' ? $trimmed : null;
    }

    protected function normalizeSortBy(mixed $sortBy): string
    {
        if (is_string($sortBy)) {
            $trimmed = trim($sortBy);
            if (in_array($trimmed, self::SORT_OPTIONS, true)) {
                return $trimmed;
            }
        }

        return 'revenue_desc';
    }

    protected function clampLimit(int $limit): int
    {
        return max(1, min(50, $limit));
    }

    /**
     * Strictly parse a YYYY-MM-DD date string using Carbon::createFromFormat('!Y-m-d', ...).
     */
    public static function parseStrictDate(string $value): ?Carbon
    {
        try {
            $parsed = Carbon::createFromFormat('!Y-m-d', $value);
        } catch (\Throwable) {
            return null;
        }

        if (! $parsed instanceof Carbon || $parsed->format('Y-m-d') !== $value) {
            return null;
        }

        return $parsed;
    }

    /**
     * @return array{0: string|null, 1: string|null, 2: Carbon|null, 3: Carbon|null}
     */
    protected function parseDateRange(mixed $fromDateRaw, mixed $toDateRaw): array
    {
        $fromDate = is_string($fromDateRaw) && trim($fromDateRaw) !== '' ? trim($fromDateRaw) : null;
        $toDate = is_string($toDateRaw) && trim($toDateRaw) !== '' ? trim($toDateRaw) : null;

        $startCarbon = null;
        if ($fromDate !== null) {
            $parsedFrom = self::parseStrictDate($fromDate);
            if ($parsedFrom === null) {
                throw new \InvalidArgumentException('Định dạng ngày from_date / to_date không hợp lệ (cần YYYY-MM-DD).');
            }
            $startCarbon = $parsedFrom->startOfDay();
        }

        $endCarbon = null;
        if ($toDate !== null) {
            $parsedTo = self::parseStrictDate($toDate);
            if ($parsedTo === null) {
                throw new \InvalidArgumentException('Định dạng ngày from_date / to_date không hợp lệ (cần YYYY-MM-DD).');
            }
            $endCarbon = $parsedTo->endOfDay();
        }

        if ($startCarbon !== null && $endCarbon !== null && $startCarbon->gt($endCarbon)) {
            throw new \InvalidArgumentException('from_date không được lớn hơn to_date.');
        }

        return [$fromDate, $toDate, $startCarbon, $endCarbon];
    }
}
