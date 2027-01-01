<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\Permissions;
use App\Exports\CompanyCostsExport;
use App\Models\AdditionalCost;
use App\Models\Contract;
use App\Models\Cost;
use App\Models\CostGroup;
use App\Models\Material;
use App\Models\MaterialBill;
use App\Models\MaterialTransaction;
use App\Models\Payroll;
use App\Models\Permission;
use App\Models\Project;
use App\Models\ProjectPayment;
use App\Models\Role;
use App\Models\Subcontractor;
use App\Models\SubcontractorPayment;
use App\Models\Supplier;
use App\Models\User;
use App\Services\CashflowAnalyticsService;
use App\Services\CompanyFinancialReportService;
use App\Services\FinanceService;
use App\Services\FinancialCalculationService;
use App\Services\FinancialService;
use App\Services\OperatingCostCategoryService;
use App\Services\ProjectReportingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CashflowAndCompanyCostSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $noPermUser;

    private User $financeUser;

    private User $companyCostViewer;

    private CostGroup $costGroup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['owner' => true]);
        $this->noPermUser = User::factory()->create(['owner' => false]);

        $this->financeUser = User::factory()->create(['owner' => false]);
        $financeRole = Role::create(['name' => 'finance_sync_tester_' . uniqid()]);
        $financeRole->permissions()->sync([
            Permission::firstOrCreate(['name' => Permissions::FINANCE_VIEW])->id,
            Permission::firstOrCreate(['name' => Permissions::OPERATIONS_DASHBOARD_VIEW])->id,
        ]);
        $this->financeUser->roles()->sync([$financeRole->id]);

        $this->companyCostViewer = User::factory()->create(['owner' => false]);
        $ccRole = Role::create(['name' => 'cc_viewer_' . uniqid()]);
        $ccRole->permissions()->sync([
            Permission::firstOrCreate(['name' => Permissions::COMPANY_COST_VIEW])->id,
            Permission::firstOrCreate(['name' => Permissions::COMPANY_COST_CREATE])->id,
            Permission::firstOrCreate(['name' => Permissions::COMPANY_COST_UPDATE])->id,
            Permission::firstOrCreate(['name' => Permissions::COMPANY_COST_DELETE])->id,
            Permission::firstOrCreate(['name' => Permissions::COMPANY_COST_SUBMIT])->id,
            Permission::firstOrCreate(['name' => Permissions::COMPANY_COST_APPROVE_MANAGEMENT])->id,
            Permission::firstOrCreate(['name' => Permissions::COMPANY_COST_APPROVE_ACCOUNTANT])->id,
        ]);
        $this->companyCostViewer->roles()->sync([$ccRole->id]);

        $this->costGroup = CostGroup::create([
            'name' => 'Chi phí chung',
            'code' => 'GEN',
            'is_active' => true,
        ]);
        CostGroup::firstOrCreate(
            ['code' => 'subcontractor'],
            ['name' => 'Nhà thầu phụ', 'is_active' => true]
        );
    }

    private function createProjectWithFinancials(): Project
    {
        $project = Project::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Dự án Sync Test',
            'code' => 'DA-SYNC-01',
            'status' => 'in_progress',
            'customer_id' => $this->owner->id,
            'created_by' => $this->owner->id,
        ]);

        Contract::create([
            'project_id' => $project->id,
            'contract_value' => 1000000000,
            'status' => 'approved',
            'signed_date' => '2026-04-01',
        ]);

        ProjectPayment::create([
            'project_id' => $project->id,
            'payment_number' => 1,
            'amount' => 400000000,
            'actual_amount' => 400000000,
            'status' => 'paid',
            'paid_date' => '2026-04-05',
            'due_date' => '2026-04-05',
        ]);

        Cost::create([
            'project_id' => $project->id,
            'cost_group_id' => $this->costGroup->id,
            'name' => 'Chi phí thi công đợt 1',
            'amount' => 250000000,
            'cost_date' => '2026-04-10',
            'status' => 'approved',
            'created_by' => $this->owner->id,
        ]);

        return $project;
    }

    public function test_capex_company_cost_does_not_overlap_operating_costs(): void
    {
        // Manual OPEX company cost: 30M
        Cost::create([
            'project_id' => null,
            'expense_category' => 'opex',
            'name' => 'Thuê văn phòng tháng 4',
            'amount' => 30000000,
            'cost_date' => '2026-04-02',
            'status' => 'approved',
            'created_by' => $this->owner->id,
        ]);

        // Manual CAPEX company cost (no equipment_id): 50M
        Cost::create([
            'project_id' => null,
            'expense_category' => 'capex',
            'name' => 'Mua máy trạm thiết kế',
            'amount' => 50000000,
            'cost_date' => '2026-04-03',
            'status' => 'approved',
            'created_by' => $this->owner->id,
        ]);

        // Company payroll cost: 70M
        $payroll = Payroll::create([
            'user_id' => $this->owner->id,
            'period_type' => 'monthly',
            'period_start' => '2026-04-01',
            'period_end' => '2026-04-30',
            'base_salary' => 70000000,
            'gross_salary' => 70000000,
            'net_salary' => 70000000,
            'status' => 'paid',
        ]);

        $payrollCost = Cost::create([
            'project_id' => null,
            'payroll_id' => $payroll->id,
            'expense_category' => 'payroll',
            'name' => 'Lương tháng 4',
            'amount' => 70000000,
            'cost_date' => '2026-04-30',
            'status' => 'approved',
            'created_by' => $this->owner->id,
        ]);

        // Verify Cost model relation & scopes
        $this->assertNotNull($payrollCost->payroll);
        $this->assertSame($payroll->id, $payrollCost->payroll->id);
        $this->assertSame(2, Cost::operatingCompanyCosts()->count());
        $this->assertSame(1, Cost::companyPayroll()->count());

        $summary = app(CashflowAnalyticsService::class)->getFinancialSummary(null);

        // Operating costs must ONLY include OPEX (30M), NOT CAPEX (50M) or payroll (70M)
        $this->assertEquals(30000000.0, $summary['operatingCosts']);
        // Asset purchase costs includes manual CAPEX (50M)
        $this->assertEquals(50000000.0, $summary['assetPurchaseCosts']);
        // Payroll costs is 70M
        $this->assertEquals(70000000.0, $summary['payrollCosts']);
        // Total actual outflow is 30M + 50M + 70M = 150M (zero double-counting)
        $this->assertEquals(150000000.0, $summary['totalCompanyActualOutflow']);
    }

    public function test_operations_dashboard_api_exposes_expected_profit_and_financial_metrics(): void
    {
        $this->createProjectWithFinancials();

        Sanctum::actingAs($this->financeUser);

        $response = $this->getJson('/api/operations/dashboard');
        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'data' => [
                    'valid_contract_total',
                    'paid_payments',
                    'total_receivables',
                    'project_costs',
                    'total_supplier_debt',
                    'total_subcontractor_debt',
                    'total_payables',
                    'expected_profit',
                    'expected_profit_margin',
                    'operations_costs',
                    'payroll_costs',
                    'asset_purchase_costs',
                    'company_net_cashflow',
                ],
            ]);

        // Contract = 1B, Paid = 400M, Receivables = 600M, Project costs = 250M => Expected profit = 750M (75%)
        $this->assertEquals(1000000000.0, (float) $response->json('data.valid_contract_total'));
        $this->assertEquals(600000000.0, (float) $response->json('data.total_receivables'));
        $this->assertEquals(0.0, (float) $response->json('data.total_payables'));
        $this->assertEquals(750000000.0, (float) $response->json('data.expected_profit'));
        $this->assertEquals(75.0, (float) $response->json('data.expected_profit_margin'));
    }

    public function test_finance_dashboard_api_returns_charts_and_enforces_rbac(): void
    {
        $project = $this->createProjectWithFinancials();

        // Without finance.view -> 403
        Sanctum::actingAs($this->noPermUser);
        $this->getJson('/api/finance/dashboard')->assertStatus(403);

        // With finance.view -> 200
        Sanctum::actingAs($this->financeUser);
        $response = $this->getJson('/api/finance/dashboard?months=6&limit=10');
        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'data' => [
                    'summary' => [
                        'paidPayments',
                        'validContractTotal',
                        'totalReceivables',
                        'projectCosts',
                        'totalPayables',
                        'expectedProfit',
                        'expectedProfitMargin',
                        'operatingCosts',
                        'payrollCosts',
                        'assetPurchaseCosts',
                    ],
                    'project_cashflow_dual' => [
                        'labels',
                        'months',
                        'monthly_net',
                        'cumulative_net',
                        'collected_cum',
                        'receivable_cum',
                        'paid_cum',
                        'summary',
                    ],
                    'per_project_overview' => [
                        'projects',
                        'totals',
                    ],
                ],
            ]);

        $this->assertEquals(750000000.0, (float) $response->json('data.summary.expectedProfit'));

        // Filtered by project_id
        $filtered = $this->getJson("/api/finance/dashboard?project_id={$project->id}&months=6");
        $filtered->assertOk()
            ->assertJsonPath('success', true);
        $this->assertEquals(400000000.0, (float) $filtered->json('data.summary.paidPayments'));
    }

    public function test_project_cash_flow_dual_api_returns_summary_and_chart_with_rbac(): void
    {
        $project = $this->createProjectWithFinancials();

        Sanctum::actingAs($this->noPermUser);
        $this->getJson("/api/projects/{$project->id}/cash-flow-dual")->assertStatus(403);

        Sanctum::actingAs($this->financeUser);
        $response = $this->getJson("/api/projects/{$project->id}/cash-flow-dual?months=6");
        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'data' => [
                    'summary' => ['paidPayments', 'projectCosts', 'expectedProfit'],
                    'chart' => ['labels', 'months', 'monthly_net', 'cumulative_net', 'summary'],
                ],
            ]);

        $this->assertEquals(400000000.0, (float) $response->json('data.summary.paidPayments'));
        $this->assertEquals(250000000.0, (float) $response->json('data.summary.projectCosts'));
    }

    public function test_company_costs_categories_api_returns_dynamic_categories_and_enforces_rbac(): void
    {
        app(OperatingCostCategoryService::class)->save([
            ['key' => 'opex', 'label' => 'Vận hành chung', 'color' => '#F97316', 'active' => true, 'sort_order' => 1],
            ['key' => 'office_rent', 'label' => 'Thuê văn phòng', 'color' => '#2563EB', 'active' => true, 'sort_order' => 2],
            ['key' => 'legacy_cat', 'label' => 'Nhóm cũ', 'color' => '#64748B', 'active' => false, 'sort_order' => 3],
        ]);

        Sanctum::actingAs($this->noPermUser);
        $this->getJson('/api/company-costs/categories')->assertStatus(403);

        Sanctum::actingAs($this->companyCostViewer);
        $response = $this->getJson('/api/company-costs/categories');
        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'data' => ['active', 'all', 'label_map', 'color_map'],
            ]);

        $activeKeys = array_column($response->json('data.active'), 'key');
        $this->assertSame(['opex', 'office_rent'], $activeKeys);
        $this->assertSame('Thuê văn phòng', $response->json('data.label_map.office_rent'));
        $this->assertSame('#2563EB', $response->json('data.color_map.office_rent'));
    }

    public function test_blocks_payroll_mutation_through_company_cost_endpoints_and_nulls_cost_group_id(): void
    {
        $payrollCost = Cost::create([
            'project_id' => null,
            'expense_category' => 'payroll',
            'name' => 'Lương nhân sự tháng 4',
            'amount' => 50000000,
            'cost_date' => '2026-04-30',
            'status' => 'draft',
            'created_by' => $this->owner->id,
        ]);

        Sanctum::actingAs($this->companyCostViewer);

        // API endpoints must return 404 for payroll-categorized company cost
        $this->getJson("/api/company-costs/{$payrollCost->id}")->assertStatus(404);
        $this->putJson("/api/company-costs/{$payrollCost->id}", ['name' => 'Hacked'])->assertStatus(404);
        $this->postJson("/api/company-costs/{$payrollCost->id}/submit")->assertStatus(404);
        $this->postJson("/api/company-costs/{$payrollCost->id}/approve-management")->assertStatus(404);
        $this->postJson("/api/company-costs/{$payrollCost->id}/approve-accountant")->assertStatus(404);
        $this->postJson("/api/company-costs/{$payrollCost->id}/reject", ['reason' => 'Test'])->assertStatus(404);
        $this->deleteJson("/api/company-costs/{$payrollCost->id}")->assertStatus(404);

        // Payroll cost remains untouched in DB
        $this->assertDatabaseHas('costs', [
            'id' => $payrollCost->id,
            'name' => 'Lương nhân sự tháng 4',
            'status' => 'draft',
            'deleted_at' => null,
        ]);

        // Creating a company operating cost ignores cost_group_id and forces null
        $createResp = $this->postJson('/api/company-costs', [
            'name' => 'Chi phí điện nước',
            'amount' => 3500000,
            'expense_category' => 'opex',
            'cost_group_id' => $this->costGroup->id,
            'cost_date' => '2026-04-15',
        ]);
        $createResp->assertStatus(201);
        $createdId = $createResp->json('data.id');
        $this->assertDatabaseHas('costs', [
            'id' => $createdId,
            'cost_group_id' => null,
            'expense_category' => 'opex',
        ]);

        // FinancialService::upsertCost also keeps cost_group_id = null for company costs
        $serviceCost = app(FinancialService::class)->upsertCost([
            'project_id' => null,
            'name' => 'Chi phí internet',
            'amount' => 1200000,
            'expense_category' => 'opex',
            'cost_date' => '2026-04-16',
        ], null, $this->owner);
        $this->assertNull($serviceCost->cost_group_id);

        // CompanyCostsExport uses 11 columns with single 'Nhóm chi phí' from OperatingCostCategoryService
        $export = new CompanyCostsExport(collect([$serviceCost]));
        $rows = $export->array();
        $this->assertCount(11, $rows[3]);
        $this->assertSame('Nhóm chi phí', $rows[3][2]);
        $this->assertSame('Đối tác / Nhà cung cấp', $rows[3][3]);
    }

    public function test_legacy_financial_services_match_cashflow_analytics_service(): void
    {
        $project = Project::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Dự án Legacy Sync',
            'code' => 'DA-LEG-01',
            'status' => 'in_progress',
            'customer_id' => $this->owner->id,
            'created_by' => $this->owner->id,
        ]);

        Contract::create([
            'project_id' => $project->id,
            'contract_value' => 1000000000,
            'status' => 'approved',
            'signed_date' => '2026-04-01',
        ]);

        // 1. Confirmed payment with actual_amount != amount (should use actual_amount = 320M)
        ProjectPayment::create([
            'project_id' => $project->id,
            'payment_number' => 1,
            'amount' => 300000000,
            'actual_amount' => 320000000,
            'status' => 'confirmed',
            'paid_date' => '2026-04-05',
            'due_date' => '2026-04-05',
        ]);

        // 2. Unconfirmed customer_paid payment (200M) -> MUST be excluded from collected revenue
        ProjectPayment::create([
            'project_id' => $project->id,
            'payment_number' => 2,
            'amount' => 200000000,
            'actual_amount' => 200000000,
            'status' => 'customer_paid',
            'paid_date' => '2026-04-06',
            'due_date' => '2026-04-06',
        ]);

        // 3. Confirmed AdditionalCost (80M) -> MUST be included in collected revenue (320M + 80M = 400M)
        AdditionalCost::create([
            'project_id' => $project->id,
            'description' => 'Phát sinh sơn ngoại thất',
            'amount' => 75000000,
            'actual_amount' => 80000000,
            'status' => 'confirmed',
            'paid_date' => '2026-04-08',
            'proposed_by' => $this->owner->id,
        ]);

        // 4. Subcontractor with 1 unpaid 'approved' payment (50M) and 1 'paid' payment (60M)
        $sub = Subcontractor::create([
            'project_id' => $project->id,
            'name' => 'Thầu phụ Điện nước',
            'total_quote' => 150000000,
        ]);

        SubcontractorPayment::create([
            'project_id' => $project->id,
            'subcontractor_id' => $sub->id,
            'payment_number' => 'PT-LEG-01',
            'amount' => 50000000,
            'status' => 'approved', // NOT paid yet -> must be excluded
            'payment_date' => '2026-04-09',
            'created_by' => $this->owner->id,
        ]);

        SubcontractorPayment::create([
            'project_id' => $project->id,
            'subcontractor_id' => $sub->id,
            'payment_number' => 'PT-LEG-02',
            'amount' => 60000000,
            'status' => 'paid', // Paid -> must be included
            'payment_date' => '2026-04-10',
            'created_by' => $this->owner->id,
        ]);

        // 5. Warehouse MaterialBill (100M) + Export to project (40M) -> zero double-counting at company level
        $supplier = Supplier::create(['name' => 'NCC Kho Test', 'status' => 'active']);
        $material = Material::create([
            'name' => 'Xi măng PCB40',
            'cost_group_id' => $this->costGroup->id,
            'unit' => 'bao',
            'unit_price' => 100000,
        ]);

        MaterialBill::create([
            'project_id' => null,
            'supplier_id' => $supplier->id,
            'cost_group_id' => $this->costGroup->id,
            'bill_number' => 'PVT-SYNC-01',
            'bill_date' => '2026-04-02',
            'total_amount' => 100000000,
            'status' => 'approved',
            'created_by' => $this->owner->id,
        ]);

        $exportedCost = Cost::create([
            'project_id' => $project->id,
            'cost_group_id' => $this->costGroup->id,
            'name' => 'Xuất kho Xi măng sang DA-LEG-01',
            'amount' => 40000000,
            'cost_date' => '2026-04-11',
            'status' => 'approved',
            'created_by' => $this->owner->id,
        ]);

        MaterialTransaction::create([
            'material_id' => $material->id,
            'project_id' => null,
            'target_project_id' => $project->id,
            'cost_id' => $exportedCost->id,
            'type' => 'export',
            'quantity' => 400,
            'unit_price' => 100000,
            'total_amount' => 40000000,
            'transaction_date' => '2026-04-11',
            'status' => 'approved',
            'created_by' => $this->owner->id,
        ]);

        // Direct project cost (30M) + Direct company OPEX (20M)
        Cost::create([
            'project_id' => $project->id,
            'cost_group_id' => $this->costGroup->id,
            'name' => 'Chi phí trực tiếp DA',
            'amount' => 30000000,
            'cost_date' => '2026-04-12',
            'status' => 'approved',
            'created_by' => $this->owner->id,
        ]);
        Cost::create([
            'project_id' => null,
            'expense_category' => 'opex',
            'name' => 'Chi phí văn phòng',
            'amount' => 20000000,
            'cost_date' => '2026-04-12',
            'status' => 'approved',
            'created_by' => $this->owner->id,
        ]);

        // SSOT baseline from CashflowAnalyticsService
        $ssotGlobal = app(CashflowAnalyticsService::class)->getFinancialSummary(null);
        $ssotProject = app(CashflowAnalyticsService::class)->getFinancialSummary($project->id);

        // Expected collected = 320M + 80M = 400M (customer_paid 200M excluded)
        $this->assertEquals(400000000.0, $ssotProject['paidPayments']);
        // Expected company actual outflow = 60M (paid sub payment mirrored cost) + 100M (warehouse bill) + 30M (direct project) + 20M (company OPEX) = 210M (40M export NOT double-counted)
        $this->assertEquals(210000000.0, $ssotGlobal['totalCompanyActualOutflow']);

        // 1. FinancialCalculationService agrees on paid_payments
        $calcRev = app(FinancialCalculationService::class)->calculateRevenue($project);
        $this->assertEquals($ssotProject['paidPayments'], $calcRev['paid_payments']);

        // 2. FinanceService agrees on cashflow total_inflow, P/L payments_received, and subcontractor_payments (excludes unpaid 'approved')
        $financeService = app(FinanceService::class);
        $cf = $financeService->getCashFlow($project->id, '2026-04-01', '2026-04-30');
        $this->assertEquals($ssotProject['paidPayments'], $cf['totals']['total_inflow']);
        $this->assertEquals(130000000.0, $cf['totals']['total_outflow']); // 60M paid sub payment + 40M export + 30M direct project cost

        $pl = $financeService->getProfitLoss($project->id);
        $this->assertEquals($ssotProject['paidPayments'], $pl['revenue']['payments_received']);
        $this->assertEquals(60000000.0, (float) $pl['costs']['subcontractor_payments']); // ONLY paid (60M), NOT approved (50M)

        // 3. CompanyFinancialReportService agrees on total_paid & deduplicated total_all_costs
        $companyReport = app(CompanyFinancialReportService::class)->getCompanyFinancialSummary(
            Carbon::parse('2026-04-01'),
            Carbon::parse('2026-04-30')
        );
        $this->assertEquals($ssotGlobal['paidPayments'], $companyReport['revenue']['total_paid']);
        $this->assertEquals($ssotGlobal['paidPayments'], $companyReport['revenue']['paid_in_period']);
        $this->assertEquals($ssotGlobal['totalCompanyActualOutflow'], $companyReport['summary']['total_all_costs']);
        $this->assertEquals(40000000.0, $companyReport['summary']['exported_warehouse_costs_deducted']);

        // 4. ProjectReportingService agrees on total_revenue_collected & chart byValue paid
        $globalStats = app(ProjectReportingService::class)->getGlobalProjectStats($this->owner);
        $this->assertEquals($ssotGlobal['paidPayments'], $globalStats['total_revenue_collected']);
        $chartRow = collect($globalStats['charts']['byValue'])->firstWhere('id', $project->id);
        $this->assertNotNull($chartRow);
        $this->assertEquals($ssotProject['paidPayments'], $chartRow['paid']);
    }
}
