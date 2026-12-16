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
use App\Models\Attachment;
use App\Models\ConstructionLog;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Services\ConstructionLogService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class ConstructionLogCreateTool extends Tool
{
    protected string $name = 'construction_log_create';

    protected string $title = 'Tạo hoặc cập nhật nhật ký thi công';

    protected string $description = 'Tạo mới hoặc cập nhật nhật ký thi công qua ConstructionLogService::upsert(). Bắt buộc leaf task nếu truyền task_id, giữ tiến độ đơn điệu tăng (trừ SuperAdmin), hỗ trợ dry_run và cảnh báo tự động kích hoạt AcceptanceService::pushFromTask() khi tiến độ >= 99.9%.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('ID dự án (bắt buộc).')->required(),
            'log_id' => $schema->integer()->description('ID nhật ký cần cập nhật (tùy chọn; bỏ trống để tạo mới).'),
            'log_date' => $schema->string()->description('Ngày ghi nhật ký theo định dạng YYYY-MM-DD (bắt buộc).')->required(),
            'task_id' => $schema->integer()->description('ID công việc WBS (tùy chọn; PHẢI là leaf task không có công việc con).'),
            'completion_percentage' => $schema->number()->description('Phần trăm hoàn thành từ 0 đến 100 (chỉ được tăng trừ SuperAdmin; >= 99.9 sẽ tự động kích hoạt nghiệm thu).'),
            'weather' => $schema->string()->description('Tình trạng thời tiết tại công trường.'),
            'workers_count' => $schema->integer()->description('Số lượng nhân công tại công trường (>= 0).')->min(0),
            'notes' => $schema->string()->description('Ghi chú thi công trong ngày.'),
            'attachment_ids' => $schema->array()->items($schema->integer())->description('Danh sách ID tệp đính kèm cần gắn vào nhật ký.'),
            'dry_run' => $schema->boolean()->description('Nếu true, mô phỏng ghi và rollback toàn bộ DB (không tạo ConstructionLog / Acceptance thật).'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        ConstructionLogService $logService,
        McpDryRunSandbox $sandbox
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:write');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $allowedFields = [
            'project_id',
            'log_id',
            'log_date',
            'task_id',
            'completion_percentage',
            'weather',
            'workers_count',
            'notes',
            'attachment_ids',
            'dry_run',
        ];

        $rules = [
            'project_id' => ['required', 'integer', 'min:1'],
            'log_id' => ['nullable', 'integer', 'min:1'],
            'log_date' => ['required', 'date_format:Y-m-d'],
            'task_id' => ['nullable', 'integer', 'min:1'],
            'completion_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'weather' => ['nullable', 'string', 'max:255'],
            'workers_count' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string'],
            'attachment_ids' => ['nullable', 'array'],
            'dry_run' => ['nullable', 'boolean'],
        ];

        try {
            $validated = McpFieldWhitelist::validateAndFilter($request->all(), $rules, $allowedFields, true);
        } catch (ValidationException $e) {
            return Response::error('Dữ liệu đầu vào không hợp lệ: '.$e->getMessage());
        }

        $attachmentIds = [];
        if (isset($validated['attachment_ids']) && is_array($validated['attachment_ids'])) {
            foreach ($validated['attachment_ids'] as $attId) {
                if (! is_int($attId) && ! (is_string($attId) && ctype_digit($attId))) {
                    return Response::error('Danh sách attachment_ids phải chỉ gồm số nguyên dương.');
                }
                $idInt = (int) $attId;
                if ($idInt <= 0) {
                    return Response::error('Danh sách attachment_ids phải chỉ gồm số nguyên dương.');
                }
                $attachmentIds[] = $idInt;
            }
            $attachmentIds = array_values(array_unique($attachmentIds));
        }

        $projectId = (int) $validated['project_id'];
        $project = Project::find($projectId);

        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        $existingLog = null;
        if (! empty($validated['log_id'])) {
            $logId = (int) $validated['log_id'];
            $existingLog = ConstructionLog::query()
                ->where('project_id', $project->id)
                ->find($logId);

            if (! $existingLog instanceof ConstructionLog) {
                return Response::error("Không tìm thấy nhật ký thi công #{$logId} thuộc dự án #{$project->id}.");
            }
        }

        $permission = $existingLog instanceof ConstructionLog
            ? Permissions::LOG_UPDATE
            : Permissions::LOG_CREATE;

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        // Explicit leaf task validation before invoking service
        if (! empty($validated['task_id'])) {
            $taskId = (int) $validated['task_id'];
            $task = ProjectTask::query()
                ->where('project_id', $project->id)
                ->find($taskId);

            if (! $task instanceof ProjectTask) {
                return Response::error("Công việc #{$taskId} không thuộc dự án #{$project->id}.");
            }

            if ($task->children()->whereNull('deleted_at')->exists()) {
                return Response::error('Chỉ có thể ghi nhật ký cho công việc con (leaf task). Tiến độ công việc cha được tự động tính.');
            }
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);

        $warnings = [];
        if (isset($validated['completion_percentage']) && (float) $validated['completion_percentage'] >= 99.9) {
            $warnings[] = 'Tiến độ >= 99.9% sẽ tự động kích hoạt AcceptanceService::pushFromTask()';
        }

        // Map whitelisted payload to exact ConstructionLog columns (safe under global Model::unguard())
        $servicePayload = [
            'project_id' => $project->id,
            'log_date' => $validated['log_date'],
        ];

        if (array_key_exists('task_id', $validated)) {
            $servicePayload['task_id'] = $validated['task_id'] !== null ? (int) $validated['task_id'] : null;
        }
        if (array_key_exists('completion_percentage', $validated)) {
            $servicePayload['completion_percentage'] = $validated['completion_percentage'] !== null
                ? (float) $validated['completion_percentage']
                : null;
        }
        if (array_key_exists('weather', $validated)) {
            $servicePayload['weather'] = $validated['weather'];
        }
        if (array_key_exists('workers_count', $validated)) {
            $servicePayload['personnel_count'] = $validated['workers_count'] !== null
                ? (int) $validated['workers_count']
                : null;
        }
        if (array_key_exists('notes', $validated)) {
            $servicePayload['notes'] = $validated['notes'];
        }

        $oldValues = $existingLog instanceof ConstructionLog ? [
            'log_date' => $existingLog->log_date?->toDateString(),
            'task_id' => $existingLog->task_id,
            'completion_percentage' => $existingLog->completion_percentage !== null ? (float) $existingLog->completion_percentage : null,
            'weather' => $existingLog->weather,
            'personnel_count' => $existingLog->personnel_count,
            'notes' => $existingLog->notes,
        ] : null;

        $execute = function () use ($logService, $servicePayload, $existingLog, $ctx, $attachmentIds): array {
            $log = $logService->upsert($servicePayload, $existingLog, $ctx->user);

            if ($attachmentIds !== []) {
                Attachment::query()
                    ->whereIn('id', $attachmentIds)
                    ->update([
                        'attachable_id' => $log->id,
                        'attachable_type' => ConstructionLog::class,
                    ]);

                $log->load('attachments');
            }

            return [
                'model' => $log,
                'data' => $this->formatLog($log),
            ];
        };

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($execute): array {
                    $outcome = $execute();

                    return $outcome['data'];
                });

                return Response::json([
                    'dry_run' => true,
                    'action' => $existingLog instanceof ConstructionLog ? 'update' : 'create',
                    'warnings' => $warnings,
                    'preview' => $sandboxResult['result'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'suppressed_events' => $sandboxResult['suppressed_events'],
                ]);
            }

            $outcome = $execute();
            /** @var ConstructionLog $log */
            $log = $outcome['model'];
            $formatted = $outcome['data'];

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $log,
                arguments: $validated,
                oldValues: $oldValues,
                newValues: $formatted,
                description: $existingLog instanceof ConstructionLog
                    ? "MCP cập nhật nhật ký thi công #{$log->id} (dự án #{$project->id})"
                    : "MCP tạo nhật ký thi công #{$log->id} (dự án #{$project->id})",
                projectId: $project->id,
            );

            return Response::json([
                'dry_run' => false,
                'action' => $existingLog instanceof ConstructionLog ? 'update' : 'create',
                'warnings' => $warnings,
                'log' => $formatted,
            ]);
        } catch (\Throwable $e) {
            return Response::error($e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatLog(ConstructionLog $log): array
    {
        return [
            'id' => $log->id,
            'uuid' => $log->uuid,
            'project_id' => $log->project_id,
            'task_id' => $log->task_id,
            'log_date' => $log->log_date?->toDateString(),
            'completion_percentage' => $log->completion_percentage !== null ? (float) $log->completion_percentage : null,
            'weather' => $log->weather,
            'workers_count' => $log->personnel_count,
            'personnel_count' => $log->personnel_count,
            'notes' => $log->notes,
            'approval_status' => $log->approval_status,
            'attachment_ids' => $log->attachments->pluck('id')->map(fn ($id): int => (int) $id)->values()->all(),
            'task' => $log->task ? [
                'id' => $log->task->id,
                'name' => $log->task->name,
                'status' => $log->task->status,
                'progress_percentage' => (float) ($log->task->progress_percentage ?? 0),
            ] : null,
        ];
    }
}
