<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Attachments;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuditLogger;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpDryRunSandbox;
use App\Mcp\Support\McpFieldWhitelist;
use App\Models\Acceptance;
use App\Models\AdditionalCost;
use App\Models\Attachment;
use App\Models\ChangeRequest;
use App\Models\ConstructionLog;
use App\Models\Cost;
use App\Models\MaterialBill;
use App\Models\Project;
use App\Models\ProjectPayment;
use App\Models\SubcontractorPayment;
use App\Services\AttachmentService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

class AttachmentLinkExistingTool extends Tool
{
    protected string $name = 'attachment_link_existing';

    protected string $title = 'Gắn tệp đính kèm có sẵn vào chứng từ (Link Existing Attachments)';

    protected string $description = 'Gắn các tệp đã upload sẵn (attachments.id) vào đối tượng hợp lệ trong danh sách cho phép thông qua AttachmentService::linkExistingAttachments(). Không nhận upload base64; kiểm tra chặt allowlist entity_type, quyền cập nhật trên entity & dự án và hỗ trợ dry_run.';

    /**
     * @var array<int, string>
     */
    private const ALLOWED_FIELDS = [
        'entity_type',
        'entity_id',
        'attachment_ids',
        'description',
        'dry_run',
    ];

    /**
     * @var array<string, class-string<Model>>
     */
    private const ENTITY_ALLOWLIST = [
        'cost' => Cost::class,
        'material_bill' => MaterialBill::class,
        'project_payment' => ProjectPayment::class,
        'subcontractor_payment' => SubcontractorPayment::class,
        'acceptance' => Acceptance::class,
        'construction_log' => ConstructionLog::class,
        'additional_cost' => AdditionalCost::class,
        'change_request' => ChangeRequest::class,
    ];

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'entity_type' => $schema->string()
                ->enum(array_keys(self::ENTITY_ALLOWLIST))
                ->description('Loại đối tượng đích (chỉ cho phép: cost, material_bill, project_payment, subcontractor_payment, acceptance, construction_log, additional_cost, change_request).')
                ->required(),
            'entity_id' => $schema->integer()
                ->description('ID của đối tượng đích (bắt buộc).')
                ->min(1)
                ->required(),
            'attachment_ids' => $schema->array()
                ->items($schema->integer())
                ->description('Danh sách ID tệp đính kèm có sẵn trong bảng attachments (tối thiểu 1 phần tử, không hỗ trợ base64).')
                ->required(),
            'description' => $schema->string()
                ->description('Nhãn/mô tả tùy chọn gắn cho các tệp đính kèm (ví dụ: before, after, invoice).'),
            'dry_run' => $schema->boolean()
                ->description('Chế độ chạy thử không ghi DB và chặn toàn bộ thông báo (mặc định false).'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        AttachmentService $attachmentService
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:write');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $rules = [
            'entity_type' => ['required', 'string', Rule::in(array_keys(self::ENTITY_ALLOWLIST))],
            'entity_id' => ['required', 'integer', 'min:1'],
            'attachment_ids' => ['required', 'array', 'min:1'],
            'description' => ['nullable', 'string', 'max:500'],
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

        /** @var array<int, mixed> $rawIds */
        $rawIds = $validated['attachment_ids'];

        try {
            Validator::make(['attachment_ids' => $rawIds], [
                'attachment_ids' => ['required', 'array', 'min:1'],
                'attachment_ids.*' => ['required', 'integer', 'min:1', 'exists:attachments,id'],
            ])->validate();
        } catch (ValidationException $e) {
            return Response::error($this->formatValidationError($e));
        }

        $attachmentIds = array_values(array_unique(array_map(static fn ($id): int => (int) $id, $rawIds)));
        $entityType = (string) $validated['entity_type'];
        $entityId = (int) $validated['entity_id'];
        $description = isset($validated['description']) ? (string) $validated['description'] : null;
        $dryRun = (bool) ($validated['dry_run'] ?? false);

        $modelClass = self::ENTITY_ALLOWLIST[$entityType];
        /** @var Model|null $entity */
        $entity = $modelClass::query()->find($entityId);

        if (! $entity instanceof Model) {
            return Response::error("Không tìm thấy đối tượng {$entityType} #{$entityId}.");
        }

        $projectId = $this->resolveProjectId($entity);
        $project = $projectId !== null ? Project::find($projectId) : null;

        try {
            $this->authorizeEntityUpdate($authorizer, $ctx, $entityType, $project ?? $projectId);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $oldValues = [
            'attachments' => $this->serializeAttachments($attachmentIds),
        ];

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($attachmentService, $attachmentIds, $entity, $description, $entityType): array {
                    $linkedCount = $attachmentService->linkExistingAttachments($attachmentIds, $entity, $description);

                    return [
                        'entity_type' => $entityType,
                        'entity_id' => (int) $entity->getKey(),
                        'attachable_type' => get_class($entity),
                        'linked_count' => $linkedCount,
                        'attachment_ids' => $attachmentIds,
                        'attachments' => $this->serializeAttachments($attachmentIds),
                    ];
                });

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'result' => $sandboxResult['result'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $linkedCount = $attachmentService->linkExistingAttachments($attachmentIds, $entity, $description);

            $resultPayload = [
                'entity_type' => $entityType,
                'entity_id' => (int) $entity->getKey(),
                'attachable_type' => get_class($entity),
                'linked_count' => $linkedCount,
                'attachment_ids' => $attachmentIds,
                'attachments' => $this->serializeAttachments($attachmentIds),
            ];

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $entity,
                arguments: $request->all(),
                oldValues: $oldValues,
                newValues: $resultPayload,
                description: sprintf(
                    'MCP gắn %d tệp đính kèm vào %s #%d',
                    $linkedCount,
                    $entityType,
                    (int) $entity->getKey()
                ),
                projectId: $projectId
            );

            return Response::json([
                'dry_run' => false,
                'status' => 'linked',
                'result' => $resultPayload,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể gắn tệp đính kèm: '.$e->getMessage());
        }
    }

    private function resolveProjectId(Model $entity): ?int
    {
        $projectId = $entity->getAttribute('project_id');

        if ($projectId === null || $projectId === '') {
            return null;
        }

        return (int) $projectId;
    }

    /**
     * @throws McpForbiddenException
     */
    private function authorizeEntityUpdate(
        McpAuthorizer $authorizer,
        McpContext $ctx,
        string $entityType,
        Project|int|null $project
    ): void {
        if ($entityType === 'cost') {
            $permission = $project === null
                ? Permissions::COMPANY_COST_UPDATE
                : Permissions::COST_UPDATE;
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);

            return;
        }

        if ($entityType === 'acceptance') {
            try {
                $authorizer->authorize($ctx, 'mcp:write', Permissions::ACCEPTANCE_ATTACH_FILES, $project);
            } catch (McpForbiddenException) {
                $authorizer->authorize($ctx, 'mcp:write', Permissions::ACCEPTANCE_UPDATE, $project);
            }

            return;
        }

        $permission = match ($entityType) {
            'material_bill' => Permissions::MATERIAL_UPDATE,
            'project_payment' => Permissions::PAYMENT_UPDATE,
            'subcontractor_payment' => Permissions::SUBCONTRACTOR_PAYMENT_UPDATE,
            'construction_log' => Permissions::LOG_UPDATE,
            'additional_cost' => Permissions::ADDITIONAL_COST_UPDATE,
            'change_request' => Permissions::CHANGE_REQUEST_UPDATE,
            default => Permissions::PROJECT_UPDATE,
        };

        $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
    }

    /**
     * @param  array<int, int>  $attachmentIds
     * @return array<int, array<string, mixed>>
     */
    private function serializeAttachments(array $attachmentIds): array
    {
        return Attachment::query()
            ->whereIn('id', $attachmentIds)
            ->orderBy('id')
            ->get()
            ->map(static fn (Attachment $attachment): array => [
                'id' => (int) $attachment->id,
                'original_name' => (string) $attachment->original_name,
                'attachable_type' => $attachment->attachable_type !== null ? (string) $attachment->attachable_type : null,
                'attachable_id' => $attachment->attachable_id !== null ? (int) $attachment->attachable_id : null,
                'description' => $attachment->description !== null ? (string) $attachment->description : null,
            ])
            ->values()
            ->all();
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
