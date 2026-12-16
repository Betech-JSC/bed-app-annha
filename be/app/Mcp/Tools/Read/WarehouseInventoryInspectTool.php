<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Read;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpRedactor;
use App\Models\MaterialInventory;
use App\Models\MaterialQuota;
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

    protected string $title = 'Kiểm tra tồn kho & định mức vật tư (Read-Only)';

    protected string $description = 'Kiểm tra tồn kho vật tư hiện tại (MaterialInventory), định mức vật tư (MaterialQuota) và cảnh báo vượt định mức / tồn kho thấp của dự án. 100% chỉ đọc, không ghi DB.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('ID của dự án cần kiểm tra kho vật tư.')->required(),
            'include_quotas' => $schema->boolean()->description('Có kèm danh sách định mức vật tư hay không (mặc định true).'),
            'include_warnings' => $schema->boolean()->description('Có kèm cảnh báo vượt định mức / tồn kho thấp hay không (mặc định true).'),
            'page' => $schema->integer()->description('Số trang phân trang danh sách tồn kho (mặc định 1).')->min(1),
            'per_page' => $schema->integer()->description('Số bản ghi tồn kho mỗi trang (mặc định 20, tối đa 100).')->min(1)->max(100),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        MaterialQuotaService $materialQuotaService
    ): Response {
        $projectId = (int) $request->get('project_id', 0);

        if ($projectId <= 0) {
            return Response::error('Tham số project_id là bắt buộc và phải lớn hơn 0.');
        }

        $project = Project::find($projectId);

        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read', Permissions::MATERIAL_VIEW, $project);
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $page = max(1, (int) $request->get('page', 1));
        $perPage = max(1, min(100, (int) $request->get('per_page', 20)));
        $includeQuotas = (bool) $request->get('include_quotas', true);
        $includeWarnings = (bool) $request->get('include_warnings', true);

        // Read-only Eloquent query (avoids MaterialQuotaService::getInventory() which calls syncAllInventory() on empty)
        $allInventory = MaterialInventory::query()
            ->where('project_id', $project->id)
            ->with('material')
            ->orderBy('material_id')
            ->get();

        $lowStockCount = $allInventory->filter(fn (MaterialInventory $inv): bool => (bool) $inv->is_low_stock)->count();
        $outOfStockCount = $allInventory->filter(fn (MaterialInventory $inv): bool => (float) $inv->current_stock <= 0)->count();
        $totalInventory = $allInventory->count();

        $paginatedInventory = $allInventory->forPage($page, $perPage)->values()->map(function (MaterialInventory $inv): array {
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
                ] : null,
                'current_stock' => (float) $inv->current_stock,
                'min_stock_level' => (float) $inv->min_stock_level,
                'is_low_stock' => (bool) $inv->is_low_stock,
                'updated_at' => $inv->updated_at?->toIso8601String(),
            ];
        })->all();

        $payload = [
            'project' => [
                'id' => $project->id,
                'code' => $project->code,
                'name' => $project->name,
            ],
            'inventory' => [
                'data' => $paginatedInventory,
                'summary' => [
                    'total_items' => $totalInventory,
                    'low_stock_count' => $lowStockCount,
                    'out_of_stock' => $outOfStockCount,
                    'adequate' => max(0, $totalInventory - $lowStockCount - $outOfStockCount),
                ],
                'meta' => [
                    'current_page' => $page,
                    'per_page' => $perPage,
                    'total' => $totalInventory,
                    'last_page' => max(1, (int) ceil($totalInventory / $perPage)),
                ],
            ],
        ];

        if ($includeQuotas) {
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

        if ($includeWarnings) {
            $payload['warnings'] = $materialQuotaService->getWarnings($project->id);
        }

        return Response::json($payload);
    }
}
