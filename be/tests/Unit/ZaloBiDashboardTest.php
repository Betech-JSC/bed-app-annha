<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\User;
use App\Services\ZaloBot\Reports\BiFormattingHelper;
use App\Services\ZaloBot\Reports\CashflowDebtBiReport;
use App\Services\ZaloBot\Reports\CompanyFinanceBiReport;
use App\Services\ZaloBot\Reports\KpiCostBiReport;
use App\Services\ZaloBot\Reports\ProjectBudgetEvmBiReport;
use App\Services\ZaloBot\Reports\ZaloBiCommentaryService;
use App\Services\ZaloBot\Reports\ZaloBiReportDispatcher;
use App\Services\ZaloBot\ZaloBiRendererService;
use App\Services\ZaloBot\ZaloChartGeneratorService;
use App\Services\ZaloBot\ZaloIntentRouterService;
use App\Services\ZaloBot\ZaloMcpToolBridgeService;
use App\Services\ZaloBot\ZaloUserPreferenceService;
use Mockery;
use Tests\TestCase;

/**
 * Read-only unit & renderer verification for the Zalo Power BI Dashboard system.
 * Strictly avoids RefreshDatabase or any destructive DB mutations.
 */
class ZaloBiDashboardTest extends TestCase
{
    public function test_intent_router_routes_bi_queries_to_report_analytics_with_executive_bi_and_commentary_hint(): void
    {
        config(['zalo_bot.intent_routing_enabled' => true]);

        $router = app(ZaloIntentRouterService::class);

        $biQueries = [
            'Cho tôi báo cáo tài chính tháng 12/2026',
            'Xem công nợ phải thu khách hàng',
            'So sánh ngân sách dự án DA-01',
            'Tình hình EVM hiện tại thế nào?',
            'Thống kê KPI nhân sự quý 4',
            'Tổng hợp chi phí theo nhóm tháng này',
            'Xuất Power BI dòng tiền 6 tháng',
            'Vẽ biểu đồ doanh thu và lợi nhuận',
            'vẽ giúp tôi dashboard dự án',
        ];

        foreach ($biQueries as $query) {
            $profile = $router->route($query);

            $this->assertSame(
                ZaloIntentRouterService::PROFILE_REPORT_ANALYTICS,
                $profile->name,
                "Expected report_analytics for query: {$query}"
            );
            $this->assertIsArray($profile->allowedTools);
            $this->assertContains(
                ZaloMcpToolBridgeService::VIRTUAL_TOOL_RENDER_BI_DASHBOARD,
                $profile->allowedTools
            );
            $this->assertStringContainsString('zalo_render_bi_dashboard', $profile->extraSystemHint);
            $this->assertStringContainsString('PHÂN TÍCH & NHẬN XÉT', $profile->extraSystemHint);
            $this->assertStringContainsString('KHÔNG lặp lại', $profile->extraSystemHint);
            $this->assertStringNotContainsString('KHÔNG viết phân tích', $profile->extraSystemHint);
        }
    }

    public function test_intent_router_does_not_false_trigger_on_normal_ve_and_preserves_approval_routing(): void
    {
        config(['zalo_bot.intent_routing_enabled' => true]);

        $router = app(ZaloIntentRouterService::class);

        // Normal Vietnamese "về" must NOT false-trigger report_analytics
        $nonBiQueries = [
            'Xin chào, hỏi về lịch họp chiều nay',
            'Mình trao đổi về tiến trình bàn giao nhé',
            'Cảm ơn bạn về thông tin vừa rồi',
        ];

        foreach ($nonBiQueries as $query) {
            $profile = $router->route($query);
            $this->assertNotSame(
                ZaloIntentRouterService::PROFILE_REPORT_ANALYTICS,
                $profile->name,
                "Normal 'về' should not false-trigger report_analytics for: {$query}"
            );
        }

        // Approval queries must still route to approval_action (priority over report_analytics)
        $approvalQueries = [
            'Phê duyệt phiếu chi #123 giúp tôi',
            'Duyệt thanh toán chi phí #456',
            'Từ chối đề xuất ngân sách #789',
            'Tạo chi phí mới cho dự án A',
        ];

        foreach ($approvalQueries as $query) {
            $profile = $router->route($query);
            $this->assertSame(
                ZaloIntentRouterService::PROFILE_APPROVAL_ACTION,
                $profile->name,
                "Expected approval_action for query: {$query}"
            );
        }
    }

