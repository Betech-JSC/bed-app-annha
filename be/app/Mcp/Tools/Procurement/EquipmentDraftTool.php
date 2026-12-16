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
use App\Models\Equipment;
use App\Models\EquipmentAllocation;
use App\Models\EquipmentPurchase;
use App\Models\EquipmentPurchaseItem;
use App\Models\EquipmentRental;
use App\Models\Project;
use App\Services\EquipmentService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

class EquipmentDraftTool extends Tool
{
    protected string $name = 'equipment_allocation_draft';

    protected string $title = 'Tạo/cập nhật Thiết bị, Điều động, Thuê hoặc Mua thiết bị (Draft)';

    protected string $description = 'Tạo hoặc cập nhật Hồ sơ thiết bị (action=equipment), Điều động thiết bị (action=allocation mặc định), Phiếu thuê thiết bị nháp (action=rental), hoặc Phiếu mua thiết bị nháp (action=purchase) qua EquipmentService. Bắt buộc draft-first, hỗ trợ dry_run rollback toàn bộ, tuyệt đối không gọi revertPurchaseToDraft hay forceDelete.';

    /**
     * @var array<int, string>
     */
    private const EQUIPMENT_ALLOWED_FIELDS = [
        'action',
        'equipment_id',
        'global_equipment_id',
        'project_id',
        'name',
        'code',
        'category',
        'type',
        'brand',
        'model',
        'serial_number',
        'quantity',
        'purchase_price',
        'purchase_date',
        'unit',
        'useful_life_months',
        'depreciation_method',
        'residual_value',
        'rental_rate_per_day',
        'notes',
        'dry_run',
    ];

    /**
     * @var array<int, string>
     */
    private const ALLOCATION_ALLOWED_FIELDS = [
        'action',
        'allocation_id',
        'equipment_id',
        'project_id',
        'allocation_type',
        'quantity',
        'allocated_to',
        'manager_id',
        'handover_date',
        'return_date',
        'start_date',
        'end_date',
        'daily_rate',
        'rental_fee',
        'billing_start_date',
        'billing_end_date',
        'notes',
        'dry_run',
    ];

    /**
     * @var array<int, string>
     */
    private const RENTAL_ALLOWED_FIELDS = [
        'action',
        'rental_id',
        'project_id',
        'equipment_id',
        'equipment_name',
        'quantity',
        'unit_price',
        'supplier_id',
        'rental_start_date',
        'rental_end_date',
        'total_cost',
        'notes',
        'dry_run',
    ];

    /**
     * @var array<int, string>
     */
    private const PURCHASE_ALLOWED_FIELDS = [
        'action',
        'purchase_id',
        'project_id',
        'supplier_id',
        'purchase_date',
        'total_amount',
        'expense_category',
        'notes',
        'items',
        'dry_run',
    ];

