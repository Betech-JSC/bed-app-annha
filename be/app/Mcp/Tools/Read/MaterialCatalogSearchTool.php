<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Read;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Models\Material;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class MaterialCatalogSearchTool extends Tool
{
    protected string $name = 'material_catalog_search';

    protected string $title = 'Tra cứu danh mục & đơn giá vật tư (Read-Only)';

    protected string $description = 'Tìm kiếm danh mục vật tư toàn công ty (Material) kèm nhóm chi phí (CostGroup), đơn vị tính và đơn giá chuẩn (unit_price). 100% chỉ đọc, không ghi DB.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'search' => $schema->string()->description('Từ khóa tìm kiếm theo tên, mã, danh mục, mô tả vật tư hoặc tên nhóm chi phí.'),
            'category' => $schema->string()->description('Lọc theo danh mục vật tư (category).'),
            'cost_group_id' => $schema->integer()->description('Lọc theo ID nhóm chi phí (cost_group_id).'),
            'status' => $schema->string()->description('Lọc theo trạng thái vật tư (mặc định "active"; truyền "all" để lấy tất cả trạng thái).'),
            'page' => $schema->integer()->description('Số trang (mặc định 1).')->min(1),
            'per_page' => $schema->integer()->description('Số bản ghi mỗi trang (mặc định 20, tối đa 100).')->min(1)->max(100),
        ];
    }

    public function handle(Request $request, McpAuthorizer $authorizer): Response
    {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read', Permissions::MATERIAL_VIEW);
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $page = max(1, (int) $request->get('page', 1));
        $perPage = max(1, min(100, (int) $request->get('per_page', 20)));
        $search = $request->get('search');
        $category = $request->get('category');
        $costGroupId = $request->get('cost_group_id') !== null ? (int) $request->get('cost_group_id') : null;
        $rawStatus = $request->get('status');
        $status = (is_string($rawStatus) && trim($rawStatus) !== '') ? trim($rawStatus) : 'active';

        $query = Material::query()
            ->with('costGroup:id,name')
            ->orderBy('name')
            ->orderBy('id');

        if (strtolower($status) !== 'all') {
            $query->where('status', $status);
        }

        if (is_string($category) && trim($category) !== '') {
            $query->where('category', trim($category));
        }

        if ($costGroupId !== null && $costGroupId > 0) {
            $query->where('cost_group_id', $costGroupId);
        }

        if (is_string($search) && trim($search) !== '') {
            $keyword = trim($search);
            $query->where(function ($q) use ($keyword) {
                $q->where('name', 'like', "%{$keyword}%")
                    ->orWhere('code', 'like', "%{$keyword}%")
                    ->orWhere('category', 'like', "%{$keyword}%")
                    ->orWhere('description', 'like', "%{$keyword}%")
                    ->orWhereHas('costGroup', function ($cg) use ($keyword) {
                        $cg->where('name', 'like', "%{$keyword}%");
                    });
            });
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $totalActiveCatalog = Material::query()->where('status', 'active')->count();

        $items = $paginator->getCollection()->map(function (Material $m): array {
            return [
                'id' => $m->id,
                'code' => $m->code,
                'name' => $m->name,
                'unit' => $m->unit,
                'category' => $m->category,
                'cost_group' => $m->costGroup ? [
                    'id' => $m->costGroup->id,
                    'name' => $m->costGroup->name,
                ] : null,
                'unit_price' => (float) $m->unit_price,
                'status' => $m->status,
                'description' => $m->description,
            ];
        })->values()->all();

        return Response::json([
            'data' => $items,
            'summary' => [
                'total_matched' => $paginator->total(),
                'total_active_catalog' => $totalActiveCatalog,
            ],
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }
}
