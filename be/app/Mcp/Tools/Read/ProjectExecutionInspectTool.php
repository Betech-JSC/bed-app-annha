<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Read;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpRedactor;
use App\Models\ConstructionLog;
use App\Models\Defect;
use App\Models\Project;
use App\Models\ProjectPhase;
use App\Models\ProjectRisk;
use App\Models\ProjectTask;
use App\Services\AuthorizationService;
use Carbon\Carbon;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ProjectExecutionInspectTool extends Tool
{
    private const VALID_SECTIONS = ['overview', 'wbs', 'logs', 'defects', 'risks'];

    protected string $name = 'project_execution_inspect';

    protected string $title = 'Kiểm tra thi công dự án — WBS, Nhật ký, Lỗi & Rủi ro (Read-Only)';

    protected string $description = 'Tra cứu tiến độ thi công dự án theo từng phần (overview, wbs, logs, defects, risks): giai đoạn (ProjectPhase), hạng mục công việc (ProjectTask), nhật ký thi công (ConstructionLog), lỗi (Defect) và rủi ro (ProjectRisk). Áp dụng RBAC theo dự án và redact thông tin nhạy cảm của User.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('ID của dự án cần kiểm tra (bắt buộc).')->required(),
            'section' => $schema->string()
                ->enum(self::VALID_SECTIONS)
                ->description('Phần dữ liệu cần tra cứu: overview (mặc định), wbs, logs, defects, risks.'),
            'status' => $schema->string()->description('Lọc theo trạng thái (task status, log approval_status, defect status, hoặc risk status).'),
            'overdue_only' => $schema->boolean()->description('Chỉ lấy các hạng mục/lỗi/rủi ro quá hạn (mặc định false).'),
            'search' => $schema->string()->description('Từ khóa tìm kiếm theo tên, mô tả, ghi chú hoặc sự cố.'),
            'from_date' => $schema->string()->description('Từ ngày (YYYY-MM-DD, tùy chọn).'),
            'to_date' => $schema->string()->description('Đến ngày (YYYY-MM-DD, tùy chọn).'),
            'page' => $schema->integer()->description('Số trang (mặc định 1).')->min(1),
            'per_page' => $schema->integer()->description('Số bản ghi mỗi trang (mặc định 20, tối đa 100).')->min(1)->max(100),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        AuthorizationService $authz
    ): Response {
        $projectId = (int) $request->get('project_id', 0);
        if ($projectId <= 0) {
            return Response::error('Tham số project_id là bắt buộc và phải lớn hơn 0.');
        }

        $section = strtolower(trim((string) $request->get('section', 'overview')));
        if ($section === '') {
            $section = 'overview';
        }
        if (! in_array($section, self::VALID_SECTIONS, true)) {
            return Response::error('Tham số section không hợp lệ. Chỉ chấp nhận: '.implode(', ', self::VALID_SECTIONS).'.');
        }

        $project = Project::with('progress')->find($projectId);
        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read', Permissions::PROJECT_VIEW, $project);

            $sectionPermission = match ($section) {
                'wbs' => Permissions::PROJECT_TASK_VIEW,
                'logs' => Permissions::LOG_VIEW,
                'defects' => Permissions::DEFECT_VIEW,
                'risks' => Permissions::PROJECT_RISK_VIEW,
                default => null,
            };

            if ($sectionPermission !== null) {
                $authorizer->authorize($ctx, 'mcp:read', $sectionPermission, $project);
            }
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $page = max(1, (int) $request->get('page', 1));
        $perPage = max(1, min(100, (int) $request->get('per_page', 20)));
        $status = is_string($request->get('status')) && trim((string) $request->get('status')) !== ''
            ? trim((string) $request->get('status'))
            : null;
        $overdueOnly = (bool) $request->get('overdue_only', false);
        $search = is_string($request->get('search')) && trim((string) $request->get('search')) !== ''
            ? trim((string) $request->get('search'))
            : null;
        $fromDate = is_string($request->get('from_date')) && trim((string) $request->get('from_date')) !== ''
            ? trim((string) $request->get('from_date'))
            : null;
        $toDate = is_string($request->get('to_date')) && trim((string) $request->get('to_date')) !== ''
            ? trim((string) $request->get('to_date'))
            : null;

        $projectMeta = [
            'id' => $project->id,
            'code' => $project->code,
            'name' => $project->name,
            'status' => $project->status,
            'start_date' => $project->start_date?->toDateString(),
            'end_date' => $project->end_date?->toDateString(),
            'overall_percentage' => (float) ($project->progress?->overall_percentage ?? 0),
        ];

        return match ($section) {
            'wbs' => $this->handleWbs($project, $projectMeta, $status, $overdueOnly, $search, $fromDate, $toDate, $page, $perPage),
            'logs' => $this->handleLogs($project, $projectMeta, $status, $search, $fromDate, $toDate, $page, $perPage),
            'defects' => $this->handleDefects($project, $projectMeta, $status, $overdueOnly, $search, $fromDate, $toDate, $page, $perPage),
            'risks' => $this->handleRisks($project, $projectMeta, $status, $overdueOnly, $search, $fromDate, $toDate, $page, $perPage),
            default => $this->handleOverview($ctx, $authz, $project, $projectMeta),
        };
    }

    /**
     * @param  array<string, mixed>  $projectMeta
     */
    private function handleOverview(
        McpContext $ctx,
        AuthorizationService $authz,
        Project $project,
        array $projectMeta
    ): Response {
        $today = Carbon::today();
        $todayDate = $today->toDateString();

        $canWbs = $authz->can($ctx->user, Permissions::PROJECT_TASK_VIEW, $project);
        $canLogs = $authz->can($ctx->user, Permissions::LOG_VIEW, $project);
        $canDefects = $authz->can($ctx->user, Permissions::DEFECT_VIEW, $project);
        $canRisks = $authz->can($ctx->user, Permissions::PROJECT_RISK_VIEW, $project);

        $wbsSnapshot = null;
        if ($canWbs) {
            $phases = ProjectPhase::query()
                ->where('project_id', $project->id)
                ->withCount('tasks')
                ->orderBy('order')
                ->orderBy('id')
                ->get()
                ->map(fn (ProjectPhase $phase): array => $this->formatPhase($phase))
                ->values()
                ->all();

            $totalTasks = ProjectTask::where('project_id', $project->id)->count();
            $completedTasks = ProjectTask::where('project_id', $project->id)->where('status', 'completed')->count();
            $inProgressTasks = ProjectTask::where('project_id', $project->id)->where('status', 'in_progress')->count();

            $overdueTasksQuery = ProjectTask::query()
                ->where('project_id', $project->id)
                ->where(function ($q) use ($todayDate): void {
                    $q->where('status', 'delayed')
                        ->orWhere(function ($q2) use ($todayDate): void {
                            $q2->where('status', '!=', 'completed')
                                ->whereNotNull('end_date')
                                ->whereDate('end_date', '<', $todayDate);
                        });
                });

            $overdueCount = (clone $overdueTasksQuery)->count();
            $overdueTasks = $overdueTasksQuery
                ->with(['phase:id,name', 'assignedUser'])
                ->orderBy('end_date')
                ->limit(10)
                ->get()
                ->map(fn (ProjectTask $task): array => $this->formatTask($task, $today))
                ->values()
                ->all();

            $wbsSnapshot = [
                'summary' => [
                    'phases_count' => count($phases),
                    'total_tasks' => $totalTasks,
                    'completed_tasks' => $completedTasks,
                    'in_progress_tasks' => $inProgressTasks,
                    'overdue_tasks' => $overdueCount,
                ],
                'phases' => $phases,
                'overdue_tasks' => $overdueTasks,
            ];
        }

        $logsSnapshot = null;
        if ($canLogs) {
            $logsTotal = ConstructionLog::where('project_id', $project->id)->count();
            $recentLogs = ConstructionLog::query()
                ->where('project_id', $project->id)
                ->with(['task:id,name', 'creator'])
                ->orderByDesc('log_date')
                ->orderByDesc('id')
                ->limit(5)
                ->get()
                ->map(fn (ConstructionLog $log): array => $this->formatLog($log))
                ->values()
                ->all();

            $logsSnapshot = [
                'total' => $logsTotal,
                'recent' => $recentLogs,
            ];
        }

        $defectsSnapshot = null;
        if ($canDefects) {
            $defectsTotal = Defect::where('project_id', $project->id)->count();
            $openDefectsQuery = Defect::query()
                ->where('project_id', $project->id)
                ->whereIn('status', ['open', 'in_progress', 'rejected']);

            $openDefectsCount = (clone $openDefectsQuery)->count();
            $criticalOpenCount = (clone $openDefectsQuery)->where('severity', 'critical')->count();
            $openDefects = $openDefectsQuery
                ->with(['task:id,name', 'reporter', 'fixer', 'verifier'])
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(10)
                ->get()
                ->map(fn (Defect $defect): array => $this->formatDefect($defect, $today))
                ->values()
                ->all();

            $defectsSnapshot = [
                'summary' => [
                    'total' => $defectsTotal,
                    'open_count' => $openDefectsCount,
                    'critical_open_count' => $criticalOpenCount,
                ],
                'open_defects' => $openDefects,
            ];
        }

        $risksSnapshot = null;
        if ($canRisks) {
            $risksTotal = ProjectRisk::where('project_id', $project->id)->count();
            $activeRisksCount = ProjectRisk::where('project_id', $project->id)
                ->where('status', '!=', 'closed')
                ->count();

            $highRisksQuery = ProjectRisk::query()
                ->where('project_id', $project->id)
                ->where('status', '!=', 'closed')
                ->whereIn('probability', ['high', 'very_high'])
                ->whereIn('impact', ['high', 'very_high']);

            $highRisksCount = (clone $highRisksQuery)->count();
            $highRisks = $highRisksQuery
                ->with(['owner', 'identifier'])
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(10)
                ->get()
                ->map(fn (ProjectRisk $risk): array => $this->formatRisk($risk, $today))
                ->values()
                ->all();

            $risksSnapshot = [
                'summary' => [
                    'total' => $risksTotal,
                    'active_count' => $activeRisksCount,
                    'high_risk_count' => $highRisksCount,
                ],
                'high_risks' => $highRisks,
            ];
        }

        return Response::json([
            'section' => 'overview',
            'project' => $projectMeta,
            'access' => [
                'wbs' => $canWbs,
                'logs' => $canLogs,
                'defects' => $canDefects,
                'risks' => $canRisks,
            ],
            'wbs' => $wbsSnapshot,
            'logs' => $logsSnapshot,
            'defects' => $defectsSnapshot,
            'risks' => $risksSnapshot,
        ]);
    }

    /**
     * @param  array<string, mixed>  $projectMeta
     */
    private function handleWbs(
        Project $project,
        array $projectMeta,
        ?string $status,
        bool $overdueOnly,
        ?string $search,
        ?string $fromDate,
        ?string $toDate,
        int $page,
        int $perPage
    ): Response {
        $today = Carbon::today();
        $todayDate = $today->toDateString();

        $phases = ProjectPhase::query()
            ->where('project_id', $project->id)
            ->withCount('tasks')
            ->orderBy('order')
            ->orderBy('id')
            ->get()
            ->map(fn (ProjectPhase $phase): array => $this->formatPhase($phase))
            ->values()
            ->all();

        $taskQuery = ProjectTask::query()
            ->where('project_id', $project->id)
            ->with(['phase:id,name', 'assignedUser'])
            ->orderBy('order')
            ->orderBy('id');

        if ($status !== null) {
            $taskQuery->where('status', $status);
        }

        if ($overdueOnly) {
            $taskQuery->where(function ($q) use ($todayDate): void {
                $q->where('status', 'delayed')
                    ->orWhere(function ($q2) use ($todayDate): void {
                        $q2->where('status', '!=', 'completed')
                            ->whereNotNull('end_date')
                            ->whereDate('end_date', '<', $todayDate);
                    });
            });
        }

        if ($search !== null) {
            $taskQuery->where(function ($q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if ($fromDate !== null) {
            $taskQuery->whereDate('start_date', '>=', $fromDate);
        }

        if ($toDate !== null) {
            $taskQuery->whereDate('end_date', '<=', $toDate);
        }

        $paginator = $taskQuery->paginate($perPage, ['*'], 'page', $page);

        $tasks = $paginator->getCollection()
            ->map(fn (ProjectTask $task): array => $this->formatTask($task, $today))
            ->values()
            ->all();

        return Response::json([
            'section' => 'wbs',
            'project' => $projectMeta,
            'phases' => $phases,
            'tasks' => $tasks,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $projectMeta
     */
    private function handleLogs(
        Project $project,
        array $projectMeta,
        ?string $status,
        ?string $search,
        ?string $fromDate,
        ?string $toDate,
        int $page,
        int $perPage
    ): Response {
        $query = ConstructionLog::query()
            ->where('project_id', $project->id)
            ->with(['task:id,name', 'creator'])
            ->orderByDesc('log_date')
            ->orderByDesc('id');

        if ($status !== null) {
            $query->where('approval_status', $status);
        }

        if ($search !== null) {
            $query->where(function ($q) use ($search): void {
                $q->where('notes', 'like', "%{$search}%")
                    ->orWhere('issues', 'like', "%{$search}%")
                    ->orWhere('weather', 'like', "%{$search}%")
                    ->orWhere('safety_notes', 'like', "%{$search}%")
                    ->orWhere('delay_reason', 'like', "%{$search}%");
            });
        }

        if ($fromDate !== null) {
            $query->whereDate('log_date', '>=', $fromDate);
        }

        if ($toDate !== null) {
            $query->whereDate('log_date', '<=', $toDate);
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        $logs = $paginator->getCollection()
            ->map(fn (ConstructionLog $log): array => $this->formatLog($log))
            ->values()
            ->all();

        return Response::json([
            'section' => 'logs',
            'project' => $projectMeta,
            'data' => $logs,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $projectMeta
     */
    private function handleDefects(
        Project $project,
        array $projectMeta,
        ?string $status,
        bool $overdueOnly,
        ?string $search,
        ?string $fromDate,
        ?string $toDate,
        int $page,
        int $perPage
    ): Response {
        $today = Carbon::today();
        $todayDate = $today->toDateString();

        $query = Defect::query()
            ->where('project_id', $project->id)
            ->with(['task:id,name', 'reporter', 'fixer', 'verifier'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($overdueOnly) {
            $query->whereNotIn('status', ['fixed', 'verified'])
                ->whereNotNull('expected_completion_date')
                ->whereDate('expected_completion_date', '<', $todayDate);
        }

        if ($search !== null) {
            $query->where(function ($q) use ($search): void {
                $q->where('description', 'like', "%{$search}%")
                    ->orWhere('defect_type', 'like', "%{$search}%")
                    ->orWhere('rejection_reason', 'like', "%{$search}%");
            });
        }

        if ($fromDate !== null) {
            $query->where(function ($q) use ($fromDate): void {
                $q->whereDate('reported_at', '>=', $fromDate)
                    ->orWhere(function ($q2) use ($fromDate): void {
                        $q2->whereNull('reported_at')
                            ->whereDate('created_at', '>=', $fromDate);
                    });
            });
        }

        if ($toDate !== null) {
            $query->where(function ($q) use ($toDate): void {
                $q->whereDate('reported_at', '<=', $toDate)
                    ->orWhere(function ($q2) use ($toDate): void {
                        $q2->whereNull('reported_at')
                            ->whereDate('created_at', '<=', $toDate);
                    });
            });
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        $defects = $paginator->getCollection()
            ->map(fn (Defect $defect): array => $this->formatDefect($defect, $today))
            ->values()
            ->all();

        return Response::json([
            'section' => 'defects',
            'project' => $projectMeta,
            'data' => $defects,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $projectMeta
     */
    private function handleRisks(
        Project $project,
        array $projectMeta,
        ?string $status,
        bool $overdueOnly,
        ?string $search,
        ?string $fromDate,
        ?string $toDate,
        int $page,
        int $perPage
    ): Response {
        $today = Carbon::today();
        $todayDate = $today->toDateString();

        $query = ProjectRisk::query()
            ->where('project_id', $project->id)
            ->with(['owner', 'identifier'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($overdueOnly) {
            $query->where('status', '!=', 'closed')
                ->whereNotNull('target_resolution_date')
                ->whereDate('target_resolution_date', '<', $todayDate);
        }

        if ($search !== null) {
            $query->where(function ($q) use ($search): void {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('category', 'like', "%{$search}%")
                    ->orWhere('mitigation_plan', 'like', "%{$search}%")
                    ->orWhere('contingency_plan', 'like', "%{$search}%");
            });
        }

        if ($fromDate !== null) {
            $query->where(function ($q) use ($fromDate): void {
                $q->whereDate('identified_date', '>=', $fromDate)
                    ->orWhere(function ($q2) use ($fromDate): void {
                        $q2->whereNull('identified_date')
                            ->whereDate('created_at', '>=', $fromDate);
                    });
            });
        }

        if ($toDate !== null) {
            $query->where(function ($q) use ($toDate): void {
                $q->whereDate('identified_date', '<=', $toDate)
                    ->orWhere(function ($q2) use ($toDate): void {
                        $q2->whereNull('identified_date')
                            ->whereDate('created_at', '<=', $toDate);
                    });
            });
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        $risks = $paginator->getCollection()
            ->map(fn (ProjectRisk $risk): array => $this->formatRisk($risk, $today))
            ->values()
            ->all();

        return Response::json([
            'section' => 'risks',
            'project' => $projectMeta,
            'data' => $risks,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatPhase(ProjectPhase $phase): array
    {
        return [
            'id' => $phase->id,
            'name' => $phase->name,
            'description' => $phase->description,
            'start_date' => $phase->start_date?->toDateString(),
            'end_date' => $phase->end_date?->toDateString(),
            'order' => (int) $phase->order,
            'status' => $phase->status,
            'progress_percentage' => (float) ($phase->progress_percentage ?? 0),
            'tasks_count' => (int) ($phase->tasks_count ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatTask(ProjectTask $task, Carbon $today): array
    {
        $isOverdue = $task->status === 'delayed'
            || ($task->status !== 'completed' && $task->end_date !== null && $task->end_date->lt($today));

        return [
            'id' => $task->id,
            'phase_id' => $task->phase_id,
            'phase_name' => $task->phase?->name,
            'parent_id' => $task->parent_id,
            'name' => $task->name,
            'description' => $task->description,
            'start_date' => $task->start_date?->toDateString(),
            'end_date' => $task->end_date?->toDateString(),
            'duration' => $task->duration !== null ? (int) $task->duration : null,
            'progress_percentage' => (float) ($task->progress_percentage ?? 0),
            'status' => $task->status,
            'priority' => $task->priority,
            'order' => (int) $task->order,
            'is_overdue' => $isOverdue,
            'assigned_user' => $task->assignedUser ? McpRedactor::redactUser($task->assignedUser) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatLog(ConstructionLog $log): array
    {
        return [
            'id' => $log->id,
            'log_date' => $log->log_date?->toDateString(),
            'task_id' => $log->task_id,
            'task_name' => $log->task?->name,
            'weather' => $log->weather,
            'personnel_count' => $log->personnel_count !== null ? (int) $log->personnel_count : null,
            'completion_percentage' => (float) ($log->completion_percentage ?? 0),
            'shift' => $log->shift,
            'work_items' => $log->work_items,
            'notes' => $log->notes,
            'issues' => $log->issues,
            'safety_notes' => $log->safety_notes,
            'delay_reason' => $log->delay_reason,
            'approval_status' => $log->approval_status,
            'creator' => $log->creator ? McpRedactor::redactUser($log->creator) : null,
            'created_at' => $log->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatDefect(Defect $defect, Carbon $today): array
    {
        $isOverdue = ! in_array($defect->status, ['fixed', 'verified'], true)
            && $defect->expected_completion_date !== null
            && $defect->expected_completion_date->lt($today);

        return [
            'id' => $defect->id,
            'task_id' => $defect->task_id,
            'task_name' => $defect->task?->name,
            'acceptance_stage_id' => $defect->acceptance_stage_id,
            'defect_type' => $defect->defect_type,
            'description' => $defect->description,
            'severity' => $defect->severity,
            'status' => $defect->status,
            'is_overdue' => $isOverdue,
            'expected_completion_date' => $defect->expected_completion_date?->toDateString(),
            'reported_at' => $defect->reported_at?->toIso8601String(),
            'fixed_at' => $defect->fixed_at?->toIso8601String(),
            'verified_at' => $defect->verified_at?->toIso8601String(),
            'rejection_reason' => $defect->rejection_reason,
            'reporter' => $defect->reporter ? McpRedactor::redactUser($defect->reporter) : null,
            'fixer' => $defect->fixer ? McpRedactor::redactUser($defect->fixer) : null,
            'verifier' => $defect->verifier ? McpRedactor::redactUser($defect->verifier) : null,
            'created_at' => $defect->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatRisk(ProjectRisk $risk, Carbon $today): array
    {
        $isOverdue = $risk->status !== 'closed'
            && $risk->target_resolution_date !== null
            && $risk->target_resolution_date->lt($today);

        return [
            'id' => $risk->id,
            'title' => $risk->title,
            'description' => $risk->description,
            'category' => $risk->category,
            'risk_type' => $risk->risk_type,
            'probability' => $risk->probability,
            'impact' => $risk->impact,
            'risk_score' => $risk->risk_score,
            'risk_level' => $risk->risk_level,
            'status' => $risk->status,
            'is_overdue' => $isOverdue,
            'mitigation_plan' => $risk->mitigation_plan,
            'contingency_plan' => $risk->contingency_plan,
            'owner' => $risk->owner ? McpRedactor::redactUser($risk->owner) : null,
            'identified_by' => $risk->identifier ? McpRedactor::redactUser($risk->identifier) : null,
            'identified_date' => $risk->identified_date?->toDateString(),
            'target_resolution_date' => $risk->target_resolution_date?->toDateString(),
            'resolved_date' => $risk->resolved_date?->toDateString(),
        ];
    }
}
