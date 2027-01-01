<?php

declare(strict_types=1);

namespace Tests\Feature\ZaloBot;

use App\Constants\Permissions;
use App\Models\Attendance;
use App\Models\Contract;
use App\Models\Cost;
use App\Models\CostGroup;
use App\Models\Equipment;
use App\Models\Kpi;
use App\Models\MaterialBill;
use App\Models\Project;
use App\Models\ProjectEvmMetric;
use App\Models\ProjectPayment;
use App\Models\Shareholder;
use App\Models\Subcontractor;
use App\Models\Supplier;
use App\Models\SupplierContract;
use App\Models\User;
use App\Models\ZaloChatSummary;
use App\Models\ZaloMessage;
use App\Services\AggregateProjectReportService;
use App\Services\ZaloBot\ClaudeZaloAgentService;
use App\Services\ZaloBot\Reports\BiFormattingHelper;
use App\Services\ZaloBot\Reports\ZaloBiReportDispatcher;
use App\Services\ZaloBot\ZaloIntentRouterService;
use App\Services\ZaloBot\ZaloMcpToolBridgeService;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Mcp\McpTestCase;

class ZaloBotOperatingCostAndRbacTest extends McpTestCase
{
    private const ANTHROPIC_URL = 'https://api.anthropic.com/v1/messages';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mcp.enabled' => true,
            'zalo_bot.enabled' => true,
            'zalo_bot.bi_enabled' => true,
            'zalo_bot.charts_enabled' => true,
            'zalo_bot.intent_routing_enabled' => true,
            'zalo_bot.fast_ack_enabled' => true,
            'zalo_bot.anthropic_api_key' => 'sk-ant-test-rbac-key',
            'zalo_bot.anthropic_model' => 'claude-sonnet-4-5',
            'zalo_bot.models.fast' => 'claude-haiku-4-5',
            'zalo_bot.models.reasoning' => 'claude-sonnet-4-5',
            'zalo_bot.history_limit' => 16,
            'zalo_bot.allow_write' => false,
            'zalo_bot.allow_approve' => false,
        ]);
    }

    public function test_operating_cost_query_routes_to_vanhanh_and_excludes_project_costs_and_payroll(): void
    {
        $admin = $this->createMcpUser([], owner: true);
        $project = $this->createMcpProject($admin, [
            'name' => 'Dự án Không Được Trộn Vào Vận Hành',
            'code' => 'DA-NO-MIX',
        ]);
        $group = CostGroup::create([
            'name' => 'Vật tư dự án',
            'code' => 'VT-' . uniqid(),
            'is_active' => true,
        ]);

        // 1. Chi phí vận hành công ty (project_id = NULL, approved): 18M
        Cost::create([
            'project_id' => null,
            'name' => 'Tiền thuê văn phòng T12',
            'amount' => 18000000,
            'expense_category' => 'opex',
            'cost_date' => now()->toDateString(),
            'status' => 'approved',
            'created_by' => $admin->id,
        ]);

        // 2. Chi phí dự án (project_id != NULL, approved): 777M -> TUYỆT ĐỐI không được lẫn vào /bc vanhanh
        Cost::create([
            'project_id' => $project->id,
            'cost_group_id' => $group->id,
            'name' => 'Đổ bê tông móng DA-NO-MIX',
            'amount' => 777000000,
            'expense_category' => 'opex',
            'cost_date' => now()->toDateString(),
            'status' => 'approved',
            'created_by' => $admin->id,
        ]);

        // 3. Lương văn phòng (expense_category = 'payroll'): 45M -> không gộp vào tổng chi phí vận hành
        Cost::create([
            'project_id' => null,
            'name' => 'Lương văn phòng T12',
            'amount' => 45000000,
            'expense_category' => 'payroll',
            'cost_date' => now()->toDateString(),
            'status' => 'approved',
            'created_by' => $admin->id,
        ]);

        // Router định tuyến câu hỏi "báo cáo chi phí vận hành" sang report_analytics kèm hướng dẫn vanhanh / company_costs
        /** @var ZaloIntentRouterService $router */
        $router = app(ZaloIntentRouterService::class);
        $profile = $router->route('báo cáo chi phí vận hành tháng này');
        $this->assertSame(ZaloIntentRouterService::PROFILE_REPORT_ANALYTICS, $profile->name);
        $this->assertTrue($profile->sendFastAck);
        $this->assertStringContainsString('vanhanh', $profile->extraSystemHint);
        $this->assertStringContainsString('company_costs', $profile->extraSystemHint);

        // Dispatcher nhận lệnh /bc vanhanh & alias /bc chiphi_vanhanh
        /** @var ZaloBiReportDispatcher $dispatcher */
        $dispatcher = app(ZaloBiReportDispatcher::class);
        $this->assertTrue($dispatcher->canHandleCommand('/bc vanhanh'));
        $this->assertTrue($dispatcher->canHandleCommand('/bc chiphi_vanhanh'));

        $spec = $dispatcher->buildPresetDashboard('vanhanh', $admin);
        $this->assertArrayNotHasKey('_error', $spec);

        $serialized = json_encode($spec, JSON_UNESCAPED_UNICODE);
        $this->assertIsString($serialized);
        $this->assertStringContainsString('Tiền thuê văn phòng T12', $serialized);
        $this->assertStringNotContainsString('Đổ bê tông móng DA-NO-MIX', $serialized);
        $this->assertStringNotContainsString('777.000.000', $serialized);

        // MCP Tool finance_ledger_inspect(section='company_costs') chỉ trả chi phí công ty + breakdown theo category/month/status
        /** @var ZaloMcpToolBridgeService $bridge */
        $bridge = app(ZaloMcpToolBridgeService::class);
        $toolRes = $bridge->executeTool(
            user: $admin,
            toolName: 'finance_ledger_inspect',
            input: ['section' => 'company_costs', 'expense_category' => 'opex'],
            chatId: 'zalo_opex_test',
            zaloUserId: 'z_admin_1'
        );
        $this->assertFalse($toolRes['is_error']);
        $decoded = json_decode($toolRes['content'], true);
        $this->assertIsArray($decoded);
        $this->assertSame('company_costs', $decoded['section'] ?? null);
        $this->assertArrayHasKey('by_expense_category', $decoded['summary'] ?? $decoded);
        $decodedJson = json_encode($decoded, JSON_UNESCAPED_UNICODE) ?: '';
        $this->assertStringContainsString('Tiền thuê văn phòng T12', $decodedJson);
        $this->assertStringNotContainsString('Đổ bê tông móng DA-NO-MIX', $decodedJson);
    }

    public function test_rbac_matrix_for_super_admin_accountant_site_supervisor_and_client(): void
    {
        // 1. Setup 4 vai trò theo đúng ma trận RBAC 1:1 CRM
        $superAdmin = $this->createMcpUser([], owner: true);

        $accountant = $this->createMcpUser();
        $this->grantGlobalPermissions($accountant, [
            Permissions::DASHBOARD_VIEW,
            Permissions::FINANCE_VIEW,
            Permissions::COMPANY_COST_VIEW,
            Permissions::COMPANY_FINANCIAL_VIEW,
            Permissions::OPERATIONS_DASHBOARD_VIEW,
            Permissions::PAYMENT_VIEW,
            Permissions::SUBCONTRACTOR_PAYMENT_VIEW,
            Permissions::SUPPLIER_VIEW,
            Permissions::COMPANY_ASSET_VIEW,
        ], 'role_accountant_' . uniqid());

        $supervisor = $this->createMcpUser();
        $this->grantGlobalPermissions($supervisor, [
            Permissions::DASHBOARD_VIEW,
            Permissions::COST_VIEW,
            Permissions::PROJECT_VIEW,
        ], 'role_supervisor_' . uniqid());

        $client = $this->createMcpUser();
        $this->grantGlobalPermissions($client, [
            Permissions::PROJECT_VIEW,
            Permissions::PAYMENT_VIEW,
        ], 'role_client_' . uniqid());

        // Tạo dự án & dữ liệu tài chính + công nợ NCC/NTP + chi phí công ty + thiết bị
        $project = $this->createMcpProject($superAdmin, [
            'name' => 'Công trình RBAC Matrix',
            'code' => 'DA-RBAC-01',
            'customer_id' => $client->id,
            'supervisor_id' => $supervisor->id,
        ]);
        $this->assignProjectPersonnel($project, $supervisor, [Permissions::COST_VIEW, Permissions::PROJECT_VIEW], $superAdmin, 'supervisor');

        $contract = Contract::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'contract_value' => 500000000,
            'signed_date' => now()->toDateString(),
            'status' => 'approved',
        ]);
        ProjectPayment::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'contract_id' => $contract->id,
            'payment_number' => 1,
            'amount' => 150000000,
            'actual_amount' => 150000000,
            'due_date' => now()->toDateString(),
            'paid_date' => now()->toDateString(),
            'status' => 'paid',
        ]);

        // Chi phí công ty bí mật (123.456.000 đ)
        Cost::create([
            'project_id' => null,
            'name' => 'Chi phí vận hành nội bộ mật',
            'amount' => 123456000,
            'expense_category' => 'opex',
            'cost_date' => now()->toDateString(),
            'status' => 'approved',
            'created_by' => $superAdmin->id,
        ]);

        // Công nợ NTP & NCC bí mật
        $supplier = Supplier::create(['name' => 'NCC Thép Mật 999', 'status' => 'active']);
        MaterialBill::create([
            'project_id' => $project->id,
            'supplier_id' => $supplier->id,
            'bill_number' => 'PVT-RBAC-01',
            'bill_date' => now()->toDateString(),
            'total_amount' => 88000000,
            'status' => 'pending_accountant',
            'created_by' => $superAdmin->id,
        ]);
        Subcontractor::create([
            'project_id' => $project->id,
            'name' => 'NTP Điện Nước Mật 888',
            'total_quote' => 66000000,
            'created_by' => $superAdmin->id,
        ]);

        Equipment::create([
            'name' => 'Máy toàn đạc Leica',
            'code' => 'EQ-RBAC-' . uniqid(),
            'category' => 'machinery',
            'quantity' => 1,
            'purchase_price' => 50000000,
            'current_value' => 50000000,
            'status' => 'available',
        ]);

        /** @var ZaloBiReportDispatcher $dispatcher */
        $dispatcher = app(ZaloBiReportDispatcher::class);
        /** @var ZaloMcpToolBridgeService $bridge */
        $bridge = app(ZaloMcpToolBridgeService::class);
        /** @var AggregateProjectReportService $aggService */
        $aggService = app(AggregateProjectReportService::class);

        // ── ROLE 1: SUPER ADMIN ──
        $this->assertSame(
            ZaloBiReportDispatcher::SUPPORTED_TYPES,
            BiFormattingHelper::allowedBiReportTypes($superAdmin)
        );
        $this->assertArrayNotHasKey('_error', $dispatcher->buildPresetDashboard('vanhanh', $superAdmin));
        $adminFinanceAll = $aggService->buildFinanceAllProjectsSummary($superAdmin, ['include_company_costs' => true]);
        $this->assertTrue($adminFinanceAll['company_overhead_costs']['included'] ?? false);
        $this->assertFalse($adminFinanceAll['company_overhead_costs']['redacted'] ?? true);
        $this->assertGreaterThanOrEqual(123456000.0, (float) ($adminFinanceAll['company_overhead_costs']['total_amount'] ?? 0));

        // ── ROLE 2: ACCOUNTANT ──
        $this->assertTrue(BiFormattingHelper::canAccessBiReport($accountant, 'vanhanh'));
        $this->assertTrue(BiFormattingHelper::canAccessBiReport($accountant, 'taichinh'));
        $this->assertTrue(BiFormattingHelper::canAccessBiReport($accountant, 'dongtien'));
        $this->assertTrue(BiFormattingHelper::canAccessBiReport($accountant, 'congno'));
        $this->assertArrayNotHasKey('_error', $dispatcher->buildPresetDashboard('vanhanh', $accountant));
        // Kế toán có COMPANY_ASSET_VIEW -> gọi được equipment_inspect (khớp CRM)
        $equipRes = $bridge->executeTool($accountant, 'equipment_inspect', [], 'chat_acc', 'z_acc');
        $this->assertFalse($equipRes['is_error']);
        $equipJson = json_encode(json_decode($equipRes['content'], true), JSON_UNESCAPED_UNICODE) ?: '';
        $this->assertStringContainsString('Máy toàn đạc Leica', $equipJson);

        // ── ROLE 3: SITE SUPERVISOR (có dashboard.view + cost.view, KHÔNG có company_cost.view / finance.view) ──
        $this->assertFalse(BiFormattingHelper::hasGlobalFinanceAccess($supervisor));
        $this->assertFalse(BiFormattingHelper::hasCompanyCostAccess($supervisor));
        $this->assertFalse(BiFormattingHelper::canAccessBiReport($supervisor, 'vanhanh'));
        $this->assertFalse(BiFormattingHelper::canAccessBiReport($supervisor, 'taichinh'));
        $this->assertFalse(BiFormattingHelper::canAccessBiReport($supervisor, 'dongtien'));

        // Bị chặn BI vanhanh / taichinh (global) / dongtien
        $this->assertArrayHasKey('_error', $dispatcher->buildPresetDashboard('vanhanh', $supervisor));
        $this->assertArrayHasKey('_error', $dispatcher->buildPresetDashboard('taichinh', $supervisor));
        $this->assertArrayHasKey('_error', $dispatcher->buildPresetDashboard('dongtien', $supervisor));

        // Enum report_type expose cho Claude không chứa vanhanh / taichinh / dongtien
        $supTools = $bridge->anthropicToolsForUser($supervisor);
        $supBiTool = collect($supTools)->firstWhere('name', ZaloMcpToolBridgeService::VIRTUAL_TOOL_RENDER_BI_DASHBOARD);
        $supEnum = $supBiTool['input_schema']['properties']['report_type']['enum'] ?? [];
        $this->assertNotContains('vanhanh', $supEnum);
        $this->assertNotContains('taichinh', $supEnum);
        $this->assertNotContains('dongtien', $supEnum);

        // AggregateProjectReportService không mở company_overhead_costs cho Supervisor (chỉ có dashboard.view + cost.view)
        $supFinanceAll = $aggService->buildFinanceAllProjectsSummary($supervisor, ['include_company_costs' => true]);
        $this->assertFalse($supFinanceAll['company_overhead_costs']['included'] ?? true);
        $this->assertTrue($supFinanceAll['company_overhead_costs']['redacted'] ?? false);
        $this->assertStringNotContainsString('123456000', json_encode($supFinanceAll, JSON_UNESCAPED_UNICODE) ?: '');

        // ── ROLE 4: CLIENT (chặn công nợ NCC/NTP & chi phí nội bộ) ──
        $this->assertFalse(BiFormattingHelper::canAccessBiReport($client, 'vanhanh'));
        $this->assertFalse(BiFormattingHelper::canAccessBiReport($client, 'dongtien'));
        $this->assertFalse(BiFormattingHelper::canAccessBiReport($client, 'chiphi'));
        $this->assertArrayHasKey('_error', $dispatcher->buildPresetDashboard('vanhanh', $client));
        $this->assertArrayHasKey('_error', $dispatcher->buildPresetDashboard('chiphi', $client));

        // Trong `congno` (Client có payment.view), tuyệt đối KHÔNG lộ công nợ NCC hoặc NTP
        $clientDebtSpec = $dispatcher->buildPresetDashboard('congno', $client);
        $debtJson = json_encode($clientDebtSpec, JSON_UNESCAPED_UNICODE) ?: '';
        $this->assertStringNotContainsString('NCC Thép Mật 999', $debtJson);
        $this->assertStringNotContainsString('NTP Điện Nước Mật 888', $debtJson);
        $this->assertStringNotContainsString('88.000.000', $debtJson);
        $this->assertStringNotContainsString('66.000.000', $debtJson);

        // Trong `duan` (1 dự án của Client), thiếu quyền tài chính/chi phí/EVM -> redact chi phí & ngân sách nội bộ
        $clientProjectSpec = $dispatcher->buildPresetDashboard('duan', $client, ['project_code' => $project->code]);
        $this->assertArrayNotHasKey('_error', $clientProjectSpec);
        $projJson = json_encode($clientProjectSpec, JSON_UNESCAPED_UNICODE) ?: '';
        $this->assertStringNotContainsString('123.456.000', $projJson);
        $this->assertStringNotContainsString('NCC Thép Mật 999', $projJson);
    }

    public function test_group_chat_history_and_summary_are_isolated_from_lower_privilege_users(): void
    {
        $admin = $this->createMcpUser(['name' => 'Giám đốc Tài chính'], owner: true);
        $supervisor = $this->createMcpUser(['name' => 'Giám sát Công trường']);
        $this->grantGlobalPermissions($supervisor, [
            Permissions::PROJECT_VIEW,
            Permissions::COST_VIEW,
        ], 'role_group_sup_' . uniqid());

        $groupChatId = 'zalo_group_isolation_' . uniqid();

        // Lịch sử chat GROUP của Admin chứa số liệu lương & tài chính nhạy cảm
        ZaloMessage::create([
            'chat_id' => $groupChatId,
            'chat_type' => 'GROUP',
            'zalo_user_id' => 'z_admin_grp',
            'user_id' => $admin->id,
            'role' => 'user',
            'sender_name' => 'Giám đốc',
            'content' => 'Tổng quỹ lương ban giám đốc tháng này là bao nhiêu?',
        ]);
        ZaloMessage::create([
            'chat_id' => $groupChatId,
            'chat_type' => 'GROUP',
            'zalo_user_id' => null,
            'user_id' => $admin->id,
            'role' => 'assistant',
            'sender_name' => 'Bot',
            'content' => 'Quỹ lương mật tháng này là SECRET_SALARY_999888777 đ và chi phí vận hành SECRET_OVERHEAD_555444333 đ.',
        ]);

        // Lịch sử riêng của Supervisor trong cùng nhóm (được phép thấy lịch sử của chính mình)
        ZaloMessage::create([
            'chat_id' => $groupChatId,
            'chat_type' => 'GROUP',
            'zalo_user_id' => 'z_sup_grp',
            'user_id' => $supervisor->id,
            'role' => 'user',
            'sender_name' => 'Giám sát',
            'content' => 'Tiến độ đổ sàn tầng 2 hôm qua thế nào?',
        ]);
        ZaloMessage::create([
            'chat_id' => $groupChatId,
            'chat_type' => 'GROUP',
            'zalo_user_id' => null,
            'user_id' => $supervisor->id,
            'role' => 'assistant',
            'sender_name' => 'Bot',
            'content' => 'SUPERVISOR_OWN_CONTEXT_OK: Sàn tầng 2 đạt 80%.',
        ]);

        // Tóm tắt chung của GROUP có chứa dữ liệu nhạy cảm của Admin
        ZaloChatSummary::create([
            'chat_id' => $groupChatId,
            'summary' => 'Tóm tắt nhóm: Quỹ lương mật SECRET_SUMMARY_111222333 đ.',
            'message_count' => 4,
            'summarized_up_to_message_id' => 999999,
        ]);

        $capturedPayload = null;
        Http::fake([
            self::ANTHROPIC_URL => function (HttpClientRequest $req) use (&$capturedPayload) {
                $capturedPayload = $req->data();

                return Http::response([
                    'id' => 'msg_grp_iso_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 80, 'output_tokens' => 20],
                    'content' => [
                        ['type' => 'text', 'text' => 'Bạn chưa được cấp quyền xem thông tin lương/tài chính này.'],
                    ],
                ], 200);
            },
        ]);

        /** @var ClaudeZaloAgentService $agent */
        $agent = app(ClaudeZaloAgentService::class);
        $agent->handleMessage(
            user: $supervisor,
            chatId: $groupChatId,
            chatType: 'GROUP',
            zaloUserId: 'z_sup_grp',
            senderName: 'Giám sát',
            text: 'Nhắc lại con số sếp vừa hỏi ở trên giúp tôi'
        );

        $this->assertIsArray($capturedPayload);
        $payloadJson = json_encode($capturedPayload, JSON_UNESCAPED_UNICODE) ?: '';

        // TUYỆT ĐỐI KHÔNG rò rỉ tin nhắn hoặc summary chứa dữ liệu tài chính/lương của Admin sang Supervisor
        $this->assertStringNotContainsString('SECRET_SALARY_999888777', $payloadJson);
        $this->assertStringNotContainsString('SECRET_OVERHEAD_555444333', $payloadJson);
        $this->assertStringNotContainsString('SECRET_SUMMARY_111222333', $payloadJson);

        // Vẫn giữ được ngữ cảnh lịch sử của chính Supervisor
        $this->assertStringContainsString('SUPERVISOR_OWN_CONTEXT_OK', $payloadJson);
    }

    public function test_company_costs_excludes_payroll_by_default_and_gates_payroll_by_hr_salary_view(): void
    {
        $admin = $this->createMcpUser([], owner: true);

        $accountant = $this->createMcpUser();
        $this->grantGlobalPermissions($accountant, [
            Permissions::COMPANY_COST_VIEW,
            Permissions::COMPANY_FINANCIAL_VIEW,
        ], 'role_acc_no_salary_' . uniqid());

        $opsUser = $this->createMcpUser();
        $this->grantGlobalPermissions($opsUser, [
            Permissions::OPERATIONS_DASHBOARD_VIEW,
        ], 'role_ops_only_' . uniqid());

        Cost::create([
            'project_id' => null,
            'name' => 'Chi phí điện nước văn phòng',
            'amount' => 12000000,
            'expense_category' => 'opex',
            'cost_date' => now()->toDateString(),
            'status' => 'approved',
            'created_by' => $admin->id,
        ]);

        Cost::create([
            'project_id' => null,
            'name' => 'Bảng lương bí mật phòng kế toán',
            'amount' => 95000000,
            'expense_category' => 'payroll',
            'cost_date' => now()->toDateString(),
            'status' => 'approved',
            'created_by' => $admin->id,
        ]);

        /** @var ZaloMcpToolBridgeService $bridge */
        $bridge = app(ZaloMcpToolBridgeService::class);

        // 1. Default company_costs excludes payroll even for Accountant
        $defaultRes = $bridge->executeTool($accountant, 'finance_ledger_inspect', ['section' => 'company_costs'], 'chat_pay_1', 'z_acc_1');
        $this->assertFalse($defaultRes['is_error']);
        $defaultJson = json_encode(json_decode($defaultRes['content'], true), JSON_UNESCAPED_UNICODE) ?: '';
        $this->assertStringContainsString('Chi phí điện nước văn phòng', $defaultJson);
        $this->assertStringNotContainsString('Bảng lương bí mật phòng kế toán', $defaultJson);
        $this->assertStringNotContainsString('95000000', $defaultJson);

        // 2. Accountant without HR_SALARY_VIEW is blocked from querying payroll explicitly
        $payrollCatRes = $bridge->executeTool($accountant, 'finance_ledger_inspect', [
            'section' => 'company_costs',
            'expense_category' => 'payroll',
        ], 'chat_pay_2', 'z_acc_1');
        $this->assertTrue($payrollCatRes['is_error']);
        $this->assertStringContainsString('hr.salary.view', $payrollCatRes['content']);

        $includePayrollRes = $bridge->executeTool($accountant, 'finance_ledger_inspect', [
            'section' => 'company_costs',
            'include_payroll' => true,
        ], 'chat_pay_3', 'z_acc_1');
        $this->assertTrue($includePayrollRes['is_error']);
        $this->assertStringContainsString('hr.salary.view', $includePayrollRes['content']);

        // 3. OPERATIONS_DASHBOARD_VIEW user can inspect company_costs (parity with /bc vanhanh) without seeing payroll
        $opsRes = $bridge->executeTool($opsUser, 'finance_ledger_inspect', ['section' => 'company_costs'], 'chat_ops_1', 'z_ops_1');
        $this->assertFalse($opsRes['is_error']);
        $opsJson = json_encode(json_decode($opsRes['content'], true), JSON_UNESCAPED_UNICODE) ?: '';
        $this->assertStringContainsString('Chi phí điện nước văn phòng', $opsJson);
        $this->assertStringNotContainsString('Bảng lương bí mật phòng kế toán', $opsJson);
    }

    public function test_mcp_read_tools_enforce_granular_crm_rbac_redaction_and_fail_closed_bridge(): void
    {
        $admin = $this->createMcpUser([], owner: true);

        $projectOnlyUser = $this->createMcpUser();
        $this->grantGlobalPermissions($projectOnlyUser, [
            Permissions::PROJECT_VIEW,
        ], 'role_proj_only_' . uniqid());

        $costOnlyUser = $this->createMcpUser();
        $this->grantGlobalPermissions($costOnlyUser, [
            Permissions::PROJECT_VIEW,
            Permissions::COST_VIEW,
        ], 'role_cost_only_' . uniqid());

        $materialOnlyUser = $this->createMcpUser();
        $this->grantGlobalPermissions($materialOnlyUser, [
            Permissions::MATERIAL_VIEW,
        ], 'role_mat_only_' . uniqid());

        $opsOnlyUser = $this->createMcpUser();
        $this->grantGlobalPermissions($opsOnlyUser, [
            Permissions::OPERATIONS_DASHBOARD_VIEW,
        ], 'role_ops_overview_' . uniqid());

        $noPermUser = $this->createMcpUser();

        $projectA = $this->createMcpProject($admin, [
            'name' => 'Dự án A — Có EVM & Hợp đồng',
            'code' => 'DA-GRAN-A',
        ]);
        $projectB = $this->createMcpProject($admin, [
            'name' => 'Dự án B — Không được phân công',
            'code' => 'DA-GRAN-B',
        ]);

        Contract::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $projectA->id,
            'contract_value' => 980000000,
            'signed_date' => now()->toDateString(),
            'status' => 'approved',
        ]);

        ProjectEvmMetric::create([
            'project_id' => $projectA->id,
            'calculation_date' => now()->toDateString(),
            'planned_value' => 500000000,
            'earned_value' => 450000000,
            'actual_cost' => 420000000,
            'cost_performance_index' => 1.07,
            'schedule_performance_index' => 0.90,
            'budget_at_completion' => 980000000,
            'progress_percentage' => 45.0,
        ]);

        $supplier = Supplier::create([
            'name' => 'NCC Xi Măng Bảo Mật',
            'status' => 'active',
            'total_debt' => 333000000,
            'total_paid' => 111000000,
        ]);
        SupplierContract::create([
            'project_id' => $projectA->id,
            'supplier_id' => $supplier->id,
            'contract_number' => 'HD-NCC-01',
            'contract_name' => 'Hợp đồng xi măng',
            'contract_date' => now()->toDateString(),
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonths(3)->toDateString(),
            'contract_value' => 444000000,
            'advance_payment' => 44000000,
            'status' => 'active',
            'created_by' => $admin->id,
        ]);

        Shareholder::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Cổ đông Mật',
            'shares_count' => 1000,
            'contributed_amount' => 500000000,
            'share_percentage' => 50,
            'contribution_date' => now()->toDateString(),
            'status' => 'active',
            'created_by' => $admin->id,
        ]);
        Equipment::create([
            'name' => 'Cần trục tháp Mật',
            'code' => 'EQ-SEC-' . uniqid(),
            'category' => 'machinery',
            'quantity' => 1,
            'purchase_price' => 300000000,
            'current_value' => 250000000,
            'status' => 'available',
        ]);
        Cost::create([
            'project_id' => null,
            'name' => 'Chi phí vận hành Mật',
            'amount' => 75000000,
            'expense_category' => 'opex',
            'cost_date' => now()->toDateString(),
            'status' => 'approved',
            'created_by' => $admin->id,
        ]);

        /** @var ZaloMcpToolBridgeService $bridge */
        $bridge = app(ZaloMcpToolBridgeService::class);

        // 1. ProjectsListTool & ProjectGetTool redact latest_evm & contract for PROJECT_VIEW-only user
        $listRes = $bridge->executeTool($projectOnlyUser, 'projects_list', ['search' => 'DA-GRAN-A'], 'c1', 'z1');
        $this->assertFalse($listRes['is_error']);
        $listData = json_decode($listRes['content'], true);
        $this->assertArrayHasKey('latest_evm', $listData['data'][0] ?? []);
        $this->assertNull($listData['data'][0]['latest_evm']);

        $getRes = $bridge->executeTool($projectOnlyUser, 'projects_get', ['project_id' => $projectA->id], 'c2', 'z1');
        $this->assertFalse($getRes['is_error']);
        $getData = json_decode($getRes['content'], true);
        $this->assertArrayHasKey('latest_evm', $getData);
        $this->assertNull($getData['latest_evm']);
        $this->assertArrayHasKey('contract', $getData);
        $this->assertNull($getData['contract']);

        // 2. FinanceSummaryGetTool: COST_VIEW-only user only sees costs, all other financial blocks redacted
        $finRes = $bridge->executeTool($costOnlyUser, 'finance_summary_get', ['project_id' => $projectA->id], 'c3', 'z2');
        $this->assertFalse($finRes['is_error']);
        $finData = json_decode($finRes['content'], true);
        $this->assertIsArray($finData['financial_calculation']['costs'] ?? null);
        $this->assertNull($finData['financial_calculation']['revenue']);
        $this->assertNull($finData['financial_calculation']['profit']);
        $this->assertNull($finData['projected_profit']);
        $this->assertNull($finData['profit_loss']);
        $this->assertNull($finData['budget_vs_actual']);
        $this->assertNull($finData['cash_flow']);
        $this->assertNull($finData['subcontractor_debt']);
        $this->assertNull($finData['supplier_debt']);
        $this->assertNull($finData['latest_evm']);

        // 3. SupplierContractInspectTool: MATERIAL_VIEW-only user gets redacted financial debt & contract values
        $supRes = $bridge->executeTool($materialOnlyUser, 'supplier_contract_inspect', ['supplier_id' => $supplier->id], 'c4', 'z3');
        $this->assertFalse($supRes['is_error']);
        $supData = json_decode($supRes['content'], true);
        $supItem = $supData['data'][0] ?? [];
        $this->assertSame('NCC Xi Măng Bảo Mật', $supItem['name'] ?? null);
        $this->assertNull($supItem['total_debt']);
        $this->assertNull($supItem['total_paid']);
        $this->assertNull($supItem['remaining_debt']);
        $this->assertNull($supItem['contracts'][0]['contract_value']);

        // 4. OperationsCashflowInspectTool: OPERATIONS_DASHBOARD_VIEW alone redacts shareholders, assets, operating_costs
        $opsRes = $bridge->executeTool($opsOnlyUser, 'operations_cashflow_inspect', ['section' => 'overview'], 'c5', 'z4');
        $this->assertFalse($opsRes['is_error']);
        $opsData = json_decode($opsRes['content'], true);
        $this->assertNull($opsData['shareholders']);
        $this->assertNull($opsData['assets']);
        $this->assertNull($opsData['operating_cashflow']['total_operating_costs']);

        // 5. HrAttendanceInspectTool & HrKpiInspectTool scope to assigned projects when project_id is omitted
        $siteSup = $this->createMcpUser();
        $this->grantGlobalPermissions($siteSup, [
            Permissions::ATTENDANCE_VIEW,
            Permissions::KPI_VIEW,
        ], 'role_hr_sup_' . uniqid());
        $this->assignProjectPersonnel($projectA, $siteSup, [Permissions::ATTENDANCE_VIEW, Permissions::KPI_VIEW], $admin, 'supervisor');

        $otherWorker = $this->createMcpUser(['name' => 'Công nhân dự án B']);
        Attendance::create([
            'user_id' => $otherWorker->id,
            'project_id' => $projectA->id,
            'work_date' => now()->toDateString(),
            'hours_worked' => 8,
            'status' => 'present',
            'workflow_status' => 'approved',
        ]);
        Attendance::create([
            'user_id' => $otherWorker->id,
            'project_id' => $projectB->id,
            'work_date' => now()->toDateString(),
            'hours_worked' => 8,
            'status' => 'present',
            'workflow_status' => 'approved',
        ]);
        Kpi::create([
            'project_id' => $projectA->id,
            'user_id' => $otherWorker->id,
            'title' => 'KPI Dự án A được phép xem',
            'target_value' => 100,
            'current_value' => 80,
            'unit' => '%',
            'status' => 'in_progress',
            'created_by' => $admin->id,
        ]);
        Kpi::create([
            'project_id' => $projectB->id,
            'user_id' => $otherWorker->id,
            'title' => 'KPI Dự án B KHÔNG được lộ',
            'target_value' => 100,
            'current_value' => 50,
            'unit' => '%',
            'status' => 'in_progress',
            'created_by' => $admin->id,
        ]);

        $attRes = $bridge->executeTool($siteSup, 'hr_attendance_inspect', ['include_shifts' => false], 'c6', 'z5');
        $this->assertFalse($attRes['is_error']);
        $attData = json_decode($attRes['content'], true);
        $attProjectIds = array_column($attData['data'] ?? [], 'project_id');
        $this->assertContains($projectA->id, $attProjectIds);
        $this->assertNotContains($projectB->id, $attProjectIds);

        $kpiRes = $bridge->executeTool($siteSup, 'hr_kpi_inspect', [], 'c7', 'z5');
        $this->assertFalse($kpiRes['is_error']);
        $kpiJson = json_encode(json_decode($kpiRes['content'], true), JSON_UNESCAPED_UNICODE) ?: '';
        $this->assertStringContainsString('KPI Dự án A được phép xem', $kpiJson);
        $this->assertStringNotContainsString('KPI Dự án B KHÔNG được lộ', $kpiJson);

        // 6. Bridge executeTool() re-checks RBAC and executeRenderChartTool() blocks unauthorized users
        $deniedTool = $bridge->executeTool($noPermUser, 'finance_summary_get', ['project_id' => $projectA->id], 'c8', 'z6');
        $this->assertTrue($deniedTool['is_error']);
        $this->assertStringContainsString('RBAC', $deniedTool['content']);

        $deniedChart = $bridge->executeTool($noPermUser, ZaloMcpToolBridgeService::VIRTUAL_TOOL_RENDER_CHART, [
            'title' => 'Biểu đồ trái phép',
            'labels' => ['A', 'B'],
            'values' => [10, 20],
        ], 'c9', 'z6');
        $this->assertTrue($deniedChart['is_error']);
        $this->assertStringContainsString('RBAC', $deniedChart['content']);
    }
}