    public function test_bi_report_dispatcher_can_handle_command_and_help_output(): void
    {
        $dispatcher = new ZaloBiReportDispatcher(
            Mockery::mock(ZaloBiRendererService::class),
            Mockery::mock(CompanyFinanceBiReport::class),
            Mockery::mock(CashflowDebtBiReport::class),
            Mockery::mock(ProjectBudgetEvmBiReport::class),
            Mockery::mock(KpiCostBiReport::class),
        );

        // Valid /bc commands
        $this->assertTrue($dispatcher->canHandleCommand('/bc'));
        $this->assertTrue($dispatcher->canHandleCommand('/bc help'));
        $this->assertTrue($dispatcher->canHandleCommand('  /bc taichinh 2026-12  '));
        $this->assertTrue($dispatcher->canHandleCommand('/BC CONGNO'));
        $this->assertTrue($dispatcher->canHandleCommand('/bc duan DA-01'));

        // Non-/bc messages and natural-language /bc prompts (should fall through to AI Agent)
        $this->assertFalse($dispatcher->canHandleCommand(''));
        $this->assertFalse($dispatcher->canHandleCommand('bc taichinh'));
        $this->assertFalse($dispatcher->canHandleCommand('/bcx taichinh'));
        $this->assertFalse($dispatcher->canHandleCommand('/help'));
        $this->assertFalse($dispatcher->canHandleCommand('cho xem báo cáo tài chính'));
        $this->assertFalse($dispatcher->canHandleCommand('/bc bằng biểu đồ doanh thu tính đến hiện tại'));
        $this->assertFalse($dispatcher->canHandleCommand('/bc báo cáo tài chính tháng 12 của An Nhà'));

        $user = new User(['name' => 'Verifier Admin', 'email' => 'verifier@annha.test']);
        $user->id = 1;

        foreach (['/bc help', '/bc', '/bc ?'] as $cmd) {
            $result = $dispatcher->handleCommand($cmd, $user);
            $this->assertSame('help', $result['type']);
            $this->assertIsString($result['text'] ?? null);
            foreach (ZaloBiReportDispatcher::SUPPORTED_TYPES as $preset) {
                $this->assertStringContainsString("/bc {$preset}", (string) $result['text']);
            }
        }

        $invalid = $dispatcher->handleCommand('/bc khongtontai', $user);
        $this->assertSame('error', $invalid['type']);
        $this->assertStringContainsString("Không hỗ trợ báo cáo '/bc khongtontai'", (string) $invalid['text']);
    }