    /**
     * @var array<int, string>
     */
    private const PURCHASE_ITEM_ALLOWED_FIELDS = [
        'name',
        'code',
        'quantity',
        'unit_price',
    ];

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'action' => $schema->string()->enum(['equipment', 'allocation', 'rental', 'purchase'])->description('Loại nghiệp vụ: allocation (mặc định), equipment, rental, purchase.'),
            'equipment_id' => $schema->integer()->description('ID thiết bị (dùng khi cập nhật equipment, hoặc liên kết trong allocation/rental).')->min(1),
            'allocation_id' => $schema->integer()->description('ID phiếu điều động cần cập nhật (action=allocation).')->min(1),
            'rental_id' => $schema->integer()->description('ID phiếu thuê thiết bị nháp cần cập nhật (action=rental).')->min(1),
            'purchase_id' => $schema->integer()->description('ID phiếu mua thiết bị nháp cần cập nhật (action=purchase).')->min(1),
            'project_id' => $schema->integer()->description('ID dự án (projects.id).')->min(1),
            'supplier_id' => $schema->integer()->description('ID nhà cung cấp (suppliers.id; dùng cho rental/purchase).')->min(1),
            'global_equipment_id' => $schema->integer()->description('ID danh mục thiết bị chung (dùng cho action=equipment).')->min(1),
            'name' => $schema->string()->description('Tên thiết bị (bắt buộc khi tạo mới equipment).'),
            'code' => $schema->string()->description('Mã thiết bị duy nhất (action=equipment).'),
            'category' => $schema->string()->description('Phân loại thiết bị.'),
            'type' => $schema->string()->description('Hình thức sở hữu thiết bị (owned / rented).'),
            'brand' => $schema->string()->description('Hãng sản xuất.'),
            'model' => $schema->string()->description('Model thiết bị.'),
            'serial_number' => $schema->string()->description('Số serial.'),
            'quantity' => $schema->integer()->description('Số lượng (>= 1).')->min(1),
            'purchase_price' => $schema->number()->description('Giá mua (>= 0, action=equipment).'),
            'purchase_date' => $schema->string()->description('Ngày mua (YYYY-MM-DD, action=equipment/purchase).'),
            'unit' => $schema->string()->description('Đơn vị tính (action=equipment).'),
            'useful_life_months' => $schema->integer()->description('Số tháng khấu hao (action=equipment).')->min(1),
            'depreciation_method' => $schema->string()->description('Phương pháp khấu hao (action=equipment).'),
            'residual_value' => $schema->number()->description('Giá trị còn lại (action=equipment).'),
            'rental_rate_per_day' => $schema->number()->description('Đơn giá thuê mỗi ngày (action=equipment).'),
            'allocation_type' => $schema->string()->enum(['rent', 'buy'])->description('Loại điều động: rent hoặc buy (action=allocation).'),
            'allocated_to' => $schema->integer()->description('ID người nhận bàn giao (users.id, action=allocation).')->min(1),
            'manager_id' => $schema->integer()->description('ID người quản lý thiết bị (users.id, action=allocation).')->min(1),
            'handover_date' => $schema->string()->description('Ngày bàn giao (YYYY-MM-DD, action=allocation).'),
            'return_date' => $schema->string()->description('Ngày trả dự kiến (YYYY-MM-DD, action=allocation).'),
            'start_date' => $schema->string()->description('Ngày bắt đầu (YYYY-MM-DD, action=allocation).'),
            'end_date' => $schema->string()->description('Ngày kết thúc (YYYY-MM-DD, action=allocation).'),
            'daily_rate' => $schema->number()->description('Đơn giá ngày (action=allocation).'),
            'rental_fee' => $schema->number()->description('Tổng phí thuê (action=allocation).'),
            'billing_start_date' => $schema->string()->description('Ngày bắt đầu tính phí (YYYY-MM-DD, action=allocation).'),
            'billing_end_date' => $schema->string()->description('Ngày kết thúc tính phí (YYYY-MM-DD, action=allocation).'),
            'equipment_name' => $schema->string()->description('Tên thiết bị thuê (action=rental).'),
            'unit_price' => $schema->number()->description('Đơn giá thuê (action=rental).'),
            'rental_start_date' => $schema->string()->description('Ngày bắt đầu thuê (YYYY-MM-DD, action=rental).'),
            'rental_end_date' => $schema->string()->description('Ngày kết thúc thuê (YYYY-MM-DD, action=rental).'),
            'total_cost' => $schema->number()->description('Tổng chi phí thuê (action=rental).'),
            'total_amount' => $schema->number()->description('Tổng tiền mua thiết bị (action=purchase).'),
            'expense_category' => $schema->string()->description('Phân loại chi phí capex/opex (action=purchase).'),
            'items' => $schema->array()->items(
                $schema->object([
                    'name' => $schema->string()->description('Tên thiết bị mua (bắt buộc).')->required(),
                    'code' => $schema->string()->description('Mã thiết bị (tùy chọn).'),
                    'quantity' => $schema->integer()->description('Số lượng (>= 1, bắt buộc).')->min(1)->required(),
                    'unit_price' => $schema->number()->description('Đơn giá (>= 0, bắt buộc).')->required(),
                ])
            )->description('Danh sách thiết bị mua (action=purchase).'),
            'notes' => $schema->string()->description('Ghi chú.'),
            'dry_run' => $schema->boolean()->description('Chế độ chạy thử không ghi DB (mặc định false).'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        EquipmentService $equipmentService
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:write');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $rawInput = $request->all();
        $action = isset($rawInput['action']) && is_string($rawInput['action']) ? $rawInput['action'] : 'allocation';

        return match ($action) {
            'equipment' => $this->handleEquipment($rawInput, $ctx, $authorizer, $sandbox, $equipmentService),
            'allocation' => $this->handleAllocation($rawInput, $ctx, $authorizer, $sandbox, $equipmentService),
            'rental' => $this->handleRental($rawInput, $ctx, $authorizer, $sandbox, $equipmentService),
            'purchase' => $this->handlePurchase($rawInput, $ctx, $authorizer, $sandbox, $equipmentService),
            default => Response::error("Tham số action không hợp lệ: '{$action}'. Chỉ chấp nhận: equipment, allocation, rental, purchase."),
        };
    }

