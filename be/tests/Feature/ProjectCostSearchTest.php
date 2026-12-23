<?php

namespace Tests\Feature;

use App\Models\Cost;
use App\Models\CostGroup;
use App\Models\Material;
use App\Models\MaterialBill;
use App\Models\MaterialBillItem;
use App\Models\Project;
use App\Models\Subcontractor;
use App\Models\SubcontractorPayment;
use App\Models\Supplier;
use App\Models\User;
use App\Services\MaterialBillService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProjectCostSearchTest extends TestCase
{
    use DatabaseTransactions;

    protected User $owner;
    protected Project $project;
    protected CostGroup $groupSteel;
    protected CostGroup $groupConcrete;
    protected CostGroup $groupLabor;
    protected Cost $standaloneCost;
    protected Cost $billCost;
    protected Cost $subPayCost;
    protected Cost $wildcardCost;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['owner' => true]);

        $this->project = Project::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Dự án Test Tìm Kiếm Chi Phí',
            'code' => 'PRJ-SRCH-' . uniqid(),
            'status' => 'in_progress',
            'customer_id' => $this->owner->id,
            'created_by' => $this->owner->id,
        ]);

        $this->groupSteel = CostGroup::create([
            'name' => 'Sắt xây dựng ' . uniqid(),
            'code' => 'SAT-' . uniqid(),
            'is_active' => true,
        ]);
        $this->groupConcrete = CostGroup::create([
            'name' => 'Bê tông thương phẩm ' . uniqid(),
            'code' => 'BT-' . uniqid(),
            'is_active' => true,
        ]);
        $this->groupLabor = CostGroup::create([
            'name' => 'Nhân công ' . uniqid(),
            'code' => 'NC-' . uniqid(),
            'is_active' => true,
        ]);

        // 1. Standalone expense voucher ("phiếu chi")
        $this->standaloneCost = Cost::create([
            'project_id' => $this->project->id,
            'cost_group_id' => $this->groupConcrete->id,
            'name' => 'Chi đổ bê tông sàn tầng 2',
            'description' => 'Xe bơm cần 37m và phụ gia đông kết nhanh',
            'amount' => 57737000,
            'cost_date' => '2026-08-04',
            'status' => 'approved',
            'created_by' => $this->owner->id,
        ]);

        // 2. Material bill voucher ("phiếu nhập") synced to Cost
        $supplier = Supplier::create([
            'name' => 'Công ty Thép Hòa Phát Miền Nam',
            'status' => 'active',
        ]);
        $material = Material::create([
            'name' => 'Thép phi 16 CB400V',
            'code' => 'MAT-D16-' . uniqid(),
            'cost_group_id' => $this->groupSteel->id,
            'unit' => 'cây',
            'unit_price' => 250000,
        ]);
        $bill = MaterialBill::create([
            'project_id' => $this->project->id,
            'supplier_id' => $supplier->id,
            'cost_group_id' => $this->groupSteel->id,
            'bill_number' => 'PVT-2026-9981',
            'bill_date' => '2026-08-04',
            'total_amount' => 86061000,
            'notes' => 'Giao hàng cổng sau công trình lúc 7h sáng',
            'status' => 'approved',
            'created_by' => $this->owner->id,
        ]);
        MaterialBillItem::create([
            'material_bill_id' => $bill->id,
            'material_id' => $material->id,
            'quantity' => 100,
            'unit_price' => 860610,
            'total_price' => 86061000,
        ]);
        app(MaterialBillService::class)->ensureLinkedCost($bill, $this->owner);
        $this->billCost = Cost::where('material_bill_id', $bill->id)->firstOrFail();

        // 3. Subcontractor payment voucher synced to Cost
        $subcontractor = Subcontractor::create([
            'project_id' => $this->project->id,
            'name' => 'Đội thợ nề Minh Tuấn',
            'category' => 'Nhân công',
            'total_quote' => 50000000,
            'created_by' => $this->owner->id,
        ]);
        $subPayment = SubcontractorPayment::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $this->project->id,
            'subcontractor_id' => $subcontractor->id,
            'payment_number' => 'NTP-2026-771',
            'payment_stage' => 'Tạm ứng đợt 2 xây tường bao',
            'amount' => 10000000,
            'payment_date' => '2026-08-03',
            'description' => 'Thanh toán khối lượng hoàn thành tầng 1',
            'status' => 'pending_management_approval',
            'created_by' => $this->owner->id,
        ]);
        $this->subPayCost = Cost::where('subcontractor_payment_id', $subPayment->id)->firstOrFail();
        // Keep cost.description distinct from subcontractor_payment.description to prove search covers both
        $this->subPayCost->update(['description' => 'Chi tạm ứng nhân công tuần 1']);

        // 4. Cost containing literal SQL LIKE wildcards in description
        $this->wildcardCost = Cost::create([
            'project_id' => $this->project->id,
            'cost_group_id' => $this->groupConcrete->id,
            'name' => 'Phụ phí chiết khấu đặc biệt',
            'description' => 'Giảm 10%_VAT cho đợt giao đầu',
            'amount' => 770000,
            'cost_date' => '2026-08-02',
            'status' => 'draft',
            'created_by' => $this->owner->id,
        ]);
    }

    public function test_api_search_by_name_and_description(): void
    {
        // Search by name (case-insensitive)
        $resName = $this->actingAs($this->owner)
            ->getJson("/api/projects/{$this->project->id}/costs?search=" . urlencode('BÊ TÔNG SÀN TẦNG 2'));

        $resName->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $this->standaloneCost->id)
            ->assertJsonPath('meta.total_amount', 57737000);

        // Search by description (nội dung)
        $resDesc = $this->actingAs($this->owner)
            ->getJson("/api/projects/{$this->project->id}/costs?search=" . urlencode('phụ gia đông kết'));

        $resDesc->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $this->standaloneCost->id);
    }

    public function test_api_search_by_linked_material_bill_and_subcontractor_payment(): void
    {
        // Search by MaterialBill bill_number
        $resBillNumber = $this->actingAs($this->owner)
            ->getJson("/api/projects/{$this->project->id}/costs?search=" . urlencode('PVT-2026-9981'));
        $resBillNumber->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $this->billCost->id);

        // Search by MaterialBill item material name
        $resMaterialItem = $this->actingAs($this->owner)
            ->getJson("/api/projects/{$this->project->id}/costs?search=" . urlencode('CB400V'));
        $resMaterialItem->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $this->billCost->id);

        // Search by MaterialBill notes
        $resBillNotes = $this->actingAs($this->owner)
            ->getJson("/api/projects/{$this->project->id}/costs?search=" . urlencode('cổng sau công trình'));
        $resBillNotes->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $this->billCost->id);

        // Search by SubcontractorPayment stage & description
        $resSubStage = $this->actingAs($this->owner)
            ->getJson("/api/projects/{$this->project->id}/costs?search=" . urlencode('xây tường bao'));
        $resSubStage->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $this->subPayCost->id);

        $resSubDesc = $this->actingAs($this->owner)
            ->getJson("/api/projects/{$this->project->id}/costs?search=" . urlencode('khối lượng hoàn thành tầng 1'));
        $resSubDesc->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $this->subPayCost->id);

        // Search by voucher ID (#id)
        $resById = $this->actingAs($this->owner)
            ->getJson("/api/projects/{$this->project->id}/costs?search=" . urlencode('#' . $this->standaloneCost->id));
        $resById->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $this->standaloneCost->id);
    }

    public function test_api_search_escapes_sql_like_wildcards_and_combines_with_filters(): void
    {
        // Literal "%" should only match wildcardCost ("10%_VAT"), NOT all costs
        $resPercent = $this->actingAs($this->owner)
            ->getJson("/api/projects/{$this->project->id}/costs?search=" . urlencode('10%_VAT'));
        $resPercent->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $this->wildcardCost->id)
            ->assertJsonPath('meta.total_amount', 770000);

        // Combine search + status + category group filter
        $resCombined = $this->actingAs($this->owner)
            ->getJson("/api/projects/{$this->project->id}/costs?search=" . urlencode('bê tông') . "&status=approved&category=group_{$this->groupConcrete->id}");
        $resCombined->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $this->standaloneCost->id);

        // Same search with mismatched status returns 0 and total_amount 0
        $resMismatch = $this->actingAs($this->owner)
            ->getJson("/api/projects/{$this->project->id}/costs?search=" . urlencode('Xe bơm cần 37m') . "&status=draft");
        $resMismatch->assertOk()
            ->assertJsonCount(0, 'data.data')
            ->assertJsonPath('meta.total_amount', 0);

        // Whitespace-only search does not filter out records
        $resBlank = $this->actingAs($this->owner)
            ->getJson("/api/projects/{$this->project->id}/costs?search=" . urlencode('   ') . '&limit=2');
        $resBlank->assertOk()
            ->assertJsonPath('data.total', 4)
            ->assertJsonCount(2, 'data.data');
    }

    public function test_crm_project_show_includes_searchable_cost_and_linked_voucher_fields(): void
    {
        $inertiaVersion = (new \App\Http\Middleware\HandleInertiaRequests())->version(request()) ?? '';

        $response = $this->actingAs($this->owner, 'admin')
            ->get("/projects/{$this->project->id}?tab=costs", [
                'X-Inertia' => 'true',
                'X-Inertia-Version' => $inertiaVersion,
                'X-Requested-With' => 'XMLHttpRequest',
            ]);

        $response->assertOk();
        $page = $response->json();
        $costs = collect($page['props']['financeData']['costs'] ?? []);

        $this->assertCount(4, $costs);

        $standalone = $costs->firstWhere('id', $this->standaloneCost->id);
        $this->assertSame('Chi đổ bê tông sàn tầng 2', $standalone['name']);
        $this->assertSame('Xe bơm cần 37m và phụ gia đông kết nhanh', $standalone['description']);

        $billItem = $costs->firstWhere('id', $this->billCost->id);
        $this->assertSame('PVT-2026-9981', $billItem['material_bill']['bill_number']);
        $this->assertSame('Giao hàng cổng sau công trình lúc 7h sáng', $billItem['material_bill']['notes']);
        $this->assertSame('Thép phi 16 CB400V', $billItem['material_bill']['items'][0]['material']['name']);

        $subItem = $costs->firstWhere('id', $this->subPayCost->id);
        $this->assertSame('NTP-2026-771', $subItem['subcontractor_payment']['payment_number']);
        $this->assertSame('Tạm ứng đợt 2 xây tường bao', $subItem['subcontractor_payment']['payment_stage']);
        $this->assertSame('Thanh toán khối lượng hoàn thành tầng 1', $subItem['subcontractor_payment']['description']);
    }
}
