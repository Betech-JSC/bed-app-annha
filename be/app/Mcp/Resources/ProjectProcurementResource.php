<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Models\Cost;
use App\Models\EquipmentAllocation;
use App\Models\EquipmentRental;
use App\Models\MaterialBill;
use App\Models\MaterialInventory;
use App\Models\Project;
use App\Models\Subcontractor;
use App\Models\Supplier;
use App\Models\SupplierContract;
use App\Services\MaterialQuotaService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Support\UriTemplate;

class ProjectProcurementResource extends Resource implements HasUriTemplate
{
    protected string $name = 'project_procurement';

    protected string $title = 'Vật tư, Kho, Nhà cung cấp, Thầu phụ & Thiết bị';

    protected string $description = 'Trả về dữ liệu cung ứng (100% chỉ đọc, không ghi DB): định mức vật tư, tồn kho, cảnh báo, phiếu vật tư, thầu phụ, nhà cung cấp và thiết bị phân bổ/thuê.';

    protected string $mimeType = 'application/json';

    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('bedcrm://projects/{id}/procurement');
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        MaterialQuotaService $quotaService
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $projectId = (int) $request->get('id');
        if ($projectId <= 0) {
            return Response::error('Tham số project id không hợp lệ.');
        }

        $project = Project::find($projectId);
        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        try {
            $authorizer->authorize($ctx, 'mcp:read', Permissions::MATERIAL_VIEW, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        // MaterialQuotaService::getQuotas() and getWarnings() are verified 100% read-only.
        $quotas = $quotaService->getQuotas($project->id);
        $warnings = $quotaService->getWarnings($project->id);

        // Read-only inventory query (intentionally avoids MaterialQuotaService::getInventory()
        // because that method calls syncAllInventory() which writes to DB when empty).
        $inventoryRows = MaterialInventory::query()
            ->where('project_id', $project->id)
            ->with('material')
            ->orderBy('material_id')
            ->get();

        $lowStock = $inventoryRows->filter(fn (MaterialInventory $inv): bool => (bool) $inv->is_low_stock)->count();
        $outOfStock = $inventoryRows->filter(fn (MaterialInventory $inv): bool => (float) $inv->current_stock <= 0)->count();

        $inventory = [
            'inventory' => $inventoryRows->toArray(),
            'summary' => [
                'total_items' => $inventoryRows->count(),
                'low_stock_count' => $lowStock,
                'out_of_stock' => $outOfStock,
                'adequate' => max(0, $inventoryRows->count() - $lowStock - $outOfStock),
            ],
        ];

        $materialBills = MaterialBill::query()
            ->where('project_id', $project->id)
            ->with(['supplier:id,name,code', 'items.material:id,name,code,unit'])
            ->orderByDesc('bill_date')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (MaterialBill $bill): array => [
                'id' => $bill->id,
                'bill_number' => $bill->bill_number,
                'bill_date' => $bill->bill_date?->toDateString(),
                'status' => $bill->status,
                'total_amount' => (float) $bill->total_amount,
                'supplier' => $bill->supplier ? [
                    'id' => $bill->supplier->id,
                    'name' => $bill->supplier->name,
                    'code' => $bill->supplier->code,
                ] : null,
                'items_count' => $bill->items->count(),
                'notes' => $bill->notes,
            ])
            ->all();

        $subcontractors = Subcontractor::query()
            ->where('project_id', $project->id)
            ->with(['contracts', 'payments', 'acceptances'])
            ->orderBy('name')
            ->get()
            ->map(fn (Subcontractor $sub): array => [
                'id' => $sub->id,
                'name' => $sub->name,
                'category' => $sub->category,
                'total_quote' => (float) ($sub->total_quote ?? 0),
                'total_paid' => (float) ($sub->total_paid ?? 0),
                'remaining_amount' => (float) $sub->remaining_amount,
                'progress_status' => $sub->progress_status,
                'payment_status' => $sub->payment_status,
                'contracts_count' => $sub->contracts->count(),
                'payments_count' => $sub->payments->count(),
                'acceptances_count' => $sub->acceptances->count(),
            ])
            ->all();

        // Read-only Supplier query — NEVER call SupplierService::getSuppliers() (it writes to DB via recalculateFinancials()).
        $supplierIds = collect()
            ->merge(MaterialBill::where('project_id', $project->id)->whereNotNull('supplier_id')->pluck('supplier_id'))
            ->merge(SupplierContract::where('project_id', $project->id)->whereNotNull('supplier_id')->pluck('supplier_id'))
            ->merge(Cost::where('project_id', $project->id)->whereNotNull('supplier_id')->pluck('supplier_id'))
            ->unique()
            ->filter()
            ->values()
            ->all();

        $suppliers = $supplierIds === []
            ? []
            : Supplier::query()
                ->whereIn('id', $supplierIds)
                ->with([
                    'contracts' => fn ($q) => $q->where('project_id', $project->id),
                    'acceptances' => fn ($q) => $q->where('project_id', $project->id),
                ])
                ->orderBy('name')
                ->get()
                ->map(fn (Supplier $supplier): array => [
                    'id' => $supplier->id,
                    'code' => $supplier->code,
                    'name' => $supplier->name,
                    'category' => $supplier->category,
                    'contact_person' => $supplier->contact_person,
                    'phone' => $supplier->phone,
                    'email' => $supplier->email,
                    'status' => $supplier->status,
                    'total_debt' => (float) ($supplier->total_debt ?? 0),
                    'total_paid' => (float) ($supplier->total_paid ?? 0),
                    'remaining_debt' => (float) $supplier->remaining_debt,
                    'contracts' => $supplier->contracts->toArray(),
                    'acceptances' => $supplier->acceptances->toArray(),
                ])
                ->all();

        $equipmentAllocations = EquipmentAllocation::query()
            ->where('project_id', $project->id)
            ->with(['equipment:id,name,code,status'])
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map(fn (EquipmentAllocation $alloc): array => [
                'id' => $alloc->id,
                'equipment_id' => $alloc->equipment_id,
                'equipment_name' => $alloc->equipment?->name,
                'equipment_code' => $alloc->equipment?->code,
                'allocation_type' => $alloc->allocation_type,
                'quantity' => (int) ($alloc->quantity ?? 0),
                'start_date' => $alloc->start_date?->toDateString(),
                'end_date' => $alloc->end_date?->toDateString(),
                'rental_fee' => $alloc->rental_fee !== null ? (float) $alloc->rental_fee : null,
                'status' => $alloc->status,
            ])
            ->all();

        $equipmentRentals = EquipmentRental::query()
            ->where('project_id', $project->id)
            ->with(['equipment:id,name,code', 'supplier:id,name'])
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map(fn (EquipmentRental $rental): array => [
                'id' => $rental->id,
                'equipment_id' => $rental->equipment_id,
                'equipment_name' => $rental->equipment_name ?: $rental->equipment?->name,
                'supplier_name' => $rental->supplier?->name,
                'quantity' => (int) ($rental->quantity ?? 0),
                'unit_price' => (float) ($rental->unit_price ?? 0),
                'total_cost' => (float) ($rental->total_cost ?? 0),
                'rental_start_date' => $rental->rental_start_date?->toDateString(),
                'rental_end_date' => $rental->rental_end_date?->toDateString(),
                'status' => $rental->status,
            ])
            ->all();

        return Response::json([
            'project' => [
                'id' => $project->id,
                'code' => $project->code,
                'name' => $project->name,
            ],
            'quotas' => $quotas,
            'inventory' => $inventory,
            'warnings' => $warnings,
            'material_bills' => $materialBills,
            'subcontractors' => $subcontractors,
            'suppliers' => $suppliers,
            'equipment' => [
                'allocations' => $equipmentAllocations,
                'rentals' => $equipmentRentals,
            ],
        ]);
    }
}
