<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Approvals;

use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\ApprovalPermissionMap;
use App\Mcp\Support\McpAuditLogger;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpDryRunSandbox;
use App\Mcp\Support\McpFieldWhitelist;
use App\Models\Acceptance;
use App\Models\Attendance;
use App\Models\ConstructionLog;
use App\Observers\AdditionalCostObserver;
use App\Observers\CostObserver;
use App\Services\ApprovalActionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Throwable;

#[IsDestructive]
class ApprovalTransitionTool extends Tool
{
    protected string $name = 'approval_transition';

    protected string $title = 'Phê duyệt / Từ chối / Hoàn về nháp hồ sơ (Approval Transition)';

    protected string $description = 'Thực thi phê duyệt (approve), từ chối (reject) hoặc hoàn về nháp (revert) cho toàn bộ 36 loại hồ sơ của ApprovalActionService. Bắt buộc bật MCP_ALLOW_APPROVE=true, token có ability mcp:approve, vượt qua kiểm tra RBAC tường minh theo ApprovalPermissionMap + McpAuthorizer, và truyền confirmed_by_human=true khi dry_run=false. Tự động bắc cầu notes/reason sang request() an toàn trong try/finally và rollback 100% DB + chặn 100% notification khi dry_run=true.';

    public const HUMAN_CONFIRMATION_ERROR = 'Bắt buộc chạy dry_run: true, trình bày kết quả cho người dùng xác nhận và truyền confirmed_by_human: true để thực thi phê duyệt.';

    /**
     * @var array<int, string>
     */
    private const ALLOWED_FIELDS = [
        'type',
        'id',
        'action',
        'notes',
        'reason',
        'dry_run',
        'confirmed_by_human',
    ];

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'type' => $schema->string()
                ->description('Loại phê duyệt trong ApprovalActionService (bắt buộc, 36 loại được ánh xạ tường minh trong ApprovalPermissionMap).')
                ->required(),
            'id' => $schema->integer()
                ->description('ID bản ghi cần chuyển trạng thái phê duyệt (bắt buộc).')
                ->min(1)
                ->required(),
            'action' => $schema->string()
                ->enum(ApprovalPermissionMap::VALID_ACTIONS)
                ->description('Hành động chuyển trạng thái: approve, reject hoặc revert (bắt buộc).')
                ->required(),
            'notes' => $schema->string()
                ->description('Ghi chú phê duyệt (tùy chọn, được bắc cầu sang request(\'notes\')).'),
            'reason' => $schema->string()
                ->description('Lý do từ chối hoặc hoàn duyệt (bắt buộc khi action=reject, được bắc cầu sang request(\'reason\')).'),
            'dry_run' => $schema->boolean()
                ->description('Chế độ chạy thử rollback toàn bộ DB (kể cả inner DB::commit của ApprovalActionService) và chặn 100% thông báo (mặc định false).'),
            'confirmed_by_human' => $schema->boolean()
                ->description('Xác nhận tường minh từ người dùng (bắt buộc true khi dry_run=false).'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox
    ): Response {
        // 1. Enforce MCP_ENABLED, MCP_ALLOW_APPROVE=true, and Sanctum ability `mcp:approve` (403)
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:approve');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $rules = [
            'type' => ['required', 'string', 'max:100'],
            'id' => ['required', 'integer', 'min:1'],
            'action' => ['required', 'string', Rule::in(ApprovalPermissionMap::VALID_ACTIONS)],
            'notes' => ['nullable', 'string', 'max:1000'],
            'reason' => ['nullable', 'string', 'max:1000'],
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

        $type = (string) $validated['type'];
        $id = (int) $validated['id'];
        $action = (string) $validated['action'];
        $notes = isset($validated['notes']) ? (string) $validated['notes'] : null;
        $reason = isset($validated['reason']) ? (string) $validated['reason'] : null;
        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $confirmedByHuman = ($validated['confirmed_by_human'] ?? false) === true;

        if ($action === 'reject' && trim((string) $reason) === '') {
            return Response::error('Tham số reason là bắt buộc khi thực hiện hành động từ chối (reject).');
        }

        // 2. Enforce ApprovalPermissionMap (422 for unknown type or unsupported action — NEVER fallback to allow)
        try {
            $resolved = ApprovalPermissionMap::resolve($type, $action, $id);
        } catch (InvalidArgumentException $e) {
            return Response::error('[422] '.$e->getMessage());
        } catch (ModelNotFoundException $e) {
            return Response::error($e->getMessage());
        }

        // 3. Enforce RBAC permission BEFORE calling ApprovalActionService (403)
        try {
            $authorizer->authorize($ctx, 'mcp:approve', $resolved['permission'], $resolved['project']);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        // 4. Enforce 2-layer human confirmation gate on live execution
        if (! $dryRun && ! $confirmedByHuman) {
            return Response::error(self::HUMAN_CONFIRMATION_ERROR);
        }

        /** @var Model $model */
        $model = $resolved['model'];
        /** @var class-string<Model> $modelClass */
        $modelClass = $resolved['model_class'];
        $projectId = $resolved['project_id'];
        $beforeStatus = $this->extractStatus($model);

        $params = [];
        if ($notes !== null && $notes !== '') {
            $params['notes'] = $notes;
        }

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($ctx, $type, $id, $action, $params, $notes, $reason, $modelClass): array {
                    $this->forgetNotificationDependentInstances();

                    $serviceResult = $this->withRequestBridge($notes, $reason, function () use ($ctx, $type, $id, $action, $params, $reason): array {
                        /** @var ApprovalActionService $service */
                        $service = app()->make(ApprovalActionService::class);

                        return $this->dispatchAction($service, $ctx->user, $type, $id, $action, $params, $reason ?? '');
                    });

                    /** @var Model|null $afterModel */
                    $afterModel = $modelClass::query()->find($id);

                    return [
                        'service_result' => $serviceResult,
                        'after_status' => $afterModel instanceof Model ? $this->extractStatus($afterModel) : null,
                    ];
                });

                $this->forgetNotificationDependentInstances();

                /** @var array{service_result?: array{success?: bool, message?: string}, after_status?: string|null} $preview */
                $preview = is_array($sandboxResult['result']) ? $sandboxResult['result'] : [];
                $serviceResult = $preview['service_result'] ?? ['success' => false, 'message' => 'Thao tác không thành công.'];

                if (! (bool) ($serviceResult['success'] ?? false)) {
                    return Response::error((string) ($serviceResult['message'] ?? 'Thao tác phê duyệt thử không thành công.'));
                }

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'type' => $type,
                    'id' => $id,
                    'action' => $action,
                    'model_class' => $modelClass,
                    'permission_checked' => $resolved['permission'],
                    'project_id' => $projectId,
                    'before_status' => $beforeStatus,
                    'after_status' => $preview['after_status'] ?? null,
                    'message' => (string) ($serviceResult['message'] ?? 'Đã chạy thử thành công.'),
                    'requires_human_confirmation' => true,
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $serviceResult = $this->withRequestBridge($notes, $reason, function () use ($ctx, $type, $id, $action, $params, $reason): array {
                /** @var ApprovalActionService $service */
                $service = app()->make(ApprovalActionService::class);

                return $this->dispatchAction($service, $ctx->user, $type, $id, $action, $params, $reason ?? '');
            });

            if (! (bool) ($serviceResult['success'] ?? false)) {
                return Response::error((string) ($serviceResult['message'] ?? 'Thao tác phê duyệt không thành công.'));
            }

            /** @var Model|null $afterModel */
            $afterModel = $modelClass::query()->find($id);
            $afterStatus = $afterModel instanceof Model ? $this->extractStatus($afterModel) : $this->extractStatus($model);

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $afterModel ?? $model,
                arguments: $request->all(),
                oldValues: [
                    'type' => $type,
                    'id' => $id,
                    'action' => $action,
                    'status' => $beforeStatus,
                ],
                newValues: [
                    'type' => $type,
                    'id' => $id,
                    'action' => $action,
                    'status' => $afterStatus,
                    'notes' => $notes,
                    'reason' => $reason,
                    'confirmed_by_human' => true,
                    'permission_checked' => $resolved['permission'],
                ],
                description: sprintf(
                    'MCP %s hồ sơ %s #%d (%s -> %s)',
                    $action,
                    $type,
                    $id,
                    $beforeStatus ?? 'unknown',
                    $afterStatus ?? 'unknown'
                ),
                projectId: $projectId
            );

