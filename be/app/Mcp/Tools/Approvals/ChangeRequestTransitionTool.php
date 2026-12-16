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

class ChangeRequestTransitionTool extends Tool
{
    protected string $name = 'change_request_transition';

    protected string $title = 'Chuyển trạng thái yêu cầu thay đổi (Change Request Transition)';

    protected string $description = 'Thực thi chuyển trạng thái ChangeRequest qua ChangeRequestService: submit (mcp:write), approve, reject, mark_as_implemented, revert_to_draft (mcp:approve + MCP_ALLOW_APPROVE=true + confirmed_by_human=true khi dry_run=false).';

    /**
     * @var array<int, string>
     */
    private const ALLOWED_FIELDS = [
        'change_request_id',
        'action',
        'notes',
        'reason',
        'dry_run',
        'confirmed_by_human',
    ];

    /**
     * @var array<string, string>
     */
    private const ACTION_ALIASES = [
        'submit' => 'submit',
        'approve' => 'approve',
        'reject' => 'reject',
        'implement' => 'mark_as_implemented',
        'mark_as_implemented' => 'mark_as_implemented',
        'markAsImplemented' => 'mark_as_implemented',
        'revert' => 'revert_to_draft',
        'revert_to_draft' => 'revert_to_draft',
        'revertToDraft' => 'revert_to_draft',
    ];

