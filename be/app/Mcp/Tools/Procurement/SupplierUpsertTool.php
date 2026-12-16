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
use App\Models\Project;
use App\Models\Supplier;
use App\Models\SupplierContract;
use App\Services\SupplierService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

class SupplierUpsertTool extends Tool
{
    protected string $name = 'supplier_upsert';

    protected string $title = 'Tạo hoặc cập nhật Nhà cung cấp / Hợp đồng NCC';

    protected string $description = 'Tạo mới hoặc cập nhật Nhà cung cấp (action=supplier qua SupplierService::upsert) hoặc Hợp đồng nhà cung cấp ở trạng thái draft (action=contract qua SupplierService::upsertContract). Hỗ trợ dry_run rollback toàn bộ và ghi audit log mcp_audit.';

    /**
     * @var array<int, string>
     */
    private const SUPPLIER_ALLOWED_FIELDS = [
        'action',
        'supplier_id',
        'name',
        'tax_code',
        'address',
        'phone',
        'email',
        'contact_person',
        'bank_name',
        'bank_account_number',
        'dry_run',
    ];

    /**
     * @var array<int, string>
     */
    private const CONTRACT_ALLOWED_FIELDS = [
        'action',
        'contract_id',
        'supplier_id',
        'project_id',
        'contract_number',
        'contract_name',
        'description',
        'contract_date',
        'start_date',
        'end_date',
        'contract_value',
        'advance_payment',
        'payment_method',
        'payment_schedule',
        'terms_and_conditions',
        'dry_run',
    ];

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'action' => $schema->string()->enum(['supplier', 'contract'])->description('Đối tượng thao tác: supplier (mặc định) hoặc contract (hợp đồng nhà cung cấp).'),
            'supplier_id' => $schema->integer()->description('ID nhà cung cấp (tùy chọn khi tạo mới supplier; bắt buộc khi action=contract).')->min(1),
            'name' => $schema->string()->description('Tên nhà cung cấp (bắt buộc khi tạo mới supplier).'),
            'tax_code' => $schema->string()->description('Mã số thuế nhà cung cấp.'),
            'address' => $schema->string()->description('Địa chỉ nhà cung cấp.'),
            'phone' => $schema->string()->description('Số điện thoại liên hệ.'),
            'email' => $schema->string()->description('Email nhà cung cấp.'),
            'contact_person' => $schema->string()->description('Người liên hệ.'),
            'bank_name' => $schema->string()->description('Tên ngân hàng.'),
            'bank_account_number' => $schema->string()->description('Số tài khoản ngân hàng.'),
            'contract_id' => $schema->integer()->description('ID hợp đồng NCC cần cập nhật (chỉ cho phép sửa hợp đồng draft).')->min(1),
            'project_id' => $schema->integer()->description('ID dự án áp dụng hợp đồng (dùng cho action=contract).')->min(1),
            'contract_number' => $schema->string()->description('Số hợp đồng (dùng cho action=contract).'),
            'contract_name' => $schema->string()->description('Tên hợp đồng (bắt buộc khi tạo mới contract).'),
            'description' => $schema->string()->description('Mô tả hợp đồng.'),
            'contract_date' => $schema->string()->description('Ngày ký/lập hợp đồng (YYYY-MM-DD).'),
            'start_date' => $schema->string()->description('Ngày bắt đầu hiệu lực (YYYY-MM-DD).'),
            'end_date' => $schema->string()->description('Ngày kết thúc hiệu lực (YYYY-MM-DD).'),
            'contract_value' => $schema->number()->description('Giá trị hợp đồng (>= 0, bắt buộc khi tạo mới contract).'),
            'advance_payment' => $schema->number()->description('Tạm ứng hợp đồng (>= 0).'),
            'payment_method' => $schema->string()->description('Phương thức thanh toán.'),
            'payment_schedule' => $schema->array()->items($schema->object([]))->description('Lịch thanh toán dạng JSON array.'),
            'terms_and_conditions' => $schema->string()->description('Điều khoản hợp đồng.'),
            'dry_run' => $schema->boolean()->description('Chế độ chạy thử không ghi DB (mặc định false).'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        SupplierService $supplierService
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:write');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $rawInput = $request->all();
        $action = isset($rawInput['action']) && is_string($rawInput['action']) ? $rawInput['action'] : 'supplier';

        if (! in_array($action, ['supplier', 'contract'], true)) {
            return Response::error("Tham số action không hợp lệ: '{$action}'. Chỉ chấp nhận 'supplier' hoặc 'contract'.");
        }

        if ($action === 'contract') {
            return $this->handleContract($rawInput, $ctx, $authorizer, $sandbox, $supplierService);
        }

        return $this->handleSupplier($rawInput, $ctx, $authorizer, $sandbox, $supplierService);
    }

