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
use App\Models\MaterialBill;
use App\Models\MaterialBillItem;
use App\Models\Project;
use App\Services\MaterialBillService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

class MaterialBillDraftUpsertTool extends Tool
{
    protected string $name = 'material_bill_draft_upsert';

    protected string $title = 'Tạo hoặc cập nhật phiếu vật tư nháp (Material Bill Draft)';

    protected string $description = 'Tạo mới (không truyền bill_id) hoặc cập nhật (truyền bill_id đang ở trạng thái draft) phiếu nhập vật tư thông qua MaterialBillService::upsert(). Bắt buộc draft-first, tự động đồng bộ 1:1 bản ghi Cost (draft), hỗ trợ dry_run rollback cả MaterialBill và Cost liên kết, và ghi audit log mcp_audit.';

    /**
     * @var array<int, string>
     */
    private const ALLOWED_FIELDS = [
        'bill_id',
        'project_id',
        'supplier_id',
        'bill_date',
        'cost_group_id',
        'notes',
        'items',
        'dry_run',
    ];

    /**
     * @var array<int, string>
     */
    private const ALLOWED_ITEM_FIELDS = [
        'material_id',
        'quantity',
        'unit_price',
        'notes',
    ];

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'bill_id' => $schema->integer()->description('ID phiếu vật tư cần cập nhật (bỏ trống để tạo mới; chỉ cho phép sửa phiếu đang ở trạng thái draft).')->min(1),
            'project_id' => $schema->integer()->description('ID dự án (projects.id). Để trống nếu là phiếu nhập kho tổng (PVT-KHO-XXX).')->min(1),
            'supplier_id' => $schema->integer()->description('ID nhà cung cấp (suppliers.id, tùy chọn).')->min(1),
            'bill_date' => $schema->string()->description('Ngày lập phiếu (YYYY-MM-DD, bắt buộc).')->required(),
            'cost_group_id' => $schema->integer()->description('ID nhóm chi phí (cost_groups.id, tùy chọn; tự lấy theo vật tư đầu tiên nếu bỏ trống).')->min(1),
            'notes' => $schema->string()->description('Ghi chú phiếu vật tư (tùy chọn).'),
            'items' => $schema->array()->items(
                $schema->object([
                    'material_id' => $schema->integer()->description('ID vật tư (materials.id, bắt buộc).')->min(1)->required(),
                    'quantity' => $schema->number()->description('Số lượng (>= 0.01, bắt buộc).')->required(),
                    'unit_price' => $schema->number()->description('Đơn giá (>= 0, bắt buộc).')->required(),
                    'notes' => $schema->string()->description('Ghi chú dòng vật tư (tùy chọn).'),
                ])
            )->description('Danh sách vật tư (bắt buộc ít nhất 1 dòng).')->required(),
            'dry_run' => $schema->boolean()->description('Chế độ chạy thử không ghi DB; rollback cả MaterialBill và Cost 1:1 (mặc định false).'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        MaterialBillService $materialBillService
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:write');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $rules = [
            'bill_id' => ['nullable', 'integer', 'min:1'],
            'project_id' => ['nullable', 'integer', 'min:1', 'exists:projects,id'],
            'supplier_id' => ['nullable', 'integer', 'min:1', 'exists:suppliers,id'],
            'bill_date' => ['required', 'date'],
            'cost_group_id' => ['nullable', 'integer', 'min:1', 'exists:cost_groups,id'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'dry_run' => ['sometimes', 'boolean'],
        ];

        try {
            $validated = McpFieldWhitelist::validateAndFilter(
                $request->all(),
                $rules,
                self::ALLOWED_FIELDS,
                rejectDisallowed: true
            );
            $validatedItems = $this->validateItems($validated['items']);
        } catch (ValidationException $e) {
            return Response::error($this->formatValidationError($e));
        }

        $existingBill = null;
        if (! empty($validated['bill_id'])) {
            $billId = (int) $validated['bill_id'];
            $existingBill = MaterialBill::query()->find($billId);

            if (! $existingBill instanceof MaterialBill) {
                return Response::error("Không tìm thấy phiếu vật tư #{$billId}.");
            }

            if ($existingBill->status !== 'draft') {
                return Response::error("Chỉ có thể chỉnh sửa phiếu vật tư ở trạng thái 'draft' (hiện tại: '{$existingBill->status}').");
            }
        }

        $projectId = array_key_exists('project_id', $validated) && $validated['project_id'] !== null
            ? (int) $validated['project_id']
            : ($existingBill instanceof MaterialBill && $existingBill->project_id !== null ? (int) $existingBill->project_id : null);

        $project = $projectId !== null ? Project::query()->find($projectId) : null;

        $permission = $existingBill instanceof MaterialBill
            ? Permissions::MATERIAL_UPDATE
            : Permissions::MATERIAL_CREATE;

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);

        $oldValues = $existingBill instanceof MaterialBill ? [
            'bill_number' => $existingBill->bill_number,
            'bill_date' => $existingBill->bill_date?->toDateString(),
            'supplier_id' => $existingBill->supplier_id,
            'cost_group_id' => $existingBill->cost_group_id,
            'total_amount' => (float) $existingBill->total_amount,
            'notes' => $existingBill->notes,
            'status' => $existingBill->status,
        ] : null;