    private const HUMAN_CONFIRMATION_ERROR = 'Bắt buộc chạy dry_run: true, trình bày kết quả cho người dùng xác nhận và truyền confirmed_by_human: true để thực thi phê duyệt.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'change_request_id' => $schema->integer()
                ->description('ID yêu cầu thay đổi (bắt buộc).')
                ->min(1)
                ->required(),
            'action' => $schema->string()
                ->enum(['submit', 'approve', 'reject', 'mark_as_implemented', 'revert_to_draft'])
                ->description('Hành động chuyển trạng thái: submit, approve, reject, mark_as_implemented, revert_to_draft.')
                ->required(),
            'notes' => $schema->string()
                ->description('Ghi chú khi phê duyệt (tùy chọn, dùng cho action=approve).'),
            'reason' => $schema->string()
                ->description('Lý do từ chối (bắt buộc khi action=reject).'),
            'dry_run' => $schema->boolean()
                ->description('Chế độ chạy thử không ghi DB và chặn toàn bộ thông báo (mặc định false).'),
            'confirmed_by_human' => $schema->boolean()
                ->description('Xác nhận tường minh từ người dùng (bắt buộc true khi dry_run=false cho approve/reject/mark_as_implemented/revert_to_draft).'),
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
        } catch (McpUnauthorizedException $e) {
            return Response::error($e->getMessage());
        }

        $rules = [
            'change_request_id' => ['required', 'integer', 'min:1'],
            'action' => ['required', 'string', Rule::in(array_keys(self::ACTION_ALIASES))],
            'notes' => ['nullable', 'string', 'max:2000'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'dry_run' => ['sometimes', 'boolean'],
            'confirmed_by_human' => ['sometimes', 'boolean'],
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

        $action = self::ACTION_ALIASES[(string) $validated['action']];
        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $confirmedByHuman = (bool) ($validated['confirmed_by_human'] ?? false);

        $ability = $action === 'submit' ? 'mcp:write' : 'mcp:approve';

        try {
            $authorizer->authorize($ctx, $ability);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        if ($action !== 'submit' && ! $dryRun && ! $confirmedByHuman) {
            return Response::error(self::HUMAN_CONFIRMATION_ERROR);
        }

        $crId = (int) $validated['change_request_id'];
        $changeRequest = ChangeRequest::with('project')->find($crId);

        if (! $changeRequest instanceof ChangeRequest) {
            return Response::error("Không tìm thấy yêu cầu thay đổi #{$crId}.");
        }

        $project = $changeRequest->project instanceof Project
            ? $changeRequest->project
            : Project::find((int) $changeRequest->project_id);

        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$changeRequest->project_id} của yêu cầu thay đổi #{$changeRequest->id}.");
        }

        $reason = trim((string) ($validated['reason'] ?? ''));
        if ($action === 'reject' && $reason === '') {
            return Response::error('Tham số reason là bắt buộc khi từ chối yêu cầu thay đổi (action=reject).');
        }

        $notes = isset($validated['notes']) ? (string) $validated['notes'] : null;

        try {
            $this->authorizeAction($authorizer, $ctx, $action, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $oldValues = $this->serializeChangeRequest($changeRequest);

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use (
                    $changeRequestService,
                    $changeRequest,
                    $ctx,
                    $action,
                    $notes,
                    $reason
                ): array {
                    $freshCr = ChangeRequest::findOrFail($changeRequest->id);
                    $this->executeTransition($changeRequestService, $freshCr, $ctx, $action, $notes, $reason);

                    return $this->serializeChangeRequest($freshCr->fresh() ?? $freshCr);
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

            $this->executeTransition($changeRequestService, $changeRequest, $ctx, $action, $notes, $reason);
            $updated = $changeRequest->fresh() ?? $changeRequest;
            $serialized = $this->serializeChangeRequest($updated);

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $updated,
                arguments: $request->all(),
                oldValues: $oldValues,
                newValues: $serialized,
                description: sprintf(
                    'MCP thực thi %s cho yêu cầu thay đổi #%d (dự án #%d)',
                    $action,
                    $updated->id,
                    $project->id
                ),
                projectId: (int) $project->id
            );

            return Response::json([
                'dry_run' => false,
                'status' => 'executed',
                'action' => $action,
                'change_request' => $serialized,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể chuyển trạng thái yêu cầu thay đổi: '.$e->getMessage());
        }
    }

    /**
     * @throws McpForbiddenException
     */
    private function authorizeAction(
        McpAuthorizer $authorizer,
        McpContext $ctx,
        string $action,
        Project $project
    ): void {
        if ($action === 'submit') {
            try {
                $authorizer->authorize($ctx, 'mcp:write', Permissions::CHANGE_REQUEST_CREATE, $project);
            } catch (McpForbiddenException) {
                $authorizer->authorize($ctx, 'mcp:write', Permissions::CHANGE_REQUEST_UPDATE, $project);
            }

            return;
        }

        $permission = match ($action) {
            'approve' => Permissions::CHANGE_REQUEST_APPROVE,
            'reject' => Permissions::CHANGE_REQUEST_REJECT,
            'mark_as_implemented' => Permissions::CHANGE_REQUEST_UPDATE,
            'revert_to_draft' => Permissions::CHANGE_REQUEST_REVERT,
            default => Permissions::CHANGE_REQUEST_UPDATE,
        };

        $authorizer->authorize($ctx, 'mcp:approve', $permission, $project);
    }

    private function executeTransition(
        ChangeRequestService $changeRequestService,
        ChangeRequest $changeRequest,
        McpContext $ctx,
        string $action,
        ?string $notes,
        string $reason
    ): void {
        match ($action) {
            'submit' => $changeRequestService->submit($changeRequest, $ctx->user),
            'approve' => $changeRequestService->approve($changeRequest, $ctx->user, $notes),
            'reject' => $changeRequestService->reject($changeRequest, $ctx->user, $reason),
            'mark_as_implemented' => $changeRequestService->markAsImplemented($changeRequest),
            'revert_to_draft' => $changeRequestService->revertToDraft($changeRequest, $ctx->user),
            default => throw new \InvalidArgumentException("Hành động không hợp lệ: {$action}"),
        };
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
            'status' => (string) $cr->status,
            'requested_by' => $cr->requested_by !== null ? (int) $cr->requested_by : null,
            'reviewed_by' => $cr->reviewed_by !== null ? (int) $cr->reviewed_by : null,
            'approved_by' => $cr->approved_by !== null ? (int) $cr->approved_by : null,
            'submitted_at' => $cr->submitted_at?->toIso8601String(),
            'reviewed_at' => $cr->reviewed_at?->toIso8601String(),
            'approved_at' => $cr->approved_at?->toIso8601String(),
            'implemented_at' => $cr->implemented_at?->toIso8601String(),
            'rejection_reason' => $cr->rejection_reason !== null ? (string) $cr->rejection_reason : null,
            'notes' => $cr->notes !== null ? (string) $cr->notes : null,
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
