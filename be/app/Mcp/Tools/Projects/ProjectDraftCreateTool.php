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
use App\Services\ProjectService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

class ProjectDraftCreateTool extends Tool
{
    protected string $name = 'project_create_draft';

    protected string $title = 'Tạo dự án nháp (Planning)';

    protected string $description = 'Tạo dự án mới ở trạng thái bắt buộc planning thông qua ProjectService::createProject(). Hỗ trợ dry_run rollback hoàn toàn (kể cả ProjectProgress và ProjectPersonnel) và ghi audit log mcp_audit.';

    /**
     * @var array<int, string>
     */
    private const ALLOWED_FIELDS = [
        'name',
        'code',
        'description',
        'address',
        'customer_id',
        'project_manager_id',
        'supervisor_id',
        'start_date',
        'end_date',
        'dry_run',
    ];

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'name' => $schema->string()->description('Tên dự án (bắt buộc).')->required(),
            'code' => $schema->string()->description('Mã dự án duy nhất (tùy chọn; tự động sinh nếu bỏ trống).'),
            'description' => $schema->string()->description('Mô tả dự án.'),
            'address' => $schema->string()->description('Địa chỉ công trình (tùy chọn).'),
            'customer_id' => $schema->integer()->description('ID khách hàng (users.id). Mặc định là actor hiện tại nếu bỏ trống.')->min(1),
            'project_manager_id' => $schema->integer()->description('ID quản lý dự án (users.id). Mặc định là actor hiện tại nếu bỏ trống.')->min(1),
            'supervisor_id' => $schema->integer()->description('ID giám sát công trình (users.id).')->min(1),
            'start_date' => $schema->string()->description('Ngày bắt đầu dự kiến (YYYY-MM-DD).'),
            'end_date' => $schema->string()->description('Ngày kết thúc dự kiến (YYYY-MM-DD, >= start_date).'),
            'dry_run' => $schema->boolean()->description('Chế độ chạy thử không ghi DB (mặc định false).'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        ProjectService $projectService
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:write', Permissions::PROJECT_CREATE);
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:50', 'unique:projects,code'],
            'description' => ['nullable', 'string'],
            'address' => ['nullable', 'string', 'max:500'],
            'customer_id' => ['nullable', 'integer', 'min:1', 'exists:users,id'],
            'project_manager_id' => ['nullable', 'integer', 'min:1', 'exists:users,id'],
            'supervisor_id' => ['nullable', 'integer', 'min:1', 'exists:users,id'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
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

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $writeData = $validated;
        unset($writeData['dry_run']);

        $warnings = [];

        if (array_key_exists('address', $writeData) && ! Schema::hasColumn('projects', 'address')) {
            unset($writeData['address']);
            $warnings[] = "Cột 'address' chưa tồn tại trên bảng projects nên không được lưu vào DB.";
        }

        if (array_key_exists('code', $writeData) && ($writeData['code'] === null || trim((string) $writeData['code']) === '')) {
            unset($writeData['code']);
        }

        if (empty($writeData['customer_id'])) {
            $writeData['customer_id'] = (int) $ctx->user->id;
        }

        // Always force draft planning status — never allow client override.
        $writeData['status'] = 'planning';

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($projectService, $writeData, $ctx): array {
                    $project = $projectService->createProject($writeData, $ctx->user);
                    $project->loadCount(['personnel']);

                    return [
                        'project' => $this->serializeProject($project),
                        'side_effects' => [
                            'progress_created' => $project->progress !== null,
                            'personnel_created_count' => (int) ($project->personnel_count ?? 0),
                        ],
                    ];
                });

                /** @var array{project: array<string, mixed>, side_effects: array<string, mixed>} $preview */
                $preview = $sandboxResult['result'];

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'project' => $preview['project'],
                    'side_effects' => $preview['side_effects'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                    'warnings' => $warnings,
                ]);
            }

            $project = $projectService->createProject($writeData, $ctx->user);
            $project->loadCount(['personnel']);
            $serialized = $this->serializeProject($project);

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $project,
                arguments: $request->all(),
                oldValues: null,
                newValues: $serialized,
                description: "MCP tạo dự án nháp #{$project->id} ({$project->name})",
                projectId: (int) $project->id
            );

            return Response::json([
                'dry_run' => false,
                'status' => 'created',
                'project' => $serialized,
                'side_effects' => [
                    'progress_created' => $project->progress !== null,
                    'personnel_created_count' => (int) ($project->personnel_count ?? 0),
                ],
                'warnings' => $warnings,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể tạo dự án nháp: '.$e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeProject(Project $project): array
    {
        return [
            'id' => (int) $project->id,
            'uuid' => (string) $project->uuid,
            'code' => (string) $project->code,
            'name' => (string) $project->name,
            'description' => $project->description,
            'status' => (string) $project->status,
            'customer_id' => $project->customer_id !== null ? (int) $project->customer_id : null,
            'project_manager_id' => $project->project_manager_id !== null ? (int) $project->project_manager_id : null,
            'supervisor_id' => $project->supervisor_id !== null ? (int) $project->supervisor_id : null,
            'start_date' => $project->start_date?->toDateString(),
            'end_date' => $project->end_date?->toDateString(),
            'created_by' => $project->created_by !== null ? (int) $project->created_by : null,
            'created_at' => $project->created_at?->toIso8601String(),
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
