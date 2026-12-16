<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Procurement;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuditLogger;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpDryRunSandbox;
use App\Mcp\Support\McpFieldWhitelist;
use App\Models\Cost;
use App\Models\Project;
use App\Models\Subcontractor;
use App\Models\SubcontractorPayment;
use App\Services\FinancialService;
use App\Services\SubcontractorService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

class SubcontractorPaymentDraftTool extends Tool
{
    protected string $name = 'subcontractor_payment_draft';

    protected string $title = 'Tạo/cập nhật Nhà thầu phụ hoặc Phiếu chi thầu phụ nháp';

    protected string $description = 'Tạo hoặc cập nhật phiếu chi thầu phụ ở trạng thái draft (action=payment mặc định qua FinancialService::upsertSubPayment, kiểm tra chặt amount <= remaining) hoặc hồ sơ nhà thầu phụ dự án (action=subcontractor qua SubcontractorService::upsert). Hỗ trợ dry_run rollback toàn bộ và ghi audit log mcp_audit.';

    /**
     * @var array<int, string>
     */
    private const PAYMENT_ALLOWED_FIELDS = [
        'action',
        'payment_id',
        'project_id',
        'subcontractor_id',
        'budget_item_id',
        'payment_stage',
        'amount',
        'accepted_volume',
        'payment_date',
        'payment_method',
        'reference_number',
        'description',
        'dry_run',
    ];

    /**
     * @var array<int, string>
     */
    private const SUBCONTRACTOR_ALLOWED_FIELDS = [
        'action',
        'subcontractor_id',
        'project_id',
        'global_subcontractor_id',
        'name',
        'category',
        'bank_name',
        'bank_account_number',
        'bank_account_name',
        'total_quote',
        'advance_payment',
        'progress_start_date',
        'progress_end_date',
        'progress_status',
        'payment_schedule',
        'dry_run',
    ];

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'action' => $schema->string()->enum(['payment', 'subcontractor'])->description('Đối tượng thao tác: payment (mặc định, phiếu chi thầu phụ nháp) hoặc subcontractor (nhà thầu phụ dự án).'),
            'payment_id' => $schema->integer()->description('ID phiếu chi thầu phụ cần cập nhật (chỉ sửa khi đang ở trạng thái draft).')->min(1),
            'project_id' => $schema->integer()->description('ID dự án (projects.id).')->min(1),
            'subcontractor_id' => $schema->integer()->description('ID nhà thầu phụ dự án (subcontractors.id; bắt buộc khi action=payment, tùy chọn khi cập nhật action=subcontractor).')->min(1),
            'budget_item_id' => $schema->integer()->description('ID hạng mục ngân sách (budget_items.id, tùy chọn).')->min(1),
            'payment_stage' => $schema->string()->description('Đợt thanh toán (ví dụ: Đợt 1, Tạm ứng).'),
            'amount' => $schema->number()->description('Số tiền thanh toán (> 0 và <= số tiền còn lại của nhà thầu phụ; bắt buộc khi action=payment).'),
            'accepted_volume' => $schema->number()->description('Khối lượng nghiệm thu (>= 0, tùy chọn).'),
            'payment_date' => $schema->string()->description('Ngày thanh toán dự kiến (YYYY-MM-DD).'),
            'payment_method' => $schema->string()->enum(['cash', 'bank_transfer', 'check', 'other'])->description('Phương thức thanh toán: cash, bank_transfer, check, other.'),
            'reference_number' => $schema->string()->description('Số chứng từ / mã tham chiếu.'),
            'description' => $schema->string()->description('Diễn giải phiếu chi.'),
            'global_subcontractor_id' => $schema->integer()->description('ID nhà thầu phụ toàn hệ thống (dùng cho action=subcontractor).')->min(1),
            'name' => $schema->string()->description('Tên nhà thầu phụ (dùng cho action=subcontractor).'),
            'category' => $schema->string()->description('Hạng mục thi công của nhà thầu phụ.'),
            'bank_name' => $schema->string()->description('Tên ngân hàng.'),
            'bank_account_number' => $schema->string()->description('Số tài khoản ngân hàng.'),
            'bank_account_name' => $schema->string()->description('Chủ tài khoản ngân hàng.'),
            'total_quote' => $schema->number()->description('Tổng giá trị hợp đồng/báo giá (>= 0, dùng cho action=subcontractor).'),
            'advance_payment' => $schema->number()->description('Tiền tạm ứng (>= 0, dùng cho action=subcontractor).'),
            'progress_start_date' => $schema->string()->description('Ngày bắt đầu thi công (YYYY-MM-DD).'),
            'progress_end_date' => $schema->string()->description('Ngày kết thúc thi công (YYYY-MM-DD).'),
            'progress_status' => $schema->string()->description('Trạng thái tiến độ thi công.'),
            'payment_schedule' => $schema->array()->items($schema->object([]))->description('Lịch thanh toán dạng JSON array.'),
            'dry_run' => $schema->boolean()->description('Chế độ chạy thử không ghi DB (mặc định false).'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        FinancialService $financialService,
        SubcontractorService $subcontractorService
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:write');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $rawInput = $request->all();
        $action = isset($rawInput['action']) && is_string($rawInput['action']) ? $rawInput['action'] : 'payment';

        if (! in_array($action, ['payment', 'subcontractor'], true)) {
            return Response::error("Tham số action không hợp lệ: '{$action}'. Chỉ chấp nhận 'payment' hoặc 'subcontractor'.");
        }

        if ($action === 'subcontractor') {
            return $this->handleSubcontractor($rawInput, $ctx, $authorizer, $sandbox, $subcontractorService);
        }

        return $this->handlePayment($rawInput, $ctx, $authorizer, $sandbox, $financialService);
    }

