<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Read;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpRedactor;
use App\Models\Equipment;
use App\Models\EquipmentAllocation;
use App\Models\Project;
use App\Services\AuthorizationService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class EquipmentInspectTool extends Tool
{
    protected string $name = 'equipment_inspect';

    protected string $title = 'Kiểm tra thiết bị & phân bổ (Read-Only)';

    protected string $description = 'Tra cứu danh sách thiết bị toàn công ty hoặc thiết bị đã phân bổ theo dự án, kèm số lượng còn lại và thông tin phân bổ (đã redact thông tin user). 100% chỉ đọc.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('Lọc thiết bị đã phân bổ cho ID dự án cụ thể (tùy chọn).'),
            'status' => $schema->string()->description('Lọc theo trạng thái thiết bị (draft, available, in_use, maintenance, retired...).'),
            'category' => $schema->string()->description('Lọc theo danh mục thiết bị.'),
            'type' => $schema->string()->description('Lọc theo loại thiết bị (owned, rented).'),
            'allocation_status' => $schema->string()->description('Lọc trạng thái phân bổ khi có project_id (VD: active, returned).'),
            'active_only' => $schema->boolean()->description('Chỉ lấy thiết bị đang sẵn sàng hoặc đang sử dụng (available, in_use).'),
            'search' => $schema->string()->description('Tìm kiếm theo tên, mã hoặc danh mục thiết bị.'),
            'page' => $schema->integer()->description('Số trang (mặc định 1).')->min(1),
            'per_page' => $schema->integer()->description('Số bản ghi mỗi trang (mặc định 20, tối đa 100).')->min(1)->max(100),
        ];
    }

    public function handle(Request $request, McpAuthorizer $authorizer, AuthorizationService $authz): Response
    {
        $projectId = $request->get('project_id') !== null ? (int) $request->get('project_id') : null;
        $project = null;

        if ($projectId !== null && $projectId > 0) {
            $project = Project::find($projectId);
            if (! $project instanceof Project) {
                return Response::error("Không tìm thấy dự án #{$projectId}.");
            }
        }

        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        // CRM 1:1 parity: allow both EQUIPMENT_VIEW and COMPANY_ASSET_VIEW (so Accountant can view assets & equipment).
        $canView = $authz->can($ctx->user, Permissions::EQUIPMENT_VIEW, $project)
            || $authz->can($ctx->user, Permissions::COMPANY_ASSET_VIEW, $project)
            || $authz->can($ctx->user, Permissions::COMPANY_ASSET_VIEW);

        if (! $canView) {
            $scope = $project instanceof Project ? " cho dự án #{$project->id}" : '';

            return Response::error("Người dùng không có quyền 'equipment.view' hoặc 'company_asset.view'{$scope}.");
        }

        $page = max(1, (int) $request->get('page', 1));
        $perPage = max(1, min(100, (int) $request->get('per_page', 20)));
        $status = $request->get('status');
        $category = $request->get('category');
        $type = $request->get('type');
        $allocationStatus = is_string($request->get('allocation_status')) && trim((string) $request->get('allocation_status')) !== ''
            ? trim((string) $request->get('allocation_status'))
            : null;
        $activeOnly = (bool) $request->get('active_only', false);
        $search = $request->get('search');

        // Read-only Eloquent query mirroring EquipmentService::getEquipment() / getEquipmentByProject()
        // with explicit pagination (per_page/page) and User PII redaction.
        $query = Equipment::query()->with(['assignedTo', 'supplier:id,name,code']);

        if ($project instanceof Project) {
            $query->whereHas('allocations', function ($q) use ($project, $allocationStatus) {
                $q->where('project_id', $project->id);
                if ($allocationStatus !== null) {
                    $q->where('status', $allocationStatus);
                }
            })->with([
                'allocations' => function ($q) use ($project) {
                    $q->where('project_id', $project->id)
                        ->with(['allocatedTo', 'creator'])
                        ->orderByDesc('start_date');
                },
            ]);
        }

        if ($activeOnly) {
            $query->whereIn('status', ['available', 'in_use']);
        }

        if (is_string($search) && trim($search) !== '') {
            $keyword = trim($search);
            $query->where(function ($q) use ($keyword) {
                $q->where('name', 'like', "%{$keyword}%")
                    ->orWhere('code', 'like', "%{$keyword}%")
                    ->orWhere('category', 'like', "%{$keyword}%");
            });
        }

        if (is_string($category) && trim($category) !== '') {
            $query->where('category', trim($category));
        }

        if (is_string($type) && trim($type) !== '') {
            $query->where('type', trim($type));
        }

        if (is_string($status) && trim($status) !== '') {
            $query->where('status', trim($status));
        }

        $paginator = $query->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);

        $items = $paginator->getCollection()->map(function (Equipment $equipment) use ($project): array {
            $row = [
                'id' => $equipment->id,
                'uuid' => $equipment->uuid,
                'code' => $equipment->code,
                'name' => $equipment->name,
                'type' => $equipment->type,
                'category' => $equipment->category,
                'brand' => $equipment->brand,
                'model' => $equipment->model,
                'serial_number' => $equipment->serial_number,
                'unit' => $equipment->unit,
                'quantity' => (int) $equipment->quantity,
                'remaining_quantity' => (int) $equipment->remaining_quantity,
                'purchase_price' => $equipment->purchase_price !== null ? (float) $equipment->purchase_price : null,
                'rental_rate_per_day' => $equipment->rental_rate_per_day !== null ? (float) $equipment->rental_rate_per_day : null,
                'status' => $equipment->status,
                'location' => $equipment->location,
                'project_id' => $equipment->project_id,
                'supplier' => $equipment->supplier ? [
                    'id' => $equipment->supplier->id,
                    'code' => $equipment->supplier->code,
                    'name' => $equipment->supplier->name,
                ] : null,
                'assigned_to' => $equipment->assignedTo ? McpRedactor::redactUser($equipment->assignedTo) : null,
            ];

            if ($project instanceof Project) {
                $row['allocations'] = $equipment->allocations->map(fn (EquipmentAllocation $alloc): array => [
                    'id' => $alloc->id,
                    'project_id' => $alloc->project_id,
                    'allocation_type' => $alloc->allocation_type,
                    'quantity' => (int) $alloc->quantity,
                    'status' => $alloc->status,
                    'start_date' => $alloc->start_date?->toDateString(),
                    'end_date' => $alloc->end_date?->toDateString(),
                    'handover_date' => $alloc->handover_date?->toDateString(),
                    'return_date' => $alloc->return_date?->toDateString(),
                    'rental_fee' => $alloc->rental_fee !== null ? (float) $alloc->rental_fee : null,
                    'allocated_to' => $alloc->allocatedTo ? McpRedactor::redactUser($alloc->allocatedTo) : null,
                    'creator' => $alloc->creator ? McpRedactor::redactUser($alloc->creator) : null,
                ])->values()->all();
            }

            return $row;
        })->values()->all();

        return Response::json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }
}
