<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Projects;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuditLogger;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpDryRunSandbox;
use App\Mcp\Support\McpFieldWhitelist;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\ProjectTaskDependency;
use App\Services\ProjectTaskService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Throwable;

#[IsDestructive]
class WbsTaskDeleteTool extends Tool
{
    protected string $name = 'wbs_task_delete';

    protected string $title = 'Xóa mềm công việc WBS';

    protected string $description = 'Xóa mềm (soft-delete, KHÔNG forceDelete) một công việc WBS thông qua ProjectTaskService::delete(). Báo cáo rõ số lượng và chi tiết dependencies & dependents sẽ bị xóa trong dry_run và kết quả thực thi.';

    /**
     * @var array<int, string>
     */
    private const ALLOWED_FIELDS = [
        'project_id',
        'task_id',
        'dry_run',
    ];

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('ID dự án (bắt buộc).')->min(1)->required(),
            'task_id' => $schema->integer()->description('ID công việc WBS cần xóa mềm (bắt buộc).')->min(1)->required(),
            'dry_run' => $schema->boolean()->description('Chế độ chạy thử không ghi DB (mặc định false).'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        ProjectTaskService $taskService
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:write');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $rules = [
            'project_id' => ['required', 'integer', 'min:1'],
            'task_id' => ['required', 'integer', 'min:1'],
            'dry_run' => ['sometimes', 'boolean'],
        ];

        try {
            $validated = McpFieldWhitelist::validateAndFilter(
                $request->all(),
                $rules,
                self::ALLOWED_FIELDS,
                rejectDisallowed: true
            );
        } catch (ValidationException $e) {
            return Response::error($this->formatValidationError($e));
        }

        $projectId = (int) $validated['project_id'];
        $taskId = (int) $validated['task_id'];

        $project = Project::find($projectId);
        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        try {
            $authorizer->authorize($ctx, 'mcp:write', Permissions::PROJECT_TASK_DELETE, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $task = ProjectTask::with(['dependencies.dependsOnTask', 'dependents.task', 'children'])
            ->where('id', $taskId)
            ->where('project_id', $project->id)
            ->first();

        if (! $task instanceof ProjectTask) {
            return Response::error("Không tìm thấy công việc #{$taskId} thuộc dự án #{$project->id}.");
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);

        $dependenciesList = $task->dependencies->map(static function (ProjectTaskDependency $dep): array {
            return [
                'id' => (int) $dep->id,
                'task_id' => (int) $dep->task_id,
                'depends_on_task_id' => (int) $dep->depends_on_task_id,
                'depends_on_task_name' => $dep->dependsOnTask?->name,
                'dependency_type' => (string) $dep->dependency_type,
            ];
        })->values()->all();

        $dependentsList = $task->dependents->map(static function (ProjectTaskDependency $dep): array {
            return [
                'id' => (int) $dep->id,
                'task_id' => (int) $dep->task_id,
                'task_name' => $dep->task?->name,
                'depends_on_task_id' => (int) $dep->depends_on_task_id,
                'dependency_type' => (string) $dep->dependency_type,
            ];
        })->values()->all();

        $childrenCount = $task->children->count();
        $impact = [
            'dependencies_removed_count' => count($dependenciesList),
            'dependencies_removed' => $dependenciesList,
            'dependents_removed_count' => count($dependentsList),
            'dependents_removed' => $dependentsList,
            'children_count' => $childrenCount,
        ];

        $warnings = [];
        if (count($dependenciesList) > 0 || count($dependentsList) > 0) {
            $warnings[] = sprintf(
                'Xóa công việc #%d sẽ xóa vĩnh viễn %d phụ thuộc đầu vào (dependencies) và %d phụ thuộc đầu ra (dependents).',
                $task->id,
                count($dependenciesList),
                count($dependentsList)
            );
        }
        if ($childrenCount > 0) {
            $warnings[] = "Công việc #{$task->id} hiện có {$childrenCount} công việc con; thao tác chỉ soft-delete công việc này và không xóa đệ quy công việc con.";
        }

        $before = [
            'id' => (int) $task->id,
            'uuid' => (string) $task->uuid,
            'project_id' => (int) $task->project_id,
            'parent_id' => $task->parent_id !== null ? (int) $task->parent_id : null,
            'phase_id' => $task->phase_id !== null ? (int) $task->phase_id : null,
            'name' => (string) $task->name,
            'status' => $task->status !== null ? (string) $task->status : null,
            'progress_percentage' => $task->progress_percentage !== null ? (float) $task->progress_percentage : 0.0,
        ];

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($taskService, $task): bool {
                    return $taskService->delete($task);
                });

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'soft_delete' => true,
                    'would_delete' => (bool) $sandboxResult['result'],
                    'project_id' => (int) $project->id,
                    'task' => $before,
                    'impact' => $impact,
                    'warnings' => $warnings,
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $deleted = $taskService->delete($task);
            $trashedTask = ProjectTask::withTrashed()->find($task->id);

            $after = [
                'soft_deleted' => true,
                'deleted' => $deleted,
                'deleted_at' => $trashedTask?->deleted_at?->toIso8601String() ?? now()->toIso8601String(),
                'dependencies_removed_count' => $impact['dependencies_removed_count'],
                'dependents_removed_count' => $impact['dependents_removed_count'],
            ];

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $trashedTask ?? $task,
                arguments: $request->all(),
                oldValues: $before,
                newValues: $after,
                description: "MCP xóa mềm công việc WBS #{$task->id} ({$task->name}) thuộc dự án #{$project->id}",
                projectId: (int) $project->id
            );

            return Response::json([
                'dry_run' => false,
                'status' => 'deleted',
                'soft_delete' => true,
                'deleted' => $deleted,
                'project_id' => (int) $project->id,
                'task' => $before,
                'deleted_at' => $after['deleted_at'],
                'impact' => $impact,
                'warnings' => $warnings,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể xóa công việc WBS: '.$e->getMessage());
        }
    }

    private function formatValidationError(ValidationException $e): string
    {
        $messages = [];
        foreach ($e->errors() as $field => $fieldErrors) {
            foreach ($fieldErrors as $message) {
                $messages[] = "{$field}: {$message}";
            }
        }

        return 'Dữ liệu đầu vào không hợp lệ: '.implode('; ', $messages);
    }
}
