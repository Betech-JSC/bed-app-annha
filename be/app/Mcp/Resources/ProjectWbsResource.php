<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Models\MonthlyPlan;
use App\Models\Project;
use App\Models\ProjectPhase;
use App\Models\ProjectTask;
use App\Models\ProjectTaskDependency;
use App\Models\ScheduleAdjustment;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Support\UriTemplate;

class ProjectWbsResource extends Resource implements HasUriTemplate
{
    protected string $name = 'project_wbs';

    protected string $title = 'WBS & Tiến độ dự án';

    protected string $description = 'Trả về cấu trúc WBS của dự án gồm giai đoạn (ProjectPhase), hạng mục công việc (ProjectTask), phụ thuộc (ProjectTaskDependency), điều chỉnh tiến độ (ScheduleAdjustment) và kế hoạch tháng (MonthlyPlan/MonthlyTask).';

    protected string $mimeType = 'application/json';

    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('bedcrm://projects/{id}/wbs');
    }

    public function handle(Request $request, McpAuthorizer $authorizer): Response
    {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $projectId = (int) $request->get('id');
        if ($projectId <= 0) {
            return Response::error('Tham số project id không hợp lệ.');
        }

        $project = Project::with('progress')->find($projectId);
        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        try {
            $authorizer->authorize($ctx, 'mcp:read', Permissions::PROJECT_TASK_VIEW, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $phases = ProjectPhase::query()
            ->where('project_id', $project->id)
            ->orderBy('order')
            ->get()
            ->map(fn (ProjectPhase $phase): array => [
                'id' => $phase->id,
                'name' => $phase->name,
                'description' => $phase->description,
                'start_date' => $phase->start_date?->toDateString(),
                'end_date' => $phase->end_date?->toDateString(),
                'order' => (int) $phase->order,
                'status' => $phase->status,
                'progress_percentage' => (float) ($phase->progress_percentage ?? 0),
            ])
            ->all();

        $tasksCollection = ProjectTask::query()
            ->where('project_id', $project->id)
            ->with(['assignedUser:id,name,email'])
            ->orderBy('order')
            ->orderBy('id')
            ->get();

        $taskIds = $tasksCollection->pluck('id')->all();

        $tasks = $tasksCollection->map(fn (ProjectTask $task): array => [
            'id' => $task->id,
            'phase_id' => $task->phase_id,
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
            'assigned_user' => $task->assignedUser ? [
                'id' => $task->assignedUser->id,
                'name' => $task->assignedUser->name,
                'email' => $task->assignedUser->email,
            ] : null,
        ])->all();

        $dependencies = $taskIds === []
            ? []
            : ProjectTaskDependency::query()
                ->whereIn('task_id', $taskIds)
                ->get()
                ->map(fn (ProjectTaskDependency $dep): array => [
                    'id' => $dep->id,
                    'task_id' => $dep->task_id,
                    'depends_on_task_id' => $dep->depends_on_task_id,
                    'dependency_type' => $dep->dependency_type,
                ])
                ->all();

        $scheduleAdjustments = ScheduleAdjustment::query()
            ->where('project_id', $project->id)
            ->with(['task:id,name', 'creator:id,name', 'approver:id,name'])
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map(fn (ScheduleAdjustment $adj): array => [
                'id' => $adj->id,
                'task_id' => $adj->task_id,
                'task_name' => $adj->task?->name,
                'type' => $adj->type,
                'original_start' => $adj->original_start?->toDateString(),
                'original_end' => $adj->original_end?->toDateString(),
                'proposed_start' => $adj->proposed_start?->toDateString(),
                'proposed_end' => $adj->proposed_end?->toDateString(),
                'delay_days' => (int) ($adj->delay_days ?? 0),
                'reason' => $adj->reason,
                'priority' => $adj->priority,
                'status' => $adj->status,
                'created_by' => $adj->creator?->name,
                'approved_by' => $adj->approver?->name,
                'approved_at' => $adj->approved_at?->toISOString(),
            ])
            ->all();

        $monthlyPlans = MonthlyPlan::query()
            ->with(['tasks.assignee:id,name', 'creator:id,name'])
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->limit(12)
            ->get()
            ->map(fn (MonthlyPlan $plan): array => [
                'id' => $plan->id,
                'month' => (int) $plan->month,
                'year' => (int) $plan->year,
                'title' => $plan->title,
                'general_goal' => $plan->general_goal,
                'status' => $plan->status,
                'created_by' => $plan->creator?->name,
                'tasks' => $plan->tasks->map(fn ($mt): array => [
                    'id' => $mt->id,
                    'title' => $mt->title,
                    'status' => $mt->status,
                    'evaluation' => $mt->evaluation,
                    'due_date' => $mt->due_date,
                    'assignee' => $mt->assignee?->name,
                ])->values()->all(),
            ])
            ->all();

        return Response::json([
            'project' => [
                'id' => $project->id,
                'code' => $project->code,
                'name' => $project->name,
                'status' => $project->status,
                'start_date' => $project->start_date?->toDateString(),
                'end_date' => $project->end_date?->toDateString(),
                'overall_percentage' => (float) ($project->progress?->overall_percentage ?? 0),
            ],
            'summary' => [
                'phases_count' => count($phases),
                'tasks_count' => count($tasks),
                'completed_tasks' => $tasksCollection->where('status', 'completed')->count(),
                'in_progress_tasks' => $tasksCollection->where('status', 'in_progress')->count(),
                'delayed_tasks' => $tasksCollection->where('status', 'delayed')->count(),
                'dependencies_count' => count($dependencies),
                'pending_adjustments' => collect($scheduleAdjustments)->where('status', 'pending')->count(),
            ],
            'phases' => $phases,
            'tasks' => $tasks,
            'dependencies' => $dependencies,
            'schedule_adjustments' => $scheduleAdjustments,
            'monthly_plans' => $monthlyPlans,
        ]);
    }
}