            return Response::json([
                'dry_run' => false,
                'status' => $action,
                'type' => $type,
                'id' => $id,
                'action' => $action,
                'model_class' => $modelClass,
                'permission_checked' => $resolved['permission'],
                'project_id' => $projectId,
                'before_status' => $beforeStatus,
                'after_status' => $afterStatus,
                'message' => (string) ($serviceResult['message'] ?? 'Thao tác thành công.'),
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể thực thi chuyển trạng thái phê duyệt: '.$e->getMessage());
        }
    }

    /**
     * Bridge MCP tool `notes` and `reason` parameters into Laravel's global `request()`
     * for ApprovalActionService, restoring original request values in `finally`.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withRequestBridge(?string $notes, ?string $reason, callable $callback): mixed
    {
        $httpRequest = request();
        $previousValues = $httpRequest->only(['notes', 'reason']);
        $hadNotes = $httpRequest->exists('notes');
        $hadReason = $httpRequest->exists('reason');

        $httpRequest->merge([
            'notes' => $notes,
            'reason' => $reason,
        ]);

        try {
            return $callback();
        } finally {
            if ($hadNotes) {
                $httpRequest->merge(['notes' => $previousValues['notes'] ?? null]);
            } else {
                $httpRequest->offsetUnset('notes');
            }

            if ($hadReason) {
                $httpRequest->merge(['reason' => $previousValues['reason'] ?? null]);
            } else {
                $httpRequest->offsetUnset('reason');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function dispatchAction(
        ApprovalActionService $service,
        \App\Models\User $user,
        string $type,
        int $id,
        string $action,
        array $params,
        string $reason
    ): array {
        return match ($action) {
            'approve' => $service->approve($user, $type, $id, $params),
            'reject' => $service->reject($user, $type, $id, $reason),
            'revert' => $service->revert($user, $type, $id),
            default => throw new InvalidArgumentException("Hành động không hợp lệ: '{$action}'.", 422),
        };
    }

    private function extractStatus(Model $model): ?string
    {
        if ($model instanceof Acceptance || $model instanceof Attendance) {
            $status = $model->getAttribute('workflow_status');

            return $status !== null ? (string) $status : null;
        }

        if ($model instanceof ConstructionLog) {
            $status = $model->getAttribute('approval_status');

            return $status !== null ? (string) $status : null;
        }

        $status = $model->getAttribute('status');

        return $status !== null ? (string) $status : null;
    }

    private function forgetNotificationDependentInstances(): void
    {
        app()->forgetInstance(ApprovalActionService::class);
        app()->forgetInstance(CostObserver::class);
        app()->forgetInstance(AdditionalCostObserver::class);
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
