<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Constants\Permissions;
use App\Models\AdditionalCost;
use App\Models\CashFlow;
use App\Models\ConstructionLog;
use App\Models\Contract;
use App\Models\Cost;
use App\Models\CostGroup;
use App\Models\Defect;
use App\Models\Department;
use App\Models\InputInvoice;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\MaterialBill;
use App\Models\MaterialBillItem;
use App\Models\MaterialInventory;
use App\Models\MaterialTransaction;
use App\Models\Payroll;
use App\Models\PettyCashTransaction;
use App\Models\ProjectBudget;
use App\Models\ProjectPayment;
use App\Models\ProjectPhase;
use App\Models\ProjectRisk;
use App\Models\ProjectTask;
use App\Models\Shareholder;
use App\Models\Subcontractor;
use App\Models\SubcontractorContract;
use App\Models\SubcontractorPayment;
use App\Models\Supplier;
use App\Models\SupplierAcceptance;
use App\Models\SupplierContract;
use App\Services\ZaloBot\ZaloIntentRouterService;
use Illuminate\Support\Str;

class ExpandedReadToolsTest extends McpTestCase
{
    /**
     * Decode JSON payload from a successful MCP tools/call response.
     *
     * @return array<string, mixed>
     */
    private function decodeToolJson(string $toolName, array $arguments, string $token): array
    {
        $res = $this->mcpJsonRpc('tools/call', [
            'name' => $toolName,
            'arguments' => $arguments,
        ], $token);

        $res->assertStatus(200);
        $this->assertFalse(
            (bool) $res->json('result.isError', false),
            "Tool {$toolName} returned error: ".json_encode($res->json('result.content'), JSON_UNESCAPED_UNICODE)
        );

        $text = (string) $res->json('result.content.0.text', '');
        $decoded = json_decode($text, true);
        $this->assertIsArray($decoded, "Tool {$toolName} did not return valid JSON: {$text}");

        return $decoded;
    }

    public function test_material_catalog_search_finds_gach_sang_and_enforces_rbac(): void
    {
        $this->configureMcpFlags(enabled: true);

        $costGroup = CostGroup::create([
            'name' => 'Vật tư hoàn thiện Test',
            'code' => 'CG-'.Str::upper(Str::random(5)),
            'is_active' => true,
        ]);

        $material = Material::create([
            'uuid' => (string) Str::uuid(),
            'code' => 'VT-0215',
            'name' => 'Gạch sáng 190x190mm',
            'unit' => 'Viên',
            'category' => 'Gạch ốp lát',
            'cost_group_id' => $costGroup->id,
            'unit_price' => 55000,
            'status' => 'active',
            'description' => 'Gạch kính sáng lấy ánh sáng tự nhiên',
        ]);

        // Authorized user
        $viewer = $this->createMcpUser();
        $this->grantGlobalPermissions($viewer, [Permissions::MATERIAL_VIEW]);
        $viewerToken = $this->createMcpToken($viewer, ['mcp:read']);

        foreach (['gạch sáng', 'sáng', 'VT-0215'] as $keyword) {
            $payload = $this->decodeToolJson('material_catalog_search', [
                'search' => $keyword,
            ], $viewerToken->plainTextToken);

            $items = $payload['data'] ?? [];
            $matched = collect($items)->firstWhere('id', $material->id);
            $this->assertNotNull($matched, "Expected to find Gạch sáng with keyword '{$keyword}'");
            $this->assertSame('VT-0215', $matched['code']);
            $this->assertSame('Gạch sáng 190x190mm', $matched['name']);
            $this->assertEquals(55000.0, (float) $matched['unit_price']);
            $this->assertSame($costGroup->id, $matched['cost_group']['id'] ?? null);
        }

        // Unauthorized user (no MATERIAL_VIEW)
        $noPermUser = $this->createMcpUser();
        $noPermToken = $this->createMcpToken($noPermUser, ['mcp:read']);

        $denied = $this->mcpJsonRpc('tools/call', [
            'name' => 'material_catalog_search',
            'arguments' => ['search' => 'gạch sáng'],
        ], $noPermToken->plainTextToken);

        $denied->assertStatus(200);
        $this->assertTrue((bool) $denied->json('result.isError', false));
    }