    /**
     * @param  array<string, mixed>  $rawInput
     */
    private function handlePayment(
        array $rawInput,
        McpContext $ctx,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        FinancialService $financialService
    ): Response {
        $isUpdate = ! empty($rawInput['payment_id']);

        $rules = [
            'action' => ['nullable', 'string', 'in:payment'],
            'payment_id' => ['nullable', 'integer', 'min:1'],
            'project_id' => ['nullable', 'integer', 'min:1', 'exists:projects,id'],
            'subcontractor_id' => $isUpdate
                ? ['sometimes', 'required', 'integer', 'min:1', 'exists:subcontractors,id']
                : ['required', 'integer', 'min:1', 'exists:subcontractors,id'],
            'budget_item_id' => ['nullable', 'integer', 'min:1', 'exists:budget_items,id'],
            'payment_stage' => ['nullable', 'string', 'max:255'],
            'amount' => $isUpdate
                ? ['sometimes', 'required', 'numeric', 'gt:0']
                : ['required', 'numeric', 'gt:0'],
            'accepted_volume' => ['nullable', 'numeric', 'min:0'],
            'payment_date' => ['nullable', 'date'],
            'payment_method' => ['nullable', 'string', 'in:cash,bank_transfer,check,other'],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string'],
            'dry_run' => ['sometimes', 'boolean'],
        ];

        try {
            $validated = McpFieldWhitelist::validateAndFilter(
                $rawInput,
                $rules,
                self::PAYMENT_ALLOWED_FIELDS,
                rejectDisallowed: true
            );
        } catch (ValidationException $e) {
            return Response::error($this->formatValidationError($e));
        }

        $existingPayment = null;
        if (! empty($validated['payment_id'])) {
            $paymentId = (int) $validated['payment_id'];
            $existingPayment = SubcontractorPayment::query()->find($paymentId);

            if (! $existingPayment instanceof SubcontractorPayment) {
                return Response::error("Không tìm thấy phiếu chi thầu phụ #{$paymentId}.");
            }

            if ($existingPayment->status !== 'draft') {
                return Response::error("Chỉ có thể chỉnh sửa phiếu chi thầu phụ ở trạng thái 'draft' (hiện tại: '{$existingPayment->status}').");
            }
        }

        $subcontractorId = isset($validated['subcontractor_id'])
            ? (int) $validated['subcontractor_id']
            : ($existingPayment instanceof SubcontractorPayment ? (int) $existingPayment->subcontractor_id : 0);

        $subcontractor = Subcontractor::query()->find($subcontractorId);
        if (! $subcontractor instanceof Subcontractor) {
            return Response::error("Không tìm thấy nhà thầu phụ #{$subcontractorId}.");
        }

        $projectId = array_key_exists('project_id', $validated) && $validated['project_id'] !== null
            ? (int) $validated['project_id']
            : (int) $subcontractor->project_id;

        if ($projectId !== (int) $subcontractor->project_id) {
            return Response::error("Nhà thầu phụ #{$subcontractor->id} không thuộc dự án #{$projectId}.");
        }

        $project = Project::query()->find($projectId);
        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        $permission = $existingPayment instanceof SubcontractorPayment
            ? Permissions::SUBCONTRACTOR_PAYMENT_UPDATE
            : Permissions::SUBCONTRACTOR_PAYMENT_CREATE;

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        // Strict remaining balance validation before executing service
        $requestedAmount = array_key_exists('amount', $validated)
            ? (float) $validated['amount']
            : ($existingPayment instanceof SubcontractorPayment ? (float) $existingPayment->amount : 0.0);

        $pendingPaymentsTotal = (float) $subcontractor->payments()
            ->whereNotIn('status', ['rejected', 'cancelled', 'paid'])
            ->when($existingPayment instanceof SubcontractorPayment, fn ($q) => $q->where('id', '!=', $existingPayment->id))
            ->sum('amount');

        $remaining = (float) $subcontractor->total_quote - (float) $subcontractor->total_paid - $pendingPaymentsTotal;

        if ($requestedAmount > $remaining) {
            return Response::error(
                sprintf(
                    'Lỗi validation: Số tiền thanh toán (%s) vượt quá số tiền còn lại có thể chi cho nhà thầu phụ #%d (%s).',
                    number_format($requestedAmount, 0, '.', ','),
                    $subcontractor->id,
                    number_format(max(0.0, $remaining), 0, '.', ',')
                )
            );
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);

        $writeData = $validated;
        unset($writeData['action'], $writeData['payment_id'], $writeData['dry_run']);
        $writeData['subcontractor_id'] = (int) $subcontractor->id;
        $writeData['project_id'] = $projectId;
        $writeData['amount'] = $requestedAmount;
        // Enforce draft-first status
        $writeData['status'] = 'draft';

        $oldValues = $existingPayment instanceof SubcontractorPayment ? $this->serializePayment($existingPayment) : null;

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($financialService, $writeData, $existingPayment, $ctx): array {
                    $payment = $financialService->upsertSubPayment($writeData, $existingPayment, $ctx->user);
                    $linkedCost = Cost::query()->where('subcontractor_payment_id', $payment->id)->first();

                    return [
                        'payment' => $this->serializePayment($payment),
                        'linked_cost' => $linkedCost instanceof Cost ? $this->serializeLinkedCost($linkedCost) : null,
                    ];
                });

