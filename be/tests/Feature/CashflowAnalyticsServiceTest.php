<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdditionalCost;
use App\Models\Contract;
use App\Models\Cost;
use App\Models\CostGroup;
use App\Models\EquipmentPurchase;
use App\Models\EquipmentPurchaseItem;
use App\Models\Material;
use App\Models\MaterialBill;
use App\Models\MaterialTransaction;
use App\Models\Payroll;
use App\Models\Project;
use App\Models\ProjectPayment;
use App\Models\Shareholder;
use App\Models\Subcontractor;
use App\Models\SubcontractorPayment;
use App\Models\Supplier;
use App\Models\User;
use App\Services\CashflowAnalyticsService;
use App\Services\OperatingCostCategoryService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CashflowAnalyticsServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private CostGroup $costGroup;

    private Supplier $supplier;

    private CashflowAnalyticsService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['owner' => true]);
        $this->costGroup = CostGroup::create([
            'name' => 'Nhóm CP Test',
            'code' => 'TBMM',
            'is_active' => true,
        ]);
        CostGroup::firstOrCreate(
            ['code' => 'subcontractor'],
            ['name' => 'Nhà thầu phụ', 'is_active' => true]
        );
        CostGroup::firstOrCreate(
            ['code' => 'NC'],
            ['name' => 'Nhân công', 'is_active' => true]
        );
        $this->supplier = Supplier::create([
            'name' => 'NCC Vật tư Test',
            'status' => 'active',
        ]);
        $this->service = app(CashflowAnalyticsService::class);
    }

    private function createProject(string $name, string $code): Project
    {
        return Project::create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'code' => $code,
            'status' => 'in_progress',
            'customer_id' => $this->admin->id,
            'created_by' => $this->admin->id,
        ]);
    }

    public function test_prevents_double_counting_warehouse_materials_exported_to_project(): void
    {
        $project = $this->createProject('Công trình Kho', 'DA-KHO-01');
        $material = Material::create([
            'name' => 'Thép D16',
            'cost_group_id' => $this->costGroup->id,
            'unit' => 'kg',
            'unit_price' => 20000,
        ]);

        // 1. Mua vật tư về kho công ty (project_id = NULL, approved): 100M
        MaterialBill::create([
            'project_id' => null,
            'supplier_id' => $this->supplier->id,
            'cost_group_id' => $this->costGroup->id,
            'bill_number' => 'PVT-KHO-001',
            'bill_date' => '2026-04-01',
            'total_amount' => 100000000,
            'status' => 'approved',
            'created_by' => $this->admin->id,
        ]);

        // 2. Xuất 40M từ kho sang dự án -> sinh bản ghi Cost ở dự án + MaterialTransaction(export, project_id=null)
        $exportedProjectCost = Cost::create([
            'project_id' => $project->id,
            'cost_group_id' => $this->costGroup->id,
            'name' => 'Xuất kho Thép D16 sang DA-KHO-01',
            'amount' => 40000000,
            'cost_date' => '2026-04-05',
            'status' => 'approved',
            'created_by' => $this->admin->id,
        ]);

        MaterialTransaction::create([
            'material_id' => $material->id,
            'project_id' => null,
            'target_project_id' => $project->id,
            'cost_id' => $exportedProjectCost->id,
            'type' => 'export',
            'quantity' => 2000,
            'unit_price' => 20000,
            'total_amount' => 40000000,
            'transaction_date' => '2026-04-05',
            'status' => 'approved',
            'created_by' => $this->admin->id,
        ]);

        // 3. Chi phí trực tiếp khác của dự án: 25M
        Cost::create([
            'project_id' => $project->id,
            'cost_group_id' => $this->costGroup->id,
            'name' => 'Nhân công trực tiếp',
            'amount' => 25000000,
            'cost_date' => '2026-04-06',
            'status' => 'approved',
            'created_by' => $this->admin->id,
        ]);

        // Ở tầng 1 dự án: vẫn tính đủ 40M xuất kho + 25M trực tiếp = 65M
        $projectSummary = $this->service->getFinancialSummary($project->id);
        $this->assertEquals(65000000.0, $projectSummary['projectCosts']);

        // Ở tầng toàn công ty: KHÔNG cộng trùng 40M -> Thực chi = 100M (phiếu kho) + 25M (trực tiếp) = 125M (KHÔNG phải 165M)
        $globalSummary = $this->service->getFinancialSummary(null);
        $this->assertEquals(65000000.0, $globalSummary['projectCosts']);
        $this->assertEquals(100000000.0, $globalSummary['warehouseBillsApproved']);
        $this->assertEquals(40000000.0, $globalSummary['warehouseExportsApproved']);
        $this->assertEquals(60000000.0, $globalSummary['warehouseInventoryCosts']);
        $this->assertEquals(125000000.0, $globalSummary['totalCompanyActualOutflow']);

        // Biểu đồ 4 theo ngày cũng phải khớp chính xác 125M (không cộng trùng)
        $dailyChart = $this->service->getDailyNetCashflowChart('all');
        $this->assertEquals(125000000.0, $dailyChart['total_out']);
        $this->assertEquals(-125000000.0, $dailyChart['current_net']);
    }

    public function test_prevents_double_counting_equipment_purchase_and_syncs_cost_date_from_purchase_date(): void
    {
        $purchaseDate = '2026-03-14';

        $purchase = EquipmentPurchase::create([
            'project_id' => null,
            'supplier_id' => $this->supplier->id,
            'purchase_date' => $purchaseDate,
            'total_amount' => 55000000,
            'expense_category' => 'capex',
            'status' => 'completed',
            'created_by' => $this->admin->id,
        ]);

        EquipmentPurchaseItem::create([
            'purchase_id' => $purchase->id,
            'name' => 'Máy trộn bê tông 500L',
            'quantity' => 1,
            'unit_price' => 55000000,
            'total_price' => 55000000,
        ]);

        $purchase->syncToCostTable();

        $syncedCost = Cost::where('equipment_purchase_id', $purchase->id)->first();
        $this->assertNotNull($syncedCost);
        $this->assertSame('approved', $syncedCost->status);
        $this->assertSame($purchaseDate, Carbon::parse($syncedCost->cost_date)->toDateString());

        // Tổng hợp tài chính lấy duy nhất từ costs (55M), KHÔNG cộng thêm equipment_purchases (110M)
        $summary = $this->service->getFinancialSummary(null);
        $this->assertEquals(55000000.0, $summary['assetPurchaseCosts']);
        $this->assertEquals(55000000.0, $summary['totalCompanyActualOutflow']);
        // Chi phí vận hành loại trừ mua tài sản (equipment_purchase_id IS NOT NULL)
        $this->assertEquals(0.0, $summary['operatingCosts']);

        // Biểu đồ 4 ghi nhận chi đúng ngày purchase_date = 2026-03-14
        $dailyChart = $this->service->getDailyNetCashflowChart('all');
        $pointOnPurchaseDate = collect($dailyChart['points'])->firstWhere('date', $purchaseDate);
        $this->assertNotNull($pointOnPurchaseDate);
        $this->assertEquals(55000000.0, $pointOnPurchaseDate['daily_out']);
        $this->assertEquals(55000000.0, $dailyChart['total_out']);
    }

    public function test_additional_cost_confirmed_is_included_in_customer_collected_revenue(): void
    {
        $project = $this->createProject('Công trình Phát Sinh', 'DA-PS-01');

        $contract = Contract::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'contract_value' => 300000000,
            'signed_date' => '2026-03-01',
            'status' => 'approved',
        ]);

        ProjectPayment::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'contract_id' => $contract->id,
            'payment_number' => 1,
            'amount' => 100000000,
            'actual_amount' => 100000000,
            'due_date' => '2026-03-05',
            'paid_date' => '2026-03-05',
            'status' => 'paid',
        ]);

        // Phát sinh đã được Kế toán xác nhận thu tiền (status = 'confirmed') -> cộng vào thực thu KH
        AdditionalCost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'description' => 'Phát sinh cửa kính đã thu',
            'amount' => 45000000,
            'actual_amount' => 45000000,
            'paid_date' => '2026-03-12',
            'status' => 'confirmed',
            'proposed_by' => $this->admin->id,
        ]);

        // Phát sinh mới approved (KH chưa trả) -> chỉ cộng vào giá trị HĐ hợp lệ & phải thu, KHÔNG cộng vào thực thu
        AdditionalCost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'description' => 'Phát sinh lan can chưa thu',
            'amount' => 30000000,
            'status' => 'approved',
            'proposed_by' => $this->admin->id,
        ]);

        $summary = $this->service->getFinancialSummary($project->id);
        $this->assertEquals(100000000.0, $summary['projectPaymentsCollected']);
        $this->assertEquals(45000000.0, $summary['additionalCostsCollected']);
        $this->assertEquals(145000000.0, $summary['paidPayments']);
        $this->assertEquals(375000000.0, $summary['validContractTotal']);
        $this->assertEquals(230000000.0, $summary['totalReceivables']);

        // Biểu đồ 4 ghi nhận 45M vào đúng ngày paid_date = 2026-03-12
        $daily = $this->service->getDailyNetCashflowChart('all');
        $point = collect($daily['points'])->firstWhere('date', '2026-03-12');
        $this->assertNotNull($point);
        $this->assertEquals(45000000.0, $point['daily_in']);
        $this->assertEquals(145000000.0, $daily['total_in']);
    }

    public function test_four_charts_exclude_shareholders_and_compute_break_cap_and_daily_negative_metrics(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 5, 10, 10, 0, 0));

        try {
            $projectA = $this->createProject('Biệt thự Thảo Điền', 'DA-TD-01');
            $projectB = $this->createProject('Nhà phố Quận 7', 'DA-Q7-02');

            // Góp vốn cổ đông 500M — TUYỆT ĐỐI KHÔNG được tính vào thực thu khách hàng hay 4 biểu đồ dòng tiền
            Shareholder::create([
                'name' => 'Cổ đông sáng lập A',
                'contributed_amount' => 500000000,
                'contribution_date' => '2026-04-01',
                'status' => 'active',
                'created_by' => $this->admin->id,
            ]);

            // Hợp đồng & thu KH cho Project A
            $contractA = Contract::create([
                'uuid' => (string) Str::uuid(),
                'project_id' => $projectA->id,
                'contract_value' => 400000000,
                'signed_date' => '2026-04-01',
                'status' => 'approved',
            ]);
            ProjectPayment::create([
                'uuid' => (string) Str::uuid(),
                'project_id' => $projectA->id,
                'contract_id' => $contractA->id,
                'payment_number' => 1,
                'amount' => 200000000,
                'actual_amount' => 200000000,
                'due_date' => '2026-05-05',
                'paid_date' => '2026-05-05',
                'status' => 'paid',
            ]);

            // Chi phí dự án A ngày 01/05 -> làm dòng tiền âm từ 01/05 đến 04/05 (4 ngày âm), sâu nhất ngày 03/05 (-180M)
            Cost::create([
                'project_id' => $projectA->id,
                'cost_group_id' => $this->costGroup->id,
                'name' => 'Chi phí thi công đợt 1',
                'amount' => 120000000,
                'cost_date' => '2026-05-01',
                'status' => 'approved',
                'created_by' => $this->admin->id,
            ]);
            Cost::create([
                'project_id' => $projectA->id,
                'cost_group_id' => $this->costGroup->id,
                'name' => 'Chi phí thi công đợt 2',
                'amount' => 60000000,
                'cost_date' => '2026-05-03',
                'status' => 'approved',
                'created_by' => $this->admin->id,
            ]);

            // Công nợ NTP cho Project A & Project B
            $subA = Subcontractor::create([
                'project_id' => $projectA->id,
                'name' => 'Thầu phụ Phần Thô',
                'total_quote' => 90000000,
                'created_by' => $this->admin->id,
            ]);
            SubcontractorPayment::create([
                'uuid' => (string) Str::uuid(),
                'project_id' => $projectA->id,
                'subcontractor_id' => $subA->id,
                'payment_number' => 'NTP-01',
                'payment_stage' => 'Đợt 1',
                'amount' => 20000000,
                'payment_date' => '2026-05-02',
                'status' => 'paid',
                'created_by' => $this->admin->id,
            ]);

            Contract::create([
                'uuid' => (string) Str::uuid(),
                'project_id' => $projectB->id,
                'contract_value' => 150000000,
                'signed_date' => '2026-04-15',
                'status' => 'approved',
            ]);
            MaterialBill::create([
                'project_id' => $projectB->id,
                'supplier_id' => $this->supplier->id,
                'cost_group_id' => $this->costGroup->id,
                'bill_number' => 'PVT-B-01',
                'bill_date' => '2026-05-04',
                'total_amount' => 35000000,
                'status' => 'pending_accountant',
                'created_by' => $this->admin->id,
            ]);

            // Chi phí vận hành nhiều tháng (tạo 1 tháng đột biến > 2.5x median để kích hoạt break_cap ở Biểu đồ 3)
            // Chọn ngày 06/05 trở về trước nhưng các tháng trước đó nằm trong cùng cửa sổ
            $monthlyOpex = [
                '2026-01-15' => 10000000,
                '2026-02-15' => 12000000,
                '2026-03-15' => 11000000,
                '2026-04-15' => 90000000, // đột biến > 2.5 * median(10M, 11M, 12M) = 27.5M
            ];
            foreach ($monthlyOpex as $date => $amount) {
                Cost::create([
                    'project_id' => null,
                    'name' => "Vận hành {$date}",
                    'amount' => $amount,
                    'expense_category' => 'opex',
                    'cost_date' => $date,
                    'status' => 'approved',
                    'created_by' => $this->admin->id,
                ]);
            }

            // 1. Biểu đồ 1: ProjectCashflowDualChart — loại trừ hoàn toàn góp vốn 500M
            $chart1 = $this->service->getProjectCashflowDualChart(null, 6);
            $this->assertArrayHasKey('labels', $chart1);
            $this->assertArrayHasKey('monthly_net', $chart1);
            $this->assertArrayHasKey('cumulative_net', $chart1);
            $this->assertArrayHasKey('collected_cum', $chart1);
            $this->assertArrayHasKey('receivable_cum', $chart1);
            $this->assertArrayHasKey('paid_cum', $chart1);
            $this->assertArrayHasKey('subcontractor_payable_cum', $chart1);
            $this->assertArrayHasKey('supplier_payable_cum', $chart1);
            // Đã thu KH = 200M (KHÔNG cộng 500M cổ đông)
            $this->assertEquals(200000000.0, $chart1['summary']['collected']);
            // Phải thu KH = (400M + 150M) - 200M = 350M
            $this->assertEquals(350000000.0, $chart1['summary']['receivable']);
            // Nợ NTP = 90M - 20M = 70M, nợ NCC = 35M
            $this->assertEquals(70000000.0, $chart1['summary']['subcontractor_payable']);
            $this->assertEquals(35000000.0, $chart1['summary']['supplier_payable']);

            // 2. Biểu đồ 2: PerProjectOverviewChart
            $chart2 = $this->service->getPerProjectOverviewChart(15);
            $this->assertCount(2, $chart2['projects']);
            $rowA = collect($chart2['projects'])->firstWhere('project_id', $projectA->id);
            $rowB = collect($chart2['projects'])->firstWhere('project_id', $projectB->id);
            $this->assertEquals(200000000.0, $rowA['collected']);
            $this->assertEquals(70000000.0, $rowA['payable']);
            $this->assertEquals(35000000.0, $rowB['payable']);

            // 3. Biểu đồ 3: MonthlyOperatingCostsChart — break_cap kích hoạt cho tháng 04/26
            $chart3 = $this->service->getMonthlyOperatingCostsChart(false, 6);
            $this->assertEquals(123000000.0, $chart3['grand_total']);
            $this->assertNotNull($chart3['break_cap']);
            $this->assertLessThan(90000000.0, $chart3['break_cap']);
            $this->assertNotEmpty($chart3['outlier_months']);
            $this->assertSame('2026-04', $chart3['outlier_months'][0]['month']);

            // 4. Biểu đồ 4: DailyNetCashflowChart — loại trừ cổ đông 500M, đếm đúng negative_days_count & deepest_negative_date
            $chart4 = $this->service->getDailyNetCashflowChart('1m');
            // Trong 1 tháng (10/04 -> 10/05):
            // 10/04 -> 14/04: runningNet = -33M (từ T1+T2+T3 opex = 33M) -> 5 ngày âm
            // 15/04 -> 30/04: runningNet = -123M -> 16 ngày âm
            // 01/05 -> 02/05: thêm 120M (+20M auto-sync cost từ SubPayment ngày 02/05) -> 2 ngày âm
            // 03/05 -> 04/05: thêm 60M -> sâu nhất = -(123M + 120M + 20M + 60M) = -323M ngày 2026-05-03 -> 2 ngày âm
            // 05/05 -> 10/05: thu +200M -> vẫn âm (-123M) -> 6 ngày âm
            $this->assertEquals(200000000.0, $chart4['total_in']); // không gồm 500M cổ đông
            $this->assertGreaterThan(0, $chart4['negative_days_count']);
            $this->assertSame('2026-05-03', $chart4['deepest_negative_date']);
            $this->assertLessThan(0, $chart4['deepest_negative_value']);
            // Verify deepest_negative_value chính là giá trị nhỏ nhất trong tất cả points
            $minPointNet = min(array_column($chart4['points'], 'cumulative_net'));
            $this->assertEquals($minPointNet, $chart4['deepest_negative_value']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_separates_office_payroll_from_operating_costs_and_keeps_site_payroll_in_project_costs(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 5, 10, 10, 0, 0));

        try {
            $project = $this->createProject('Công trình Lương', 'DA-LUONG-01');
        $employee = User::factory()->create();

        // 1. Lương văn phòng / công ty (project_id = NULL, approved): 30M
        $officePayroll = Payroll::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $employee->id,
            'project_id' => null,
            'period_type' => 'monthly',
            'period_start' => '2026-04-01',
            'period_end' => '2026-04-30',
            'base_salary' => 30000000,
            'net_salary' => 30000000,
            'status' => 'approved',
        ]);

        Cost::updateOrCreate(
            ['payroll_id' => $officePayroll->id],
            [
                'project_id' => null,
                'name' => 'Lương văn phòng T04',
                'amount' => 30000000,
                'category' => 'labor',
                'expense_category' => 'payroll',
                'cost_date' => '2026-04-30',
                'status' => 'approved',
                'created_by' => $this->admin->id,
            ]
        );

        // 2. Lương công trình (project_id != NULL, approved): 18M -> giữ ở Chi phí dự án
        $sitePayroll = Payroll::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $employee->id,
            'project_id' => $project->id,
            'period_type' => 'monthly',
            'period_start' => '2026-04-01',
            'period_end' => '2026-04-30',
            'base_salary' => 18000000,
            'net_salary' => 18000000,
            'status' => 'approved',
        ]);

        Cost::updateOrCreate(
            ['payroll_id' => $sitePayroll->id],
            [
                'project_id' => $project->id,
                'name' => 'Lương công trình DA-LUONG-01',
                'amount' => 18000000,
                'category' => 'labor',
                'expense_category' => 'payroll',
                'cost_date' => '2026-04-30',
                'status' => 'approved',
                'created_by' => $this->admin->id,
            ]
        );

        // 3. Chi phí vận hành thực (project_id = NULL, expense_category = 'opex', approved): 12M
        Cost::create([
            'project_id' => null,
            'name' => 'Tiền thuê văn phòng T04',
            'amount' => 12000000,
            'expense_category' => 'opex',
            'cost_date' => '2026-04-20',
            'status' => 'approved',
            'created_by' => $this->admin->id,
        ]);

        // 4. Chi phí vận hành chưa duyệt (draft): 99M -> KHÔNG được cộng
        Cost::create([
            'project_id' => null,
            'name' => 'Chi phí nháp chưa duyệt',
            'amount' => 99000000,
            'expense_category' => 'opex',
            'cost_date' => '2026-04-22',
            'status' => 'draft',
            'created_by' => $this->admin->id,
        ]);

        $summary = $this->service->getFinancialSummary(null);

        // Lương văn phòng tách sạch sang payrollCosts (30M), không dính vào operatingCosts (12M)
        $this->assertEquals(30000000.0, $summary['payrollCosts']);
        $this->assertEquals(12000000.0, $summary['operatingCosts']);
        // Lương công trình nằm ở projectCosts (18M), không bị tính nhầm sang payrollCosts công ty
        $this->assertEquals(18000000.0, $summary['projectCosts']);
        // Tổng thực chi toàn công ty = 30M + 18M + 12M = 60M (không cộng draft 99M)
        $this->assertEquals(60000000.0, $summary['totalCompanyActualOutflow']);

        // Biểu đồ 3 mặc định (includePayroll=false) chỉ có 12M vận hành
        $chartNoPayroll = $this->service->getMonthlyOperatingCostsChart(false, 6);
        $this->assertEquals(12000000.0, $chartNoPayroll['grand_total']);
        $this->assertNotContains('payroll', array_column($chartNoPayroll['series'], 'key'));

        // Biểu đồ 3 khi bật includePayroll=true bổ sung đúng 30M lương văn phòng (không gồm 18M lương công trình)
        $chartWithPayroll = $this->service->getMonthlyOperatingCostsChart(true, 6);
        $this->assertEquals(42000000.0, $chartWithPayroll['grand_total']);
        $payrollSeries = collect($chartWithPayroll['series'])->firstWhere('key', 'payroll');
        $this->assertNotNull($payrollSeries);
        $this->assertEquals(30000000.0, $payrollSeries['total']);
        } finally {
            Carbon::setTestNow();
        }
    }
}
