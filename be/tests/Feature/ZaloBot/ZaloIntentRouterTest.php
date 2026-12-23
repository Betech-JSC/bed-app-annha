<?php

declare(strict_types=1);

namespace Tests\Feature\ZaloBot;

use App\Constants\Permissions;
use App\Models\ZaloMessage;
use App\Services\ZaloBot\ClaudeZaloAgentService;
use App\Services\ZaloBot\ZaloIntentRouterService;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Mcp\McpTestCase;

class ZaloIntentRouterTest extends McpTestCase
{
    private const ANTHROPIC_URL = 'https://api.anthropic.com/v1/messages';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'zalo_bot.enabled' => true,
            'zalo_bot.intent_routing_enabled' => true,
            'zalo_bot.fast_ack_enabled' => true,
            'zalo_bot.anthropic_api_key' => 'sk-ant-test-router-key',
            'zalo_bot.anthropic_model' => 'claude-sonnet-4-5',
            'zalo_bot.models.fast' => 'claude-haiku-4-5',
            'zalo_bot.models.reasoning' => 'claude-sonnet-4-5',
            'zalo_bot.models.premium' => 'claude-opus-4-1',
            'zalo_bot.anthropic_version' => '2023-06-01',
            'zalo_bot.anthropic_max_tokens' => 2048,
            'zalo_bot.max_tool_rounds' => 6,
            'zalo_bot.history_limit' => 16,
            'zalo_bot.allow_write' => true,
            'zalo_bot.allow_approve' => true,
            'zalo_bot.charts_enabled' => true,
        ]);
    }

    public function test_routes_all_four_profiles_with_vietnamese_diacritics_and_ascii_normalization(): void
    {
        /** @var ZaloIntentRouterService $router */
        $router = app(ZaloIntentRouterService::class);

        // 1. approval_action (Vietnamese diacritics + ASCII)
        $approvalDiacritic = $router->route('Phê duyệt phiếu chi #102 giúp tôi');
        $approvalAscii = $router->route('phe duyet phieu chi #102 giup toi');
        $createCost = $router->route('Tạo chi phí vật tư thép cho dự án DA-01');

        foreach ([$approvalDiacritic, $approvalAscii, $createCost] as $profile) {
            $this->assertSame(ZaloIntentRouterService::PROFILE_APPROVAL_ACTION, $profile->name);
            $this->assertSame('claude-sonnet-4-5', $profile->model);
            $this->assertFalse($profile->sendFastAck);
            $this->assertIsArray($profile->allowedTools);
            $this->assertContains('approval_transition', $profile->allowedTools);
            $this->assertContains('cost_draft_upsert', $profile->allowedTools);
        }

        // 2. report_analytics (Vietnamese diacritics + ASCII)
        $reportDiacritic = $router->route('Báo cáo doanh thu và lợi nhuận quý này');
        $reportAscii = $router->route('bao cao doanh thu va loi nhuan quy nay');
        $chartPrompt = $router->route('Vẽ biểu đồ so sánh chi phí toàn công ty');

        foreach ([$reportDiacritic, $reportAscii, $chartPrompt] as $profile) {
            $this->assertSame(ZaloIntentRouterService::PROFILE_REPORT_ANALYTICS, $profile->name);
            $this->assertSame('claude-sonnet-4-5', $profile->model);
            $this->assertTrue($profile->sendFastAck);
            $this->assertNotEmpty($profile->fastAckMessage);
            $this->assertIsArray($profile->allowedTools);
            $this->assertContains('company_overview_report', $profile->allowedTools);
            $this->assertContains('zalo_render_chart', $profile->allowedTools);
        }

        // 3. quick_lookup (Vietnamese diacritics + ASCII + "chờ duyệt" read-only distinction)
        $lookupDiacritic = $router->route('Danh sách dự án đang thi công');
        $lookupAscii = $router->route('danh sach du an dang thi cong');
        $pendingView = $router->route('Xem các phiếu chờ duyệt hôm nay');

        foreach ([$lookupDiacritic, $lookupAscii, $pendingView] as $profile) {
            $this->assertSame(ZaloIntentRouterService::PROFILE_QUICK_LOOKUP, $profile->name);
            $this->assertSame('claude-haiku-4-5', $profile->model);
            $this->assertFalse($profile->sendFastAck);
            $this->assertIsArray($profile->allowedTools);
            $this->assertLessThanOrEqual(10, count($profile->allowedTools));
            $this->assertNotContains('approval_transition', $profile->allowedTools);
        }

        // 4. general (fallback for conversational/non-matching prompts)
        $general = $router->route('Xin chào, bạn có thể hỗ trợ những gì?');
        $this->assertSame(ZaloIntentRouterService::PROFILE_GENERAL, $general->name);
        $this->assertSame('claude-sonnet-4-5', $general->model);
        $this->assertNull($general->allowedTools);
        $this->assertFalse($general->sendFastAck);
    }

    public function test_report_analytics_uses_16384_max_tokens_and_gates_power_bi_fast_ack_to_visual_requests(): void
    {
        /** @var ZaloIntentRouterService $router */
        $router = app(ZaloIntentRouterService::class);

        // Explicit report/chart requests -> sendFastAck = true, maxTokens = 16384
        foreach ([
            'Báo cáo doanh thu dự án DA-2026-006',
            'Vẽ biểu đồ doanh thu và công nợ toàn công ty',
            'Cho tôi xem dashboard tài chính tháng này',
            'Doanh thu của An Nhà tính luôn nợ NCC và NTP bằng biểu đồ',
        ] as $visualPrompt) {
            $profile = $router->route($visualPrompt);
            $this->assertSame(ZaloIntentRouterService::PROFILE_REPORT_ANALYTICS, $profile->name);
            $this->assertSame(16384, $profile->maxTokens);
            $this->assertTrue($profile->sendFastAck, "Expected Fast Ack for visual prompt: {$visualPrompt}");
            $this->assertNotEmpty($profile->fastAckMessage);
        }

        // Pure text formula / calculation questions -> report_analytics (16384 tokens) WITHOUT Power BI Fast Ack
        foreach ([
            'Bạn phải lấy doanh thu - chi phí - chi phí nợ nhà cung cấp và nhà thầu phụ',
            'Doanh thu và chi phí dự án DA-2026-006 hiện tại là bao nhiêu?',
        ] as $textFormulaPrompt) {
            $profile = $router->route($textFormulaPrompt);
            $this->assertSame(ZaloIntentRouterService::PROFILE_REPORT_ANALYTICS, $profile->name);
            $this->assertSame(16384, $profile->maxTokens);
            $this->assertFalse($profile->sendFastAck, "Did not expect Power BI Fast Ack for text formula prompt: {$textFormulaPrompt}");
            $this->assertNull($profile->fastAckMessage);
        }
    }

    public function test_unapproved_and_approved_read_queries_do_not_misroute_to_approval_action_and_token_floors_are_enforced(): void
    {
        /** @var ZaloIntentRouterService $router */
        $router = app(ZaloIntentRouterService::class);

        // Real customer query 1 (19/12 10:21): must NOT route to approval_action
        $unapprovedQuery = $router->route('Có phiếu chi nào chưa duyệt không bạn?');
        $this->assertNotSame(ZaloIntentRouterService::PROFILE_APPROVAL_ACTION, $unapprovedQuery->name);
        $this->assertGreaterThanOrEqual(4096, $unapprovedQuery->maxTokens);

        // Real customer query 2 (19/12 14:05): must route to report_analytics (16384 tokens, Fast Ack = true)
        $unapprovedReportChart = $router->route('Lợi nhuận dự kiến dự án sẽ tính luôn các phiếu chưa duyệt bạn, bạn báo cáo lại công trình Trịnh Tố Tâm và thể hiện bằng biểu đồ');
        $this->assertSame(ZaloIntentRouterService::PROFILE_REPORT_ANALYTICS, $unapprovedReportChart->name);
        $this->assertSame(16384, $unapprovedReportChart->maxTokens);
        $this->assertTrue($unapprovedReportChart->sendFastAck);

        // "đã duyệt" read query must also NOT route to approval_action
        $approvedReadQuery = $router->route('Tổng chi phí đã duyệt của công trình này là bao nhiêu?');
        $this->assertNotSame(ZaloIntentRouterService::PROFILE_APPROVAL_ACTION, $approvedReadQuery->name);
        $this->assertGreaterThanOrEqual(4096, $approvedReadQuery->maxTokens);

        // Genuine approval command still routes to approval_action with 4096 maxTokens
        $realApproval = $router->route('Duyệt phiếu chi #123 giúp tôi');
        $this->assertSame(ZaloIntentRouterService::PROFILE_APPROVAL_ACTION, $realApproval->name);
        $this->assertSame(4096, $realApproval->maxTokens);

        // Quick lookup & general profiles both have >= 4096 maxTokens for extended-thinking models
        $this->assertSame(4096, $router->route('Danh sách dự án đang thi công')->maxTokens);
        $this->assertSame(4096, $router->route('Xin chào, bạn có thể hỗ trợ những gì?')->maxTokens);
    }

    public function test_quick_lookup_sends_at_most_ten_tools_and_fast_model_to_anthropic(): void
    {
        $user = $this->createMcpUser();
        $this->grantGlobalPermissions($user, [
            Permissions::PROJECT_VIEW,
            Permissions::COST_VIEW,
            Permissions::COST_CREATE,
            Permissions::COST_APPROVE_MANAGEMENT,
            Permissions::BUDGET_VIEW,
            Permissions::MATERIAL_VIEW,
            Permissions::EQUIPMENT_VIEW,
        ]);

        $capturedPayload = null;
        Http::fake([
            self::ANTHROPIC_URL => function (HttpClientRequest $req) use (&$capturedPayload) {
                $capturedPayload = $req->data();

                return Http::response([
                    'id' => 'msg_ql_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 90, 'output_tokens' => 25],
                    'content' => [
                        ['type' => 'text', 'text' => 'Hiện có 2 dự án đang thi công.'],
                    ],
                ], 200);
            },
        ]);

        /** @var ClaudeZaloAgentService $agent */
        $agent = app(ClaudeZaloAgentService::class);
        $result = $agent->handleMessage(
            user: $user,
            chatId: 'zalo_ql_chat_1',
            chatType: 'PRIVATE',
            zaloUserId: 'zuser_ql_1',
            senderName: 'PM Quick',
            text: 'Kiểm tra danh sách dự án giúp tôi'
        );

        $this->assertSame('Hiện có 2 dự án đang thi công.', $result['reply']);
        $this->assertIsArray($capturedPayload);
        $this->assertSame('claude-haiku-4-5', $capturedPayload['model'] ?? null);

        $tools = $capturedPayload['tools'] ?? [];
        $this->assertIsArray($tools);
        $this->assertNotEmpty($tools);
        $this->assertLessThanOrEqual(10, count($tools));

        $toolNames = array_column($tools, 'name');
        $this->assertNotContains('approval_transition', $toolNames);
        $this->assertNotContains('cost_draft_upsert', $toolNames);

        /** @var ZaloMessage|null $assistantMsg */
        $assistantMsg = ZaloMessage::query()
            ->where('chat_id', 'zalo_ql_chat_1')
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ZaloMessage::class, $assistantMsg);
        $this->assertSame(ZaloIntentRouterService::PROFILE_QUICK_LOOKUP, $assistantMsg->meta['intent_profile'] ?? null);
        $this->assertSame('claude-haiku-4-5', $assistantMsg->meta['selected_model'] ?? null);
        $this->assertSame('intent_profile', $assistantMsg->meta['model_source'] ?? null);
    }

    public function test_intent_routing_disabled_falls_back_to_general_profile(): void
    {
        config(['zalo_bot.intent_routing_enabled' => false]);

        /** @var ZaloIntentRouterService $router */
        $router = app(ZaloIntentRouterService::class);

        foreach ([
            'Phê duyệt phiếu chi #12',
            'Báo cáo tổng quan doanh thu toàn công ty',
            'Danh sách dự án đang thi công',
        ] as $prompt) {
            $profile = $router->route($prompt);
            $this->assertSame(ZaloIntentRouterService::PROFILE_GENERAL, $profile->name);
            $this->assertSame('claude-sonnet-4-5', $profile->model);
            $this->assertNull($profile->allowedTools);
            $this->assertFalse($profile->sendFastAck);
        }
    }
}