    /**
     * @param  array<string, mixed>  $rawInput
     */
    private function handleSupplier(
        array $rawInput,
        McpContext $ctx,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        SupplierService $supplierService
    ): Response {
        $isUpdate = ! empty($rawInput['supplier_id']);

        $rules = [
            'action' => ['nullable', 'string', 'in:supplier'],
            'supplier_id' => ['nullable', 'integer', 'min:1'],
            'name' => $isUpdate ? ['sometimes', 'required', 'string', 'max:255'] : ['required', 'string', 'max:255'],
            'tax_code' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'bank_account_number' => ['nullable', 'string', 'max:50'],
            'dry_run' => ['sometimes', 'boolean'],
        ];

        try {
            $validated = McpFieldWhitelist::validateAndFilter(
                $rawInput,
                $rules,
                self::SUPPLIER_ALLOWED_FIELDS,
                rejectDisallowed: true
            );
        } catch (ValidationException $e) {
            return Response::error($this->formatValidationError($e));
        }

        $existingSupplier = null;
        if (! empty($validated['supplier_id'])) {
            $supplierId = (int) $validated['supplier_id'];
            $existingSupplier = Supplier::query()->find($supplierId);

            if (! $existingSupplier instanceof Supplier) {
                return Response::error("Không tìm thấy nhà cung cấp #{$supplierId}.");
            }
        }

        $permission = $existingSupplier instanceof Supplier
            ? Permissions::SUPPLIER_UPDATE
            : Permissions::SUPPLIER_CREATE;

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $writeData = $validated;
        unset($writeData['action'], $writeData['supplier_id'], $writeData['dry_run']);

        $oldValues = $existingSupplier instanceof Supplier ? $this->serializeSupplier($existingSupplier) : null;

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($supplierService, $writeData, $existingSupplier, $ctx): array {
                    $supplier = $supplierService->upsert($writeData, $existingSupplier, $ctx->user);

                    return $this->serializeSupplier($supplier);
                });

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'action' => 'supplier',
                    'operation' => $existingSupplier instanceof Supplier ? 'update' : 'create',
                    'supplier' => $sandboxResult['result'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $supplier = $supplierService->upsert($writeData, $existingSupplier, $ctx->user);
            $serialized = $this->serializeSupplier($supplier);

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $supplier,
                arguments: $rawInput,
                oldValues: $oldValues,
                newValues: $serialized,
                description: ($existingSupplier instanceof Supplier ? 'MCP cập nhật' : 'MCP tạo')
                    ." nhà cung cấp #{$supplier->id} ({$supplier->name})"
            );

