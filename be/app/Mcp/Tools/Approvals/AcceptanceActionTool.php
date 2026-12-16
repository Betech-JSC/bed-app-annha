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
use App\Models\Acceptance;
use App\Models\Defect;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Services\AcceptanceService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

class AcceptanceActionTool extends Tool
{
    protected string $name = 'acceptance_action';

    protected string $title = 'Thực thi hành động luồng nghiệm thu (Acceptance Workflow)';

    protected string $description = 'Thực thi submit (mcp:write), approve, reject (tự tạo Defect nếu chưa có lỗi mở), revert_to_draft hoặc batch_approve (mcp:approve + MCP_ALLOW_APPROVE=true + confirmed_by_human=true khi dry_run=false) thông qua AcceptanceService. Tôn trọng cột workflow_status và chặn duyệt khi has_open_defects=true.';

    /**
     * @var array<int, string>
     */
    private const ALLOWED_FIELDS = [
        'action',
        'acceptance_id',
        'parent_task_id',
        'level',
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
        'revert' => 'revert_to_draft',
        'revert_to_draft' => 'revert_to_draft',
        'revertToDraft' => 'revert_to_draft',
        'batch_approve' => 'batch_approve',
        'batchApprove' => 'batch_approve',
    ];

    private const HUMAN_CONFIRMATION_ERROR = 'Bắt buộc chạy dry_run: true, trình bày kết quả cho người dùng xác nhận và truyền confirmed_by_human: true để thực thi phê duyệt.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'action' => $schema->string()
                ->enum(['submit', 'approve', 'reject', 'revert_to_draft', 'batch_approve'])
                ->description('Hành động nghiệm thu cần thực thi: submit, approve, reject, revert_to_draft, batch_approve.')
                ->required(),
            'acceptance_id' => $schema->integer()
                ->description('ID phiếu nghiệm thu (bắt buộc cho submit, approve, reject, revert_to_draft).')
                ->min(1),
            'parent_task_id' => $schema->integer()
                ->description('ID công việc cha WBS (project_tasks.id, bắt buộc cho batch_approve).')
                ->min(1),
            'level' => $schema->integer()
                ->description('Cấp duyệt: 1 = Giám sát (supervisor), 3 = Khách hàng (customer). Bắt buộc cho batch_approve; tùy chọn cho approve (tự suy luận theo workflow_status nếu bỏ trống).')
                ->enum([1, 3]),
            'reason' => $schema->string()
                ->description('Lý do từ chối nghiệm thu (bắt buộc khi action=reject; dùng để tự tạo Defect).'),
            'dry_run' => $schema->boolean()
                ->description('Chế độ chạy thử không ghi DB và chặn toàn bộ thông báo (mặc định false).'),
            'confirmed_by_human' => $schema->boolean()
                ->description('Xác nhận tường minh từ người dùng (bắt buộc true khi dry_run=false cho approve/reject/revert_to_draft/batch_approve).'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        AcceptanceService $acceptanceService
    ): Response {
        try {
            $ctx = McpContext::resolve();
        } catch (McpUnauthorizedException $e) {
            return Response::error($e->getMessage());
        }

        $rules = [
            'action' => ['required', 'string', Rule::in(array_keys(self::ACTION_ALIASES))],
            'acceptance_id' => ['nullable', 'integer', 'min:1'],
            'parent_task_id' => ['nullable', 'integer', 'min:1'],
            'level' => ['nullable', 'integer', Rule::in([1, 3])],
            'reason' => ['nullable', 'string', 'max:500'],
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

        if ($action === 'batch_approve') {
            return $this->handleBatchApprove($request, $validated, $ctx, $authorizer, $sandbox, $acceptanceService, $dryRun);
        }

        if (empty($validated['acceptance_id'])) {
            return Response::error("Tham số acceptance_id là bắt buộc cho hành động '{$action}'.");
        }

        $acceptanceId = (int) $validated['acceptance_id'];
        $acceptance = Acceptance::with('project')->find($acceptanceId);

        if (! $acceptance instanceof Acceptance) {
            return Response::error("Không tìm thấy phiếu nghiệm thu #{$acceptanceId}.");
        }

        $project = $acceptance->project instanceof Project
            ? $acceptance->project
            : Project::find((int) $acceptance->project_id);

        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$acceptance->project_id} của phiếu nghiệm thu #{$acceptance->id}.");
        }

        $level = null;
        if ($action === 'approve') {
            $level = isset($validated['level'])
                ? (int) $validated['level']
                : ($acceptance->workflow_status === 'supervisor_approved' ? 3 : 1);
        }