                /** @var array{payment: array<string, mixed>, linked_cost: array<string, mixed>|null} $preview */
                $preview = $sandboxResult['result'];

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'action' => 'payment',
                    'operation' => $existingPayment instanceof SubcontractorPayment ? 'update' : 'create',
                    'remaining_before' => max(0.0, $remaining),
                    'remaining_after' => max(0.0, $remaining - $requestedAmount),
                    'payment' => $preview['payment'],
                    'linked_cost' => $preview['linked_cost'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $payment = $financialService->upsertSubPayment($writeData, $existingPayment, $ctx->user);
            $linkedCost = Cost::query()->where('subcontractor_payment_id', $payment->id)->first();

            $serializedPayment = $this->serializePayment($payment);
            $serializedCost = $linkedCost instanceof Cost ? $this->serializeLinkedCost($linkedCost) : null;

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $payment,
                arguments: $rawInput,
                oldValues: $oldValues,
                newValues: [
                    'payment' => $serializedPayment,
                    'linked_cost' => $serializedCost,
                ],
                description: ($existingPayment instanceof SubcontractorPayment ? 'MCP cập nhật' : 'MCP tạo')
                    ." phiếu chi thầu phụ nháp #{$payment->id} ({$payment->payment_number})",
                projectId: $projectId
            );

