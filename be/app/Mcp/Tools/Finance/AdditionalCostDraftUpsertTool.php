<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Finance;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuditLogger;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpDryRunSandbox;
use App\Mcp\Support\McpFieldWhitelist;
use App\Models\AdditionalCost;
use App\Models\Project;
use App\Observers\AdditionalCostObserver;
use App\Services\AdditionalCostService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

class AdditionalCostDraftUpsertTool extends Tool
{
    protected string $name = 'additional_cost_draft_upsert';

    protected string $title = 'Tạo hoặc cập nhật chi phí phát sinh nháp (Additional Cost Draft)';

    protected string $description = 'Tạo mới hoặc cập nhật chi phí phát sinh dự án ở trạng thái bắt buộc draft thông qua AdditionalCostService::upsert(). Chặn sửa bản ghi không còn ở trạng thái draft và chặn mọi thông báo từ AdditionalCostObserver khi dry_run=true.';

    /**
     * @var array<int, string>
     */
    private const ALLOWED_FIELDS = [
        'project_id',
        'additional_cost_id',
        'amount',
        'description',
        'defect_id',
        'task_id',
        'attachment_ids',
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
            'additional_cost_id' => $schema->integer()->description('ID chi phí phát sinh cần cập nhật (bỏ trống để tạo mới ở trạng thái draft).')->min(1),
            'amount' => $schema->number()->description('Số tiền phát sinh (>= 0, bắt buộc khi tạo mới).'),
            'description' => $schema->string()->description('Mô tả chi phí phát sinh (bắt buộc khi tạo mới).'),
            'defect_id' => $schema->integer()->description('ID lỗi thi công liên quan (defects.id).')->min(1),
            'task_id' => $schema->integer()->description('ID công việc WBS liên quan (project_tasks.id).')->min(1),
            'attachment_ids' => $schema->array()->items($schema->integer())->description('Danh sách ID tệp đính kèm có sẵn (attachments.id).'),
            'dry_run' => $schema->boolean()->description('Chế độ chạy thử không ghi DB và chặn toàn bộ thông báo (mặc định false).'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        AdditionalCostService $additionalCostService
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:write');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $rules = [
            'project_id' => ['required', 'integer', 'min:1'],
            'additional_cost_id' => ['nullable', 'integer', 'min:1'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:1000'],
            'defect_id' => ['nullable', 'integer', 'min:1', 'exists:defects,id'],
            'task_id' => ['nullable', 'integer', 'min:1', 'exists:project_tasks,id'],
            'attachment_ids' => ['nullable', 'array'],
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

        if (array_key_exists('attachment_ids', $validated) && is_array($validated['attachment_ids'])) {
            try {
                Validator::make(['attachment_ids' => $validated['attachment_ids']], [
                    'attachment_ids' => ['array'],
                    'attachment_ids.*' => ['required', 'integer', 'min:1', 'exists:attachments,id'],
                ])->validate();
            } catch (ValidationException $e) {
                return Response::error($this->formatValidationError($e));
            }
        }

        $projectId = (int) $validated['project_id'];
        $project = Project::find($projectId);

        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        $existingCost = null;
        if (! empty($validated['additional_cost_id'])) {
            $additionalCostId = (int) $validated['additional_cost_id'];
            $existingCost = AdditionalCost::query()
                ->where('project_id', $project->id)
                ->find($additionalCostId);

            if (! $existingCost instanceof AdditionalCost) {
                return Response::error("Không tìm thấy chi phí phát sinh #{$additionalCostId} thuộc dự án #{$project->id}.");
            }
        }

        $isUpdate = $existingCost instanceof AdditionalCost;
        $permission = $isUpdate
            ? Permissions::ADDITIONAL_COST_UPDATE
            : Permissions::ADDITIONAL_COST_CREATE;

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        if ($isUpdate) {
            if ($existingCost->status !== 'draft') {
                return Response::error(
                    "Chỉ có thể chỉnh sửa chi phí phát sinh ở trạng thái nháp (draft). Trạng thái hiện tại của bản ghi #{$existingCost->id} là '{$existingCost->status}'."
                );
            }
        } else {
            if (! array_key_exists('amount', $validated) || $validated['amount'] === null) {
                return Response::error('Tham số amount là bắt buộc khi tạo chi phí phát sinh mới.');
            }
            if (empty($validated['description'])) {
                return Response::error('Tham số description là bắt buộc khi tạo chi phí phát sinh mới.');
            }
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $action = $isUpdate ? 'update' : 'create';
        $oldValues = $isUpdate ? $this->serializeAdditionalCost($existingCost) : null;

        $writeData = $validated;
        unset($writeData['project_id'], $writeData['additional_cost_id'], $writeData['dry_run']);

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($additionalCostService, $project, $writeData, $existingCost, $ctx): array {
                    // Ensure AdditionalCostObserver resolves NullNotificationService inside sandbox.
                    app()->forgetInstance(AdditionalCostObserver::class);
                    $additionalCost = $additionalCostService->upsert($project, $writeData, $existingCost, $ctx->user);

                    return $this->serializeAdditionalCost($additionalCost);
                });

                app()->forgetInstance(AdditionalCostObserver::class);

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'action' => $action,
                    'additional_cost' => $sandboxResult['result'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $additionalCost = $additionalCostService->upsert($project, $writeData, $existingCost, $ctx->user);
            $serialized = $this->serializeAdditionalCost($additionalCost);

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $additionalCost,
                arguments: $request->all(),
                oldValues: $oldValues,
                newValues: $serialized,
                description: sprintf(
                    'MCP %s chi phí phát sinh nháp #%d cho dự án #%d',
                    $isUpdate ? 'cập nhật' : 'tạo',
                    $additionalCost->id,
                    $project->id
                ),
                projectId: (int) $project->id
            );

            return Response::json([
                'dry_run' => false,
                'status' => $isUpdate ? 'updated' : 'created',
                'action' => $action,
                'additional_cost' => $serialized,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể lưu chi phí phát sinh nháp: '.$e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeAdditionalCost(AdditionalCost $cost): array
    {
        return [
            'id' => (int) $cost->id,
            'uuid' => (string) $cost->uuid,
            'project_id' => (int) $cost->project_id,
            'defect_id' => $cost->defect_id !== null ? (int) $cost->defect_id : null,
            'task_id' => $cost->task_id !== null ? (int) $cost->task_id : null,
            'amount' => (float) ($cost->amount ?? 0),
            'description' => (string) $cost->description,
            'status' => (string) $cost->status,
            'proposed_by' => $cost->proposed_by !== null ? (int) $cost->proposed_by : null,
            'created_at' => $cost->created_at?->toIso8601String(),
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