        if ($action === 'reject') {
            $reason = trim((string) ($validated['reason'] ?? ''));
            if ($reason === '') {
                return Response::error('Tham số reason là bắt buộc khi từ chối nghiệm thu (action=reject).');
            }
        } else {
            $reason = '';
        }

        try {
            $this->authorizeSingleAction($authorizer, $ctx, $action, $level, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $oldValues = $this->serializeAcceptance($acceptance);

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use (
                    $acceptanceService,
                    $acceptance,
                    $ctx,
                    $action,
                    $level,
                    $reason
                ): array {
                    $freshAcceptance = Acceptance::findOrFail($acceptance->id);

                    return $this->executeSingleAction($acceptanceService, $freshAcceptance, $ctx, $action, $level, $reason);
                });

                /** @var array{acceptance: array<string, mixed>, auto_created_defect: array<string, mixed>|null} $resultPayload */
                $resultPayload = $sandboxResult['result'];

                $response = [
                    'dry_run' => true,
                    'status' => 'preview',
                    'action' => $action,
                    'acceptance' => $resultPayload['acceptance'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ];

                if ($action === 'reject') {
                    $response['auto_created_defect'] = $resultPayload['auto_created_defect'];
                }

                return Response::json($response);
            }

            $resultPayload = $this->executeSingleAction($acceptanceService, $acceptance, $ctx, $action, $level, $reason);
            $updatedAcceptance = Acceptance::find($acceptance->id) ?? $acceptance;

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $updatedAcceptance,
                arguments: $request->all(),
                oldValues: $oldValues,
                newValues: $resultPayload['acceptance'],
                description: sprintf(
                    'MCP thực thi %s cho phiếu nghiệm thu #%d (dự án #%d)',
                    $action,
                    $acceptance->id,
                    $project->id
                ),
                projectId: (int) $project->id
            );

            $response = [
                'dry_run' => false,
                'status' => 'executed',
                'action' => $action,
                'acceptance' => $resultPayload['acceptance'],
            ];

            if ($action === 'reject') {
                $response['auto_created_defect'] = $resultPayload['auto_created_defect'];
            }

