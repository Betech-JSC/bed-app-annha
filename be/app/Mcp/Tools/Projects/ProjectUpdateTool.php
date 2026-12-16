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
use Carbon\Carbon;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

class ProjectUpdateTool extends Tool
{
    protected string $name = 'project_update';

    protected string $title = 'Cập nhật thông tin dự án';

    protected string $description = 'Cập nhật các trường cho phép của dự án (name, description, address, start_date, end_date, supervisor_id). Chặn tuyệt đối sửa customer_id, status và các trường ngoài whitelist. Hỗ trợ dry_run và ghi audit log mcp_audit.';

    /**
     * @var array<int, string>
     */
    private const ALLOWED_FIELDS = [
        'project_id',
        'name',
        'description',
        'address',
        'start_date',
        'end_date',
        'supervisor_id',
        'dry_run',
    ];

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('ID dự án cần cập nhật (bắt buộc).')->min(1)->required(),
            'name' => $schema->string()->description('Tên dự án mới.'),
            'description' => $schema->string()->description('Mô tả dự án mới.'),
            'address' => $schema->string()->description('Địa chỉ công trình.'),
            'start_date' => $schema->string()->description('Ngày bắt đầu (YYYY-MM-DD).'),
            'end_date' => $schema->string()->description('Ngày kết thúc (YYYY-MM-DD).'),
            'supervisor_id' => $schema->integer()->description('ID giám sát công trình (users.id).')->min(1),
            'dry_run' => $schema->boolean()->description('Chế độ chạy thử không ghi DB (mặc định false).'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:write');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $rules = [
            'project_id' => ['required', 'integer', 'min:1'],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'start_date' => ['sometimes', 'nullable', 'date'],
            'end_date' => ['sometimes', 'nullable', 'date'],
            'supervisor_id' => ['sometimes', 'nullable', 'integer', 'min:1', 'exists:users,id'],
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
        $project = Project::find($projectId);

        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        try {
            $authorizer->authorize($ctx, 'mcp:write', Permissions::PROJECT_UPDATE, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $updateData = $validated;
        unset($updateData['project_id'], $updateData['dry_run']);

        $warnings = [];
        if (array_key_exists('address', $updateData) && ! Schema::hasColumn('projects', 'address')) {
            unset($updateData['address']);
            $warnings[] = "Cột 'address' chưa tồn tại trên bảng projects nên không được lưu vào DB.";
        }

        if ($updateData === []) {
            return Response::error('Không có trường hợp lệ nào được cung cấp để cập nhật dự án.');
        }

        // Validate effective date ordering against existing project dates
        $effectiveStart = array_key_exists('start_date', $updateData)
            ? $updateData['start_date']
            : $project->start_date?->toDateString();
        $effectiveEnd = array_key_exists('end_date', $updateData)
            ? $updateData['end_date']
            : $project->end_date?->toDateString();

        if (is_string($effectiveStart) && $effectiveStart !== '' && is_string($effectiveEnd) && $effectiveEnd !== '') {
            if (Carbon::parse($effectiveEnd)->lt(Carbon::parse($effectiveStart))) {
                return Response::error('Dữ liệu đầu vào không hợp lệ: end_date phải lớn hơn hoặc bằng start_date.');
            }
        }

        $before = $this->snapshotProject($project);
        $updatePayload = array_merge($updateData, [
            'updated_by' => (int) $ctx->user->id,
        ]);

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($project, $updatePayload): array {
                    $project->update($updatePayload);
                    $project->refresh();

                    return $this->snapshotProject($project);
                });

                /** @var array<string, mixed> $after */
                $after = $sandboxResult['result'];

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'project_id' => (int) $project->id,
                    'changed_fields' => $this->diffKeys($before, $after),
                    'before' => $before,
                    'after' => $after,
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                    'warnings' => $warnings,
                ]);
            }

            $project->update($updatePayload);
            $project->refresh();
            $after = $this->snapshotProject($project);
            $changedFields = $this->diffKeys($before, $after);

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $project,
                arguments: $request->all(),
                oldValues: $before,
                newValues: $after,
                description: "MCP cập nhật dự án #{$project->id} ({$project->name})",
                projectId: (int) $project->id
            );

            return Response::json([
                'dry_run' => false,
                'status' => 'updated',
                'project_id' => (int) $project->id,
                'changed_fields' => $changedFields,
                'before' => $before,
                'after' => $after,
                'warnings' => $warnings,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể cập nhật dự án: '.$e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotProject(Project $project): array
    {
        return [
            'id' => (int) $project->id,
            'code' => (string) $project->code,
            'name' => (string) $project->name,
            'description' => $project->description,
            'status' => (string) $project->status,
            'customer_id' => $project->customer_id !== null ? (int) $project->customer_id : null,
            'project_manager_id' => $project->project_manager_id !== null ? (int) $project->project_manager_id : null,
            'supervisor_id' => $project->supervisor_id !== null ? (int) $project->supervisor_id : null,
            'start_date' => $project->start_date?->toDateString(),
            'end_date' => $project->end_date?->toDateString(),
            'updated_by' => $project->updated_by !== null ? (int) $project->updated_by : null,
            'updated_at' => $project->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<int, string>
     */
    private function diffKeys(array $before, array $after): array
    {
        $changed = [];
        foreach (['name', 'description', 'start_date', 'end_date', 'supervisor_id'] as $field) {
            if (($before[$field] ?? null) !== ($after[$field] ?? null)) {
                $changed[] = $field;
            }
        }

        return $changed;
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