            return Response::json([
                'dry_run' => false,
                'status' => $existingSupplier instanceof Supplier ? 'updated' : 'created',
                'action' => 'supplier',
                'operation' => $existingSupplier instanceof Supplier ? 'update' : 'create',
                'supplier' => $serialized,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể lưu nhà cung cấp: '.$e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $rawInput
     */
    private function handleContract(
        array $rawInput,
        McpContext $ctx,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        SupplierService $supplierService
    ): Response {
        $isUpdate = ! empty($rawInput['contract_id']);

        $rules = [
            'action' => ['required', 'string', 'in:contract'],
            'contract_id' => ['nullable', 'integer', 'min:1'],
            'supplier_id' => $isUpdate
                ? ['sometimes', 'required', 'integer', 'min:1', 'exists:suppliers,id']
                : ['required', 'integer', 'min:1', 'exists:suppliers,id'],
            'project_id' => ['nullable', 'integer', 'min:1', 'exists:projects,id'],
            'contract_number' => ['nullable', 'string', 'max:100'],
            'contract_name' => $isUpdate
                ? ['sometimes', 'required', 'string', 'max:255']
                : ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'contract_date' => ['nullable', 'date'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'contract_value' => $isUpdate
                ? ['sometimes', 'required', 'numeric', 'min:0']
                : ['required', 'numeric', 'min:0'],
            'advance_payment' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'string', 'max:100'],
            'payment_schedule' => ['nullable', 'array'],
            'terms_and_conditions' => ['nullable', 'string'],
            'dry_run' => ['sometimes', 'boolean'],
        ];

        try {
            $validated = McpFieldWhitelist::validateAndFilter(
                $rawInput,
                $rules,
                self::CONTRACT_ALLOWED_FIELDS,
                rejectDisallowed: true
            );
        } catch (ValidationException $e) {
            return Response::error($this->formatValidationError($e));
        }

        $existingContract = null;
        if (! empty($validated['contract_id'])) {
            $contractId = (int) $validated['contract_id'];
            $existingContract = SupplierContract::query()->find($contractId);

            if (! $existingContract instanceof SupplierContract) {
                return Response::error("Không tìm thấy hợp đồng nhà cung cấp #{$contractId}.");
            }

            if ($existingContract->status !== 'draft') {
                return Response::error("Chỉ có thể chỉnh sửa hợp đồng nhà cung cấp ở trạng thái 'draft' (hiện tại: '{$existingContract->status}').");
            }
        }

        $projectId = array_key_exists('project_id', $validated) && $validated['project_id'] !== null
            ? (int) $validated['project_id']
            : ($existingContract instanceof SupplierContract && $existingContract->project_id !== null ? (int) $existingContract->project_id : null);

        $project = $projectId !== null ? Project::query()->find($projectId) : null;

        $permission = $existingContract instanceof SupplierContract
            ? Permissions::SUPPLIER_CONTRACT_UPDATE
            : Permissions::SUPPLIER_CONTRACT_CREATE;

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $writeData = $validated;
        unset($writeData['action'], $writeData['contract_id'], $writeData['dry_run']);

        // Enforce draft-first status on supplier contracts.
        $writeData['status'] = 'draft';

        $oldValues = $existingContract instanceof SupplierContract ? $this->serializeContract($existingContract) : null;

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($supplierService, $writeData, $existingContract, $ctx): array {
                    $contract = $supplierService->upsertContract($writeData, $existingContract, $ctx->user);

                    return $this->serializeContract($contract);
                });

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'action' => 'contract',
                    'operation' => $existingContract instanceof SupplierContract ? 'update' : 'create',
                    'contract' => $sandboxResult['result'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $contract = $supplierService->upsertContract($writeData, $existingContract, $ctx->user);
            $serialized = $this->serializeContract($contract);

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $contract,
                arguments: $rawInput,
                oldValues: $oldValues,
                newValues: $serialized,
                description: ($existingContract instanceof SupplierContract ? 'MCP cập nhật' : 'MCP tạo')
                    ." hợp đồng nhà cung cấp nháp #{$contract->id} ({$contract->contract_name})",
                projectId: $contract->project_id !== null ? (int) $contract->project_id : null
            );

            return Response::json([
                'dry_run' => false,
                'status' => $existingContract instanceof SupplierContract ? 'updated' : 'created',
                'action' => 'contract',
                'operation' => $existingContract instanceof SupplierContract ? 'update' : 'create',
                'contract' => $serialized,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể lưu hợp đồng nhà cung cấp: '.$e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeSupplier(Supplier $supplier): array
    {
        return [
            'id' => (int) $supplier->id,
            'uuid' => (string) $supplier->uuid,
            'code' => $supplier->code,
            'name' => (string) $supplier->name,
            'tax_code' => $supplier->tax_code,
            'address' => $supplier->address,
            'phone' => $supplier->phone,
            'email' => $supplier->email,
            'contact_person' => $supplier->contact_person,
            'bank_name' => $supplier->bank_name,
            'status' => $supplier->status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeContract(SupplierContract $contract): array
    {
        return [
            'id' => (int) $contract->id,
            'uuid' => (string) $contract->uuid,
            'supplier_id' => (int) $contract->supplier_id,
            'supplier_name' => $contract->supplier?->name,
            'project_id' => $contract->project_id !== null ? (int) $contract->project_id : null,
            'contract_number' => $contract->contract_number,
            'contract_name' => (string) $contract->contract_name,
            'contract_date' => $contract->contract_date?->toDateString(),
            'start_date' => $contract->start_date?->toDateString(),
            'end_date' => $contract->end_date?->toDateString(),
            'contract_value' => (float) $contract->contract_value,
            'advance_payment' => (float) ($contract->advance_payment ?? 0),
            'payment_method' => $contract->payment_method,
            'status' => (string) $contract->status,
            'created_by' => $contract->created_by !== null ? (int) $contract->created_by : null,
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