    /**
     * @param  array<string, mixed>  $rawInput
     */
    private function handleEquipment(
        array $rawInput,
        McpContext $ctx,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        EquipmentService $equipmentService
    ): Response {
        $isUpdate = ! empty($rawInput['equipment_id']);

        $rules = [
            'action' => ['required', 'string', 'in:equipment'],
            'equipment_id' => ['nullable', 'integer', 'min:1'],
            'global_equipment_id' => ['nullable', 'integer', 'min:1'],
            'project_id' => ['nullable', 'integer', 'min:1', 'exists:projects,id'],
            'name' => $isUpdate ? ['sometimes', 'required', 'string', 'max:255'] : ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:50'],
            'category' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', 'string', 'max:100'],
            'brand' => ['nullable', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:100'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'quantity' => ['nullable', 'integer', 'min:1'],
            'purchase_price' => ['nullable', 'numeric', 'min:0'],
            'purchase_date' => ['nullable', 'date'],
            'unit' => ['nullable', 'string', 'max:50'],
            'useful_life_months' => ['nullable', 'integer', 'min:1'],
            'depreciation_method' => ['nullable', 'string', 'max:50'],
            'residual_value' => ['nullable', 'numeric', 'min:0'],
            'rental_rate_per_day' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
            'dry_run' => ['sometimes', 'boolean'],
        ];

        try {
            $validated = McpFieldWhitelist::validateAndFilter(
                $rawInput,
                $rules,
                self::EQUIPMENT_ALLOWED_FIELDS,
                rejectDisallowed: true
            );
        } catch (ValidationException $e) {
            return Response::error($this->formatValidationError($e));
        }

        $existing = null;
        if (! empty($validated['equipment_id'])) {
            $equipmentId = (int) $validated['equipment_id'];
            $existing = Equipment::query()->find($equipmentId);

            if (! $existing instanceof Equipment) {
                return Response::error("Không tìm thấy thiết bị #{$equipmentId}.");
            }

            if ($existing->status !== 'draft') {
                return Response::error("Chỉ có thể chỉnh sửa hồ sơ thiết bị ở trạng thái 'draft' (hiện tại: '{$existing->status}').");
            }
        }

        $projectId = array_key_exists('project_id', $validated) && $validated['project_id'] !== null
            ? (int) $validated['project_id']
            : ($existing instanceof Equipment && $existing->project_id !== null ? (int) $existing->project_id : null);

        $project = $projectId !== null ? Project::query()->find($projectId) : null;
        $permission = $existing instanceof Equipment ? Permissions::EQUIPMENT_UPDATE : Permissions::EQUIPMENT_CREATE;

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $writeData = $validated;
        unset($writeData['action'], $writeData['equipment_id'], $writeData['dry_run']);
        $writeData['status'] = 'draft';

        $oldValues = $existing instanceof Equipment ? $this->serializeEquipment($existing) : null;

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($equipmentService, $writeData, $existing, $ctx): array {
                    $equipment = $equipmentService->upsert($writeData, $existing, $ctx->user);

                    return $this->serializeEquipment($equipment);
                });

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'action' => 'equipment',
                    'operation' => $existing instanceof Equipment ? 'update' : 'create',
                    'equipment' => $sandboxResult['result'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $equipment = $equipmentService->upsert($writeData, $existing, $ctx->user);
            $serialized = $this->serializeEquipment($equipment);

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $equipment,
                arguments: $rawInput,
                oldValues: $oldValues,
                newValues: $serialized,
                description: ($existing instanceof Equipment ? 'MCP cập nhật' : 'MCP tạo')
                    ." thiết bị nháp #{$equipment->id} ({$equipment->name})",
                projectId: $equipment->project_id !== null ? (int) $equipment->project_id : null
            );

            return Response::json([
                'dry_run' => false,
                'status' => $existing instanceof Equipment ? 'updated' : 'created',
                'action' => 'equipment',
                'operation' => $existing instanceof Equipment ? 'update' : 'create',
                'equipment' => $serialized,
            ]);
        } catch (ValidationException $e) {
            return Response::error($this->formatValidationError($e));
        } catch (Throwable $e) {
            return Response::error('Không thể lưu thiết bị nháp: '.$e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $rawInput
     */
    private function handleAllocation(
        array $rawInput,
        McpContext $ctx,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        EquipmentService $equipmentService
    ): Response {
        $isUpdate = ! empty($rawInput['allocation_id']);

        $rules = [
            'action' => ['nullable', 'string', 'in:allocation'],
            'allocation_id' => ['nullable', 'integer', 'min:1'],
            'equipment_id' => $isUpdate
                ? ['sometimes', 'required', 'integer', 'min:1', 'exists:equipment,id']
                : ['required', 'integer', 'min:1', 'exists:equipment,id'],
            'project_id' => $isUpdate
                ? ['sometimes', 'required', 'integer', 'min:1', 'exists:projects,id']
                : ['required', 'integer', 'min:1', 'exists:projects,id'],
            'allocation_type' => ['nullable', 'string', 'in:rent,buy'],
            'quantity' => ['nullable', 'integer', 'min:1'],
            'allocated_to' => ['nullable', 'integer', 'min:1', 'exists:users,id'],
            'manager_id' => ['nullable', 'integer', 'min:1', 'exists:users,id'],
            'handover_date' => ['nullable', 'date'],
            'return_date' => ['nullable', 'date'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'daily_rate' => ['nullable', 'numeric', 'min:0'],
            'rental_fee' => ['nullable', 'numeric', 'min:0'],
            'billing_start_date' => ['nullable', 'date'],
            'billing_end_date' => ['nullable', 'date', 'after_or_equal:billing_start_date'],
            'notes' => ['nullable', 'string'],
            'dry_run' => ['sometimes', 'boolean'],
        ];

        try {
            $validated = McpFieldWhitelist::validateAndFilter(
                $rawInput,
                $rules,
                self::ALLOCATION_ALLOWED_FIELDS,
                rejectDisallowed: true
            );
        } catch (ValidationException $e) {
            return Response::error($this->formatValidationError($e));
        }

        $existing = null;
        if (! empty($validated['allocation_id'])) {
            $allocationId = (int) $validated['allocation_id'];
            $existing = EquipmentAllocation::query()->find($allocationId);

            if (! $existing instanceof EquipmentAllocation) {
                return Response::error("Không tìm thấy phiếu điều động thiết bị #{$allocationId}.");
            }

            if ($existing->status === 'returned') {
                return Response::error('Không thể chỉnh sửa phiếu điều động thiết bị đã hoàn trả.');
            }
        }

        $projectId = array_key_exists('project_id', $validated) && $validated['project_id'] !== null
            ? (int) $validated['project_id']
            : ($existing instanceof EquipmentAllocation ? (int) $existing->project_id : 0);

        $project = Project::query()->find($projectId);
        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        $permission = $existing instanceof EquipmentAllocation ? Permissions::EQUIPMENT_UPDATE : Permissions::EQUIPMENT_CREATE;

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $writeData = $validated;
        unset($writeData['action'], $writeData['allocation_id'], $writeData['dry_run']);

        $oldValues = $existing instanceof EquipmentAllocation ? $this->serializeAllocation($existing) : null;

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($equipmentService, $writeData, $existing, $ctx): array {
                    $allocation = $equipmentService->upsertAllocation($writeData, $existing, $ctx->user);
                    $allocation->load(['equipment', 'cost']);

                    return $this->serializeAllocation($allocation);
                });

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'action' => 'allocation',
                    'operation' => $existing instanceof EquipmentAllocation ? 'update' : 'create',
                    'allocation' => $sandboxResult['result'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $allocation = $equipmentService->upsertAllocation($writeData, $existing, $ctx->user);
            $allocation->load(['equipment', 'cost']);
            $serialized = $this->serializeAllocation($allocation);

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $allocation,
                arguments: $rawInput,
                oldValues: $oldValues,
                newValues: $serialized,
                description: ($existing instanceof EquipmentAllocation ? 'MCP cập nhật' : 'MCP tạo')
                    ." điều động thiết bị #{$allocation->id} cho dự án #{$projectId}",
                projectId: $projectId
            );

            return Response::json([
                'dry_run' => false,
                'status' => $existing instanceof EquipmentAllocation ? 'updated' : 'created',
                'action' => 'allocation',
                'operation' => $existing instanceof EquipmentAllocation ? 'update' : 'create',
                'allocation' => $serialized,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể lưu điều động thiết bị: '.$e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $rawInput
     */
    private function handleRental(
        array $rawInput,
        McpContext $ctx,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        EquipmentService $equipmentService
    ): Response {
        $isUpdate = ! empty($rawInput['rental_id']);

        $rules = [
            'action' => ['required', 'string', 'in:rental'],
            'rental_id' => ['nullable', 'integer', 'min:1'],
            'project_id' => $isUpdate
                ? ['sometimes', 'required', 'integer', 'min:1', 'exists:projects,id']
                : ['required', 'integer', 'min:1', 'exists:projects,id'],
            'equipment_id' => ['nullable', 'integer', 'min:1', 'exists:equipment,id'],
            'equipment_name' => $isUpdate
                ? ['sometimes', 'nullable', 'string', 'max:255']
                : ['required_without:equipment_id', 'nullable', 'string', 'max:255'],
            'quantity' => ['nullable', 'integer', 'min:1'],
            'unit_price' => ['nullable', 'numeric', 'min:0'],
            'supplier_id' => ['nullable', 'integer', 'min:1', 'exists:suppliers,id'],
            'rental_start_date' => ['nullable', 'date'],
            'rental_end_date' => ['nullable', 'date', 'after_or_equal:rental_start_date'],
            'total_cost' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
            'dry_run' => ['sometimes', 'boolean'],
        ];

        try {
            $validated = McpFieldWhitelist::validateAndFilter(
                $rawInput,
                $rules,
                self::RENTAL_ALLOWED_FIELDS,
                rejectDisallowed: true
            );
        } catch (ValidationException $e) {
            return Response::error($this->formatValidationError($e));
        }

        $existing = null;
        if (! empty($validated['rental_id'])) {
            $rentalId = (int) $validated['rental_id'];
            $existing = EquipmentRental::query()->find($rentalId);

            if (! $existing instanceof EquipmentRental) {
                return Response::error("Không tìm thấy phiếu thuê thiết bị #{$rentalId}.");
            }

            if ($existing->status !== 'draft') {
                return Response::error("Chỉ có thể chỉnh sửa phiếu thuê thiết bị ở trạng thái 'draft' (hiện tại: '{$existing->status}').");
            }
        }

        $projectId = array_key_exists('project_id', $validated) && $validated['project_id'] !== null
            ? (int) $validated['project_id']
            : ($existing instanceof EquipmentRental ? (int) $existing->project_id : 0);

        $project = Project::query()->find($projectId);
        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        $permission = $existing instanceof EquipmentRental ? Permissions::EQUIPMENT_UPDATE : Permissions::EQUIPMENT_CREATE;

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $writeData = $validated;
        unset($writeData['action'], $writeData['rental_id'], $writeData['dry_run']);
        $writeData['status'] = 'draft';

        $oldValues = $existing instanceof EquipmentRental ? $this->serializeRental($existing) : null;

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($equipmentService, $writeData, $existing, $ctx): array {
                    $rental = $equipmentService->upsertRental($writeData, $existing, $ctx->user);
                    $linkedCost = Cost::query()->where('equipment_rental_id', $rental->id)->first();

                    return [
                        'rental' => $this->serializeRental($rental),
                        'linked_cost' => $linkedCost instanceof Cost ? $this->serializeLinkedCost($linkedCost) : null,
                    ];
                });

                /** @var array{rental: array<string, mixed>, linked_cost: array<string, mixed>|null} $preview */
                $preview = $sandboxResult['result'];

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'action' => 'rental',
                    'operation' => $existing instanceof EquipmentRental ? 'update' : 'create',
                    'rental' => $preview['rental'],
                    'linked_cost' => $preview['linked_cost'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $rental = $equipmentService->upsertRental($writeData, $existing, $ctx->user);
            $linkedCost = Cost::query()->where('equipment_rental_id', $rental->id)->first();

            $serializedRental = $this->serializeRental($rental);
            $serializedCost = $linkedCost instanceof Cost ? $this->serializeLinkedCost($linkedCost) : null;

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $rental,
                arguments: $rawInput,
                oldValues: $oldValues,
                newValues: [
                    'rental' => $serializedRental,
                    'linked_cost' => $serializedCost,
                ],
                description: ($existing instanceof EquipmentRental ? 'MCP cập nhật' : 'MCP tạo')
                    ." phiếu thuê thiết bị nháp #{$rental->id} cho dự án #{$projectId}",
                projectId: $projectId
            );

            return Response::json([
                'dry_run' => false,
                'status' => $existing instanceof EquipmentRental ? 'updated' : 'created',
                'action' => 'rental',
                'operation' => $existing instanceof EquipmentRental ? 'update' : 'create',
                'rental' => $serializedRental,
                'linked_cost' => $serializedCost,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể lưu phiếu thuê thiết bị nháp: '.$e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $rawInput
     */
    private function handlePurchase(
        array $rawInput,
        McpContext $ctx,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        EquipmentService $equipmentService
    ): Response {
        $isUpdate = ! empty($rawInput['purchase_id']);

        $rules = [
            'action' => ['required', 'string', 'in:purchase'],
            'purchase_id' => ['nullable', 'integer', 'min:1'],
            'project_id' => ['nullable', 'integer', 'min:1', 'exists:projects,id'],
            'supplier_id' => ['nullable', 'integer', 'min:1', 'exists:suppliers,id'],
            'purchase_date' => ['nullable', 'date'],
            'total_amount' => ['nullable', 'numeric', 'min:0'],
            'expense_category' => ['nullable', 'string', 'in:capex,opex'],
            'notes' => ['nullable', 'string'],
            'items' => $isUpdate ? ['sometimes', 'array', 'min:1'] : ['required', 'array', 'min:1'],
            'dry_run' => ['sometimes', 'boolean'],
        ];

        try {
            $validated = McpFieldWhitelist::validateAndFilter(
                $rawInput,
                $rules,
                self::PURCHASE_ALLOWED_FIELDS,
                rejectDisallowed: true
            );

            $validatedItems = array_key_exists('items', $validated)
                ? $this->validatePurchaseItems($validated['items'])
                : null;
        } catch (ValidationException $e) {
            return Response::error($this->formatValidationError($e));
        }

        $existing = null;
        if (! empty($validated['purchase_id'])) {
            $purchaseId = (int) $validated['purchase_id'];
            $existing = EquipmentPurchase::query()->find($purchaseId);

            if (! $existing instanceof EquipmentPurchase) {
                return Response::error("Không tìm thấy phiếu mua thiết bị #{$purchaseId}.");
            }

            if ($existing->status !== 'draft') {
                return Response::error("Chỉ có thể chỉnh sửa phiếu mua thiết bị ở trạng thái 'draft' (hiện tại: '{$existing->status}').");
            }
        }

        $projectId = array_key_exists('project_id', $validated) && $validated['project_id'] !== null
            ? (int) $validated['project_id']
            : ($existing instanceof EquipmentPurchase && $existing->project_id !== null ? (int) $existing->project_id : null);

        $project = $projectId !== null ? Project::query()->find($projectId) : null;
        $permission = $existing instanceof EquipmentPurchase ? Permissions::EQUIPMENT_UPDATE : Permissions::EQUIPMENT_CREATE;

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $writeData = $validated;
        unset($writeData['action'], $writeData['purchase_id'], $writeData['dry_run']);
        if ($validatedItems !== null) {
            $writeData['items'] = $validatedItems;
        }
        $writeData['status'] = 'draft';

        $oldValues = $existing instanceof EquipmentPurchase ? $this->serializePurchase($existing) : null;

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($equipmentService, $writeData, $existing, $ctx): array {
                    $purchase = $equipmentService->upsertPurchase($writeData, $existing, $ctx->user);
                    $purchase->load('items');
                    $linkedCost = Cost::query()->where('equipment_purchase_id', $purchase->id)->first();

                    return [
                        'purchase' => $this->serializePurchase($purchase),
                        'linked_cost' => $linkedCost instanceof Cost ? $this->serializeLinkedCost($linkedCost) : null,
                    ];
                });

                /** @var array{purchase: array<string, mixed>, linked_cost: array<string, mixed>|null} $preview */
                $preview = $sandboxResult['result'];

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'action' => 'purchase',
                    'operation' => $existing instanceof EquipmentPurchase ? 'update' : 'create',
                    'purchase' => $preview['purchase'],
                    'linked_cost' => $preview['linked_cost'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $purchase = $equipmentService->upsertPurchase($writeData, $existing, $ctx->user);
            $purchase->load('items');
            $linkedCost = Cost::query()->where('equipment_purchase_id', $purchase->id)->first();

            $serializedPurchase = $this->serializePurchase($purchase);
            $serializedCost = $linkedCost instanceof Cost ? $this->serializeLinkedCost($linkedCost) : null;

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $purchase,
                arguments: $rawInput,
                oldValues: $oldValues,
                newValues: [
                    'purchase' => $serializedPurchase,
                    'linked_cost' => $serializedCost,
                ],
                description: ($existing instanceof EquipmentPurchase ? 'MCP cập nhật' : 'MCP tạo')
                    ." phiếu mua thiết bị nháp #{$purchase->id}",
                projectId: $purchase->project_id !== null ? (int) $purchase->project_id : null
            );

            return Response::json([
                'dry_run' => false,
                'status' => $existing instanceof EquipmentPurchase ? 'updated' : 'created',
                'action' => 'purchase',
                'operation' => $existing instanceof EquipmentPurchase ? 'update' : 'create',
                'purchase' => $serializedPurchase,
                'linked_cost' => $serializedCost,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể lưu phiếu mua thiết bị nháp: '.$e->getMessage());
        }
    }

    /**
     * @param  mixed  $rawItems
     * @return array<int, array<string, mixed>>
     *
     * @throws ValidationException
     */
    private function validatePurchaseItems(mixed $rawItems): array
    {
        if (! is_array($rawItems) || $rawItems === []) {
            throw ValidationException::withMessages([
                'items' => ['Danh sách thiết bị mua phải có ít nhất 1 dòng.'],
            ]);
        }

        $normalized = [];
        foreach (array_values($rawItems) as $index => $item) {
            if (! is_array($item)) {
                throw ValidationException::withMessages([
                    "items.{$index}" => ['Mỗi dòng thiết bị mua phải là một object hợp lệ.'],
                ]);
            }

            $disallowed = array_diff(array_keys($item), self::PURCHASE_ITEM_ALLOWED_FIELDS);
            if ($disallowed !== []) {
                $errors = [];
                foreach ($disallowed as $field) {
                    $errors["items.{$index}.{$field}"] = ["Trường '{$field}' không được phép gán qua MCP."];
                }
                throw ValidationException::withMessages($errors);
            }

            $normalized[] = $item;
        }

        /** @var array{items: array<int, array<string, mixed>>} $validated */
        $validated = Validator::make(['items' => $normalized], [
            'items' => ['required', 'array', 'min:1'],
            'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.code' => ['nullable', 'string', 'max:50'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
        ])->validate();

        return array_values($validated['items']);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeEquipment(Equipment $equipment): array
    {
        return [
            'id' => (int) $equipment->id,
            'uuid' => (string) $equipment->uuid,
            'code' => $equipment->code,
            'name' => (string) $equipment->name,
            'category' => $equipment->category,
            'type' => $equipment->type,
            'quantity' => (int) ($equipment->quantity ?? 1),
            'purchase_price' => $equipment->purchase_price !== null ? (float) $equipment->purchase_price : null,
            'project_id' => $equipment->project_id !== null ? (int) $equipment->project_id : null,
            'status' => (string) $equipment->status,
            'notes' => $equipment->notes,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeAllocation(EquipmentAllocation $allocation): array
    {
        $cost = $allocation->cost;

        return [
            'id' => (int) $allocation->id,
            'uuid' => (string) $allocation->uuid,
            'equipment_id' => (int) $allocation->equipment_id,
            'equipment_name' => $allocation->equipment?->name,
            'project_id' => (int) $allocation->project_id,
            'allocation_type' => $allocation->allocation_type,
            'quantity' => (int) ($allocation->quantity ?? 1),
            'start_date' => $allocation->start_date?->toDateString(),
            'end_date' => $allocation->end_date?->toDateString(),
            'rental_fee' => $allocation->rental_fee !== null ? (float) $allocation->rental_fee : null,
            'status' => (string) $allocation->status,
            'notes' => $allocation->notes,
            'linked_cost' => $cost instanceof Cost ? $this->serializeLinkedCost($cost) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeRental(EquipmentRental $rental): array
    {
        return [
            'id' => (int) $rental->id,
            'uuid' => (string) $rental->uuid,
            'project_id' => (int) $rental->project_id,
            'equipment_id' => $rental->equipment_id !== null ? (int) $rental->equipment_id : null,
            'equipment_name' => $rental->equipment_name,
            'supplier_id' => $rental->supplier_id !== null ? (int) $rental->supplier_id : null,
            'quantity' => (int) ($rental->quantity ?? 1),
            'unit_price' => $rental->unit_price !== null ? (float) $rental->unit_price : null,
            'total_cost' => (float) ($rental->total_cost ?? 0),
            'rental_start_date' => $rental->rental_start_date?->toDateString(),
            'rental_end_date' => $rental->rental_end_date?->toDateString(),
            'status' => (string) $rental->status,
            'notes' => $rental->notes,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializePurchase(EquipmentPurchase $purchase): array
    {
        return [
            'id' => (int) $purchase->id,
            'uuid' => (string) $purchase->uuid,
            'project_id' => $purchase->project_id !== null ? (int) $purchase->project_id : null,
            'supplier_id' => $purchase->supplier_id !== null ? (int) $purchase->supplier_id : null,
            'purchase_date' => $purchase->purchase_date?->toDateString(),
            'total_amount' => (float) ($purchase->total_amount ?? 0),
            'expense_category' => $purchase->expense_category,
            'status' => (string) $purchase->status,
            'notes' => $purchase->notes,
            'items' => $purchase->items->map(static fn (EquipmentPurchaseItem $item): array => [
                'id' => (int) $item->id,
                'name' => (string) $item->name,
                'code' => $item->code,
                'quantity' => (int) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'total_price' => (float) $item->total_price,
            ])->values()->all(),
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
