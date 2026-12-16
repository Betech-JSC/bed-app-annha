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
use App\Models\MaterialTransaction;
use App\Models\Project;
use App\Services\MaterialInventoryService;
use App\Services\MaterialQuotaService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

class MaterialTransactionDraftTool extends Tool
{
    protected string $name = 'material_transaction_draft';

    protected string $title = 'Ghi nhận giao dịch vật tư (Usage / Import / Export)';

    protected string $description = 'Tạo giao dịch sử dụng vật tư dự án (action=usage qua MaterialInventoryService::createUsageTransaction, có thể sinh Cost draft), nhập kho (action=import qua MaterialQuotaService::importMaterial), hoặc xuất kho (action=export qua MaterialQuotaService::exportMaterial). Hỗ trợ dry_run rollback toàn bộ và ghi audit log mcp_audit.';

    /**
     * @var array<int, string>
     */
    private const ALLOWED_FIELDS = [
        'action',
        'project_id',
        'material_id',
        'quantity',
        'unit_price',
        'amount',
        'cost_group_id',
        'supplier_id',
        'reference_number',
        'transaction_date',
        'warehouse_location',
        'batch_number',
        'notes',
        'dry_run',
    ];

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'action' => $schema->string()->enum(['usage', 'import', 'export'])->description('Loại giao dịch: usage (mặc định, ghi nhận sử dụng), import (nhập kho), export (xuất kho).'),
            'project_id' => $schema->integer()->description('ID dự án (projects.id, bắt buộc).')->min(1)->required(),
            'material_id' => $schema->integer()->description('ID vật tư (materials.id, bắt buộc).')->min(1)->required(),
            'quantity' => $schema->number()->description('Số lượng vật tư (>= 0.01, bắt buộc).')->required(),
            'unit_price' => $schema->number()->description('Đơn giá (tùy chọn; dùng cho import/export).'),
            'amount' => $schema->number()->description('Tổng thành tiền (tùy chọn; dùng cho action=usage).'),
            'cost_group_id' => $schema->integer()->description('ID nhóm chi phí (cost_groups.id; dùng cho action=usage để sinh Cost draft).')->min(1),
            'supplier_id' => $schema->integer()->description('ID nhà cung cấp (suppliers.id; dùng cho action=import).')->min(1),
            'reference_number' => $schema->string()->description('Số chứng từ tham chiếu (dùng cho import/export).'),
            'transaction_date' => $schema->string()->description('Ngày giao dịch (YYYY-MM-DD, tùy chọn; mặc định hôm nay).'),
            'warehouse_location' => $schema->string()->description('Vị trí kho (dùng cho import/export).'),
            'batch_number' => $schema->string()->description('Số lô (dùng cho import/export).'),
            'notes' => $schema->string()->description('Ghi chú giao dịch.'),
            'dry_run' => $schema->boolean()->description('Chế độ chạy thử không ghi DB (mặc định false).'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        MaterialInventoryService $inventoryService,
        MaterialQuotaService $quotaService
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:write');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $rules = [
            'action' => ['nullable', 'string', 'in:usage,import,export'],
            'project_id' => ['required', 'integer', 'min:1', 'exists:projects,id'],
            'material_id' => ['required', 'integer', 'min:1', 'exists:materials,id'],
            'quantity' => ['required', 'numeric', 'min:0.01'],
            'unit_price' => ['nullable', 'numeric', 'min:0'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'cost_group_id' => ['nullable', 'integer', 'min:1', 'exists:cost_groups,id'],
            'supplier_id' => ['nullable', 'integer', 'min:1', 'exists:suppliers,id'],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'transaction_date' => ['nullable', 'date'],
            'warehouse_location' => ['nullable', 'string', 'max:255'],
            'batch_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string'],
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

        $projectId = (int) $validated['project_id'];
        $project = Project::query()->find($projectId);

        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        try {
            $authorizer->authorize($ctx, 'mcp:write', Permissions::MATERIAL_CREATE, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $action = (string) ($validated['action'] ?? 'usage');
        $dryRun = (bool) ($validated['dry_run'] ?? false);

        $execute = function () use ($action, $validated, $projectId, $ctx, $inventoryService, $quotaService): MaterialTransaction {
            $materialId = (int) $validated['material_id'];
            $quantity = (float) $validated['quantity'];
            $notes = isset($validated['notes']) ? (string) $validated['notes'] : '';
            $transactionDate = isset($validated['transaction_date']) ? (string) $validated['transaction_date'] : null;

            if ($action === 'usage') {
                $costGroupId = isset($validated['cost_group_id']) ? (int) $validated['cost_group_id'] : null;
                $amount = array_key_exists('amount', $validated) && $validated['amount'] !== null
                    ? (float) $validated['amount']
                    : null;

                $tx = $inventoryService->createUsageTransaction(
                    materialId: $materialId,
                    projectId: $projectId,
                    quantity: $quantity,
                    notes: $notes,
                    createdBy: (int) $ctx->user->id,
                    transactionDate: $transactionDate,
                    costGroupId: $costGroupId,
                    amount: $amount,
                );

                if (! $tx instanceof MaterialTransaction) {
                    throw new \RuntimeException('Không tạo được giao dịch sử dụng vật tư.');
                }

                return $tx;
            }

            $quotaPayload = [
                'material_id' => $materialId,
                'quantity' => $quantity,
                'unit_price' => array_key_exists('unit_price', $validated) && $validated['unit_price'] !== null
                    ? (float) $validated['unit_price']
                    : null,
                'supplier_id' => isset($validated['supplier_id']) ? (int) $validated['supplier_id'] : null,
                'reference_number' => $validated['reference_number'] ?? null,
                'transaction_date' => $transactionDate,
                'warehouse_location' => $validated['warehouse_location'] ?? null,
                'batch_number' => $validated['batch_number'] ?? null,
                'notes' => $notes !== '' ? $notes : null,
                'created_by' => (int) $ctx->user->id,
            ];

            if ($action === 'import') {
                $tx = $quotaService->importMaterial($projectId, $quotaPayload);
            } else {
                $tx = $quotaService->exportMaterial($projectId, $quotaPayload);
            }

            $tx->load(['material', 'project', 'cost']);

            return $tx;
        };

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($execute): array {
                    $tx = $execute();

                    return $this->serializeTransaction($tx);
                });

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'action' => $action,
                    'transaction' => $sandboxResult['result'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $tx = $execute();
            $serialized = $this->serializeTransaction($tx);

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $tx,
                arguments: $request->all(),
                oldValues: null,
                newValues: $serialized,
                description: "MCP tạo giao dịch vật tư ({$action}) #{$tx->id} cho dự án #{$projectId}",
                projectId: $projectId
            );

            return Response::json([
                'dry_run' => false,
                'status' => 'created',
                'action' => $action,
                'transaction' => $serialized,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể tạo giao dịch vật tư: '.$e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeTransaction(MaterialTransaction $tx): array
    {
        $linkedCost = $tx->cost;

        return [
            'id' => (int) $tx->id,
            'uuid' => (string) $tx->uuid,
            'project_id' => $tx->project_id !== null ? (int) $tx->project_id : null,
            'material_id' => (int) $tx->material_id,
            'material_name' => $tx->material?->name,
            'type' => (string) $tx->type,
            'quantity' => (float) $tx->quantity,
            'unit_price' => (float) $tx->unit_price,
            'total_amount' => (float) $tx->total_amount,
            'supplier_id' => $tx->supplier_id !== null ? (int) $tx->supplier_id : null,
            'reference_number' => $tx->reference_number,
            'transaction_date' => $tx->transaction_date?->toDateString(),
            'status' => (string) $tx->status,
            'notes' => $tx->notes,
            'created_by' => $tx->created_by !== null ? (int) $tx->created_by : null,
            'linked_cost' => $linkedCost instanceof Cost ? [
                'id' => (int) $linkedCost->id,
                'name' => (string) $linkedCost->name,
                'amount' => (float) $linkedCost->amount,
                'status' => (string) $linkedCost->status,
                'cost_group_id' => $linkedCost->cost_group_id !== null ? (int) $linkedCost->cost_group_id : null,
            ] : null,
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
