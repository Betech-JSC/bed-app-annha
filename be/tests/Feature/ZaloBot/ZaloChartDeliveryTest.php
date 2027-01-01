<?php

declare(strict_types=1);

namespace Tests\Feature\ZaloBot;

use App\Jobs\ProcessZaloBotUpdateJob;
use App\Models\User;
use App\Models\ZaloBotRule;
use App\Models\ZaloLink;
use App\Models\ZaloMessage;
use App\Services\ZaloBot\Reports\ZaloBiReportDispatcher;
use App\Services\ZaloBot\ZaloBiSkillBlueprint;
use App\Services\ZaloBot\ZaloBotApiService;
use App\Services\ZaloBot\ZaloChartGeneratorService;
use App\Services\ZaloBot\ZaloMcpToolBridgeService;
use App\Services\ZaloBot\ZaloSkillRouterService;
use App\Services\ZaloBot\ZaloUserPreferenceService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Mockery;
use Tests\Feature\Mcp\McpTestCase;

class ZaloChartDeliveryTest extends McpTestCase
{
    private const BOT_TOKEN = '123456:ZALO-CHART-TOKEN';

    private const CHAT_ID = 'zalo_chart_chat_01';

    private const ANTHROPIC_URL = 'https://api.anthropic.com/v1/messages';