    public function test_mcp_tool_bridge_registers_render_bi_dashboard_alongside_existing_tools(): void
    {
        config([
            'zalo_bot.bi_enabled' => true,
            'zalo_bot.charts_enabled' => true,
            'zalo_bot.allow_write' => false,
            'zalo_bot.allow_approve' => false,
        ]);

        $prefService = Mockery::mock(ZaloUserPreferenceService::class);
        $prefService->shouldReceive('getForUser')->andReturn([
            'chart_preference' => 'auto',
        ]);

        $bridge = new ZaloMcpToolBridgeService(
            chartGenerator: app(ZaloChartGeneratorService::class),
            userPreferenceService: $prefService,
            biRenderer: app(ZaloBiRendererService::class),
            biReportDispatcher: Mockery::mock(ZaloBiReportDispatcher::class),
        );

        $user = new User(['name' => 'Verifier Admin', 'email' => 'verifier@annha.test']);
        $user->id = 1;

        $tools = $bridge->anthropicToolsForUser($user);
        $toolNames = array_column($tools, 'name');

        $this->assertContains(ZaloMcpToolBridgeService::VIRTUAL_TOOL_RENDER_BI_DASHBOARD, $toolNames);
        $this->assertContains(ZaloMcpToolBridgeService::VIRTUAL_TOOL_RENDER_CHART, $toolNames);
        $this->assertContains(ZaloMcpToolBridgeService::VIRTUAL_TOOL_SAVE_PREFERENCE, $toolNames);
        $this->assertContains('projects_list', $toolNames);

        $biTool = collect($tools)->firstWhere('name', ZaloMcpToolBridgeService::VIRTUAL_TOOL_RENDER_BI_DASHBOARD);
        $this->assertIsArray($biTool);
        $this->assertSame(
            ['taichinh', 'congno', 'dongtien', 'duan', 'kpi', 'chiphi'],
            $biTool['input_schema']['properties']['report_type']['enum'] ?? null
        );
        $this->assertArrayHasKey('custom_spec', $biTool['input_schema']['properties'] ?? []);

        // Respects bi_enabled = false
        config(['zalo_bot.bi_enabled' => false]);
        $toolsWhenDisabled = array_column($bridge->anthropicToolsForUser($user), 'name');
        $this->assertNotContains(ZaloMcpToolBridgeService::VIRTUAL_TOOL_RENDER_BI_DASHBOARD, $toolsWhenDisabled);
    }

    public function test_bi_renderer_service_produces_valid_png_and_one_line_caption(): void
    {
        config(['zalo_bot.bi_renderer.driver' => 'playwright']);

        /** @var ZaloBiRendererService $renderer */
        $renderer = app(ZaloBiRendererService::class);

        $spec = [
            'title' => "Báo cáo Tài chính\nTổng hợp",
            'subtitle' => 'Kiểm thử tự động Playwright Power BI',
            'period_label' => 'Tháng 12/2026',
            'layout' => 'mobile_portrait',
            'kpis' => [
                ['label' => 'Doanh thu', 'value' => '12,45 tỷ', 'delta_pct' => 14.2, 'good_direction' => 'up'],
                ['label' => 'Chi phí', 'value' => '8,32 tỷ', 'delta_pct' => 4.1, 'good_direction' => 'down'],
            ],
            'charts' => [
                [
                    'type' => 'bar',
                    'title' => 'Doanh thu theo quý',
                    'unit' => 'tỷ đ',
                    'labels' => ['Q1', 'Q2', 'Q3', 'Q4'],
                    'series' => [
                        ['name' => 'Doanh thu', 'data' => [9.2, 10.5, 11.4, 12.45]],
                    ],
                ],
            ],
            'table' => [
                'title' => 'Bảng đối chiếu',
                'headers' => ['Chỉ tiêu', 'Kỳ này', 'Kỳ trước', 'Biến động'],
                'rows' => [
                    ['Doanh thu', '12,45 tỷ', '10,90 tỷ', '+14,2%'],
                ],
                'summary_row' => ['Tổng cộng', '12,45 tỷ', '10,90 tỷ', '+14,2%'],
            ],
        ];

        $result = $renderer->renderDashboard($spec);

        $this->assertTrue($result['success'], 'Expected renderDashboard to succeed: '.($result['error'] ?? ''));
        $this->assertSame('playwright', $result['driver']);
        $this->assertNotEmpty($result['uuid']);
        $this->assertStringContainsString('/api/zalo-bot/charts/', $result['url']);
        $this->assertFileExists($result['path']);
        $this->assertGreaterThan(5000, filesize($result['path']));

        // Verify valid PNG magic header
        $header = file_get_contents($result['path'], false, null, 0, 8);
        $this->assertSame("\x89PNG\r\n\x1a\n", $header);

        // Verify strict 1-line caption (newlines collapsed, <= 140 chars)
        $this->assertSame('Báo cáo Tài chính Tổng hợp — Tháng 12/2026', $result['caption']);
        $this->assertStringNotContainsString("\n", $result['caption']);
        $this->assertLessThanOrEqual(140, mb_strlen($result['caption'], 'UTF-8'));
    }

