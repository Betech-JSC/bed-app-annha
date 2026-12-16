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
use App\Models\ProjectPhase;
use App\Models\ProjectTask;
use App\Models\ProjectTaskDependency;
use App\Services\ProjectTaskService;
use Carbon\Carbon;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

class WbsTaskUpsertTool extends Tool
{
    protected string $name = 'wbs_task_upsert';

    protected string $title = 'Tạo / Cập nhật công việc WBS';

    protected string $description = 'Tạo mới hoặc cập nhật công việc WBS (ProjectTask) thông qua ProjectTaskService::upsert(), hỗ trợ thêm/xóa phụ thuộc (addDependency/removeDependency), chống phụ thuộc vòng tròn, hỗ trợ dry_run và ghi audit log mcp_audit.';

    /**
     * @var array<int, string>
     */
    private const ALLOWED_FIELDS = [
        'project_id',
        'task_id',
        'name',
        'description',
        'start_date',
        'end_date',
        'duration',
        'priority',
        'assigned_to',
        'order',
        'parent_id',
        'phase_id',
        'dependencies',
        'remove_dependency_ids',
        'dry_run',
    ];

    /**
     * @var array<string, string>
     */
    private const DEPENDENCY_TYPE_MAP = [
        'FS' => 'finish_to_start',
        'SS' => 'start_to_start',
        'FF' => 'finish_to_finish',
        'SF' => 'start_to_finish',
        'finish_to_start' => 'finish_to_start',
        'start_to_start' => 'start_to_start',
        'finish_to_finish' => 'finish_to_finish',
        'start_to_finish' => 'start_to_finish',
    ];

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('ID dự án (bắt buộc).')->min(1)->required(),
            'task_id' => $schema->integer()->description('ID công việc cần cập nhật (bỏ trống để tạo mới).')->min(1),
            'name' => $schema->string()->description('Tên công việc (bắt buộc khi tạo mới).'),
            'description' => $schema->string()->description('Mô tả công việc.'),
            'start_date' => $schema->string()->description('Ngày bắt đầu (YYYY-MM-DD).'),
            'end_date' => $schema->string()->description('Ngày kết thúc (YYYY-MM-DD).'),
            'duration' => $schema->integer()->description('Thời lượng thực hiện (ngày).')->min(0),
            'priority' => $schema->string()->description('Mức độ ưu tiên: low, medium, high, urgent.')->enum(['low', 'medium', 'high', 'urgent']),
            'assigned_to' => $schema->integer()->description('ID nhân sự được giao (users.id).')->min(1),
            'order' => $schema->integer()->description('Thứ tự hiển thị trong WBS.')->min(0),
            'parent_id' => $schema->integer()->description('ID công việc cha (cùng dự án).')->min(1),
            'phase_id' => $schema->integer()->description('ID giai đoạn dự án (cùng dự án).')->min(1),
            'dependencies' => $schema->array()->items(
                $schema->object([
                    'depends_on_task_id' => $schema->integer()->description('ID công việc phụ thuộc (cùng dự án).')->min(1)->required(),
                    'type' => $schema->string()->description('Loại phụ thuộc: FS, SS, FF, SF (mặc định FS).')->enum([
                        'FS',
                        'SS',
                        'FF',
                        'SF',
                        'finish_to_start',
                        'start_to_start',
                        'finish_to_finish',
                        'start_to_finish',
                    ]),
                ])->withoutAdditionalProperties()
            )->description('Danh sách phụ thuộc cần thêm/cập nhật ({depends_on_task_id, type}).'),
            'remove_dependency_ids' => $schema->array()->items(
                $schema->integer()->min(1)
            )->description('Danh sách ID bản ghi ProjectTaskDependency cần xóa.'),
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
            'task_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'start_date' => ['sometimes', 'nullable', 'date'],
            'end_date' => ['sometimes', 'nullable', 'date'],
            'duration' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'priority' => ['sometimes', 'nullable', Rule::in(['low', 'medium', 'high', 'urgent'])],
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'min:1', 'exists:users,id'],
            'order' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'parent_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'phase_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'dependencies' => ['sometimes', 'array'],
            'remove_dependency_ids' => ['sometimes', 'array'],
            'dry_run' => ['sometimes', 'boolean'],
        ];

        try {
            $validated = McpFieldWhitelist::validateAndFilter(
                $request->all(),
                $rules,
                self::ALLOWED_FIELDS,
                rejectDisallowed: true
            );

            $nestedDependencies = $this->validateDependencies($validated['dependencies'] ?? []);
            $removeDependencyIds = $this->validateRemoveDependencyIds($validated['remove_dependency_ids'] ?? []);
        } catch (ValidationException $e) {
            return Response::error($this->formatValidationError($e));
        }

        $projectId = (int) $validated['project_id'];
        $project = Project::find($projectId);

        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        $existingTask = null;
        $isUpdate = ! empty($validated['task_id']);

        if ($isUpdate) {
            $taskId = (int) $validated['task_id'];
            $existingTask = ProjectTask::with(['dependencies.dependsOnTask', 'parent', 'assignedUser'])
                ->where('id', $taskId)
                ->where('project_id', $project->id)
                ->first();

            if (! $existingTask instanceof ProjectTask) {
                return Response::error("Không tìm thấy công việc #{$taskId} thuộc dự án #{$project->id}.");
            }
        } elseif (! array_key_exists('name', $validated) || trim((string) $validated['name']) === '') {
            return Response::error('Dữ liệu đầu vào không hợp lệ: name là bắt buộc khi tạo công việc WBS mới.');
        }

        $requiredPermission = $isUpdate
            ? Permissions::PROJECT_TASK_UPDATE
            : Permissions::PROJECT_TASK_CREATE;

        try {
            $authorizer->authorize($ctx, 'mcp:write', $requiredPermission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        // Validate date ordering
        $effectiveStart = array_key_exists('start_date', $validated)
            ? $validated['start_date']
            : $existingTask?->start_date?->toDateString();
        $effectiveEnd = array_key_exists('end_date', $validated)
            ? $validated['end_date']
            : $existingTask?->end_date?->toDateString();

        if (is_string($effectiveStart) && $effectiveStart !== '' && is_string($effectiveEnd) && $effectiveEnd !== '') {
            if (Carbon::parse($effectiveEnd)->lt(Carbon::parse($effectiveStart))) {
                return Response::error('Dữ liệu đầu vào không hợp lệ: end_date phải lớn hơn hoặc bằng start_date.');
            }
        }

        // Validate parent_id belongs to the same project and is not circular
        if (array_key_exists('parent_id', $validated) && $validated['parent_id'] !== null) {
            $parentId = (int) $validated['parent_id'];
            $parentExists = ProjectTask::where('id', $parentId)
                ->where('project_id', $project->id)
                ->exists();

            if (! $parentExists) {
                return Response::error("Không tìm thấy công việc cha #{$parentId} trong dự án #{$project->id}.");
            }

            if ($existingTask instanceof ProjectTask) {
                if ($parentId === (int) $existingTask->id) {
                    return Response::error('Công việc không thể chọn chính nó làm công việc cha.');
                }

                $descendantIds = array_map('intval', $taskService->getDescendantIds($existingTask));
                if (in_array($parentId, $descendantIds, true)) {
                    return Response::error("Không thể đặt công việc con #{$parentId} làm công việc cha (phân cấp vòng tròn).");
                }
            }
        }

        // Validate phase_id belongs to the same project
        if (array_key_exists('phase_id', $validated) && $validated['phase_id'] !== null) {
            $phaseId = (int) $validated['phase_id'];
            $phaseExists = ProjectPhase::where('id', $phaseId)
                ->where('project_id', $project->id)
                ->exists();

            if (! $phaseExists) {
                return Response::error("Không tìm thấy giai đoạn #{$phaseId} trong dự án #{$project->id}.");
            }
        }

        // Validate dependency target tasks belong to the same project
        foreach ($nestedDependencies as $dep) {
            $targetId = $dep['depends_on_task_id'];
            $targetExists = ProjectTask::where('id', $targetId)
                ->where('project_id', $project->id)
                ->exists();

            if (! $targetExists) {
                return Response::error("Không tìm thấy công việc phụ thuộc #{$targetId} trong dự án #{$project->id}.");
            }
        }

        // Validate remove_dependency_ids belong to this task
        if ($removeDependencyIds !== []) {
            if (! $existingTask instanceof ProjectTask) {
                return Response::error('Chỉ có thể dùng remove_dependency_ids khi cập nhật công việc đã tồn tại (task_id).');
            }

            $ownedIds = ProjectTaskDependency::where('task_id', $existingTask->id)
                ->whereIn('id', $removeDependencyIds)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $invalidIds = array_values(array_diff($removeDependencyIds, $ownedIds));
            if ($invalidIds !== []) {
                return Response::error('Không tìm thấy phụ thuộc thuộc công việc này với ID: '.implode(', ', $invalidIds).'.');
            }
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $before = $existingTask instanceof ProjectTask ? $this->serializeTask($existingTask) : null;

        $upsertData = [
            'project_id' => (int) $project->id,
        ];
        foreach (['name', 'description', 'start_date', 'end_date', 'duration', 'priority', 'assigned_to', 'order', 'parent_id', 'phase_id'] as $field) {
            if (array_key_exists($field, $validated)) {
                $upsertData[$field] = $validated[$field];
            }
        }

        $mutate = function () use ($taskService, $upsertData, $existingTask, $ctx, $nestedDependencies, $removeDependencyIds): array {
            $task = $taskService->upsert($upsertData, $existingTask, $ctx->user);

            $removedIds = [];
            foreach ($removeDependencyIds as $depId) {
                if ($taskService->removeDependency($depId)) {
                    $removedIds[] = $depId;
                }
            }

            $upsertedDeps = [];
            foreach ($nestedDependencies as $dep) {
                $createdDep = $taskService->addDependency(
                    $task,
                    $dep['depends_on_task_id'],
                    $dep['dependency_type']
                );
                $upsertedDeps[] = [
                    'id' => (int) $createdDep->id,
                    'depends_on_task_id' => (int) $createdDep->depends_on_task_id,
                    'dependency_type' => (string) $createdDep->dependency_type,
                ];
            }

            $task = $task->fresh(['dependencies.dependsOnTask', 'parent', 'assignedUser']) ?? $task;

            return [
                'task_model' => $task,
                'task' => $this->serializeTask($task),
                'dependencies_upserted' => $upsertedDeps,
                'dependencies_removed_ids' => $removedIds,
            ];
        };

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($mutate): array {
                    $outcome = $mutate();
                    unset($outcome['task_model']);

                    return $outcome;
                });

                /** @var array{task: array<string, mixed>, dependencies_upserted: array<int, array<string, mixed>>, dependencies_removed_ids: array<int, int>} $preview */
                $preview = $sandboxResult['result'];

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'operation' => $isUpdate ? 'update' : 'create',
                    'project_id' => (int) $project->id,
                    'before' => $before,
                    'after' => $preview['task'],
                    'dependencies_upserted' => $preview['dependencies_upserted'],
                    'dependencies_removed_ids' => $preview['dependencies_removed_ids'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            /** @var array{task_model: ProjectTask, task: array<string, mixed>, dependencies_upserted: array<int, array<string, mixed>>, dependencies_removed_ids: array<int, int>} $outcome */
            $outcome = DB::transaction($mutate);
            $taskModel = $outcome['task_model'];
            $after = $outcome['task'];

            $verb = $isUpdate ? 'cập nhật' : 'tạo mới';
            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $taskModel,
                arguments: $request->all(),
                oldValues: $before,
                newValues: $after,
                description: "MCP {$verb} công việc WBS #{$taskModel->id} ({$taskModel->name}) thuộc dự án #{$project->id}",
                projectId: (int) $project->id
            );

            return Response::json([
                'dry_run' => false,
                'status' => $isUpdate ? 'updated' : 'created',
                'operation' => $isUpdate ? 'update' : 'create',
                'project_id' => (int) $project->id,
                'before' => $before,
                'after' => $after,
                'dependencies_upserted' => $outcome['dependencies_upserted'],
                'dependencies_removed_ids' => $outcome['dependencies_removed_ids'],
            ]);
        } catch (Throwable $e) {
            return Response::error('Lỗi khi lưu công việc WBS: '.$e->getMessage());
        }
    }

    /**
     * @param  mixed  $rawDependencies
     * @return array<int, array{depends_on_task_id: int, dependency_type: string}>
     *
     * @throws ValidationException
     */
    private function validateDependencies(mixed $rawDependencies): array
    {
        if (! is_array($rawDependencies) || $rawDependencies === []) {
            return [];
        }

        Validator::make(
            ['dependencies' => $rawDependencies],
            [
                'dependencies' => ['array'],
                'dependencies.*' => ['array'],
                'dependencies.*.depends_on_task_id' => ['required', 'integer', 'min:1'],
                'dependencies.*.type' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(self::DEPENDENCY_TYPE_MAP))],
            ]
        )->validate();

        $normalized = [];
        foreach ($rawDependencies as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            $extraKeys = array_diff(array_keys($item), ['depends_on_task_id', 'type']);
            if ($extraKeys !== []) {
                throw ValidationException::withMessages([
                    "dependencies.{$index}" => ['Trường không được phép trong dependencies: '.implode(', ', $extraKeys)],
                ]);
            }

            $rawType = isset($item['type']) && is_string($item['type']) && $item['type'] !== ''
                ? $item['type']
                : 'FS';

            $normalized[] = [
                'depends_on_task_id' => (int) $item['depends_on_task_id'],
                'dependency_type' => self::DEPENDENCY_TYPE_MAP[$rawType],
            ];
        }

        return $normalized;
    }

    /**
     * @param  mixed  $rawIds
     * @return array<int, int>
     *
     * @throws ValidationException
     */
    private function validateRemoveDependencyIds(mixed $rawIds): array
    {
        if (! is_array($rawIds) || $rawIds === []) {
            return [];
        }

        Validator::make(
            ['remove_dependency_ids' => $rawIds],
            [
                'remove_dependency_ids' => ['array'],
                'remove_dependency_ids.*' => ['required', 'integer', 'min:1'],
            ]
        )->validate();

        return array_values(array_unique(array_map(static fn ($id): int => (int) $id, $rawIds)));
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeTask(ProjectTask $task): array
    {
        $dependencies = $task->dependencies->map(static function (ProjectTaskDependency $dep): array {
            return [
                'id' => (int) $dep->id,
                'depends_on_task_id' => (int) $dep->depends_on_task_id,
                'depends_on_task_name' => $dep->dependsOnTask?->name,
                'dependency_type' => (string) $dep->dependency_type,
            ];
        })->values()->all();

        return [
            'id' => (int) $task->id,
            'uuid' => (string) $task->uuid,
            'project_id' => (int) $task->project_id,
            'phase_id' => $task->phase_id !== null ? (int) $task->phase_id : null,
            'parent_id' => $task->parent_id !== null ? (int) $task->parent_id : null,
            'name' => (string) $task->name,
            'description' => $task->description,
            'start_date' => $task->start_date?->toDateString(),
            'end_date' => $task->end_date?->toDateString(),
            'duration' => $task->duration !== null ? (int) $task->duration : null,
            'priority' => $task->priority !== null ? (string) $task->priority : null,
            'status' => $task->status !== null ? (string) $task->status : null,
            'progress_percentage' => $task->progress_percentage !== null ? (float) $task->progress_percentage : 0.0,
            'assigned_to' => $task->assigned_to !== null ? (int) $task->assigned_to : null,
            'order' => $task->order !== null ? (int) $task->order : 0,
            'dependencies' => $dependencies,
        ];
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