    /** @var array<int, string> */
    private array $generatedChartPaths = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'zalo_bot.enabled' => true,
            'zalo_bot.api_base_url' => 'https://bot-api.zaloplatforms.com',
            'zalo_bot.bot_token' => self::BOT_TOKEN,
            'zalo_bot.bot_name' => 'Bot AnNhaERP',
            'zalo_bot.anthropic_api_key' => 'sk-ant-test-chart-key',
            'zalo_bot.anthropic_model' => 'claude-sonnet-4-5',
            'zalo_bot.anthropic_version' => '2023-06-01',
            'zalo_bot.anthropic_max_tokens' => 2048,
            'zalo_bot.max_tool_rounds' => 6,
            'zalo_bot.history_limit' => 16,
            'zalo_bot.charts_enabled' => false,
            'zalo_bot.photo_upload_mode' => 'url',
            'zalo_bot.allow_write' => false,
            'zalo_bot.allow_approve' => false,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->generatedChartPaths as $path) {
            if (is_string($path) && is_file($path)) {
                @unlink($path);
            }
        }
        $this->generatedChartPaths = [];

        parent::tearDown();
    }

    private function linkUser(User $user, string $zaloUserId): ZaloLink
    {
        return ZaloLink::query()->create([
            'user_id' => $user->id,
            'zalo_user_id' => $zaloUserId,
            'zalo_display_name' => $user->name,
            'is_active' => true,
            'linked_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function makePayload(string $text, string $zaloUserId = 'zuser_chart_1'): array
    {
        return [
            'event_name' => 'message.text.received',
            'message' => [
                'message_id' => 'zmsg_chart_'.Str::lower(Str::random(10)),
                'date' => (int) (microtime(true) * 1000),
                'message_type' => 'CHAT_TEXT',
                'from' => [
                    'id' => $zaloUserId,
                    'display_name' => 'Nguyễn Văn Minh',
                    'is_bot' => false,
                ],
                'chat' => [
                    'id' => self::CHAT_ID,
                    'chat_type' => 'PRIVATE',
                ],
                'text' => $text,
            ],
        ];
    }

    public function test_chart_generator_produces_valid_png_for_all_four_types_with_vietnamese_diacritics(): void
    {
        /** @var ZaloChartGeneratorService $generator */
        $generator = app(ZaloChartGeneratorService::class);

        $specs = [
            'bar' => [
                'type' => 'bar',
                'title' => 'Doanh thu các dự án Quý 4/2026',
                'subtitle' => 'Đơn vị: Tỷ đồng — Báo cáo tổng hợp',
                'unit' => 'tỷ đ',
                'labels' => ['Đà Nẵng Riverside', 'Hồ Chí Minh Tower', 'Hà Nội Residence'],
                'values' => [12.5, 18.2, 9.7],
            ],
            'grouped_bar' => [
                'type' => 'grouped_bar',
                'title' => 'So sánh Doanh thu & Chi phí theo dự án',
                'unit' => 'tỷ đ',
                'labels' => ['Dự án Ánh Dương', 'Dự án Bình Minh', 'Dự án Cát Tường'],
                'series' => [
                    ['name' => 'Doanh thu', 'values' => [15.4, 11.2, 8.9]],
                    ['name' => 'Chi phí', 'values' => [10.1, 8.4, 6.2]],
                ],
            ],
            'pie' => [
                'type' => 'pie',
                'title' => 'Cơ cấu chi phí công trình',
                'unit' => 'triệu đ',
                'labels' => ['Thầu phụ', 'Nhân công & Lương', 'Vật tư & Thiết bị'],
                'values' => [450, 280, 320],
            ],
            'line' => [
                'type' => 'line',
                'title' => 'Xu hướng dòng tiền theo tháng',
                'unit' => 'tỷ đ',
                'labels' => ['Tháng 7', 'Tháng 8', 'Tháng 9', 'Tháng 10'],
                'series' => [
                    ['name' => 'Thực thu', 'values' => [3.2, 4.5, 4.1, 5.8]],
                    ['name' => 'Thực chi', 'values' => [2.5, 3.1, 3.4, 4.0]],
                ],
            ],
        ];

        $pngMagicHeader = "\x89PNG\r\n\x1a\n";

        foreach ($specs as $type => $spec) {
            $result = $generator->generate($spec);
            $this->generatedChartPaths[] = $result['path'];

            $this->assertFileExists($result['path'], "Missing PNG file for chart type {$type}");
            $this->assertGreaterThanOrEqual(1000, $result['width']);
            $this->assertGreaterThanOrEqual(600, $result['height']);
            $this->assertNotEmpty($result['uuid']);
            $this->assertStringContainsString('/api/zalo-bot/charts/'.$result['uuid'], $result['url']);

            $bytes = file_get_contents($result['path']);
            $this->assertIsString($bytes);
            $this->assertStringStartsWith($pngMagicHeader, $bytes, "Invalid PNG magic header for chart type {$type}");

            $imageInfo = @getimagesize($result['path']);
            $this->assertIsArray($imageInfo);
            $this->assertSame($result['width'], $imageInfo[0]);
            $this->assertSame($result['height'], $imageInfo[1]);
            $this->assertSame('image/png', $imageInfo['mime']);
        }

        // Verify long Vietnamese supplier/project names auto-expand to horizontal bar (1200px width) with full VND values
        $longBarResult = $generator->generate([
            'type' => 'bar',
            'title' => 'Công nợ nhà cung cấp còn phải trả',
            'unit' => 'VNĐ',
            'labels' => [
                'NCC-016 Thế Giới Vật Liệu Xây Dựng Miền Trung',
                'NCC-025 Thái Hòa Phát — Vật Tư Điện Nước',
                'NCC-003 Công Ty TNHH Bê Tông Tươi Đắk Lắk',
                'NCC-012 Cửa Hàng Sắt Thép Minh Long',
                'NCC-019 Đại Lý Sơn Dulux Hoàng Gia',
                'NCC-028 Công Ty Gạch Men Cao Cấp An Phát',
                'NCC-031 Vật Liệu Hoàn Thiện Xuân Thành',
            ],
            'values' => [10_630_000, 5_310_000, 4_250_000, 2_180_000, 1_450_000, 890_000, 315_900],
        ]);
        $this->generatedChartPaths[] = $longBarResult['path'];
        $this->assertFileExists($longBarResult['path']);
        $this->assertSame(1200, $longBarResult['width']);
        $this->assertGreaterThanOrEqual(600, $longBarResult['height']);
    }

    public function test_signed_chart_route_returns_200_for_valid_403_for_tampered_and_404_for_missing(): void
    {
        /** @var ZaloChartGeneratorService $generator */
        $generator = app(ZaloChartGeneratorService::class);
        $generated = $generator->generate([
            'type' => 'bar',
            'title' => 'Kiểm tra Signed URL Tiếng Việt',
            'labels' => ['Dự án A', 'Dự án B'],
            'values' => [100, 200],
        ]);
        $this->generatedChartPaths[] = $generated['path'];

        // 1) Valid signed URL -> 200 image/png
        $okRes = $this->get($generated['url']);
        $okRes->assertStatus(200);
        $this->assertStringContainsString('image/png', (string) $okRes->headers->get('Content-Type'));

        // 2) Tampered signature -> 403
        $tamperedUrl = $generated['url'].'tampered';
        $this->get($tamperedUrl)->assertStatus(403);

        // 3) Missing signature completely -> 403
        $this->get('/api/zalo-bot/charts/'.$generated['uuid'])->assertStatus(403);

        // 4) Nonexistent UUID with valid signature -> 404
        $missingUuid = (string) Str::uuid();
        $missingSignedUrl = URL::temporarySignedRoute(
            'zalo-bot.charts.show',
            now()->addHour(),
            ['uuid' => $missingUuid]
        );
        $this->get($missingSignedUrl)->assertStatus(404);
    }

    public function test_zalo_render_chart_virtual_tool_exposure_follows_charts_enabled_flag(): void
    {
        $user = $this->createMcpUser();
        $this->grantGlobalPermissions($user, [\App\Constants\Permissions::PROJECT_VIEW], 'role_chart_sec_' . uniqid());
        /** @var ZaloMcpToolBridgeService $bridge */
        $bridge = app(ZaloMcpToolBridgeService::class);

        // Default: charts_enabled = false -> NOT exposed
        config(['zalo_bot.charts_enabled' => false]);
        $disabledToolNames = array_column($bridge->anthropicToolsForUser($user), 'name');
        $this->assertNotContains(ZaloMcpToolBridgeService::VIRTUAL_TOOL_RENDER_CHART, $disabledToolNames);

        // Enabled: charts_enabled = true -> exposed
        config(['zalo_bot.charts_enabled' => true]);
        $enabledToolNames = array_column($bridge->anthropicToolsForUser($user), 'name');
        $this->assertContains(ZaloMcpToolBridgeService::VIRTUAL_TOOL_RENDER_CHART, $enabledToolNames);
    }

    public function test_process_job_sends_photo_and_text_and_persists_meta_attachments_on_success(): void
    {
        config(['zalo_bot.charts_enabled' => true]);

        $user = $this->createMcpUser([], owner: true);
        $this->linkUser($user, 'zuser_chart_ok');

        Http::fake([
            self::ANTHROPIC_URL => Http::sequence()
                ->push([
                    'id' => 'msg_chart_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'tool_use',
                    'usage' => ['input_tokens' => 150, 'output_tokens' => 80],
                    'content' => [
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_chart_1',
                            'name' => 'zalo_render_chart',
                            'input' => [
                                'type' => 'bar',
                                'title' => 'Doanh thu 2 dự án lớn',
                                'unit' => 'tỷ đ',
                                'labels' => ['Dự án An Phú', 'Dự án Bình An'],
                                'values' => [14.5, 9.8],
                                'caption' => 'Biểu đồ doanh thu Quý 4',
                            ],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_chart_2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 220, 'output_tokens' => 60],
                    'content' => [
                        ['type' => 'text', 'text' => 'Đã gửi biểu đồ doanh thu: Dự án An Phú dẫn đầu với 14,5 tỷ đ.'],
                    ],
                ], 200),
            'https://bot-api.zaloplatforms.com/*' => Http::response(['ok' => true, 'result' => ['message_id' => 'zout_1']], 200),
        ]);

        $job = new ProcessZaloBotUpdateJob($this->makePayload('Vẽ biểu đồ doanh thu giúp tôi', 'zuser_chart_ok'));
        app()->call([$job, 'handle']);

        // Track generated PNG for cleanup in tearDown
        /** @var ZaloMessage|null $assistantMsg */
        $assistantMsg = ZaloMessage::query()
            ->where('chat_id', self::CHAT_ID)
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ZaloMessage::class, $assistantMsg);
        $attachments = $assistantMsg->meta['attachments'] ?? [];
        $this->assertIsArray($attachments);
        $this->assertCount(1, $attachments);
        $this->assertSame('photo', $attachments[0]['type'] ?? null);
        $this->assertNotEmpty($attachments[0]['uuid'] ?? null);
        $this->assertNotEmpty($attachments[0]['url'] ?? null);

        $expectedPath = storage_path('app/zalo_charts/'.$attachments[0]['uuid'].'.png');
        $this->generatedChartPaths[] = $expectedPath;
        $this->assertFileExists($expectedPath);

        // Assert both sendPhoto and sendMessage were called
        Http::assertSent(function (HttpClientRequest $req): bool {
            return str_contains($req->url(), '/sendPhoto')
                && ($req['chat_id'] ?? null) === self::CHAT_ID
                && str_contains((string) ($req['photo'] ?? ''), '/api/zalo-bot/charts/');
        });

        Http::assertSent(function (HttpClientRequest $req): bool {
            return str_contains($req->url(), '/sendMessage')
                && ($req['chat_id'] ?? null) === self::CHAT_ID
                && str_contains((string) ($req['text'] ?? ''), 'Dự án An Phú dẫn đầu');
        });
    }

    public function test_process_job_gracefully_delivers_text_summary_when_send_photo_fails(): void
    {
        config(['zalo_bot.charts_enabled' => true]);

        $user = $this->createMcpUser([], owner: true);
        $this->linkUser($user, 'zuser_chart_fail');

        Log::spy();

        Http::fake([
            self::ANTHROPIC_URL => Http::sequence()
                ->push([
                    'id' => 'msg_chart_f1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'tool_use',
                    'usage' => ['input_tokens' => 120, 'output_tokens' => 70],
                    'content' => [
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_chart_f1',
                            'name' => 'zalo_render_chart',
                            'input' => [
                                'type' => 'pie',
                                'title' => 'Tỷ trọng chi phí',
                                'labels' => ['Thầu phụ', 'Vật tư'],
                                'values' => [60, 40],
                            ],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_chart_f2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 190, 'output_tokens' => 50],
                    'content' => [
                        ['type' => 'text', 'text' => 'Tóm tắt chi phí: Thầu phụ chiếm 60%, Vật tư chiếm 40%.'],
                    ],
                ], 200),
            'https://bot-api.zaloplatforms.com/*/sendPhoto' => Http::response(
                ['ok' => false, 'error_code' => 500, 'description' => 'Internal Zalo photo error'],
                500
            ),
            'https://bot-api.zaloplatforms.com/*' => Http::response(['ok' => true, 'result' => ['message_id' => 'zout_2']], 200),
        ]);

        // Must NOT throw despite sendPhoto returning HTTP 500
        $job = new ProcessZaloBotUpdateJob($this->makePayload('Vẽ biểu đồ tròn chi phí', 'zuser_chart_fail'));
        app()->call([$job, 'handle']);

        /** @var ZaloMessage|null $assistantMsg */
        $assistantMsg = ZaloMessage::query()
            ->where('chat_id', self::CHAT_ID)
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        if ($assistantMsg && ! empty($assistantMsg->meta['attachments'][0]['uuid'])) {
            $this->generatedChartPaths[] = storage_path('app/zalo_charts/'.$assistantMsg->meta['attachments'][0]['uuid'].'.png');
        }

        // Warning must be logged
        Log::shouldHaveReceived('warning')->atLeast()->once();

        // Text summary MUST still be sent via sendMessage with Vietnamese photo failure notice appended
        Http::assertSent(function (HttpClientRequest $req): bool {
            $text = (string) ($req['text'] ?? '');

            return str_contains($req->url(), '/sendMessage')
                && ($req['chat_id'] ?? null) === self::CHAT_ID
                && str_contains($text, 'Thầu phụ chiếm 60%')
                && str_contains($text, 'không gửi được ảnh biểu đồ lúc này');
        });
    }

    public function test_zalo_bot_api_service_redacts_bot_token_on_connection_exception(): void
    {
        $secretToken = '999888:SECRET_TOKEN_DO_NOT_LEAK';
        config([
            'zalo_bot.api_base_url' => 'https://bot-api.zaloplatforms.com',
            'zalo_bot.bot_token' => $secretToken,
        ]);

        Http::fake(function () use ($secretToken): never {
            throw new ConnectionException(
                "cURL error 28: Operation timed out after 15000 milliseconds for https://bot-api.zaloplatforms.com/bot{$secretToken}/sendMessage"
            );
        });

        /** @var ZaloBotApiService $api */
        $api = app(ZaloBotApiService::class);
        $res = $api->sendMessage(self::CHAT_ID, 'Xin chào');

        $this->assertFalse($res['ok'] ?? true);
        $this->assertSame(0, $res['status'] ?? null);
        $description = (string) ($res['description'] ?? '');
        $this->assertStringNotContainsString($secretToken, $description);
        $this->assertStringContainsString('/bot[REDACTED]/sendMessage', $description);
    }

    public function test_pie_chart_edge_cases_and_series_cap_produce_valid_png(): void
    {
        /** @var ZaloChartGeneratorService $generator */
        $generator = app(ZaloChartGeneratorService::class);
        $pngMagicHeader = "\x89PNG\r\n\x1a\n";

        // 1) Tiny slice (0.001 vs 1000)
        $tinyPie = $generator->generate([
            'type' => 'pie',
            'title' => 'Tỷ trọng cực nhỏ',
            'labels' => ['Phần cực nhỏ', 'Phần chính'],
            'values' => [0.001, 1000],
        ]);
        $this->generatedChartPaths[] = $tinyPie['path'];
        $this->assertFileExists($tinyPie['path']);
        $this->assertStringStartsWith($pngMagicHeader, (string) file_get_contents($tinyPie['path']));

        // 2) 100% single slice
        $singlePie = $generator->generate([
            'type' => 'pie',
            'title' => 'Một hạng mục duy nhất 100%',
            'labels' => ['Vật tư chính'],
            'values' => [500],
        ]);
        $this->generatedChartPaths[] = $singlePie['path'];
        $this->assertFileExists($singlePie['path']);
        $this->assertStringStartsWith($pngMagicHeader, (string) file_get_contents($singlePie['path']));

        // 3) More than 8 series (e.g. 12 series) is capped cleanly without error
        $manySeries = [];
        for ($i = 1; $i <= 12; $i++) {
            $manySeries[] = [
                'name' => "Chuỗi {$i}",
                'values' => [$i * 10, $i * 15, $i * 12],
            ];
        }

        $cappedBar = $generator->generate([
            'type' => 'grouped_bar',
            'title' => 'Kiểm tra giới hạn số chuỗi > 8',
            'labels' => ['Q1', 'Q2', 'Q3'],
            'series' => $manySeries,
        ]);
        $this->generatedChartPaths[] = $cappedBar['path'];
        $this->assertFileExists($cappedBar['path']);
        $this->assertStringStartsWith($pngMagicHeader, (string) file_get_contents($cappedBar['path']));
        $imageInfo = @getimagesize($cappedBar['path']);
        $this->assertIsArray($imageInfo);
        $this->assertSame('image/png', $imageInfo['mime']);
    }

    public function test_zalo_render_chart_omits_server_path_in_tool_result_and_respects_chart_preference(): void
    {
        config(['zalo_bot.charts_enabled' => true]);

        $user = $this->createMcpUser();
        $this->grantGlobalPermissions($user, [\App\Constants\Permissions::PROJECT_VIEW], 'role_chart_sec_' . uniqid());
        /** @var ZaloMcpToolBridgeService $bridge */
        $bridge = app(ZaloMcpToolBridgeService::class);
        /** @var ZaloUserPreferenceService $prefService */
        $prefService = app(ZaloUserPreferenceService::class);

        // Execute virtual tool and inspect JSON returned to Claude
        $exec = $bridge->executeTool(
            user: $user,
            toolName: ZaloMcpToolBridgeService::VIRTUAL_TOOL_RENDER_CHART,
            input: [
                'chart_type' => 'bar',
                'title' => 'Kiểm tra ẩn đường dẫn máy chủ',
                'labels' => ['DA-01', 'DA-02'],
                'series' => [['name' => 'Doanh thu', 'values' => [10, 20]]],
            ],
            chatId: self::CHAT_ID,
            zaloUserId: 'zuser_chart_sec'
        );

        $this->assertFalse($exec['is_error']);
        $this->assertIsArray($exec['attachment']);
        if (! empty($exec['attachment']['path'])) {
            $this->generatedChartPaths[] = (string) $exec['attachment']['path'];
        }

        $decoded = json_decode($exec['content'], true);
        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['ok'] ?? false);
        $this->assertArrayHasKey('url', $decoded['attachment'] ?? []);
        $this->assertArrayNotHasKey('path', $decoded['attachment'] ?? []);
        $this->assertStringNotContainsString(storage_path(), $exec['content']);

        // chart_preference = 'text' -> zalo_render_chart is NOT exposed
        $prefService->updateForUser($user, ['chart_preference' => 'text']);
        $textTools = array_column($bridge->anthropicToolsForUser($user), 'name');
        $this->assertNotContains(ZaloMcpToolBridgeService::VIRTUAL_TOOL_RENDER_CHART, $textTools);

        // chart_preference = 'none' -> zalo_render_chart is NOT exposed
        $prefService->updateForUser($user, ['chart_preference' => 'none']);
        $noneTools = array_column($bridge->anthropicToolsForUser($user), 'name');
        $this->assertNotContains(ZaloMcpToolBridgeService::VIRTUAL_TOOL_RENDER_CHART, $noneTools);

        // chart_preference = 'image' -> zalo_render_chart IS exposed
        $prefService->updateForUser($user, ['chart_preference' => 'image']);
        $imageTools = array_column($bridge->anthropicToolsForUser($user), 'name');
        $this->assertContains(ZaloMcpToolBridgeService::VIRTUAL_TOOL_RENDER_CHART, $imageTools);
    }

    public function test_redundant_caption_reply_triggers_analytical_synthesis_instead_of_duplicate_caption(): void
    {
        config([
            'zalo_bot.charts_enabled' => true,
            'zalo_bot.bi_enabled' => true,
            'zalo_bot.bi_renderer.driver' => 'gd',
        ]);

        $user = $this->createMcpUser([], owner: true);
        $this->linkUser($user, 'zuser_yon_dup');

        $caption = 'Báo cáo tổng hợp Y Ơn (DA-2026-002) — Lũy kế đến 23/12/2026';
        $analysisText = "📌 Điểm nhấn chính: Dự án Y Ơn (DA-2026-002) đạt lợi nhuận dự kiến 79.533.868 đ (biên 5,4%) trên HĐ 1.470.000.000 đ.\n\n📊 Phân tích trọng tâm:\n• Chi phí đã duyệt chiếm 81,9% giá trị HĐ (1.204.554.782 đ).\n• Nợ NTP và NCC còn lại 185.911.350 đ đang thu hẹp biên lợi nhuận.\n\n⚠️ Cảnh báo rủi ro:\n• Biên lợi nhuận dự kiến 5,4% khá mỏng, dễ chuyển lỗ nếu phát sinh thêm chi phí.\n\n🎯 Đề xuất hành động:\n• Kiểm soát chặt nghiệm thu NTP và chốt đối chiếu công nợ NCC ngay trong tuần.";

        $sentMessages = [];
        $sentPhotos = [];

        Http::fake([
            self::ANTHROPIC_URL => Http::sequence()
                ->push([
                    'id' => 'msg_yon_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'tool_use',
                    'usage' => ['input_tokens' => 150, 'output_tokens' => 90],
                    'content' => [
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_yon_1',
                            'name' => 'zalo_render_chart',
                            'input' => [
                                'chart_type' => 'bar',
                                'title' => 'Dự án 49/29 Y Ơn (DA-2026-002): Lợi nhuận dự kiến so với hợp đồng',
                                'unit' => 'VNĐ',
                                'labels' => ['Giá trị HĐ', 'Chi phí đã duyệt', 'LN dự kiến'],
                                'series' => [
                                    ['name' => 'Giá trị', 'values' => [1470000000, 1204554782, 79533868]],
                                ],
                                'caption' => $caption,
                            ],
                        ],
                    ],
                ], 200)
                // Round 2: Model mistakenly echoes the exact photo caption (reproducing the 15:22 bug)
                ->push([
                    'id' => 'msg_yon_2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 220, 'output_tokens' => 25],
                    'content' => [
                        ['type' => 'text', 'text' => $caption],
                    ],
                ], 200)
                // Round 3: Automatic 1-shot analytical synthesis triggered by redundant_caption_reply guard
                ->push([
                    'id' => 'msg_yon_3',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 260, 'output_tokens' => 140],
                    'content' => [
                        ['type' => 'text', 'text' => $analysisText],
                    ],
                ], 200),
            'https://bot-api.zaloplatforms.com/*' => function (HttpClientRequest $req) use (&$sentMessages, &$sentPhotos) {
                if (str_contains($req->url(), '/sendPhoto')) {
                    $sentPhotos[] = $req->data();
                } elseif (str_contains($req->url(), '/sendMessage')) {
                    $sentMessages[] = (string) ($req->data()['text'] ?? '');
                }

                return Http::response(['ok' => true, 'result' => ['message_id' => 'zout_yon']], 200);
            },
        ]);

        $job = new ProcessZaloBotUpdateJob($this->makePayload('Báo cáo tổng hợp dự án Y Ơn DA-2026-002 bằng biểu đồ', 'zuser_yon_dup'));
        app()->call([$job, 'handle']);

        /** @var ZaloMessage|null $assistantMsg */
        $assistantMsg = ZaloMessage::query()
            ->where('chat_id', self::CHAT_ID)
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ZaloMessage::class, $assistantMsg);
        if (! empty($assistantMsg->meta['attachments'][0]['uuid'])) {
            $this->generatedChartPaths[] = storage_path('app/zalo_charts/'.$assistantMsg->meta['attachments'][0]['uuid'].'.png');
        }

        $this->assertCount(1, $sentPhotos);
        $this->assertSame($caption, $sentPhotos[0]['caption'] ?? null);

        // Final text bubble (after fast ack) MUST be the analytical commentary, NEVER the duplicate caption
        $finalText = (string) end($sentMessages);
        $this->assertNotSame($caption, $finalText);
        $this->assertStringContainsString('Điểm nhấn chính', $finalText);
        $this->assertStringContainsString('79.533.868 đ', $finalText);
        $this->assertSame('final_synthesis:redundant_caption_reply', $assistantMsg->meta['recovery_mode'] ?? null);
    }

    public function test_bc_preset_command_sends_dashboard_photo_followed_by_cfo_commentary(): void
    {
        $user = $this->createMcpUser([], owner: true);
        $this->linkUser($user, 'zuser_bc_commentary');

        $caption = 'Báo cáo Tài chính Công ty — Tháng 12/2026';
        $commentary = "📌 Điểm nhấn chính: Lợi nhuận ròng đạt 450.000.000 đ (biên 22,5%).\n\n📊 Phân tích trọng tâm:\n• Doanh thu kỳ: 2.000.000.000 đ.\n• Tổng chi phí: 1.550.000.000 đ.\n\n⚠️ Cảnh báo & lưu ý:\n• Tiếp tục theo dõi công nợ NCC & NTP.\n\n🎯 Đề xuất hành động:\n• Duy trì kỷ luật kiểm soát chi phí theo dự toán.";

        $mockDispatcher = Mockery::mock(ZaloBiReportDispatcher::class);
        $mockDispatcher->shouldReceive('canHandleCommand')->once()->with('/bc taichinh')->andReturn(true);
        $mockDispatcher->shouldReceive('handleCommand')->once()->with('/bc taichinh', Mockery::type(User::class))->andReturn([
            'type' => 'dashboard',
            'caption' => $caption,
            'commentary' => $commentary,
            'attachment' => [
                'type' => 'photo',
                'url' => 'https://erp.test/api/zalo-bot/charts/test-bc-uuid',
                'path' => '/tmp/test-bc-uuid.png',
                'caption' => $caption,
                'commentary' => $commentary,
            ],
            'spec' => ['title' => 'Báo cáo Tài chính Công ty'],
        ]);
        app()->instance(ZaloBiReportDispatcher::class, $mockDispatcher);

        $events = [];
        Http::fake([
            'https://bot-api.zaloplatforms.com/*' => function (HttpClientRequest $req) use (&$events) {
                if (str_contains($req->url(), '/sendPhoto')) {
                    $events[] = ['method' => 'sendPhoto', 'caption' => (string) ($req->data()['caption'] ?? '')];
                } elseif (str_contains($req->url(), '/sendMessage')) {
                    $events[] = ['method' => 'sendMessage', 'text' => (string) ($req->data()['text'] ?? '')];
                }

                return Http::response(['ok' => true, 'result' => ['message_id' => 'zout_bc']], 200);
            },
        ]);

        $job = new ProcessZaloBotUpdateJob($this->makePayload('/bc taichinh', 'zuser_bc_commentary'));
        app()->call([$job, 'handle']);

        $this->assertCount(2, $events);
        $this->assertSame('sendPhoto', $events[0]['method']);
        $this->assertSame($caption, $events[0]['caption']);
        $this->assertSame('sendMessage', $events[1]['method']);
        $this->assertSame($commentary, $events[1]['text']);
        $this->assertNotSame($caption, $events[1]['text']);
    }

    public function test_sync_bi_skill_command_is_idempotent_and_routes_on_report_analytics_queries(): void
    {
        // 1. --dry-run does not create row
        $dryExit = Artisan::call('zalo-bot:sync-bi-skill', ['--dry-run' => true]);
        $this->assertSame(0, $dryExit);
        $this->assertStringContainsString('[DRY-RUN]', Artisan::output());
        $this->assertSame(0, ZaloBotRule::query()->where('title', ZaloBiSkillBlueprint::SKILL_TITLE)->count());

        // 2. First real run creates skill
        $exit1 = Artisan::call('zalo-bot:sync-bi-skill');
        $this->assertSame(0, $exit1);
        $this->assertSame(1, ZaloBotRule::query()->where('title', ZaloBiSkillBlueprint::SKILL_TITLE)->count());

        // 3. Second run updates idempotently (no duplicates)
        $exit2 = Artisan::call('zalo-bot:sync-bi-skill');
        $this->assertSame(0, $exit2);
        $this->assertSame(1, ZaloBotRule::query()->where('title', ZaloBiSkillBlueprint::SKILL_TITLE)->count());

        /** @var ZaloBotRule $skill */
        $skill = ZaloBotRule::query()->where('title', ZaloBiSkillBlueprint::SKILL_TITLE)->firstOrFail();
        $this->assertSame('skill', $skill->type);
        $this->assertSame('on_demand', $skill->scope);
        $this->assertTrue($skill->is_active);

        // 4. Skill router injects it for report_analytics / finance prompts and isolates it from general prompts
        /** @var ZaloSkillRouterService $skillRouter */
        $skillRouter = app(ZaloSkillRouterService::class);

        $reportMatch = $skillRouter->selectForRequest(
            userMessage: 'Báo cáo lợi nhuận dự án Y Ơn bằng biểu đồ',
            profileName: 'report_analytics',
            profileSkillTags: ['report', 'analytics', 'finance', 'chart']
        );
        $this->assertContains($skill->id, $reportMatch['injected_skill_ids']);
        $this->assertStringContainsString('waterfall', $reportMatch['prompt']);
        $this->assertStringContainsString('Điểm nhấn chính', $reportMatch['prompt']);

        $generalIsolated = $skillRouter->selectForRequest(
            userMessage: 'Xin chào buổi sáng',
            profileName: 'general',
            profileSkillTags: ['general']
        );
        $this->assertNotContains($skill->id, $generalIsolated['injected_skill_ids']);
    }
}
