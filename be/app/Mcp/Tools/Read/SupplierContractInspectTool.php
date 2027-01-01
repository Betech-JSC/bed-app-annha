<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Read;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Models\Project;
use App\Models\Supplier;
use App\Models\SupplierAcceptance;
use App\Models\SupplierContract;
use App\Services\AuthorizationService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class SupplierContractInspectTool extends Tool
{
    protected string $name = 'supplier_contract_inspect';

    protected string $title = 'Kiểm tra nhà cung cấp & hợp đồng (Read-Only)';

    protected string $description = 'Tra cứu nhà cung cấp kèm hợp đồng (SupplierContract) và nghiệm thu (SupplierAcceptance) bằng truy vấn Eloquent chỉ đọc, tuyệt đối không ghi DB.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('Lọc hợp đồng / nghiệm thu theo ID dự án (tùy chọn).'),
            'supplier_id' => $schema->integer()->description('Lọc theo ID nhà cung cấp cụ thể (tùy chọn).'),
            'status' => $schema->string()->description('Lọc theo trạng thái nhà cung cấp (tùy chọn).'),
            'include_cancelled' => $schema->boolean()->description('Có bao gồm hợp đồng / nghiệm thu đã hủy (cancelled) hoặc bị từ chối (rejected) hay không (mặc định false).'),
            'search' => $schema->string()->description('Tìm kiếm theo tên, mã, người liên hệ hoặc số điện thoại nhà cung cấp.'),
            'page' => $schema->integer()->description('Số trang (mặc định 1).')->min(1),
            'per_page' => $schema->integer()->description('Số bản ghi mỗi trang (mặc định 20, tối đa 100).')->min(1)->max(100),
        ];
    }

    public function handle(Request $request, McpAuthorizer $authorizer, AuthorizationService $authz): Response
    {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $projectId = $request->get('project_id') !== null ? (int) $request->get('project_id') : null;
        $project = null;

        if ($projectId !== null && $projectId > 0) {
            $project = Project::find($projectId);
            if (! $project instanceof Project) {
                return Response::error("Không tìm thấy dự án #{$projectId}.");
            }
        }

        $canViewFinancials = $authz->can($ctx->user, Permissions::SUPPLIER_VIEW, $project)
            || $authz->can($ctx->user, Permissions::SUPPLIER_CONTRACT_VIEW, $project)
            || $authz->can($ctx->user, Permissions::FINANCE_VIEW, $project);
        $canView = $canViewFinancials
            || $authz->can($ctx->user, Permissions::MATERIAL_VIEW, $project);

        if (! $canView) {
            return Response::error("Người dùng không có quyền 'suppliers.view', 'supplier.contract.view', 'finance.view' hoặc 'material.view'.");
        }

        $page = max(1, (int) $request->get('page', 1));
        $perPage = max(1, min(100, (int) $request->get('per_page', 20)));
        $supplierId = $request->get('supplier_id') !== null ? (int) $request->get('supplier_id') : null;
        $status = $request->get('status');
        $includeCancelled = filter_var($request->get('include_cancelled', false), FILTER_VALIDATE_BOOLEAN);
        $search = $request->get('search');

        // CRITICAL: Read-only Eloquent query — NEVER call SupplierService::getSuppliers()
        // because it invokes $supplier->recalculateFinancials() which writes to DB!
        $query = Supplier::query()->with([
            'contracts' => function ($q) use ($project, $includeCancelled) {
                if ($project instanceof Project) {
                    $q->where('project_id', $project->id);
                }
                if (! $includeCancelled) {
                    $q->where(fn ($sq) => $sq->whereNull('status')->orWhereNotIn('status', ['cancelled', 'rejected']));
                }
                $q->orderByDesc('contract_date');
            },
            'acceptances' => function ($q) use ($project, $includeCancelled) {
                if ($project instanceof Project) {
                    $q->where('project_id', $project->id);
                }
                if (! $includeCancelled) {
                    $q->where(fn ($sq) => $sq->whereNull('status')->orWhereNotIn('status', ['cancelled', 'rejected']));
                }
                $q->orderByDesc('acceptance_date');
            },
        ])->orderBy('name');

        if ($supplierId !== null && $supplierId > 0) {
            $query->where('id', $supplierId);
        }

        if ($project instanceof Project) {
            $query->where(function ($q) use ($project, $includeCancelled) {
                $q->whereHas('contracts', function ($cq) use ($project, $includeCancelled) {
                    $cq->where('project_id', $project->id);
                    if (! $includeCancelled) {
                        $cq->where(fn ($sq) => $sq->whereNull('status')->orWhereNotIn('status', ['cancelled', 'rejected']));
                    }
                })->orWhereHas('acceptances', function ($aq) use ($project, $includeCancelled) {
                    $aq->where('project_id', $project->id);
                    if (! $includeCancelled) {
                        $aq->where(fn ($sq) => $sq->whereNull('status')->orWhereNotIn('status', ['cancelled', 'rejected']));
                    }
                });
            });
        }

        if (is_string($status) && trim($status) !== '') {
            $query->where('status', trim($status));
        }

        if (is_string($search) && trim($search) !== '') {
            $keyword = trim($search);
            $query->where(function ($q) use ($keyword) {
                $q->where('name', 'like', "%{$keyword}%")
                    ->orWhere('code', 'like', "%{$keyword}%")
                    ->orWhere('contact_person', 'like', "%{$keyword}%")
                    ->orWhere('phone', 'like', "%{$keyword}%");
            });
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        $items = $paginator->getCollection()->map(function (Supplier $supplier) use ($canViewFinancials): array {
            return [
                'id' => $supplier->id,
                'uuid' => $supplier->uuid,
                'code' => $supplier->code,
                'name' => $supplier->name,
                'category' => $supplier->category,
                'contact_person' => $supplier->contact_person,
                'phone' => $supplier->phone,
                'email' => $supplier->email,
                'tax_code' => $supplier->tax_code,
                'status' => $supplier->status,
                'total_debt' => $canViewFinancials ? (float) $supplier->total_debt : null,
                'total_paid' => $canViewFinancials ? (float) $supplier->total_paid : null,
                'remaining_debt' => $canViewFinancials ? (float) $supplier->remaining_debt : null,
                'contracts' => $supplier->contracts->map(fn (SupplierContract $c): array => [
                    'id' => $c->id,
                    'project_id' => $c->project_id,
                    'contract_number' => $c->contract_number,
                    'contract_name' => $c->contract_name,
                    'contract_date' => $c->contract_date?->toDateString(),
                    'start_date' => $c->start_date?->toDateString(),
                    'end_date' => $c->end_date?->toDateString(),
                    'contract_value' => $canViewFinancials ? (float) $c->contract_value : null,
                    'advance_payment' => $canViewFinancials ? (float) $c->advance_payment : null,
                    'status' => $c->status,
                ])->values()->all(),
                'acceptances' => $supplier->acceptances->map(fn (SupplierAcceptance $a): array => [
                    'id' => $a->id,
                    'project_id' => $a->project_id,
                    'supplier_contract_id' => $a->supplier_contract_id,
                    'acceptance_number' => $a->acceptance_number,
                    'acceptance_name' => $a->acceptance_name,
                    'acceptance_date' => $a->acceptance_date?->toDateString(),
                    'accepted_quantity' => (float) $a->accepted_quantity,
                    'quantity_unit' => $a->quantity_unit,
                    'accepted_amount' => $canViewFinancials ? (float) $a->accepted_amount : null,
                    'quality_score' => $a->quality_score !== null ? (float) $a->quality_score : null,
                    'status' => $a->status,
                ])->values()->all(),
            ];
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
