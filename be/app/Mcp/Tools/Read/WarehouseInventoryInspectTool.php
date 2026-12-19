<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Read;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpRedactor;
use App\Models\MaterialBill;
use App\Models\MaterialBillItem;
use App\Models\MaterialInventory;
use App\Models\MaterialQuota;
use App\Models\MaterialTransaction;
use App\Models\Project;
use App\Services\MaterialQuotaService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class WarehouseInventoryInspectTool extends Tool
{
    protected string $name = 'warehouse_inventory_inspect';

    protected string $title = 'Kiểm tra tồn kho, đơn giá & phiếu vật tư (Read-Only)';

    protected string $description = 'Kiểm tra tồn kho vật tư hiện tại (MaterialInventory) kèm đơn giá (unit_price), giá trị tồn (total_value), phiếu nhập vật tư (MaterialBill) và lịch sử giao dịch kho (MaterialTransaction) của kho tổng công ty (bỏ trống project_id) hoặc kho dự án (truyền project_id, kèm định mức MaterialQuota & cảnh báo). 100% chỉ đọc, không ghi DB.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('ID của dự án cần kiểm tra kho vật tư (tùy chọn; bỏ trống hoặc 0 để kiểm tra Kho tổng công ty).'),
            'search' => $schema->string()->description('Tìm kiếm theo tên hoặc mã vật tư.'),
            'include_quotas' => $schema->boolean()->description('Có kèm danh sách định mức vật tư hay không (mặc định true, chỉ áp dụng khi có project_id).'),
            'include_warnings' => $schema->boolean()->description('Có kèm cảnh báo vượt định mức / tồn kho thấp hay không (mặc định true, chỉ áp dụng khi có project_id).'),
            'include_bills' => $schema->boolean()->description('Có kèm danh sách phiếu mua/nhập vật tư gần nhất (MaterialBill) kèm chi tiết đơn giá hay không (mặc định false).'),
            'include_transactions' => $schema->boolean()->description('Có kèm lịch sử giao dịch nhập/xuất/chuyển kho gần nhất (MaterialTransaction) hay không (mặc định false).'),
            'include_cancelled' => $schema->boolean()->description('Có bao gồm phiếu nhập vật tư / giao dịch kho đã hủy (cancelled) hoặc bị từ chối (rejected) hay không (mặc định false).'),
            'page' => $schema->integer()->description('Số trang phân trang danh sách tồn kho (mặc định 1).')->min(1),
            'per_page' => $schema->integer()->description('Số bản ghi tồn kho mỗi trang (mặc định 20, tối đa 100).')->min(1)->max(100),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        MaterialQuotaService $materialQuotaService
    ): Response {
        $rawProjectId = $request->get('project_id');
        $projectId = $rawProjectId !== null ? (int) $rawProjectId : 0;
        $project = null;

        if ($projectId > 0) {
            $project = Project::find($projectId);

            if (! $project instanceof Project) {
                return Response::error("Không tìm thấy dự án #{$projectId}.");
            }
        }

        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read', Permissions::MATERIAL_VIEW, $project);
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $page = max(1, (int) $request->get('page', 1));
        $perPage = max(1, min(100, (int) $request->get('per_page', 20)));
        $search = is_string($request->get('search')) && trim((string) $request->get('search')) !== ''
            ? trim((string) $request->get('search'))
            : null;
        $includeQuotas = (bool) $request->get('include_quotas', true);
        $includeWarnings = (bool) $request->get('include_warnings', true);
        $includeBills = (bool) $request->get('include_bills', false);
        $includeTransactions = (bool) $request->get('include_transactions', false);
        $includeCancelled = filter_var($request->get('include_cancelled', false), FILTER_VALIDATE_BOOLEAN);

        // Read-only Eloquent query (avoids MaterialQuotaService::getInventory() which calls syncAllInventory() on empty)
        $inventoryQuery = MaterialInventory::query()
            ->with('material')
            ->orderBy('material_id');

        if ($project instanceof Project) {
            $inventoryQuery->where('project_id', $project->id);
        } else {
            $inventoryQuery->whereNull('project_id');
        }

        if ($search !== null) {
            $inventoryQuery->whereHas('material', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            });
        }

        $allInventory = $inventoryQuery->get();

        $lowStockCount = $allInventory->filter(fn (MaterialInventory $inv): bool => (bool) $inv->is_low_stock)->count();
        $outOfStockCount = $allInventory->filter(fn (MaterialInventory $inv): bool => (float) $inv->current_stock <= 0)->count();
        $totalInventory = $allInventory->count();
        $totalInventoryValue = round($allInventory->sum(function (MaterialInventory $inv): float {
            return (float) $inv->current_stock * (float) ($inv->material?->unit_price ?? 0);
        }), 2);

        $paginatedInventory = $allInventory->forPage($page, $perPage)->values()->map(function (MaterialInventory $inv): array {
            $unitPrice = (float) ($inv->material?->unit_price ?? 0);
            $currentStock = (float) $inv->current_stock;

            return [
                'id' => $inv->id,
                'project_id' => $inv->project_id,
                'material_id' => $inv->material_id,
                'material' => $inv->material ? [
                    'id' => $inv->material->id,
                    'code' => $inv->material->code,
                    'name' => $inv->material->name,
                    'unit' => $inv->material->unit,
                    'category' => $inv->material->category,
                    'unit_price' => $unitPrice,
                ] : null,
                'current_stock' => $currentStock,
                'min_stock_level' => (float) $inv->min_stock_level,
                'unit_price' => $unitPrice,
                'total_value' => round($currentStock * $unitPrice, 2),
                'is_low_stock' => (bool) $inv->is_low_stock,
                'updated_at' => $inv->updated_at?->toIso8601String(),
            ];
        })->all();

        $payload = [
            'scope' => $project instanceof Project ? 'project' : 'company_warehouse',
            'project' => $project instanceof Project ? [
                'id' => $project->id,
                'code' => $project->code,
                'name' => $project->name,
            ] : null,
            'inventory' => [
                'data' => $paginatedInventory,
                'summary' => [
                    'total_items' => $totalInventory,
                    'low_stock_count' => $lowStockCount,
                    'out_of_stock' => $outOfStockCount,
                    'adequate' => max(0, $totalInventory - $lowStockCount - $outOfStockCount),
                    'total_inventory_value' => $totalInventoryValue,
                ],
                'meta' => [
                    'current_page' => $page,
                    'per_page' => $perPage,
                    'total' => $totalInventory,
                    'last_page' => max(1, (int) ceil($totalInventory / $perPage)),
                ],
            ],
        ];

        if ($project instanceof Project && $includeQuotas) {
            $quotaResult = $materialQuotaService->getQuotas($project->id);
            $quotaItems = $quotaResult['quotas']->map(function (MaterialQuota $quota): array {
                return [
                    'id' => $quota->id,
                    'project_id' => $quota->project_id,
                    'material_id' => $quota->material_id,
                    'task_id' => $quota->task_id,
                    'material' => $quota->material ? [
                        'id' => $quota->material->id,
                        'code' => $quota->material->code,
                        'name' => $quota->material->name,
                        'unit' => $quota->material->unit,
                    ] : null,
                    'task' => $quota->task ? [
                        'id' => $quota->task->id,
                        'name' => $quota->task->name,
                    ] : null,
                    'planned_quantity' => (float) $quota->planned_quantity,
                    'actual_quantity' => (float) $quota->actual_quantity,
                    'usage_percentage' => (float) $quota->usage_percentage,
                    'is_exceeded' => (bool) $quota->is_exceeded,
                    'creator' => $quota->creator ? McpRedactor::redactUser($quota->creator) : null,
                ];
            })->values()->all();

            $payload['quotas'] = [
                'data' => $quotaItems,
                'summary' => $quotaResult['summary'],
            ];
        }

        if ($project instanceof Project && $includeWarnings) {
            $payload['warnings'] = $materialQuotaService->getWarnings($project->id);
        }

        if ($includeBills) {
            $billsQuery = MaterialBill::query()
                ->with([
                    'supplier:id,code,name',
                    'costGroup:id,name',
                    'creator',
                    'items.material:id,code,name,unit',
                ])
                ->orderByDesc('bill_date')
                ->orderByDesc('id');

            if ($project instanceof Project) {
                $billsQuery->where('project_id', $project->id);
            } else {
                $billsQuery->whereNull('project_id');
            }

            if (! $includeCancelled) {
                $billsQuery->where(fn ($sq) => $sq->whereNull('status')->orWhereNotIn('status', ['cancelled', 'rejected']));
            }

            if ($search !== null) {
                $billsQuery->where(function ($q) use ($search) {
                    $q->where('bill_number', 'like', "%{$search}%")
                        ->orWhereHas('items.material', function ($mq) use ($search) {
                            $mq->where('name', 'like', "%{$search}%")
                                ->orWhere('code', 'like', "%{$search}%");
                        });
                });
            }

            $payload['bills'] = $billsQuery->limit(20)->get()->map(function (MaterialBill $bill): array {
                return [
                    'id' => $bill->id,
                    'project_id' => $bill->project_id,
                    'bill_number' => $bill->bill_number,
                    'bill_date' => $bill->bill_date?->toDateString(),
                    'status' => $bill->status,
                    'total_amount' => (float) $bill->total_amount,
                    'notes' => $bill->notes,
                    'supplier' => $bill->supplier ? [
                        'id' => $bill->supplier->id,
                        'code' => $bill->supplier->code,
                        'name' => $bill->supplier->name,
                    ] : null,
                    'cost_group' => $bill->costGroup ? [
                        'id' => $bill->costGroup->id,
                        'name' => $bill->costGroup->name,
                    ] : null,
                    'creator' => $bill->creator ? McpRedactor::redactUser($bill->creator) : null,
                    'items' => $bill->items->map(fn (MaterialBillItem $item): array => [
                        'id' => $item->id,
                        'material_id' => $item->material_id,
                        'material' => $item->material ? [
                            'id' => $item->material->id,
                            'code' => $item->material->code,
                            'name' => $item->material->name,
                            'unit' => $item->material->unit,
                        ] : null,
                        'quantity' => (float) $item->quantity,
                        'unit_price' => (float) $item->unit_price,
                        'total_price' => (float) $item->total_price,
                        'notes' => $item->notes,
                    ])->values()->all(),
                ];
            })->values()->all();
        }

        if ($includeTransactions) {
            $txQuery = MaterialTransaction::query()
                ->with([
                    'material:id,code,name,unit',
                    'supplier:id,code,name',
                    'targetProject:id,code,name',
                    'creator',
                ])
                ->orderByDesc('transaction_date')
                ->orderByDesc('id');

            if ($project instanceof Project) {
                $txQuery->where(function ($q) use ($project) {
                    $q->where('project_id', $project->id)
                        ->orWhere('target_project_id', $project->id);
                });
            } else {
                $txQuery->whereNull('project_id');
            }

            if (! $includeCancelled) {
                $txQuery->where(fn ($sq) => $sq->whereNull('status')->orWhereNotIn('status', ['cancelled', 'rejected']));
            }

            if ($search !== null) {
                $txQuery->whereHas('material', function ($mq) use ($search) {
                    $mq->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%");
                });
            }

            $payload['transactions'] = $txQuery->limit(30)->get()->map(function (MaterialTransaction $tx): array {
                return [
                    'id' => $tx->id,
                    'type' => $tx->type,
                    'status' => $tx->status,
                    'project_id' => $tx->project_id,
                    'target_project_id' => $tx->target_project_id,
                    'target_project' => $tx->targetProject ? [
                        'id' => $tx->targetProject->id,
                        'code' => $tx->targetProject->code,
                        'name' => $tx->targetProject->name,
                    ] : null,
                    'material_id' => $tx->material_id,
                    'material' => $tx->material ? [
                        'id' => $tx->material->id,
                        'code' => $tx->material->code,
                        'name' => $tx->material->name,
                        'unit' => $tx->material->unit,
                    ] : null,
                    'quantity' => (float) $tx->quantity,
                    'unit_price' => (float) $tx->unit_price,
                    'total_amount' => (float) $tx->total_amount,
                    'supplier' => $tx->supplier ? [
                        'id' => $tx->supplier->id,
                        'code' => $tx->supplier->code,
                        'name' => $tx->supplier->name,
                    ] : null,
                    'reference_number' => $tx->reference_number,
                    'transaction_date' => $tx->transaction_date?->toDateString(),
                    'notes' => $tx->notes,
                    'creator' => $tx->creator ? McpRedactor::redactUser($tx->creator) : null,
                ];
            })->values()->all();
        }

        return Response::json($payload);
    }
}
