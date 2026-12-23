<?php

namespace Tests\Feature\Admin;

use App\Models\AdditionalCost;
use App\Models\Contract;
use App\Models\Cost;
use App\Models\CostGroup;
use App\Models\MaterialBill;
use App\Models\Project;
use App\Models\ProjectPayment;
use App\Models\Role;
use App\Models\Subcontractor;
use App\Models\SubcontractorPayment;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class CrmDashboardExpectedProfitTest extends TestCase
{
    use DatabaseTransactions;

    protected User $owner;
    protected CostGroup $costGroup;
    protected Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['owner' => true]);
        $superAdminRole = Role::firstOrCreate(
            ['name' => 'super_admin'],
            ['description' => 'Super Admin']
        );
        $this->owner->roles()->syncWithoutDetaching([$superAdminRole->id]);

        $this->costGroup = CostGroup::create([
            'name' => 'Nhân công Test Dashboard ' . uniqid(),
            'code' => 'DASH-' . uniqid(),
            'is_active' => true,
        ]);

        $this->supplier = Supplier::create([
            'name' => 'NCC Test Dashboard ' . uniqid(),
            'status' => 'active',
        ]);
    }

    private function fetchDashboardStats(string|int $projectId = 'all'): array
    {
        $inertiaVersion = (new \App\Http\Middleware\HandleInertiaRequests())->version(request()) ?? '';

        $response = $this->actingAs($this->owner, 'admin')
            ->get('/dashboard?project_id=' . urlencode((string) $projectId), [
                'X-Inertia' => 'true',
                'X-Inertia-Version' => $inertiaVersion,
                'X-Requested-With' => 'XMLHttpRequest',
            ]);

        $response->assertOk();

        return $response->json('props.stats') ?? [];
    }

    private function createProject(string $name, string $status = 'in_progress'): Project
    {
        return Project::create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'code' => 'DA-DASH-' . uniqid(),
            'status' => $status,
            'customer_id' => $this->owner->id,
            'created_by' => $this->owner->id,
        ]);
    }

    public function test_single_project_expected_profit_matches_locked_formula(): void
    {
        $project = $this->createProject('Dự án 59 Trịnh Test');

        $contract = Contract::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'contract_value' => 1600000000,
            'signed_date' => '2026-01-10',
            'status' => 'approved',
        ]);

        AdditionalCost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'amount' => 216342250,
            'description' => 'Phát sinh hợp đồng đã duyệt',
            'status' => 'approved',
            'proposed_by' => $this->owner->id,
        ]);

        ProjectPayment::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'contract_id' => $contract->id,
            'payment_number' => 1,
            'amount' => 1574842250,
            'actual_amount' => 1574842250,
            'due_date' => '2026-06-01',
            'paid_date' => '2026-06-01',
            'status' => 'paid',
        ]);

        // Standalone approved cost (1,348,695,986) + auto-synced subcontractor payment cost (25,566,700) = 1,374,262,686
        Cost::create([
            'project_id' => $project->id,
            'cost_group_id' => $this->costGroup->id,
            'name' => 'Chi phí thi công đã duyệt',
            'amount' => 1348695986,
            'cost_date' => '2026-06-15',
            'status' => 'approved',
            'created_by' => $this->owner->id,
        ]);

        // Unpaid supplier bill (waiting accountant payment -> included in supplier payables)
        MaterialBill::create([
            'project_id' => $project->id,
            'supplier_id' => $this->supplier->id,
            'cost_group_id' => $this->costGroup->id,
            'bill_number' => 'PVT-DASH-' . uniqid(),
            'bill_date' => '2026-06-20',
            'total_amount' => 200000000,
            'status' => 'pending_accountant',
            'created_by' => $this->owner->id,
        ]);

        // Subcontractor quote 150,000,000 - paid 25,566,700 = 124,433,300 remaining debt
        $sub = Subcontractor::create([
            'project_id' => $project->id,
            'name' => 'Thầu phụ Test Dashboard',
            'category' => 'Nhân công',
            'total_quote' => 150000000,
            'created_by' => $this->owner->id,
        ]);

        SubcontractorPayment::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'subcontractor_id' => $sub->id,
            'payment_number' => 'NTP-DASH-' . uniqid(),
            'payment_stage' => 'Đợt 1',
            'amount' => 25566700,
            'payment_date' => '2026-06-21',
            'payment_method' => 'bank_transfer',
            'status' => 'paid',
            'created_by' => $this->owner->id,
        ]);

        $stats = $this->fetchDashboardStats($project->id);

        $this->assertEquals(1574842250.0, (float) $stats['paidPayments']);
        $this->assertEquals(241500000.0, (float) $stats['totalReceivables']);
        $this->assertEquals(1374262686.0, (float) $stats['totalCosts']);
        $this->assertEquals(324433300.0, (float) $stats['totalPayables']);
        $this->assertEquals(117646264.0, (float) $stats['expectedProfit']);
        $this->assertEquals(6.5, (float) $stats['expectedProfitMargin']);
        $this->assertArrayHasKey('cashBalance', $stats);
    }

    public function test_negative_expected_profit_when_costs_and_payables_exceed_revenue(): void
    {
        $project = $this->createProject('Dự án Lỗ Dự Kiến');

        $contract = Contract::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'contract_value' => 500000000,
            'signed_date' => '2026-02-01',
            'status' => 'approved',
        ]);

        ProjectPayment::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'contract_id' => $contract->id,
            'payment_number' => 1,
            'amount' => 300000000,
            'actual_amount' => 300000000,
            'due_date' => '2026-03-01',
            'paid_date' => '2026-03-01',
            'status' => 'paid',
        ]);

        Cost::create([
            'project_id' => $project->id,
            'cost_group_id' => $this->costGroup->id,
            'name' => 'Chi phí vượt dự toán',
            'amount' => 450000000,
            'cost_date' => '2026-03-10',
            'status' => 'approved',
            'created_by' => $this->owner->id,
        ]);

        MaterialBill::create([
            'project_id' => $project->id,
            'supplier_id' => $this->supplier->id,
            'cost_group_id' => $this->costGroup->id,
            'bill_number' => 'PVT-NEG-' . uniqid(),
            'bill_date' => '2026-03-15',
            'total_amount' => 150000000,
            'status' => 'pending_management',
            'created_by' => $this->owner->id,
        ]);

        Subcontractor::create([
            'project_id' => $project->id,
            'name' => 'Thầu phụ Lỗ Test',
            'category' => 'Nhân công',
            'total_quote' => 50000000,
            'created_by' => $this->owner->id,
        ]);

        $stats = $this->fetchDashboardStats($project->id);

        // (300M + 200M) - 450M - (150M + 50M) = -150M
        $this->assertEquals(200000000.0, (float) $stats['totalReceivables']);
        $this->assertEquals(200000000.0, (float) $stats['totalPayables']);
        $this->assertEquals(-150000000.0, (float) $stats['expectedProfit']);
        $this->assertEquals(-30.0, (float) $stats['expectedProfitMargin']);
    }

    public function test_overpaid_project_uses_paid_plus_zero_receivable(): void
    {
        $project = $this->createProject('Dự án Thu Vượt Hợp Đồng');

        $contract = Contract::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'contract_value' => 100000000,
            'signed_date' => '2026-02-01',
            'status' => 'approved',
        ]);

        ProjectPayment::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'contract_id' => $contract->id,
            'payment_number' => 1,
            'amount' => 120000000,
            'actual_amount' => 120000000,
            'due_date' => '2026-03-01',
            'paid_date' => '2026-03-01',
            'status' => 'paid',
        ]);

        Cost::create([
            'project_id' => $project->id,
            'cost_group_id' => $this->costGroup->id,
            'name' => 'Chi phí thực tế',
            'amount' => 70000000,
            'cost_date' => '2026-03-05',
            'status' => 'approved',
            'created_by' => $this->owner->id,
        ]);

        Subcontractor::create([
            'project_id' => $project->id,
            'name' => 'Thầu phụ Thu Vượt',
            'category' => 'Nhân công',
            'total_quote' => 10000000,
            'created_by' => $this->owner->id,
        ]);

        $stats = $this->fetchDashboardStats($project->id);

        // totalReceivables = max(0, 100M - 120M) = 0
        // expectedProfit = (120M + 0) - 70M - 10M = 40M
        $this->assertEquals(0.0, (float) $stats['totalReceivables']);
        $this->assertEquals(40000000.0, (float) $stats['expectedProfit']);
        $this->assertEquals(33.3, (float) $stats['expectedProfitMargin']);
    }

    public function test_all_projects_expected_profit_reconciles_with_dashboard_cards_and_excludes_cancelled(): void
    {
        $baseline = $this->fetchDashboardStats('all');
        $this->assertEquals(
            round(($baseline['paidPayments'] + $baseline['totalReceivables']) - $baseline['totalCosts'] - $baseline['totalPayables'], 2),
            (float) $baseline['expectedProfit']
        );

        // Active project 1: contract 300M, paid 200M (recv 100M), cost 150M, supplier debt 30M => +120M
        $p1 = $this->createProject('Dự án All Active 1', 'in_progress');
        $c1 = Contract::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $p1->id,
            'contract_value' => 300000000,
            'signed_date' => '2026-04-01',
            'status' => 'approved',
        ]);
        ProjectPayment::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $p1->id,
            'contract_id' => $c1->id,
            'payment_number' => 1,
            'amount' => 200000000,
            'actual_amount' => 200000000,
            'due_date' => '2026-04-10',
            'paid_date' => '2026-04-10',
            'status' => 'paid',
        ]);
        Cost::create([
            'project_id' => $p1->id,
            'cost_group_id' => $this->costGroup->id,
            'name' => 'Chi phí Active 1',
            'amount' => 150000000,
            'cost_date' => '2026-04-12',
            'status' => 'approved',
            'created_by' => $this->owner->id,
        ]);
        MaterialBill::create([
            'project_id' => $p1->id,
            'supplier_id' => $this->supplier->id,
            'cost_group_id' => $this->costGroup->id,
            'bill_number' => 'PVT-ALL1-' . uniqid(),
            'bill_date' => '2026-04-15',
            'total_amount' => 30000000,
            'status' => 'pending_accountant',
            'created_by' => $this->owner->id,
        ]);

        // Cancelled project: should NOT affect all-projects dashboard metrics
        $cancelled = $this->createProject('Dự án Cancelled Ignored', 'cancelled');
        Contract::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $cancelled->id,
            'contract_value' => 999000000,
            'signed_date' => '2026-04-01',
            'status' => 'approved',
        ]);
        Cost::create([
            'project_id' => $cancelled->id,
            'cost_group_id' => $this->costGroup->id,
            'name' => 'Chi phí Cancelled',
            'amount' => 111000000,
            'cost_date' => '2026-04-12',
            'status' => 'approved',
            'created_by' => $this->owner->id,
        ]);

        $after = $this->fetchDashboardStats('all');

        // Verify strict formula identity with the 4 displayed CEO Dashboard metrics
        $expectedFromCards = round(
            ($after['paidPayments'] + $after['totalReceivables']) - $after['totalCosts'] - $after['totalPayables'],
            2
        );
        $this->assertEquals($expectedFromCards, (float) $after['expectedProfit']);

        // Verify delta equals exactly Active project 1 (+120M), ignoring Cancelled project
        $this->assertEquals(120000000.0, round((float) $after['expectedProfit'] - (float) $baseline['expectedProfit'], 2));
    }
}