    public function test_warehouse_inventory_inspect_supports_company_warehouse_bills_and_transactions(): void
    {
        $this->configureMcpFlags(enabled: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);

        $material = Material::create([
            'uuid' => (string) Str::uuid(),
            'code' => 'VT-KHO-'.Str::upper(Str::random(4)),
            'name' => 'Gạch sáng kho tổng 190x190',
            'unit' => 'Viên',
            'category' => 'Vật tư xây thô',
            'unit_price' => 55000,
            'status' => 'active',
        ]);

        MaterialInventory::create([
            'project_id' => null,
            'material_id' => $material->id,
            'current_stock' => 100,
            'min_stock_level' => 20,
            'last_updated_at' => now(),
        ]);

        $supplier = Supplier::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'NCC Gạch Sáng Test',
            'code' => 'SUP-'.Str::upper(Str::random(5)),
            'status' => 'active',
        ]);

        $bill = MaterialBill::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'supplier_id' => $supplier->id,
            'bill_number' => 'BILL-'.Str::upper(Str::random(6)),
            'bill_date' => now()->toDateString(),
            'total_amount' => 5500000,
            'status' => 'approved',
            'created_by' => $creator->id,
        ]);

        MaterialBillItem::create([
            'material_bill_id' => $bill->id,
            'material_id' => $material->id,
            'quantity' => 100,
            'unit_price' => 55000,
            'total_price' => 5500000,
        ]);

        MaterialTransaction::create([
            'uuid' => (string) Str::uuid(),
            'material_id' => $material->id,
            'project_id' => $project->id,
            'type' => 'in',
            'quantity' => 100,
            'unit_price' => 55000,
            'total_amount' => 5500000,
            'supplier_id' => $supplier->id,
            'transaction_date' => now()->toDateString(),
            'status' => 'approved',
            'created_by' => $creator->id,
        ]);

        $viewer = $this->createMcpUser();
        $this->grantGlobalPermissions($viewer, [Permissions::MATERIAL_VIEW]);
        $token = $this->createMcpToken($viewer, ['mcp:read']);

        // Call WITHOUT project_id -> Company Warehouse
        $companyPayload = $this->decodeToolJson('warehouse_inventory_inspect', [
            'search' => $material->code,
            'include_bills' => true,
            'include_transactions' => true,
        ], $token->plainTextToken);

        $this->assertSame('company_warehouse', $companyPayload['scope'] ?? null);
        $this->assertNull($companyPayload['project'] ?? null);

        $invRow = collect($companyPayload['inventory']['data'] ?? [])->firstWhere('material_id', $material->id);
        $this->assertNotNull($invRow);
        $this->assertEquals(55000.0, (float) $invRow['unit_price']);
        $this->assertEquals(5500000.0, (float) $invRow['total_value']);
        $this->assertArrayHasKey('bills', $companyPayload);
        $this->assertArrayHasKey('transactions', $companyPayload);

        // Call WITH project_id + bills/transactions
        $projectPayload = $this->decodeToolJson('warehouse_inventory_inspect', [
            'project_id' => $project->id,
            'include_bills' => true,
            'include_transactions' => true,
        ], $token->plainTextToken);

        $this->assertSame('project', $projectPayload['scope'] ?? null);
        $this->assertNotEmpty($projectPayload['bills'] ?? []);
        $this->assertNotEmpty($projectPayload['transactions'] ?? []);
    }

    public function test_subcontractor_inspect_returns_contracts_payments_and_enforces_rbac(): void
    {
        $this->configureMcpFlags(enabled: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);

        $sub = Subcontractor::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'name' => 'Thầu phụ Điện Nước An Phú Test',
            'category' => 'M&E',
            'total_quote' => 500000000,
            'advance_payment' => 100000000,
            'total_paid' => 150000000,
            'progress_status' => 'in_progress',
            'payment_status' => 'partial',
            'created_by' => $creator->id,
        ]);

        SubcontractorContract::create([
            'subcontractor_id' => $sub->id,
            'project_id' => $project->id,
            'contract_number' => 'HD-TP-'.Str::upper(Str::random(5)),
            'contract_name' => 'Thi công hệ thống MEP',
            'contract_date' => now()->subDays(10)->toDateString(),
            'start_date' => now()->subDays(5)->toDateString(),
            'end_date' => now()->addDays(60)->toDateString(),
            'contract_value' => 500000000,
            'status' => 'active',
            'created_by' => $creator->id,
        ]);

        SubcontractorPayment::withoutEvents(function () use ($sub, $project, $creator): void {
            SubcontractorPayment::forceCreate([
                'uuid' => (string) Str::uuid(),
                'subcontractor_id' => $sub->id,
                'project_id' => $project->id,
                'payment_number' => 'TT-TP-'.Str::upper(Str::random(5)),
                'payment_stage' => 'Đợt 1',
                'amount' => 150000000,
                'payment_date' => now()->subDays(3)->toDateString(),
                'status' => 'paid',
                'created_by' => $creator->id,
            ]);
        });

        $authorized = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $authorized, [
            Permissions::SUBCONTRACTOR_VIEW,
            Permissions::SUBCONTRACTOR_PAYMENT_VIEW,
        ], $creator);
        $authToken = $this->createMcpToken($authorized, ['mcp:read']);

        $payload = $this->decodeToolJson('subcontractor_inspect', [
            'project_id' => $project->id,
            'include_contracts' => true,
            'include_payments' => true,
        ], $authToken->plainTextToken);

        $row = collect($payload['data'] ?? [])->firstWhere('id', $sub->id);
        $this->assertNotNull($row);
        $this->assertSame('Thầu phụ Điện Nước An Phú Test', $row['name']);
        $this->assertNotEmpty($row['contracts'] ?? []);
        $this->assertNotEmpty($row['payments'] ?? []);

        // Unauthorized user
        $unauth = $this->createMcpUser();
        $unauthToken = $this->createMcpToken($unauth, ['mcp:read']);
        $denied = $this->mcpJsonRpc('tools/call', [
            'name' => 'subcontractor_inspect',
            'arguments' => ['project_id' => $project->id],
        ], $unauthToken->plainTextToken);

        $denied->assertStatus(200);
        $this->assertTrue((bool) $denied->json('result.isError', false));
    }

    public function test_finance_ledger_inspect_covers_all_sections_with_rbac_isolation(): void
    {
        $this->configureMcpFlags(enabled: true);

        $creator = $this->createMcpUser();
        $projectA = $this->createMcpProject($creator, ['name' => 'Project Ledger A']);
        $projectB = $this->createMcpProject($creator, ['name' => 'Project Ledger B']);

        $costGroup = CostGroup::create([
            'name' => 'Chi phí vận hành Test',
            'code' => 'CG-FIN-'.Str::upper(Str::random(4)),
            'is_active' => true,
        ]);

        // Project A cost & Project B cost
        $costA = Cost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $projectA->id,
            'cost_group_id' => $costGroup->id,
            'name' => 'Chi phí dự án A Test',
            'amount' => 12000000,
            'cost_date' => now()->toDateString(),
            'status' => 'approved',
            'created_by' => $creator->id,
        ]);

        Cost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $projectB->id,
            'cost_group_id' => $costGroup->id,
            'name' => 'Chi phí dự án B Bí Mật',
            'amount' => 99000000,
            'cost_date' => now()->toDateString(),
            'status' => 'approved',
            'created_by' => $creator->id,
        ]);

        // Company cost (project_id = null)
        $companyCost = Cost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => null,
            'cost_group_id' => $costGroup->id,
            'name' => 'Tiền thuê văn phòng công ty Test',
            'amount' => 45000000,
            'cost_date' => now()->toDateString(),
            'status' => 'approved',
            'created_by' => $creator->id,
        ]);

        $contractA = Contract::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $projectA->id,
            'contract_value' => 1000000000,
            'signed_date' => now()->subDays(15)->toDateString(),
            'status' => 'approved',
            'approved_by' => $creator->id,
            'approved_at' => now()->subDays(14),
        ]);

        $paymentA = ProjectPayment::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $projectA->id,
            'contract_id' => $contractA->id,
            'payment_number' => 1,
            'amount' => 250000000,
            'due_date' => now()->toDateString(),
            'status' => 'paid',
            'paid_date' => now()->toDateString(),
        ]);

        $additionalA = AdditionalCost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $projectA->id,
            'amount' => 35000000,
            'description' => 'Phát sinh ép cọc bổ sung',
            'status' => 'approved',
            'proposed_by' => $creator->id,
        ]);

        $budgetA = ProjectBudget::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $projectA->id,
            'code' => 'BG-'.Str::upper(Str::random(5)),
            'name' => 'Ngân sách thi công dự án A',
            'version' => 1,
            'total_budget' => 700000000,
            'estimated_cost' => 700000000,
            'actual_cost' => 12000000,
            'remaining_budget' => 688000000,
            'budget_date' => now()->toDateString(),
            'status' => 'approved',
            'created_by' => $creator->id,
        ]);

        $invoiceA = Invoice::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $projectA->id,
            'cost_group_id' => $costGroup->id,
            'invoice_number' => 'INV-OUT-'.Str::upper(Str::random(5)),
            'invoice_date' => now()->toDateString(),
            'customer_id' => $projectA->customer_id,
            'subtotal' => 100000000,
            'tax_amount' => 10000000,
            'discount_amount' => 0,
            'total_amount' => 110000000,
            'created_by' => $creator->id,
        ]);

        InputInvoice::create([
            'project_id' => $projectA->id,
            'invoice_type' => 'VAT',
            'issue_date' => now()->toDateString(),
            'invoice_number' => 'INV-IN-'.Str::upper(Str::random(5)),
            'supplier_name' => 'NCC Vật tư đầu vào Test',
            'amount_before_vat' => 50000000,
            'vat_percentage' => 10,
            'vat_amount' => 5000000,
            'total_amount' => 55000000,
            'created_by' => $creator->id,
        ]);

        // Finance user with global permissions
        $financeUser = $this->createMcpUser();
        $this->grantGlobalPermissions($financeUser, [
            Permissions::COST_VIEW,
            Permissions::FINANCE_VIEW,
            Permissions::PAYMENT_VIEW,
            Permissions::ADDITIONAL_COST_VIEW,
            Permissions::BUDGET_VIEW,
            Permissions::INVOICE_VIEW,
            Permissions::INPUT_INVOICE_VIEW,
            Permissions::COMPANY_COST_VIEW,
        ]);
        $finToken = $this->createMcpToken($financeUser, ['mcp:read']);

        $costsRes = $this->decodeToolJson('finance_ledger_inspect', [
            'section' => 'costs',
            'project_id' => $projectA->id,
        ], $finToken->plainTextToken);
        $this->assertNotNull(collect($costsRes['data'] ?? [])->firstWhere('id', $costA->id));

        $companyCostsRes = $this->decodeToolJson('finance_ledger_inspect', [
            'section' => 'company_costs',
            'search' => 'Tiền thuê văn phòng công ty Test',
        ], $finToken->plainTextToken);
        $this->assertNotNull(collect($companyCostsRes['data'] ?? [])->firstWhere('id', $companyCost->id));

        $paymentsRes = $this->decodeToolJson('finance_ledger_inspect', [
            'section' => 'payments',
            'project_id' => $projectA->id,
        ], $finToken->plainTextToken);
        $this->assertNotNull(collect($paymentsRes['data'] ?? [])->firstWhere('id', $paymentA->id));

        $addCostsRes = $this->decodeToolJson('finance_ledger_inspect', [
            'section' => 'additional_costs',
            'project_id' => $projectA->id,
        ], $finToken->plainTextToken);
        $this->assertNotNull(collect($addCostsRes['data'] ?? [])->firstWhere('id', $additionalA->id));

        $budgetsRes = $this->decodeToolJson('finance_ledger_inspect', [
            'section' => 'budgets',
            'project_id' => $projectA->id,
        ], $finToken->plainTextToken);
        $this->assertNotNull(collect($budgetsRes['data'] ?? [])->firstWhere('id', $budgetA->id));

        $invoicesRes = $this->decodeToolJson('finance_ledger_inspect', [
            'section' => 'invoices',
            'project_id' => $projectA->id,
        ], $finToken->plainTextToken);
        $matchedOutputInvoice = collect($invoicesRes['data'] ?? [])->first(
            fn (array $row): bool => ($row['invoice_direction'] ?? null) === 'output' && (int) ($row['id'] ?? 0) === $invoiceA->id
        );
        $this->assertNotNull($matchedOutputInvoice);

        // Scoped user assigned ONLY to projectA must NOT see projectB costs and must be denied company_costs
        $scopedUser = $this->createMcpUser();
        $this->assignProjectPersonnel($projectA, $scopedUser, [Permissions::COST_VIEW], $creator);
        $scopedToken = $this->createMcpToken($scopedUser, ['mcp:read']);

        $deniedProjectB = $this->mcpJsonRpc('tools/call', [
            'name' => 'finance_ledger_inspect',
            'arguments' => ['section' => 'costs', 'project_id' => $projectB->id],
        ], $scopedToken->plainTextToken);
        $deniedProjectB->assertStatus(200);
        $this->assertTrue((bool) $deniedProjectB->json('result.isError', false));

        $deniedCompanyCosts = $this->mcpJsonRpc('tools/call', [
            'name' => 'finance_ledger_inspect',
            'arguments' => ['section' => 'company_costs'],
        ], $scopedToken->plainTextToken);
        $deniedCompanyCosts->assertStatus(200);
        $this->assertTrue((bool) $deniedCompanyCosts->json('result.isError', false));
    }

    public function test_operations_cashflow_inspect_returns_all_sections_and_enforces_rbac(): void
    {
        $this->configureMcpFlags(enabled: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);

        $petty = PettyCashTransaction::create([
            'code' => 'PC-'.Str::upper(Str::random(6)),
            'type' => 'inflow',
            'category' => 'Nạp quỹ',
            'amount' => 50000000,
            'transaction_date' => now()->toDateString(),
            'project_id' => $project->id,
            'payer_receiver_name' => 'Kế toán trưởng',
            'description' => 'Nạp quỹ tiền mặt tháng này',
            'status' => 'approved',
            'created_by' => $creator->id,
        ]);

        $shareholder = Shareholder::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Cổ đông Nguyễn Văn A Test',
            'contributed_amount' => 2000000000,
            'share_percentage' => 40,
            'shares_count' => 200000,
            'contribution_date' => now()->subMonths(6)->toDateString(),
            'status' => 'active',
            'created_by' => $creator->id,
        ]);

        $cashflow = CashFlow::create([
            'project_id' => $project->id,
            'type' => 'inflow',
            'category' => 'progress_payment',
            'amount' => 300000000,
            'planned_date' => now()->toDateString(),
            'actual_date' => now()->toDateString(),
            'notes' => 'Thu đợt 1 hợp đồng',
            'created_by' => $creator->id,
        ]);

        $opsUser = $this->createMcpUser();
        $this->grantGlobalPermissions($opsUser, [
            Permissions::OPERATIONS_DASHBOARD_VIEW,
            Permissions::SHAREHOLDER_VIEW,
            Permissions::FINANCE_VIEW,
        ]);
        $opsToken = $this->createMcpToken($opsUser, ['mcp:read']);

        $overview = $this->decodeToolJson('operations_cashflow_inspect', [
            'section' => 'overview',
        ], $opsToken->plainTextToken);
        $this->assertSame('overview', $overview['section'] ?? null);

        $pettyRes = $this->decodeToolJson('operations_cashflow_inspect', [
            'section' => 'petty_cash',
        ], $opsToken->plainTextToken);
        $this->assertNotNull(collect($pettyRes['data'] ?? [])->firstWhere('id', $petty->id));

        $shRes = $this->decodeToolJson('operations_cashflow_inspect', [
            'section' => 'shareholders',
        ], $opsToken->plainTextToken);
        $this->assertNotNull(collect($shRes['data'] ?? [])->firstWhere('id', $shareholder->id));

        $cfRes = $this->decodeToolJson('operations_cashflow_inspect', [
            'section' => 'cashflow',
        ], $opsToken->plainTextToken);
        $this->assertNotNull(collect($cfRes['data'] ?? [])->firstWhere('id', $cashflow->id));

        // User with operations.dashboard.view but WITHOUT shareholder.view -> denied shareholders
        $opsOnlyUser = $this->createMcpUser();
        $this->grantGlobalPermissions($opsOnlyUser, [Permissions::OPERATIONS_DASHBOARD_VIEW]);
        $opsOnlyToken = $this->createMcpToken($opsOnlyUser, ['mcp:read']);

        $deniedSh = $this->mcpJsonRpc('tools/call', [
            'name' => 'operations_cashflow_inspect',
            'arguments' => ['section' => 'shareholders'],
        ], $opsOnlyToken->plainTextToken);
        $deniedSh->assertStatus(200);
        $this->assertTrue((bool) $deniedSh->json('result.isError', false));

        // User with NO operations permission -> denied overview
        $noPermUser = $this->createMcpUser();
        $noPermToken = $this->createMcpToken($noPermUser, ['mcp:read']);
        $deniedOverview = $this->mcpJsonRpc('tools/call', [
            'name' => 'operations_cashflow_inspect',
            'arguments' => ['section' => 'overview'],
        ], $noPermToken->plainTextToken);
        $deniedOverview->assertStatus(200);
        $this->assertTrue((bool) $deniedOverview->json('result.isError', false));
    }

    public function test_project_execution_inspect_returns_all_sections_with_project_scoped_rbac(): void
    {
        $this->configureMcpFlags(enabled: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $otherProject = $this->createMcpProject($creator);

        $phase = ProjectPhase::create([
            'project_id' => $project->id,
            'name' => 'Giai đoạn 1: Phần móng',
            'start_date' => now()->subDays(10)->toDateString(),
            'end_date' => now()->addDays(20)->toDateString(),
            'order' => 1,
            'status' => 'in_progress',
            'progress_percentage' => 45,
            'created_by' => $creator->id,
        ]);

        $task = ProjectTask::create([
            'project_id' => $project->id,
            'phase_id' => $phase->id,
            'name' => 'Đổ bê tông đài móng',
            'start_date' => now()->subDays(5)->toDateString(),
            'end_date' => now()->addDays(5)->toDateString(),
            'duration' => 10,
            'priority' => 'high',
            'order' => 1,
            'created_by' => $creator->id,
        ]);

        $log = ConstructionLog::create([
            'project_id' => $project->id,
            'task_id' => $task->id,
            'log_date' => now()->toDateString(),
            'weather' => 'Nắng ráo',
            'personnel_count' => 18,
            'completion_percentage' => 50,
            'notes' => 'Thi công cốt thép đài móng đạt tiến độ',
            'approval_status' => 'approved',
            'created_by' => $creator->id,
        ]);

        $defect = Defect::create([
            'project_id' => $project->id,
            'task_id' => $task->id,
            'description' => 'Rỗ bề mặt cột trục A2',
            'severity' => 'medium',
            'status' => 'open',
            'reported_by' => $creator->id,
            'reported_at' => now(),
        ]);

        $risk = ProjectRisk::create([
            'project_id' => $project->id,
            'title' => 'Nguy cơ chậm cung ứng thép D16',
            'description' => 'Nhà cung cấp báo khan hàng',
            'category' => 'schedule',
            'probability' => 'high',
            'impact' => 'high',
            'status' => 'identified',
            'risk_type' => 'threat',
            'identified_date' => now()->toDateString(),
            'identified_by' => $creator->id,
        ]);

        // Project-scoped engineer assigned to $project only
        $engineer = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $engineer, [
            Permissions::PROJECT_VIEW,
            Permissions::PROJECT_TASK_VIEW,
            Permissions::LOG_VIEW,
            Permissions::DEFECT_VIEW,
            Permissions::PROJECT_RISK_VIEW,
        ], $creator);
        $engToken = $this->createMcpToken($engineer, ['mcp:read']);

        $overview = $this->decodeToolJson('project_execution_inspect', [
            'project_id' => $project->id,
            'section' => 'overview',
        ], $engToken->plainTextToken);
        $this->assertSame('overview', $overview['section'] ?? null);

        $wbs = $this->decodeToolJson('project_execution_inspect', [
            'project_id' => $project->id,
            'section' => 'wbs',
        ], $engToken->plainTextToken);
        $this->assertNotNull(collect($wbs['tasks'] ?? [])->firstWhere('id', $task->id));
        $this->assertNotNull(collect($wbs['phases'] ?? [])->firstWhere('id', $phase->id));

        $logs = $this->decodeToolJson('project_execution_inspect', [
            'project_id' => $project->id,
            'section' => 'logs',
        ], $engToken->plainTextToken);
        $this->assertNotNull(collect($logs['data'] ?? [])->firstWhere('id', $log->id));

        $defects = $this->decodeToolJson('project_execution_inspect', [
            'project_id' => $project->id,
            'section' => 'defects',
        ], $engToken->plainTextToken);
        $this->assertNotNull(collect($defects['data'] ?? [])->firstWhere('id', $defect->id));

        $risks = $this->decodeToolJson('project_execution_inspect', [
            'project_id' => $project->id,
            'section' => 'risks',
        ], $engToken->plainTextToken);
        $this->assertNotNull(collect($risks['data'] ?? [])->firstWhere('id', $risk->id));

        // Denied on unassigned $otherProject
        $denied = $this->mcpJsonRpc('tools/call', [
            'name' => 'project_execution_inspect',
            'arguments' => ['project_id' => $otherProject->id, 'section' => 'overview'],
        ], $engToken->plainTextToken);
        $denied->assertStatus(200);
        $this->assertTrue((bool) $denied->json('result.isError', false));
    }

    public function test_hr_directory_payroll_inspect_returns_sections_and_enforces_salary_rbac(): void
    {
        $this->configureMcpFlags(enabled: true);

        $dept = Department::create([
            'name' => 'Phòng Kỹ Thuật Thi Công Test',
            'code' => 'DEPT-'.Str::upper(Str::random(5)),
            'status' => 'active',
        ]);

        $employee = $this->createMcpUser([
            'name' => 'Kỹ sư Trần Minh Test',
            'user_type' => 'employee',
            'department_id' => $dept->id,
        ]);

        $customer = $this->createMcpUser([
            'name' => 'Khách hàng Lê Thị B Test',
            'user_type' => 'customer',
        ]);

        $payroll = Payroll::create([
            'payroll_number' => 'PAY-'.Str::upper(Str::random(6)),
            'user_id' => $employee->id,
            'period_type' => 'monthly',
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'base_salary' => 18000000,
            'gross_salary' => 20000000,
            'net_salary' => 17500000,
            'status' => 'approved',
        ]);

        // HR viewer WITHOUT hr.salary.view
        $hrViewer = $this->createMcpUser();
        $this->grantGlobalPermissions($hrViewer, [Permissions::HR_EMPLOYEE_VIEW]);
        $hrViewerToken = $this->createMcpToken($hrViewer, ['mcp:read']);

        $empRes = $this->decodeToolJson('hr_directory_payroll_inspect', [
            'section' => 'employees',
            'search' => 'Trần Minh Test',
        ], $hrViewerToken->plainTextToken);
        $this->assertNotNull(collect($empRes['data'] ?? [])->firstWhere('id', $employee->id));

        $custRes = $this->decodeToolJson('hr_directory_payroll_inspect', [
            'section' => 'customers',
            'search' => 'Lê Thị B Test',
        ], $hrViewerToken->plainTextToken);
        $this->assertNotNull(collect($custRes['data'] ?? [])->firstWhere('id', $customer->id));

        $deptRes = $this->decodeToolJson('hr_directory_payroll_inspect', [
            'section' => 'departments',
            'search' => $dept->code,
        ], $hrViewerToken->plainTextToken);
        $this->assertNotNull(collect($deptRes['data'] ?? [])->firstWhere('id', $dept->id));

        // Payrolls MUST be denied without hr.salary.view
        $deniedPayroll = $this->mcpJsonRpc('tools/call', [
            'name' => 'hr_directory_payroll_inspect',
            'arguments' => ['section' => 'payrolls'],
        ], $hrViewerToken->plainTextToken);
        $deniedPayroll->assertStatus(200);
        $this->assertTrue((bool) $deniedPayroll->json('result.isError', false));

        // HR salary viewer WITH hr.salary.view
        $salaryViewer = $this->createMcpUser();
        $this->grantGlobalPermissions($salaryViewer, [Permissions::HR_SALARY_VIEW]);
        $salaryToken = $this->createMcpToken($salaryViewer, ['mcp:read']);

        $payrollRes = $this->decodeToolJson('hr_directory_payroll_inspect', [
            'section' => 'payrolls',
            'search' => $payroll->payroll_number,
        ], $salaryToken->plainTextToken);
        $this->assertNotNull(collect($payrollRes['data'] ?? [])->firstWhere('id', $payroll->id));
    }

    public function test_zalo_intent_router_routes_material_price_and_new_domain_queries_to_matching_tools(): void
    {
        config(['zalo_bot.intent_routing_enabled' => true]);

        /** @var ZaloIntentRouterService $router */
        $router = app(ZaloIntentRouterService::class);

        // "Giá gạch sáng" -> quick_lookup with <= 10 tools containing material_catalog_search & warehouse_inventory_inspect
        $priceProfile = $router->route('Giá gạch sáng');
        $this->assertSame(ZaloIntentRouterService::PROFILE_QUICK_LOOKUP, $priceProfile->name);
        $this->assertIsArray($priceProfile->allowedTools);
        $this->assertLessThanOrEqual(10, count($priceProfile->allowedTools));
        $this->assertContains('material_catalog_search', $priceProfile->allowedTools);
        $this->assertContains('warehouse_inventory_inspect', $priceProfile->allowedTools);

        // Domain queries must route to profiles whose allowedTools (or null = all) include the required new Read Tool
        $domainAssertions = [
            'Danh sách nhà thầu phụ đang thi công' => 'subcontractor_inspect',
            'Kiểm tra quỹ tiền mặt công ty hiện tại' => 'operations_cashflow_inspect',
            'Xem bảng lương nhân viên tháng này' => 'hr_directory_payroll_inspect',
            'Xem nhật ký thi công và WBS dự án DA-01' => 'project_execution_inspect',
            'Kiểm tra chi phí công ty tháng này' => 'finance_ledger_inspect',
        ];

        foreach ($domainAssertions as $prompt => $expectedTool) {
            $profile = $router->route($prompt);
            $hasTool = $profile->allowedTools === null || in_array($expectedTool, $profile->allowedTools, true);
            $this->assertTrue(
                $hasTool,
                "Prompt '{$prompt}' routed to '{$profile->name}' which does not include '{$expectedTool}'."
            );
        }
    }

    public function test_read_tools_exclude_cancelled_and_rejected_by_default_and_reveal_with_include_cancelled(): void
    {
        $this->configureMcpFlags(enabled: true);

        $owner = $this->createMcpUser([], true);
        $token = $this->createMcpToken($owner, ['mcp:read']);
        $project = $this->createMcpProject($owner);

        // 1. SubcontractorInspectTool: active vs cancelled/rejected payment & contract
        $sub = Subcontractor::create([
            'project_id' => $project->id,
            'name' => 'NTP Kiểm Tra Hủy ' . Str::random(4),
            'category' => 'Nhôm kính',
            'total_quote' => 50_000_000,
            'total_paid' => 10_000_000,
            'progress_status' => 'in_progress',
            'payment_status' => 'partial',
        ]);

        $activeSubPay = SubcontractorPayment::withoutEvents(fn () => SubcontractorPayment::create([
            'uuid' => (string) Str::uuid(),
            'subcontractor_id' => $sub->id,
            'project_id' => $project->id,
            'payment_number' => 'PT-ACTIVE-' . Str::upper(Str::random(4)),
            'amount' => 10_000_000,
            'payment_date' => now()->toDateString(),
            'status' => 'paid',
            'created_by' => $owner->id,
        ]));

        $cancelledSubPay = SubcontractorPayment::withoutEvents(fn () => SubcontractorPayment::create([
            'uuid' => (string) Str::uuid(),
            'subcontractor_id' => $sub->id,
            'project_id' => $project->id,
            'payment_number' => 'PT-CANCEL-' . Str::upper(Str::random(4)),
            'amount' => 15_000_000,
            'payment_date' => now()->toDateString(),
            'status' => 'cancelled',
            'created_by' => $owner->id,
        ]));

        $cancelledSubContract = SubcontractorContract::create([
            'subcontractor_id' => $sub->id,
            'project_id' => $project->id,
            'contract_number' => 'HDNTP-CANCEL-' . Str::upper(Str::random(4)),
            'contract_name' => 'Hợp đồng NTP đã hủy',
            'contract_date' => now()->toDateString(),
            'start_date' => now()->toDateString(),
            'contract_value' => 20_000_000,
            'status' => 'cancelled',
            'created_by' => $owner->id,
        ]);

        $subDefault = $this->decodeToolJson('subcontractor_inspect', ['project_id' => $project->id], $token->plainTextToken);
        $subRowDefault = collect($subDefault['data'] ?? [])->firstWhere('id', $sub->id);
        $this->assertNotNull($subRowDefault);
        $this->assertNotNull(collect($subRowDefault['payments'])->firstWhere('id', $activeSubPay->id));
        $this->assertNull(collect($subRowDefault['payments'])->firstWhere('id', $cancelledSubPay->id));
        $this->assertNull(collect($subRowDefault['contracts'])->firstWhere('id', $cancelledSubContract->id));

        $subWithCancelled = $this->decodeToolJson('subcontractor_inspect', [
            'project_id' => $project->id,
            'include_cancelled' => true,
        ], $token->plainTextToken);
        $subRowWithCancelled = collect($subWithCancelled['data'] ?? [])->firstWhere('id', $sub->id);
        $this->assertNotNull(collect($subRowWithCancelled['payments'])->firstWhere('id', $cancelledSubPay->id));
        $this->assertNotNull(collect($subRowWithCancelled['contracts'])->firstWhere('id', $cancelledSubContract->id));

        // 2. FinanceLedgerInspectTool: approved vs rejected cost
        $activeCost = Cost::create([
            'project_id' => $project->id,
            'name' => 'Chi phí hợp lệ Test',
            'amount' => 5_000_000,
            'cost_date' => now()->toDateString(),
            'status' => 'approved',
            'created_by' => $owner->id,
        ]);
        $rejectedCost = Cost::create([
            'project_id' => $project->id,
            'name' => 'Chi phí bị từ chối Test',
            'amount' => 7_000_000,
            'cost_date' => now()->toDateString(),
            'status' => 'rejected',
            'created_by' => $owner->id,
        ]);

        $costsDefault = $this->decodeToolJson('finance_ledger_inspect', [
            'section' => 'costs',
            'project_id' => $project->id,
        ], $token->plainTextToken);
        $this->assertNotNull(collect($costsDefault['data'] ?? [])->firstWhere('id', $activeCost->id));
        $this->assertNull(collect($costsDefault['data'] ?? [])->firstWhere('id', $rejectedCost->id));

        $costsWithCancelled = $this->decodeToolJson('finance_ledger_inspect', [
            'section' => 'costs',
            'project_id' => $project->id,
            'include_cancelled' => true,
        ], $token->plainTextToken);
        $this->assertNotNull(collect($costsWithCancelled['data'] ?? [])->firstWhere('id', $rejectedCost->id));

        // Explicit status='rejected' overrides default exclusion
        $costsExplicit = $this->decodeToolJson('finance_ledger_inspect', [
            'section' => 'costs',
            'project_id' => $project->id,
            'status' => 'rejected',
        ], $token->plainTextToken);
        $this->assertNotNull(collect($costsExplicit['data'] ?? [])->firstWhere('id', $rejectedCost->id));

        // 3. SupplierContractInspectTool: active vs cancelled contract & acceptance
        $supplier = Supplier::create([
            'name' => 'NCC Kiểm Tra Hủy ' . Str::random(4),
            'code' => 'NCC-C-' . Str::upper(Str::random(4)),
            'status' => 'active',
        ]);
        $activeSupContract = SupplierContract::create([
            'supplier_id' => $supplier->id,
            'project_id' => $project->id,
            'contract_number' => 'HDNCC-OK-' . Str::upper(Str::random(4)),
            'contract_name' => 'HĐ NCC hợp lệ',
            'contract_date' => now()->toDateString(),
            'start_date' => now()->toDateString(),
            'contract_value' => 30_000_000,
            'status' => 'active',
            'created_by' => $owner->id,
        ]);
        $cancelledSupContract = SupplierContract::create([
            'supplier_id' => $supplier->id,
            'project_id' => $project->id,
            'contract_number' => 'HDNCC-CAN-' . Str::upper(Str::random(4)),
            'contract_name' => 'HĐ NCC đã hủy',
            'contract_date' => now()->toDateString(),
            'start_date' => now()->toDateString(),
            'contract_value' => 12_000_000,
            'status' => 'cancelled',
            'created_by' => $owner->id,
        ]);
        $rejectedAcceptance = SupplierAcceptance::create([
            'supplier_id' => $supplier->id,
            'project_id' => $project->id,
            'acceptance_number' => 'NT-REJ-' . Str::upper(Str::random(4)),
            'acceptance_name' => 'Nghiệm thu bị từ chối',
            'acceptance_date' => now()->toDateString(),
            'accepted_amount' => 4_000_000,
            'status' => 'rejected',
            'created_by' => $owner->id,
        ]);

        $supDefault = $this->decodeToolJson('supplier_contract_inspect', ['supplier_id' => $supplier->id], $token->plainTextToken);
        $supRowDefault = collect($supDefault['data'] ?? [])->firstWhere('id', $supplier->id);
        $this->assertNotNull(collect($supRowDefault['contracts'])->firstWhere('id', $activeSupContract->id));
        $this->assertNull(collect($supRowDefault['contracts'])->firstWhere('id', $cancelledSupContract->id));
        $this->assertNull(collect($supRowDefault['acceptances'])->firstWhere('id', $rejectedAcceptance->id));

        $supWithCancelled = $this->decodeToolJson('supplier_contract_inspect', [
            'supplier_id' => $supplier->id,
            'include_cancelled' => true,
        ], $token->plainTextToken);
        $supRowWithCancelled = collect($supWithCancelled['data'] ?? [])->firstWhere('id', $supplier->id);
        $this->assertNotNull(collect($supRowWithCancelled['contracts'])->firstWhere('id', $cancelledSupContract->id));
        $this->assertNotNull(collect($supRowWithCancelled['acceptances'])->firstWhere('id', $rejectedAcceptance->id));

        // 4. WarehouseInventoryInspectTool: approved vs rejected MaterialBill
        $approvedBill = MaterialBill::create([
            'project_id' => $project->id,
            'supplier_id' => $supplier->id,
            'bill_number' => 'PN-OK-' . Str::upper(Str::random(4)),
            'bill_date' => now()->toDateString(),
            'total_amount' => 8_000_000,
            'status' => 'approved',
            'created_by' => $owner->id,
        ]);
        $rejectedBill = MaterialBill::create([
            'project_id' => $project->id,
            'supplier_id' => $supplier->id,
            'bill_number' => 'PN-REJ-' . Str::upper(Str::random(4)),
            'bill_date' => now()->toDateString(),
            'total_amount' => 9_000_000,
            'status' => 'rejected',
            'created_by' => $owner->id,
        ]);

        $whDefault = $this->decodeToolJson('warehouse_inventory_inspect', [
            'project_id' => $project->id,
            'include_bills' => true,
        ], $token->plainTextToken);
        $this->assertNotNull(collect($whDefault['bills'] ?? [])->firstWhere('id', $approvedBill->id));
        $this->assertNull(collect($whDefault['bills'] ?? [])->firstWhere('id', $rejectedBill->id));

        $whWithCancelled = $this->decodeToolJson('warehouse_inventory_inspect', [
            'project_id' => $project->id,
            'include_bills' => true,
            'include_cancelled' => true,
        ], $token->plainTextToken);
        $this->assertNotNull(collect($whWithCancelled['bills'] ?? [])->firstWhere('id', $rejectedBill->id));

        // 5. OperationsCashflowInspectTool: completed vs rejected PettyCashTransaction
        $completedPetty = PettyCashTransaction::create([
            'code' => 'PC-OK-' . Str::upper(Str::random(4)),
            'type' => 'outflow',
            'amount' => 1_000_000,
            'transaction_date' => now()->toDateString(),
            'status' => 'completed',
            'description' => 'Chi quỹ hợp lệ',
            'created_by' => $owner->id,
        ]);
        $rejectedPetty = PettyCashTransaction::create([
            'code' => 'PC-REJ-' . Str::upper(Str::random(4)),
            'type' => 'outflow',
            'amount' => 2_000_000,
            'transaction_date' => now()->toDateString(),
            'status' => 'rejected',
            'description' => 'Chi quỹ bị từ chối',
            'created_by' => $owner->id,
        ]);

        $pettyDefault = $this->decodeToolJson('operations_cashflow_inspect', [
            'section' => 'petty_cash',
        ], $token->plainTextToken);
        $this->assertNotNull(collect($pettyDefault['data'] ?? [])->firstWhere('id', $completedPetty->id));
        $this->assertNull(collect($pettyDefault['data'] ?? [])->firstWhere('id', $rejectedPetty->id));

        $pettyWithCancelled = $this->decodeToolJson('operations_cashflow_inspect', [
            'section' => 'petty_cash',
            'include_cancelled' => true,
        ], $token->plainTextToken);
        $this->assertNotNull(collect($pettyWithCancelled['data'] ?? [])->firstWhere('id', $rejectedPetty->id));
    }
}
