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
use App\Models\Project;
use App\Models\ProjectPayment;
use App\Services\FinancialService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

class ProjectPaymentDraftUpsertTool extends Tool
{
    protected string $name = 'project_payment_draft_upsert';

    protected string $title = 'Tạo hoặc cập nhật đợt thanh toán dự án nháp (Project Payment Draft)';

    protected string $description = 'Tạo mới hoặc cập nhật đợt thanh toán khách hàng ở trạng thái bắt buộc draft thông qua FinancialService::upsertProjectPayment(). Chặn sửa đợt thanh toán không còn ở trạng thái draft và chặn 100% thông báo / SendNotificationJob / NotificationSent khi dry_run=true.';

    /**
     * @var array<int, string>
     */
    private const ALLOWED_FIELDS = [
        'project_id',
        'payment_id',
        'contract_id',
        'payment_number',
        'amount',
        'due_date',
        'notes',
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
            'payment_id' => $schema->integer()->description('ID đợt thanh toán cần cập nhật (bỏ trống để tạo mới ở trạng thái draft).')->min(1),
            'contract_id' => $schema->integer()->description('ID hợp đồng liên kết (contracts.id).')->min(1),
            'payment_number' => $schema->string()->description('Số/mã đợt thanh toán (tự động sinh nếu bỏ trống).'),
            'amount' => $schema->number()->description('Số tiền đợt thanh toán (>= 0, bắt buộc khi tạo mới).'),
            'due_date' => $schema->string()->description('Ngày đến hạn thanh toán (YYYY-MM-DD, bắt buộc khi tạo mới).'),
            'notes' => $schema->string()->description('Ghi chú đợt thanh toán.'),
            'attachment_ids' => $schema->array()->items($schema->integer())->description('Danh sách ID tệp đính kèm có sẵn (attachments.id).'),
            'dry_run' => $schema->boolean()->description('Chế độ chạy thử không ghi DB và chặn toàn bộ thông báo/job (mặc định false).'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        FinancialService $financialService
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:write');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $rules = [
            'project_id' => ['required', 'integer', 'min:1'],
            'payment_id' => ['nullable', 'integer', 'min:1'],
            'contract_id' => ['nullable', 'integer', 'min:1', 'exists:contracts,id'],
            'payment_number' => ['nullable', 'string', 'max:50'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'due_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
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

        $existingPayment = null;
        if (! empty($validated['payment_id'])) {
            $paymentId = (int) $validated['payment_id'];
            $existingPayment = ProjectPayment::query()
                ->where('project_id', $project->id)
                ->find($paymentId);

            if (! $existingPayment instanceof ProjectPayment) {
                return Response::error("Không tìm thấy đợt thanh toán #{$paymentId} thuộc dự án #{$project->id}.");
            }
        }

        $isUpdate = $existingPayment instanceof ProjectPayment;
        $permission = $isUpdate
            ? Permissions::PAYMENT_UPDATE
            : Permissions::PAYMENT_CREATE;

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        if ($isUpdate) {
            if ($existingPayment->status !== 'draft') {
                return Response::error(
                    "Chỉ có thể chỉnh sửa đợt thanh toán ở trạng thái nháp (draft). Trạng thái hiện tại của đợt thanh toán #{$existingPayment->id} là '{$existingPayment->status}'."
                );
            }
        } else {
            if (! array_key_exists('amount', $validated) || $validated['amount'] === null) {
                return Response::error('Tham số amount là bắt buộc khi tạo đợt thanh toán mới.');
            }
            if (empty($validated['due_date'])) {
                return Response::error('Tham số due_date là bắt buộc khi tạo đợt thanh toán mới.');
            }
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $action = $isUpdate ? 'update' : 'create';
        $oldValues = $isUpdate ? $this->serializePayment($existingPayment) : null;

        $writeData = $validated;
        unset($writeData['payment_id'], $writeData['dry_run']);
        $writeData['project_id'] = $project->id;

        // Strictly enforce draft-first — never allow status escalation.
        $writeData['status'] = 'draft';

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($financialService, $writeData, $existingPayment, $ctx): array {
                    $payment = $financialService->upsertProjectPayment($writeData, $existingPayment, $ctx->user);

                    return $this->serializePayment($payment);
                });

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'action' => $action,
                    'payment' => $sandboxResult['result'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'suppressed_events' => $sandboxResult['suppressed_events'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $payment = $financialService->upsertProjectPayment($writeData, $existingPayment, $ctx->user);
            $serialized = $this->serializePayment($payment);

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $payment,
                arguments: $request->all(),
                oldValues: $oldValues,
                newValues: $serialized,
                description: sprintf(
                    'MCP %s đợt thanh toán nháp #%d (%s) cho dự án #%d',
                    $isUpdate ? 'cập nhật' : 'tạo',
                    $payment->id,
                    (string) ($payment->payment_number ?? $payment->id),
                    $project->id
                ),
                projectId: (int) $project->id
            );

            return Response::json([
                'dry_run' => false,
                'status' => $isUpdate ? 'updated' : 'created',
                'action' => $action,
                'payment' => $serialized,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể lưu đợt thanh toán nháp: '.$e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializePayment(ProjectPayment $payment): array
    {
        return [
            'id' => (int) $payment->id,
            'uuid' => (string) $payment->uuid,
            'project_id' => (int) $payment->project_id,
            'contract_id' => $payment->contract_id !== null ? (int) $payment->contract_id : null,
            'payment_number' => $payment->payment_number !== null ? (string) $payment->payment_number : null,
            'amount' => (float) ($payment->amount ?? 0),
            'due_date' => $payment->due_date?->toDateString(),
            'notes' => $payment->notes,
            'status' => (string) $payment->status,
            'created_at' => $payment->created_at?->toIso8601String(),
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