            return Response::json([
                'dry_run' => false,
                'status' => $existingPayment instanceof SubcontractorPayment ? 'updated' : 'created',
                'action' => 'payment',
                'operation' => $existingPayment instanceof SubcontractorPayment ? 'update' : 'create',
                'remaining_before' => max(0.0, $remaining),
                'remaining_after' => max(0.0, $remaining - $requestedAmount),
                'payment' => $serializedPayment,
                'linked_cost' => $serializedCost,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể lưu phiếu chi thầu phụ nháp: '.$e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $rawInput
     */
    private function handleSubcontractor(
        array $rawInput,
        McpContext $ctx,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        SubcontractorService $subcontractorService
    ): Response {
        $isUpdate = ! empty($rawInput['subcontractor_id']);

        $rules = [
            'action' => ['required', 'string', 'in:subcontractor'],
            'subcontractor_id' => ['nullable', 'integer', 'min:1'],
            'project_id' => $isUpdate
                ? ['sometimes', 'required', 'integer', 'min:1', 'exists:projects,id']
                : ['required', 'integer', 'min:1', 'exists:projects,id'],
            'global_subcontractor_id' => ['nullable', 'integer', 'min:1', 'exists:global_subcontractors,id'],
            'name' => $isUpdate
                ? ['sometimes', 'required', 'string', 'max:255']
                : ['required', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'bank_account_number' => ['nullable', 'string', 'max:50'],
            'bank_account_name' => ['nullable', 'string', 'max:255'],
            'total_quote' => ['nullable', 'numeric', 'min:0'],
            'advance_payment' => ['nullable', 'numeric', 'min:0'],
            'progress_start_date' => ['nullable', 'date'],
            'progress_end_date' => ['nullable', 'date', 'after_or_equal:progress_start_date'],
            'progress_status' => ['nullable', 'string', 'max:50'],
            'payment_schedule' => ['nullable', 'array'],
            'dry_run' => ['sometimes', 'boolean'],
        ];

        try {
            $validated = McpFieldWhitelist::validateAndFilter(
                $rawInput,
                $rules,
                self::SUBCONTRACTOR_ALLOWED_FIELDS,
                rejectDisallowed: true
            );
        } catch (ValidationException $e) {
            return Response::error($this->formatValidationError($e));
        }

        $existingSubcontractor = null;
        if (! empty($validated['subcontractor_id'])) {
            $subId = (int) $validated['subcontractor_id'];
            $existingSubcontractor = Subcontractor::query()->find($subId);

            if (! $existingSubcontractor instanceof Subcontractor) {
                return Response::error("Không tìm thấy nhà thầu phụ #{$subId}.");
            }
        }

        $projectId = array_key_exists('project_id', $validated) && $validated['project_id'] !== null
            ? (int) $validated['project_id']
            : ($existingSubcontractor instanceof Subcontractor ? (int) $existingSubcontractor->project_id : 0);

        $project = Project::query()->find($projectId);
        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        $permission = $existingSubcontractor instanceof Subcontractor
            ? Permissions::SUBCONTRACTOR_UPDATE
            : Permissions::SUBCONTRACTOR_CREATE;

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $writeData = $validated;
        unset($writeData['action'], $writeData['subcontractor_id'], $writeData['dry_run']);
        $writeData['project_id'] = $projectId;

        $oldValues = $existingSubcontractor instanceof Subcontractor ? $this->serializeSubcontractor($existingSubcontractor) : null;

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($subcontractorService, $writeData, $existingSubcontractor, $ctx): array {
                    $sub = $subcontractorService->upsert($writeData, $existingSubcontractor, $ctx->user);

                    return $this->serializeSubcontractor($sub);
                });

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'action' => 'subcontractor',
                    'operation' => $existingSubcontractor instanceof Subcontractor ? 'update' : 'create',
                    'subcontractor' => $sandboxResult['result'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $sub = $subcontractorService->upsert($writeData, $existingSubcontractor, $ctx->user);
            $serialized = $this->serializeSubcontractor($sub);

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $sub,
                arguments: $rawInput,
                oldValues: $oldValues,
                newValues: $serialized,
                description: ($existingSubcontractor instanceof Subcontractor ? 'MCP cập nhật' : 'MCP tạo')
                    ." nhà thầu phụ #{$sub->id} ({$sub->name}) thuộc dự án #{$projectId}",
                projectId: $projectId
            );

            return Response::json([
                'dry_run' => false,
                'status' => $existingSubcontractor instanceof Subcontractor ? 'updated' : 'created',
                'action' => 'subcontractor',
                'operation' => $existingSubcontractor instanceof Subcontractor ? 'update' : 'create',
                'subcontractor' => $serialized,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể lưu nhà thầu phụ: '.$e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializePayment(SubcontractorPayment $payment): array
    {
        return [
            'id' => (int) $payment->id,
            'uuid' => (string) $payment->uuid,
            'payment_number' => (string) $payment->payment_number,
            'project_id' => (int) $payment->project_id,
            'subcontractor_id' => (int) $payment->subcontractor_id,
            'subcontractor_name' => $payment->subcontractor?->name,
            'budget_item_id' => $payment->budget_item_id !== null ? (int) $payment->budget_item_id : null,
            'payment_stage' => $payment->payment_stage,
            'amount' => (float) $payment->amount,
            'accepted_volume' => $payment->accepted_volume !== null ? (float) $payment->accepted_volume : null,
            'payment_date' => $payment->payment_date?->toDateString(),
            'payment_method' => $payment->payment_method,
            'reference_number' => $payment->reference_number,
            'description' => $payment->description,
            'status' => (string) $payment->status,
            'created_by' => $payment->created_by !== null ? (int) $payment->created_by : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeSubcontractor(Subcontractor $sub): array
    {
        return [
            'id' => (int) $sub->id,
            'uuid' => (string) $sub->uuid,
            'project_id' => (int) $sub->project_id,
            'global_subcontractor_id' => $sub->global_subcontractor_id !== null ? (int) $sub->global_subcontractor_id : null,
            'name' => (string) $sub->name,
            'category' => $sub->category,
            'total_quote' => (float) ($sub->total_quote ?? 0),
            'advance_payment' => (float) ($sub->advance_payment ?? 0),
            'total_paid' => (float) ($sub->total_paid ?? 0),
            'remaining_amount' => (float) $sub->remaining_amount,
            'progress_status' => $sub->progress_status,
            'payment_status' => $sub->payment_status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeLinkedCost(Cost $cost): array
    {
        return [
            'id' => (int) $cost->id,
            'project_id' => $cost->project_id !== null ? (int) $cost->project_id : null,
            'subcontractor_payment_id' => $cost->subcontractor_payment_id !== null ? (int) $cost->subcontractor_payment_id : null,
            'name' => (string) $cost->name,
            'amount' => (float) $cost->amount,
            'status' => (string) $cost->status,
            'cost_date' => $cost->cost_date?->toDateString(),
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