            return Response::json($response);
        } catch (Throwable $e) {
            return Response::error('Không thể thực thi hành động nghiệm thu: '.$e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function handleBatchApprove(
        Request $request,
        array $validated,
        McpContext $ctx,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        AcceptanceService $acceptanceService,
        bool $dryRun
    ): Response {
        if (empty($validated['parent_task_id'])) {
            return Response::error('Tham số parent_task_id là bắt buộc khi action=batch_approve.');
        }

        if (empty($validated['level'])) {
            return Response::error('Tham số level (1 hoặc 3) là bắt buộc khi action=batch_approve.');
        }

        $parentTaskId = (int) $validated['parent_task_id'];
        $level = (int) $validated['level'];

        $parentTask = ProjectTask::find($parentTaskId);
        if (! $parentTask instanceof ProjectTask) {
            return Response::error("Không tìm thấy công việc cha #{$parentTaskId}.");
        }

        $project = Project::find((int) $parentTask->project_id);
        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$parentTask->project_id} của công việc cha #{$parentTask->id}.");
        }

        $permission = $level === 3
            ? Permissions::ACCEPTANCE_APPROVE_LEVEL_3
            : Permissions::ACCEPTANCE_APPROVE_LEVEL_1;

        try {
            $authorizer->authorize($ctx, 'mcp:approve', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($acceptanceService, $parentTask, $ctx, $level): array {
                    $approvedCount = $acceptanceService->batchApprove($parentTask, $ctx->user, $level);

                    return [
                        'parent_task_id' => (int) $parentTask->id,
                        'project_id' => (int) $parentTask->project_id,
                        'level' => $level,
                        'approved_count' => $approvedCount,
                    ];
                });

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'action' => 'batch_approve',
                    'batch' => $sandboxResult['result'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $approvedCount = $acceptanceService->batchApprove($parentTask, $ctx->user, $level);
            $batchResult = [
                'parent_task_id' => (int) $parentTask->id,
                'project_id' => (int) $parentTask->project_id,
                'level' => $level,
                'approved_count' => $approvedCount,
            ];

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $parentTask,
                arguments: $request->all(),
                oldValues: null,
                newValues: $batchResult,
                description: sprintf(
                    'MCP duyệt hàng loạt (%d phiếu, cấp %d) cho công việc cha #%d (dự án #%d)',
                    $approvedCount,
                    $level,
                    $parentTask->id,
                    $project->id
                ),
                projectId: (int) $project->id
            );

            return Response::json([
                'dry_run' => false,
                'status' => 'executed',
                'action' => 'batch_approve',
                'batch' => $batchResult,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể duyệt hàng loạt phiếu nghiệm thu: '.$e->getMessage());
        }
    }

    /**
     * @throws McpForbiddenException
     */
    private function authorizeSingleAction(
        McpAuthorizer $authorizer,
        McpContext $ctx,
        string $action,
        ?int $level,
        Project $project
    ): void {
        if ($action === 'submit') {
            $authorizer->authorize($ctx, 'mcp:write', Permissions::ACCEPTANCE_UPDATE, $project);

            return;
        }

        if ($action === 'approve') {
            $permission = $level === 3
                ? Permissions::ACCEPTANCE_APPROVE_LEVEL_3
                : Permissions::ACCEPTANCE_APPROVE_LEVEL_1;
            $authorizer->authorize($ctx, 'mcp:approve', $permission, $project);

            return;
        }

        if ($action === 'reject') {
            try {
                $authorizer->authorize($ctx, 'mcp:approve', Permissions::ACCEPTANCE_APPROVE_LEVEL_1, $project);
            } catch (McpForbiddenException) {
                $authorizer->authorize($ctx, 'mcp:approve', Permissions::ACCEPTANCE_APPROVE_LEVEL_3, $project);
            }

            return;
        }

        if ($action === 'revert_to_draft') {
            $authorizer->authorize($ctx, 'mcp:approve', Permissions::ACCEPTANCE_REVERT, $project);
        }
    }

    /**
     * @return array{acceptance: array<string, mixed>, auto_created_defect: array<string, mixed>|null}
     */
    private function executeSingleAction(
        AcceptanceService $acceptanceService,
        Acceptance $acceptance,
        McpContext $ctx,
        string $action,
        ?int $level,
        string $reason
    ): array {
        $autoCreatedDefect = null;

        if ($action === 'submit') {
            $acceptanceService->submit($acceptance, $ctx->user);
        } elseif ($action === 'approve') {
            $acceptanceService->approve($acceptance, $ctx->user, $level ?? 1);
        } elseif ($action === 'reject') {
            $existingDefectIds = Defect::query()
                ->where('project_id', $acceptance->project_id)
                ->where('task_id', $acceptance->task_id)
                ->pluck('id')
                ->all();

            $acceptanceService->reject($acceptance, $ctx->user, $reason);

            $newDefect = Defect::query()
                ->where('project_id', $acceptance->project_id)
                ->where('task_id', $acceptance->task_id)
                ->when($existingDefectIds !== [], fn ($q) => $q->whereNotIn('id', $existingDefectIds))
                ->latest('id')
                ->first();

            if ($newDefect instanceof Defect) {
                $autoCreatedDefect = [
                    'id' => (int) $newDefect->id,
                    'project_id' => (int) $newDefect->project_id,
                    'task_id' => $newDefect->task_id !== null ? (int) $newDefect->task_id : null,
                    'status' => (string) $newDefect->status,
                    'severity' => (string) $newDefect->severity,
                    'description' => (string) $newDefect->description,
                ];
            }
        } elseif ($action === 'revert_to_draft') {
            $acceptanceService->revertToDraft($acceptance, $ctx->user);
        }

        $refreshed = $acceptance->fresh() ?? $acceptance;

        return [
            'acceptance' => $this->serializeAcceptance($refreshed),
            'auto_created_defect' => $autoCreatedDefect,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeAcceptance(Acceptance $acceptance): array
    {
        return [
            'id' => (int) $acceptance->id,
            'uuid' => (string) $acceptance->uuid,
            'project_id' => (int) $acceptance->project_id,
            'task_id' => $acceptance->task_id !== null ? (int) $acceptance->task_id : null,
            'name' => (string) $acceptance->name,
            'workflow_status' => (string) $acceptance->workflow_status,
            'has_open_defects' => (bool) $acceptance->has_open_defects,
            'is_parent_task' => (bool) $acceptance->is_parent_task,
            'submitted_by' => $acceptance->submitted_by !== null ? (int) $acceptance->submitted_by : null,
            'submitted_at' => $acceptance->submitted_at?->toIso8601String(),
            'supervisor_approved_by' => $acceptance->supervisor_approved_by !== null ? (int) $acceptance->supervisor_approved_by : null,
            'supervisor_approved_at' => $acceptance->supervisor_approved_at?->toIso8601String(),
            'customer_approved_by' => $acceptance->customer_approved_by !== null ? (int) $acceptance->customer_approved_by : null,
            'customer_approved_at' => $acceptance->customer_approved_at?->toIso8601String(),
            'rejected_by' => $acceptance->rejected_by !== null ? (int) $acceptance->rejected_by : null,
            'rejected_at' => $acceptance->rejected_at?->toIso8601String(),
            'rejection_reason' => $acceptance->rejection_reason !== null ? (string) $acceptance->rejection_reason : null,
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
