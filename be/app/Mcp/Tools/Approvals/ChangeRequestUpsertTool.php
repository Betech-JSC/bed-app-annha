<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Approvals;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuditLogger;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpDryRunSandbox;
use App\Mcp\Support\McpFieldWhitelist;
use App\Models\ChangeRequest;
use App\Models\Project;
use App\Services\ChangeRequestService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

class ChangeRequestUpsertTool extends Tool
{
    protected string $name = 'change_request_upsert';

    protected string $title = 'Tạo hoặc cập nhật yêu cầu thay đổi nháp (Change Request Draft)';

    protected string $description = 'Tạo mới hoặc cập nhật yêu cầu thay đổi (ChangeRequest) ở trạng thái bắt buộc draft thông qua ChangeRequestService::upsert(). Yêu cầu mcp:write và chặn sửa bản ghi không còn ở trạng thái draft.';

    /**
     * @var array<int, string>
     */
    private const ALLOWED_FIELDS = [
        'project_id',
        'change_request_id',
        'title',
        'description',
        'change_type',
        'priority',
        'reason',
        'impact_analysis',
        'estimated_cost_impact',
        'estimated_schedule_impact_days',
        'implementation_plan',
        'dry_run',
    ];

    /**
     * @var array<int, string>
     */
    private const CHANGE_TYPES = [
        'scope',
        'schedule',
        'cost',
        'quality',
        'resource',
        'other',
    ];

