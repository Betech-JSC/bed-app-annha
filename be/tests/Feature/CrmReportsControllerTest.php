<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\Permissions;
use App\Models\Contract;
use App\Models\Cost;
use App\Models\CostGroup;
use App\Models\Material;
use App\Models\MaterialBill;
use App\Models\MaterialBillItem;
use App\Models\MaterialQuota;
use App\Models\Permission;
use App\Models\Project;
use App\Models\ProjectPayment;
use App\Models\Role;
use App\Models\Subcontractor;
use App\Models\Supplier;
use App\Models\User;
use App\Services\CashflowAnalyticsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CrmReportsControllerTest extends TestCase
{
    use DatabaseTransactions;

    private User $superAdmin;

    private User $noPermUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdmin = User::factory()->create(['owner' => true]);
        $superRole = Role::firstOrCreate(['name' => 'super_admin']);
        $this->superAdmin->roles()->syncWithoutDetaching([$superRole->id]);

        $this->noPermUser = User::factory()->create(['owner' => false]);
    }

    private function createUserWithPermissions(array $permissionNames): User
    {
        $user = User::factory()->create(['owner' => false]);
        $role = Role::create(['name' => 'report_test_role_' . Str::random(8)]);
        $permIds = [];
        foreach ($permissionNames as $name) {
            $permIds[] = Permission::firstOrCreate(['name' => $name])->id;
        }
        $role->permissions()->sync($permIds);
        $user->roles()->sync([$role->id]);

        return $user;
    }

    public function test_unauthenticated_and_unauthorized_users_are_blocked_from_all_reports(): void
    {
        $routes = [
            '/reports/projects',
            '/reports/cashflow',
            '/reports/cashflow/realtime-data',
            '/reports/materials',
            '/reports/subcontractors',
            '/reports/suppliers',
        ];

        foreach ($routes as $url) {
            $guestResp = $this->get($url);
            $guestResp->assertRedirect();
        }

        foreach ($routes as $url) {
            $forbiddenResp = $this->actingAs($this->noPermUser, 'admin')->get($url);
            $forbiddenResp->assertStatus(403, "Expected 403 for no-permission user on {$url}");
        }
    }

    public function test_rbac_granularity_allows_matching_module_or_report_permissions(): void
    {
        $reportViewer = $this->createUserWithPermissions([Permissions::REPORT_VIEW]);
        foreach ([
            '/reports/projects',
            '/reports/cashflow',
            '/reports/cashflow/realtime-data',
            '/reports/materials',
            '/reports/subcontractors',
            '/reports/suppliers',
        ] as $url) {
            $this->actingAs($reportViewer, 'admin')->get($url)->assertOk();
        }

        // Material-only viewer can access /reports/materials but NOT /reports/suppliers or /reports/cashflow
        $materialViewer = $this->createUserWithPermissions([Permissions::MATERIAL_VIEW]);
        $this->actingAs($materialViewer, 'admin')->get('/reports/materials')->assertOk();
        $this->actingAs($materialViewer, 'admin')->get('/reports/suppliers')->assertStatus(403);
        $this->actingAs($materialViewer, 'admin')->get('/reports/cashflow')->assertStatus(403);

        // Supplier-only viewer can access /reports/suppliers but NOT /reports/materials
        $supplierViewer = $this->createUserWithPermissions([Permissions::SUPPLIER_VIEW]);
        $this->actingAs($supplierViewer, 'admin')->get('/reports/suppliers')->assertOk();
        $this->actingAs($supplierViewer, 'admin')->get('/reports/materials')->assertStatus(403);

        // Subcontractor-only viewer can access /reports/subcontractors but NOT /reports/suppliers
        $subViewer = $this->createUserWithPermissions([Permissions::SUBCONTRACTOR_VIEW]);
        $this->actingAs($subViewer, 'admin')->get('/reports/subcontractors')->assertOk();
        $this->actingAs($subViewer, 'admin')->get('/reports/suppliers')->assertStatus(403);

        // Operations / financial viewer can access /reports/cashflow and its realtime JSON endpoint
        $opsViewer = $this->createUserWithPermissions([Permissions::OPERATIONS_DASHBOARD_VIEW]);
        $this->actingAs($opsViewer, 'admin')->get('/reports/cashflow')->assertOk();
        $this->actingAs($opsViewer, 'admin')->getJson('/reports/cashflow/realtime-data')
            ->assertOk()
            ->assertJsonStructure(['stats', 'operatingCostMonthly', 'dailyNetCashflow', 'updated_at']);

        // Project viewer can access /reports/projects
        $projViewer = $this->createUserWithPermissions([Permissions::PROJECT_VIEW]);
        $this->actingAs($projViewer, 'admin')->get('/reports/projects')->assertOk();
    }

    public function test_all_five_reports_render_exact_inertia_components_and_match_ssot_data(): void
    {
        $suffix = Str::upper(Str::random(5));
        $costGroup = CostGroup::firstOrCreate(
            ['code' => 'RPT-MAT'],
            ['name' => 'Vật tư báo cáo', 'is_active' => true]
        );

        $project = Project::create([
            'uuid' => (string) Str::uuid(),
            'code' => 'DA-RPT-' . $suffix,
            'name' => 'Dự án Test Báo Cáo ' . $suffix,
            'status' => 'in_progress',
            'customer_id' => $this->superAdmin->id,
            'created_by' => $this->superAdmin->id,
            'project_manager_id' => $this->superAdmin->id,
        ]);

        $contract = Contract::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'contract_value' => 1000000000,
            'status' => 'approved',
            'signed_date' => now()->toDateString(),
        ]);

        ProjectPayment::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'contract_id' => $contract->id,
            'payment_number' => 1,
            'amount' => 400000000,
            'actual_amount' => 400000000,
            'status' => 'paid',
            'due_date' => now()->toDateString(),
            'paid_date' => now()->toDateString(),
        ]);

        Cost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'cost_group_id' => $costGroup->id,
            'name' => 'Chi phí test báo cáo ' . $suffix,
            'amount' => 150000000,
            'cost_date' => now()->toDateString(),
            'status' => 'approved',
            'created_by' => $this->superAdmin->id,
        ]);

        $supplier = Supplier::create([
            'uuid' => (string) Str::uuid(),
            'code' => 'NCC-RPT-' . $suffix,
            'name' => 'Nhà cung cấp Test ' . $suffix,
            'category' => 'Thép xây dựng',
            'status' => 'active',
            'total_debt' => 0,
            'total_paid' => 0,
        ]);

        $material = Material::create([
            'uuid' => (string) Str::uuid(),
            'code' => 'VT-RPT-' . $suffix,
            'name' => 'Thép Hòa Phát Test ' . $suffix,
            'unit' => 'kg',
            'unit_price' => 18000,
            'cost_group_id' => $costGroup->id,
        ]);

        // 1 approved bill (paid) + 1 pending bill (unpaid debt)
        $approvedBill = MaterialBill::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'supplier_id' => $supplier->id,
            'bill_number' => 'PVT-RPT-A-' . $suffix,
            'bill_date' => now()->toDateString(),
            'cost_group_id' => $costGroup->id,
            'total_amount' => 90000000,
            'status' => 'approved',
            'created_by' => $this->superAdmin->id,
        ]);

        MaterialBillItem::create([
            'material_bill_id' => $approvedBill->id,
            'material_id' => $material->id,
            'quantity' => 5000,
            'unit_price' => 18000,
            'total_price' => 90000000,
        ]);

        MaterialBill::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'supplier_id' => $supplier->id,
            'bill_number' => 'PVT-RPT-P-' . $suffix,
            'bill_date' => now()->toDateString(),
            'cost_group_id' => $costGroup->id,
            'total_amount' => 30000000,
            'status' => 'pending_management',
            'created_by' => $this->superAdmin->id,
        ]);

        MaterialQuota::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'material_id' => $material->id,
            'planned_quantity' => 1000,
            'actual_quantity' => 1250,
            'unit' => 'kg',
            'variance_percentage' => 25.0,
            'created_by' => $this->superAdmin->id,
        ]);

        Subcontractor::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'name' => 'Thầu phụ Test ' . $suffix,
            'category' => 'Nhân công hoàn thiện',
            'total_quote' => 200000000,
            'total_paid' => 80000000,
            'advance_payment' => 20000000,
            'progress_status' => 'delayed',
            'payment_status' => 'partial',
            'created_by' => $this->superAdmin->id,
        ]);

        $ssot = app(CashflowAnalyticsService::class)->getFinancialSummary(null);

        // 1. /reports/projects — SSOT parity
        $projResp = $this->actingAs($this->superAdmin, 'admin')->get('/reports/projects');
        $projResp->assertOk();
        $projPage = $projResp->viewData('page');
        $this->assertSame('Crm/Reports/Projects', $projPage['component']);
        $this->assertEquals($ssot['validContractTotal'], $projPage['props']['stats']['validContractTotal']);
        $this->assertEquals($ssot['paidPayments'], $projPage['props']['stats']['paidPayments']);
        $this->assertEquals($ssot['projectCosts'], $projPage['props']['stats']['totalCosts']);
        $this->assertEquals($ssot['expectedProfit'], $projPage['props']['stats']['expectedProfit']);
        $this->assertArrayHasKey('projectCashflowDual', $projPage['props']);
        $this->assertArrayHasKey('perProjectOverview', $projPage['props']);
        $this->assertArrayHasKey('overviewCharts', $projPage['props']);

        // 2. /reports/cashflow — SSOT parity
        $cfResp = $this->actingAs($this->superAdmin, 'admin')->get('/reports/cashflow');
        $cfResp->assertOk();
        $cfPage = $cfResp->viewData('page');
        $this->assertSame('Crm/Reports/Cashflow', $cfPage['component']);
        $this->assertEquals($ssot['companyNetCashFlow'], $cfPage['props']['stats']['companyNetCashFlow']);
        $this->assertEquals($ssot['expectedProfit'], $cfPage['props']['stats']['expectedProfit']);
        $this->assertSame('/reports/cashflow/realtime-data', $cfPage['props']['realtimeUrl']);

        // 3. /reports/materials — KPIs, 4 charts & quota alert
        $matResp = $this->actingAs($this->superAdmin, 'admin')->get('/reports/materials?project_id=' . $project->id);
        $matResp->assertOk();
        $matPage = $matResp->viewData('page');
        $this->assertSame('Crm/Reports/Materials', $matPage['component']);
        $this->assertGreaterThanOrEqual(90000000, $matPage['props']['stats']['totalMaterialSpend']);
        $this->assertGreaterThanOrEqual(1, $matPage['props']['stats']['exceededQuotasCount']);
        $this->assertNotEmpty($matPage['props']['quotaAlerts']);
        $this->assertArrayHasKey('monthlySpend', $matPage['props']['charts']);
        $this->assertArrayHasKey('topMaterials', $matPage['props']['charts']);
        $this->assertArrayHasKey('byProject', $matPage['props']['charts']);
        $this->assertArrayHasKey('warehouseFlow', $matPage['props']['charts']);

        // 4. /reports/subcontractors — grouped KPIs & 4 charts
        $subResp = $this->actingAs($this->superAdmin, 'admin')->get('/reports/subcontractors?project_id=' . $project->id);
        $subResp->assertOk();
        $subPage = $subResp->viewData('page');
        $this->assertSame('Crm/Reports/Subcontractors', $subPage['component']);
        $this->assertEquals(200000000.0, $subPage['props']['stats']['totalQuote']);
        $this->assertEquals(80000000.0, $subPage['props']['stats']['totalPaid']);
        $this->assertEquals(120000000.0, $subPage['props']['stats']['totalRemainingDebt']);
        $this->assertEquals(1, $subPage['props']['stats']['delayed']);
        $this->assertArrayHasKey('topByDebt', $subPage['props']['charts']);

        // 5. /reports/suppliers — read-only live calculation & filtering
        $supResp = $this->actingAs($this->superAdmin, 'admin')
            ->get('/reports/suppliers?debt_only=1&search=' . urlencode($suffix));
        $supResp->assertOk();
        $supPage = $supResp->viewData('page');
        $this->assertSame('Crm/Reports/Suppliers', $supPage['component']);
        $this->assertCount(1, $supPage['props']['suppliers']);
        $row = $supPage['props']['suppliers'][0];
        $this->assertSame($supplier->id, $row['id']);
        $this->assertEquals(120000000.0, $row['total_payable']);
        $this->assertEquals(90000000.0, $row['total_paid']);
        $this->assertEquals(30000000.0, $row['remaining_debt']);
        $this->assertArrayHasKey('topByVolume', $supPage['props']['charts']);
        $this->assertArrayHasKey('topByDebt', $supPage['props']['charts']);
        $this->assertArrayHasKey('byCategory', $supPage['props']['charts']);
        $this->assertArrayHasKey('monthlyPurchases', $supPage['props']['charts']);
    }

    public function test_all_five_report_endpoints_execute_zero_write_queries_on_get(): void
    {
        $mutatingQueries = [];

        DB::listen(function ($query) use (&$mutatingQueries) {
            $sql = ltrim((string) $query->sql);
            if (preg_match('/^(insert|update|delete|replace)\b/i', $sql) === 1) {
                $mutatingQueries[] = $sql;
            }
        });

        foreach ([
            '/reports/projects',
            '/reports/cashflow',
            '/reports/cashflow/realtime-data',
            '/reports/materials',
            '/reports/subcontractors',
            '/reports/suppliers',
        ] as $url) {
            $this->actingAs($this->superAdmin, 'admin')->get($url)->assertOk();
        }

        $this->assertSame(
            [],
            $mutatingQueries,
            'Expected ZERO INSERT/UPDATE/DELETE queries during GET /reports/*, found: ' . implode(' | ', $mutatingQueries)
        );
    }
}
