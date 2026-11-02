<?php

namespace Tests\Feature;

use App\Models\Cost;
use App\Models\CostGroup;
use App\Models\Material;
use App\Models\MaterialBill;
use App\Models\MaterialBillItem;
use App\Models\Project;
use App\Models\Supplier;
use App\Models\User;
use App\Services\MaterialBillService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class MaterialBillCostSyncTest extends TestCase
{
    use DatabaseTransactions;

    public function test_material_bill_syncs_to_single_consolidated_cost(): void
    {
        $user = User::factory()->create();
        $project = Project::create([
            'name' => 'Test Project',
            'code' => 'TEST-PRJ-' . uniqid(),
            'status' => 'in_progress',
            'customer_id' => $user->id,
            'created_by' => $user->id,
        ]);
        $supplier = Supplier::create(['name' => 'NCC Test ' . uniqid(), 'status' => 'active']);
        $group1 = CostGroup::create(['name' => 'CPQL ' . uniqid(), 'code' => 'G1-' . uniqid()]);
        $group2 = CostGroup::create(['name' => 'Sắt ' . uniqid(), 'code' => 'G2-' . uniqid()]);
        $mat1 = Material::create(['name' => 'Vật tư 1', 'cost_group_id' => $group1->id, 'unit' => 'cái', 'unit_price' => 100000]);
        $mat2 = Material::create(['name' => 'Vật tư 2', 'cost_group_id' => $group2->id, 'unit' => 'kg', 'unit_price' => 500000]);

        $bill = MaterialBill::create([
            'project_id' => $project->id,
            'supplier_id' => $supplier->id,
            'bill_number' => 'PVT-' . uniqid(),
            'bill_date' => now()->toDateString(),
            'total_amount' => 600000,
            'status' => 'draft',
            'created_by' => $user->id,
        ]);
        MaterialBillItem::create(['material_bill_id' => $bill->id, 'material_id' => $mat1->id, 'quantity' => 1, 'unit_price' => 100000, 'total_price' => 100000]);
        MaterialBillItem::create(['material_bill_id' => $bill->id, 'material_id' => $mat2->id, 'quantity' => 1, 'unit_price' => 500000, 'total_price' => 500000]);

        app(MaterialBillService::class)->ensureLinkedCost($bill);

        $costs = Cost::where('material_bill_id', $bill->id)->get();
        $this->assertCount(1, $costs);
        $this->assertEquals(600000, (float) $costs->first()->amount);
    }

    public function test_material_bill_cleans_up_and_consolidates_existing_split_costs(): void
    {
        $user = User::factory()->create();
        $project = Project::create([
            'name' => 'Test Project',
            'code' => 'TEST-PRJ-' . uniqid(),
            'status' => 'in_progress',
            'customer_id' => $user->id,
            'created_by' => $user->id,
        ]);
        $supplier = Supplier::create(['name' => 'NCC Test ' . uniqid(), 'status' => 'active']);
        $group = CostGroup::create(['name' => 'Group ' . uniqid(), 'code' => 'G-' . uniqid()]);
        $mat = Material::create(['name' => 'Vật tư', 'cost_group_id' => $group->id, 'unit' => 'cái', 'unit_price' => 500000]);

        $bill = MaterialBill::create([
            'project_id' => $project->id,
            'supplier_id' => $supplier->id,
            'bill_number' => 'PVT-' . uniqid(),
            'bill_date' => now()->toDateString(),
            'total_amount' => 500000,
            'status' => 'draft',
            'created_by' => $user->id,
        ]);
        MaterialBillItem::create(['material_bill_id' => $bill->id, 'material_id' => $mat->id, 'quantity' => 1, 'unit_price' => 500000, 'total_price' => 500000]);

        // Giả lập phiếu đã bị tách thành 2 bản ghi Cost cũ
        Cost::create(['project_id' => $project->id, 'material_bill_id' => $bill->id, 'name' => 'Cost 1', 'amount' => 200000, 'cost_date' => now(), 'status' => 'draft', 'created_by' => $user->id]);
        Cost::create(['project_id' => $project->id, 'material_bill_id' => $bill->id, 'name' => 'Cost 2', 'amount' => 300000, 'cost_date' => now(), 'status' => 'draft', 'created_by' => $user->id]);

        $this->assertCount(2, Cost::where('material_bill_id', $bill->id)->get());

        // Chạy đồng bộ lại
        app(MaterialBillService::class)->ensureLinkedCost($bill);

        $consolidatedCosts = Cost::where('material_bill_id', $bill->id)->get();
        $this->assertCount(1, $consolidatedCosts);
        $this->assertEquals(500000, (float) $consolidatedCosts->first()->amount);
    }

    public function test_cancelled_status_syncs_two_way_and_locks_editing(): void
    {
        $user = User::factory()->create(['owner' => true]);
        $project = Project::create([
            'name' => 'Test Cancel Project',
            'code' => 'TEST-CXL-' . uniqid(),
            'status' => 'in_progress',
            'customer_id' => $user->id,
            'created_by' => $user->id,
        ]);
        $supplier = Supplier::create(['name' => 'NCC Cancel ' . uniqid(), 'status' => 'active']);
        $group = CostGroup::create(['name' => 'Group ' . uniqid(), 'code' => 'GC-' . uniqid()]);
        $mat = Material::create(['name' => 'Vật tư CXL', 'cost_group_id' => $group->id, 'unit' => 'cái', 'unit_price' => 300000]);

        $bill = MaterialBill::create([
            'project_id' => $project->id,
            'supplier_id' => $supplier->id,
            'bill_number' => 'PVT-CXL-' . uniqid(),
            'bill_date' => now()->toDateString(),
            'total_amount' => 300000,
            'status' => 'rejected',
            'created_by' => $user->id,
        ]);
        MaterialBillItem::create(['material_bill_id' => $bill->id, 'material_id' => $mat->id, 'quantity' => 1, 'unit_price' => 300000, 'total_price' => 300000]);
        app(MaterialBillService::class)->ensureLinkedCost($bill);

        $cost = Cost::where('material_bill_id', $bill->id)->firstOrFail();
        $cost->status = 'cancelled';
        $cost->save();

        $this->assertEquals('cancelled', $cost->fresh()->status);
        $this->assertEquals('cancelled', $bill->fresh()->status);

        // Chặn chỉnh sửa và hoàn duyệt khi đã hủy
        $this->expectException(\Exception::class);
        app(\App\Services\FinancialService::class)->upsertCost(['name' => 'Hack Edit'], $cost->fresh(), $user);
    }

    public function test_approved_bills_export_excludes_linked_costs_and_sorts_by_date(): void
    {
        $user = User::factory()->create(['owner' => true]);
        $project = Project::create(['name' => 'P', 'code' => 'EXP-' . uniqid(), 'status' => 'in_progress', 'customer_id' => $user->id, 'created_by' => $user->id]);
        $group = CostGroup::create(['name' => 'G ' . uniqid(), 'code' => 'GE-' . uniqid()]);
        $mat = Material::create(['name' => 'VT', 'cost_group_id' => $group->id, 'unit' => 'kg', 'unit_price' => 100000]);

        $standaloneCost = Cost::create(['project_id' => $project->id, 'cost_group_id' => $group->id, 'name' => 'CP độc lập', 'amount' => 400000, 'cost_date' => '2026-09-10', 'status' => 'approved', 'created_by' => $user->id]);
        $bill = MaterialBill::create(['project_id' => $project->id, 'bill_number' => 'PVT-EXP-' . uniqid(), 'bill_date' => '2026-09-15', 'total_amount' => 250000, 'status' => 'approved', 'created_by' => $user->id]);
        MaterialBillItem::create(['material_bill_id' => $bill->id, 'material_id' => $mat->id, 'quantity' => 1, 'unit_price' => 250000, 'total_price' => 250000]);
        app(MaterialBillService::class)->ensureLinkedCost($bill);
        $linkedCost = Cost::where('material_bill_id', $bill->id)->firstOrFail();

        $ctrl = app(\App\Http\Controllers\Admin\CrmApprovalController::class);
        $method = new \ReflectionMethod($ctrl, 'collectApprovedBills');
        $method->setAccessible(true);
        $bills = collect($method->invoke($ctrl, '2026-09-01', '2026-09-30', 'all'));

        // Không được chứa bản ghi Cost liên kết (tránh trùng với MaterialBill gốc)
        $this->assertFalse($bills->contains('code', 'COST-' . $linkedCost->id));
        // Ngày 15/09/2026 (MaterialBill) phải xếp trước ngày 10/09/2026 (Cost độc lập)
        $filtered = $bills->whereIn('code', [$bill->bill_number, 'COST-' . $standaloneCost->id])->values();
        $this->assertSame([$bill->bill_number, 'COST-' . $standaloneCost->id], $filtered->pluck('code')->all());
    }
}