    /**
     * @var array<int, string>
     */
    private const PRIORITIES = [
        'low',
        'medium',
        'high',
        'urgent',
    ];

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('ID dự án (bắt buộc).')->min(1)->required(),
            'change_request_id' => $schema->integer()->description('ID yêu cầu thay đổi cần cập nhật (bỏ trống để tạo mới ở trạng thái draft).')->min(1),
            'title' => $schema->string()->description('Tiêu đề yêu cầu thay đổi (bắt buộc khi tạo mới, tối đa 255 ký tự).'),
            'description' => $schema->string()->description('Mô tả chi tiết yêu cầu thay đổi (bắt buộc khi tạo mới).'),
            'change_type' => $schema->string()->enum(self::CHANGE_TYPES)->description('Loại thay đổi: scope, schedule, cost, quality, resource, other (bắt buộc khi tạo mới).'),
            'priority' => $schema->string()->enum(self::PRIORITIES)->description('Mức độ ưu tiên: low, medium, high, urgent (bắt buộc khi tạo mới).'),
            'reason' => $schema->string()->description('Lý do đề xuất thay đổi.'),
            'impact_analysis' => $schema->string()->description('Phân tích tác động.'),
            'estimated_cost_impact' => $schema->number()->description('Ước tính tác động chi phí (>= 0).'),
            'estimated_schedule_impact_days' => $schema->integer()->description('Ước tính tác động tiến độ theo ngày (>= 0).')->min(0),
            'implementation_plan' => $schema->string()->description('Kế hoạch triển khai.'),
            'dry_run' => $schema->boolean()->description('Chế độ chạy thử không ghi DB và chặn toàn bộ thông báo (mặc định false).'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        ChangeRequestService $changeRequestService
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:write');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $rules = [
            'project_id' => ['required', 'integer', 'min:1'],
            'change_request_id' => ['nullable', 'integer', 'min:1'],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'change_type' => ['nullable', 'string', Rule::in(self::CHANGE_TYPES)],
            'priority' => ['nullable', 'string', Rule::in(self::PRIORITIES)],
            'reason' => ['nullable', 'string', 'max:2000'],
            'impact_analysis' => ['nullable', 'string', 'max:5000'],
            'estimated_cost_impact' => ['nullable', 'numeric', 'min:0'],
            'estimated_schedule_impact_days' => ['nullable', 'integer', 'min:0'],
            'implementation_plan' => ['nullable', 'string', 'max:5000'],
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

        $existingCr = null;
        if (! empty($validated['change_request_id'])) {
            $crId = (int) $validated['change_request_id'];
            $existingCr = ChangeRequest::query()
                ->where('project_id', $project->id)
                ->find($crId);

            if (! $existingCr instanceof ChangeRequest) {
                return Response::error("Không tìm thấy yêu cầu thay đổi #{$crId} thuộc dự án #{$project->id}.");
            }
        }

        $isUpdate = $existingCr instanceof ChangeRequest;
        $permission = $isUpdate
            ? Permissions::CHANGE_REQUEST_UPDATE
            : Permissions::CHANGE_REQUEST_CREATE;

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        if ($isUpdate) {
            if ($existingCr->status !== 'draft') {
                return Response::error(
                    "Chỉ có thể chỉnh sửa yêu cầu thay đổi ở trạng thái nháp (draft). Trạng thái hiện tại của bản ghi #{$existingCr->id} là '{$existingCr->status}'."
                );
            }
        } else {
            foreach (['title', 'description', 'change_type', 'priority'] as $requiredField) {
                if (empty($validated[$requiredField])) {
                    return Response::error("Tham số {$requiredField} là bắt buộc khi tạo yêu cầu thay đổi mới.");
                }
            }
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $action = $isUpdate ? 'update' : 'create';
        $oldValues = $isUpdate ? $this->serializeChangeRequest($existingCr) : null;

        $writeData = $validated;
        unset($writeData['change_request_id'], $writeData['dry_run']);

        if ($isUpdate) {
            unset($writeData['project_id']);
        } else {
            $writeData['project_id'] = (int) $project->id;
        }

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($changeRequestService, $writeData, $existingCr, $ctx): array {
                    $crTarget = $existingCr instanceof ChangeRequest
                        ? ChangeRequest::findOrFail($existingCr->id)
                        : null;
                    $cr = $changeRequestService->upsert($writeData, $crTarget, $ctx->user);

                    return $this->serializeChangeRequest($cr);
                });

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'action' => $action,
                    'change_request' => $sandboxResult['result'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $changeRequest = $changeRequestService->upsert($writeData, $existingCr, $ctx->user);
            $serialized = $this->serializeChangeRequest($changeRequest);

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $changeRequest,
                arguments: $request->all(),
                oldValues: $oldValues,
                newValues: $serialized,
                description: sprintf(
                    'MCP %s yêu cầu thay đổi nháp #%d cho dự án #%d',
                    $isUpdate ? 'cập nhật' : 'tạo',
                    $changeRequest->id,
                    $project->id
                ),
                projectId: (int) $project->id
            );

            return Response::json([
                'dry_run' => false,
                'status' => $isUpdate ? 'updated' : 'created',
                'action' => $action,
                'change_request' => $serialized,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể lưu yêu cầu thay đổi nháp: '.$e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeChangeRequest(ChangeRequest $cr): array
    {
        return [
            'id' => (int) $cr->id,
            'uuid' => (string) $cr->uuid,
            'project_id' => (int) $cr->project_id,
            'title' => (string) $cr->title,
            'description' => (string) $cr->description,
            'change_type' => (string) $cr->change_type,
            'priority' => (string) $cr->priority,
            'status' => (string) $cr->status,
            'reason' => $cr->reason !== null ? (string) $cr->reason : null,
            'impact_analysis' => $cr->impact_analysis !== null ? (string) $cr->impact_analysis : null,
            'estimated_cost_impact' => $cr->estimated_cost_impact !== null ? (float) $cr->estimated_cost_impact : null,
            'estimated_schedule_impact_days' => $cr->estimated_schedule_impact_days !== null ? (int) $cr->estimated_schedule_impact_days : null,
            'implementation_plan' => $cr->implementation_plan !== null ? (string) $cr->implementation_plan : null,
            'requested_by' => $cr->requested_by !== null ? (int) $cr->requested_by : null,
            'created_at' => $cr->created_at?->toIso8601String(),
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