    public function test_bi_renderer_service_supports_gd_fallback_driver(): void
    {
        config(['zalo_bot.bi_renderer.driver' => 'gd']);

        /** @var ZaloBiRendererService $renderer */
        $renderer = app(ZaloBiRendererService::class);

        $result = $renderer->renderDashboard([
            'title' => 'Báo cáo Công nợ',
            'period_label' => 'Tháng 12/2026',
            'charts' => [
                [
                    'type' => 'grouped_bar',
                    'title' => 'Phải thu vs Phải trả',
                    'unit' => 'tỷ đ',
                    'labels' => ['DA-01', 'DA-02'],
                    'series' => [
                        ['name' => 'Phải thu', 'data' => [4.5, 3.2]],
                        ['name' => 'Phải trả', 'data' => [2.1, 1.8]],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame('gd', $result['driver']);
        $this->assertFileExists($result['path']);
        $this->assertSame("\x89PNG\r\n\x1a\n", file_get_contents($result['path'], false, null, 0, 8));
        $this->assertSame('Báo cáo Công nợ — Tháng 12/2026', $result['caption']);
    }

    public function test_bi_formatting_helper_formats_vnd_and_zero_safe_deltas(): void
    {
        $this->assertSame('1.250.000.000 đ', BiFormattingHelper::formatVnd(1_250_000_000));
        $this->assertSame('450.500.000 đ', BiFormattingHelper::formatVnd(450_500_000));
        $this->assertSame('-74.523.800 đ', BiFormattingHelper::formatVnd(-74_523_800));
        $this->assertSame('0 đ', BiFormattingHelper::formatVnd(0));
        $this->assertSame('0 đ', BiFormattingHelper::formatVndTable(0));

        $unit = BiFormattingHelper::chooseChartUnit([1_250_000_000, 450_500_000]);
        $this->assertSame(1.0, $unit['divisor']);
        $this->assertSame('VNĐ', $unit['unit']);
        $this->assertSame(' đ', $unit['suffix']);
        $this->assertSame([1_250_000_000.0, 450_500_000.0], BiFormattingHelper::scaleSeries([1_250_000_000, 450_500_000], $unit));

        $longName = 'DA-2026-006 — Dự án Thảo, Krong Pắc (Cải tạo hoàn thiện nội thất)';
        $this->assertSame($longName, BiFormattingHelper::truncate($longName, 20));

        $zeroDelta = BiFormattingHelper::computeDelta(100_000_000, 0);
        $this->assertSame('up', $zeroDelta['trend']);

        $bothZero = BiFormattingHelper::computeDelta(0, 0);
        $this->assertSame('neutral', $bothZero['trend']);
    }

    public function test_mcp_tool_bridge_bi_schema_and_runtime_guards_for_project_code_include_payables_and_caption(): void
    {
        config(['zalo_bot.bi_enabled' => true]);

        $dispatcher = Mockery::mock(ZaloBiReportDispatcher::class);
        $bridge = new ZaloMcpToolBridgeService(
            chartGenerator: null,
            userPreferenceService: null,
            biRenderer: null,
            biReportDispatcher: $dispatcher,
        );

        $user = new User(['name' => 'Boss', 'email' => 'boss@annha.test', 'owner' => true]);

        // 1. Verify updated schema: include_payables, project_code scope, custom_spec layout/headers
        $tools = $bridge->anthropicToolsForUser($user, [ZaloMcpToolBridgeService::VIRTUAL_TOOL_RENDER_BI_DASHBOARD]);
        $this->assertCount(1, $tools);
        $props = $tools[0]['input_schema']['properties'] ?? [];
        $this->assertArrayHasKey('include_payables', $props);
        $this->assertSame('boolean', $props['include_payables']['type'] ?? null);
        $this->assertStringContainsString('taichinh', (string) ($props['project_code']['description'] ?? ''));
        $this->assertStringContainsString('duan', (string) ($props['project_code']['description'] ?? ''));
        $this->assertSame(
            ['mobile_portrait', 'landscape'],
            $props['custom_spec']['properties']['layout']['enum'] ?? null
        );
        $this->assertStringContainsString(
            'Bảng số liệu',
            (string) ($props['custom_spec']['properties']['table']['description'] ?? '')
        );
        $this->assertArrayHasKey('callout', $props['custom_spec']['properties'] ?? []);
        $this->assertArrayHasKey('theme', $props['custom_spec']['properties'] ?? []);
        $chartTypeEnum = $props['custom_spec']['properties']['charts']['items']['properties']['type']['enum'] ?? [];
        $this->assertContains('waterfall', $chartTypeEnum);
        $this->assertContains('bullet', $chartTypeEnum);
        $this->assertContains('donut_kpi', $chartTypeEnum);

        // 2. Runtime guard: project_code rejected on company-wide-only presets
        foreach (['congno', 'dongtien', 'kpi', 'chiphi'] as $companyOnlyPreset) {
            $res = $bridge->executeTool(
                user: $user,
                toolName: ZaloMcpToolBridgeService::VIRTUAL_TOOL_RENDER_BI_DASHBOARD,
                input: [
                    'report_type' => $companyOnlyPreset,
                    'project_code' => 'DA-2026-006',
                ],
                chatId: 'chat_guard_1',
                zaloUserId: 'zuser_guard_1',
            );
            $this->assertTrue($res['is_error'], "Expected error for project_code on {$companyOnlyPreset}");
            $this->assertStringContainsString('toàn công ty', $res['content']);
            $this->assertNull($res['attachment']);
        }

        // 3. include_payables forwarded & company-wide caption protected against misleading project_code caption
        $dispatcher->shouldReceive('renderPresetDashboard')
            ->once()
            ->with('taichinh', $user, ['include_payables' => true])
            ->andReturn([
                'caption' => 'Báo cáo Tài chính Công ty (đã tính công nợ NCC & NTP) — Tháng 12/2026',
                'spec' => ['title' => 'Báo cáo Tài chính Công ty'],
                'render' => [
                    'success' => true,
                    'driver' => 'playwright',
                    'uuid' => 'uuid-test-1',
                    'url' => 'https://erp.test/api/zalo-bot/charts/uuid-test-1',
                    'path' => '/tmp/uuid-test-1.png',
                ],
                'attachment' => [
                    'type' => 'photo',
                    'uuid' => 'uuid-test-1',
                    'url' => 'https://erp.test/api/zalo-bot/charts/uuid-test-1',
                    'path' => '/tmp/uuid-test-1.png',
                    'caption' => 'Báo cáo Tài chính Công ty (đã tính công nợ NCC & NTP) — Tháng 12/2026',
                ],
            ]);

        $okRes = $bridge->executeTool(
            user: $user,
            toolName: ZaloMcpToolBridgeService::VIRTUAL_TOOL_RENDER_BI_DASHBOARD,
            input: [
                'report_type' => 'taichinh',
                'include_payables' => true,
                'caption' => 'Báo cáo doanh thu — DA-2026-006 (sai phạm vi)',
            ],
            chatId: 'chat_guard_2',
            zaloUserId: 'zuser_guard_2',
        );

        $this->assertFalse($okRes['is_error']);
        $this->assertSame(
            'Báo cáo Tài chính Công ty (đã tính công nợ NCC & NTP) — Tháng 12/2026',
            $okRes['attachment']['caption'] ?? null
        );

        $decoded = json_decode($okRes['content'], true);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('report_summary', $decoded);
        $this->assertStringContainsString('PHÂN TÍCH & NHẬN XÉT', (string) ($decoded['note'] ?? ''));
        $this->assertStringNotContainsString('KHÔNG viết phân tích', (string) ($decoded['note'] ?? ''));
    }

    public function test_bi_commentary_service_builds_distinct_four_part_cfo_commentary_from_spec(): void
    {
        $service = new ZaloBiCommentaryService;

        $spec = [
            'title' => 'Báo cáo Tài chính — DA-2026-002',
            'period_label' => 'Lũy kế đến 23/12/2026',
            'callout' => [
                'tone' => 'warning',
                'title' => 'Tóm tắt điều hành',
                'text' => 'Lợi nhuận dự kiến đạt 79.533.868 đ (biên 5,4%) sau khi trừ 185.911.350 đ nợ NCC & NTP.',
            ],
            'kpis' => [
                [
                    'label' => 'Giá trị Hợp đồng',
                    'value' => '1.470.000.000 đ',
                    'unit' => 'Doanh thu hợp đồng',
                ],
                [
                    'label' => 'Lợi nhuận dự kiến',
                    'value' => '79.533.868 đ',
                    'unit' => 'Biên dự kiến: 5,4%',
                    'delta' => 'Nợ phải chi: 185.911.350 đ',
                    'highlight' => true,
                    'status_label' => 'Biên mỏng',
                    'status_tone' => 'warning',
                ],
            ],
            'table' => [
                'headers' => ['Chỉ tiêu', 'Giá trị'],
                'rows' => [['Chi phí đã duyệt', '1.204.554.782 đ']],
            ],
        ];

        $caption = 'Báo cáo tổng hợp Y Ơn (DA-2026-002) — Lũy kế đến 23/12/2026';
        $commentary = $service->buildForSpec('taichinh', $spec);

        $this->assertNotSame($caption, $commentary);
        $this->assertStringContainsString('Điểm nhấn chính', $commentary);
        $this->assertStringContainsString('Phân tích trọng tâm', $commentary);
        $this->assertStringContainsString('Cảnh báo', $commentary);
        $this->assertStringContainsString('Đề xuất hành động', $commentary);
        $this->assertStringContainsString('79.533.868 đ', $commentary);
        $this->assertStringNotContainsString('|', $commentary);
    }

    public function test_bi_renderer_resolves_playwright_browsers_path_from_config(): void
    {
        $renderer = app(ZaloBiRendererService::class);

        config(['zalo_bot.bi_renderer.playwright_browsers_path' => '/opt/custom-ms-playwright']);
        $this->assertSame('/opt/custom-ms-playwright', $renderer->resolvePlaywrightBrowsersPath());

        config(['zalo_bot.bi_renderer.playwright_browsers_path' => '   ']);
        $fallback = $renderer->resolvePlaywrightBrowsersPath();
        $expectedFallback = is_dir('/opt/ms-playwright') ? '/opt/ms-playwright' : null;
        $this->assertSame($expectedFallback, $fallback);
    }

    public function test_mcp_tool_bridge_truncates_oversized_tool_result_with_vietnamese_notice(): void
    {
        config(['zalo_bot.max_tool_result_chars' => 2000]);

        $bridge = app(ZaloMcpToolBridgeService::class);

        // Normal payload under cap stays untouched
        $shortPayload = str_repeat("Dòng chi phí hợp lệ 120.000.000 đ\n", 20);
        $this->assertSame($shortPayload, $bridge->truncateToolResult($shortPayload, 'finance_ledger_inspect'));

        // Oversized payload over cap is cleanly truncated <= max_tool_result_chars with explicit Vietnamese notice
        $hugePayload = str_repeat("Hạng mục nhà thầu phụ Công trình Y Ơn: 150.000.000 đ\n", 120);
        $this->assertGreaterThan(2000, mb_strlen($hugePayload, 'UTF-8'));

        $truncated = $bridge->truncateToolResult($hugePayload, 'subcontractor_inspect');
        $this->assertLessThanOrEqual(2000, mb_strlen($truncated, 'UTF-8'));
        $this->assertStringContainsString('subcontractor_inspect', $truncated);
        $this->assertStringContainsString('đã được rút gọn', $truncated);
    }
}