        $writeData = [
            'bill_date' => (string) $validated['bill_date'],
            'items' => $validatedItems,
        ];

        if ($projectId !== null) {
            $writeData['project_id'] = $projectId;
        }
        if (array_key_exists('supplier_id', $validated)) {
            $writeData['supplier_id'] = $validated['supplier_id'];
        }
        if (array_key_exists('cost_group_id', $validated)) {
            $writeData['cost_group_id'] = $validated['cost_group_id'];
        }
        if (array_key_exists('notes', $validated)) {
            $writeData['notes'] = $validated['notes'];
        }

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($materialBillService, $writeData, $existingBill, $ctx): array {
                    $bill = $materialBillService->upsert($writeData, $existingBill, $ctx->user);
                    $bill->load(['items.material', 'supplier']);
                    $linkedCost = Cost::query()->where('material_bill_id', $bill->id)->first();

                    return [
                        'material_bill' => $this->serializeBill($bill),
                        'linked_cost' => $linkedCost instanceof Cost ? $this->serializeLinkedCost($linkedCost) : null,
                    ];
                });

                /** @var array{material_bill: array<string, mixed>, linked_cost: array<string, mixed>|null} $preview */
                $preview = $sandboxResult['result'];

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'action' => $existingBill instanceof MaterialBill ? 'update' : 'create',
                    'material_bill' => $preview['material_bill'],
                    'linked_cost' => $preview['linked_cost'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $bill = $materialBillService->upsert($writeData, $existingBill, $ctx->user);
            $bill->load(['items.material', 'supplier']);
            $linkedCost = Cost::query()->where('material_bill_id', $bill->id)->first();

            $serializedBill = $this->serializeBill($bill);
            $serializedCost = $linkedCost instanceof Cost ? $this->serializeLinkedCost($linkedCost) : null;

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $bill,
                arguments: $request->all(),
                oldValues: $oldValues,
                newValues: [
                    'material_bill' => $serializedBill,
                    'linked_cost' => $serializedCost,
                ],
                description: ($existingBill instanceof MaterialBill ? 'MCP cập nhật' : 'MCP tạo')
                    ." phiếu vật tư nháp #{$bill->id} ({$bill->bill_number})",
                projectId: $bill->project_id !== null ? (int) $bill->project_id : null
            );

            return Response::json([
                'dry_run' => false,
                'status' => $existingBill instanceof MaterialBill ? 'updated' : 'created',
                'action' => $existingBill instanceof MaterialBill ? 'update' : 'create',
                'material_bill' => $serializedBill,
                'linked_cost' => $serializedCost,
            ]);
        } catch (ValidationException $e) {
            return Response::error($this->formatValidationError($e));
        } catch (Throwable $e) {
            return Response::error('Không thể lưu phiếu vật tư nháp: '.$e->getMessage());
        }
    }

    /**
     * @param  mixed  $rawItems
     * @return array<int, array<string, mixed>>
     *
     * @throws ValidationException
     */
    private function validateItems(mixed $rawItems): array
    {
        if (! is_array($rawItems) || $rawItems === []) {
            throw ValidationException::withMessages([
                'items' => ['Danh sách vật tư phải có ít nhất 1 dòng.'],
            ]);
        }

        $normalized = [];
        foreach (array_values($rawItems) as $index => $item) {
            if (! is_array($item)) {
                throw ValidationException::withMessages([
                    "items.{$index}" => ['Mỗi dòng vật tư phải là một object hợp lệ.'],
                ]);
            }

            $disallowed = array_diff(array_keys($item), self::ALLOWED_ITEM_FIELDS);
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
            'items.*.material_id' => ['required', 'integer', 'min:1', 'exists:materials,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string'],
        ])->validate();

        return array_values($validated['items']);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeBill(MaterialBill $bill): array
    {
        return [
            'id' => (int) $bill->id,
            'uuid' => (string) $bill->uuid,
            'bill_number' => (string) $bill->bill_number,
            'project_id' => $bill->project_id !== null ? (int) $bill->project_id : null,
            'supplier_id' => $bill->supplier_id !== null ? (int) $bill->supplier_id : null,
            'supplier_name' => $bill->supplier?->name,
            'cost_group_id' => $bill->cost_group_id !== null ? (int) $bill->cost_group_id : null,
            'bill_date' => $bill->bill_date?->toDateString(),
            'total_amount' => (float) $bill->total_amount,
            'status' => (string) $bill->status,
            'notes' => $bill->notes,
            'created_by' => $bill->created_by !== null ? (int) $bill->created_by : null,
            'items' => $bill->items->map(static fn (MaterialBillItem $item): array => [
                'id' => (int) $item->id,
                'material_id' => (int) $item->material_id,
                'material_name' => $item->material?->name,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'total_price' => (float) $item->total_price,
                'notes' => $item->notes,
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
            'material_bill_id' => $cost->material_bill_id !== null ? (int) $cost->material_bill_id : null,
            'cost_group_id' => $cost->cost_group_id !== null ? (int) $cost->cost_group_id : null,
            'supplier_id' => $cost->supplier_id !== null ? (int) $cost->supplier_id : null,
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
