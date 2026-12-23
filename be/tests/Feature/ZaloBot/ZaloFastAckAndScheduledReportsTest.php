<?php

declare(strict_types=1);

namespace Tests\Feature\ZaloBot;

use App\Constants\Permissions;
use App\Jobs\ProcessZaloBotUpdateJob;
use App\Models\User;
use App\Models\ZaloLink;
use App\Models\ZaloMessage;
use App\Models\ZaloScheduledReport;
use Illuminate\Http\Client\Factory as HttpClientFactory;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Mcp\McpTestCase;

class ZaloFastAckAndScheduledReportsTest extends McpTestCase
{
    private const BOT_TOKEN = '123456:ZALO-SCHED-TOKEN';

    private const CHAT_ID = 'zalo_sched_chat_01';

    private const ANTHROPIC_URL = 'https://api.anthropic.com/v1/messages';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'zalo_bot.enabled' => true,
            'zalo_bot.api_base_url' => 'https://bot-api.zaloplatforms.com',
            'zalo_bot.bot_token' => self::BOT_TOKEN,
            'zalo_bot.bot_name' => 'Bot AnNhaERP',
            'zalo_bot.intent_routing_enabled' => true,
            'zalo_bot.fast_ack_enabled' => true,
            'zalo_bot.anthropic_api_key' => 'sk-ant-test-sched-key',
            'zalo_bot.anthropic_model' => 'claude-sonnet-4-5',
            'zalo_bot.models.fast' => 'claude-haiku-4-5',
            'zalo_bot.models.reasoning' => 'claude-sonnet-4-5',
            'zalo_bot.anthropic_version' => '2023-06-01',
            'zalo_bot.anthropic_max_tokens' => 2048,
            'zalo_bot.max_tool_rounds' => 6,
            'zalo_bot.history_limit' => 16,
            'zalo_bot.charts_enabled' => false,
        ]);
    }

    private function linkUser(User $user, string $zaloUserId): void
    {
        ZaloLink::query()->create([
            'user_id' => $user->id,
            'zalo_user_id' => $zaloUserId,
            'zalo_display_name' => $user->name,
            'is_active' => true,
            'linked_at' => now(),
        ]);
    }

    private function sendZaloText(string $text, string $zaloUserId, string $chatId = self::CHAT_ID): void
    {
        $job = new ProcessZaloBotUpdateJob([
            'event_name' => 'message.text.received',
            'message' => [
                'message_id' => 'zmsg_sched_'.Str::lower(Str::random(12)),
                'date' => (int) (microtime(true) * 1000),
                'message_type' => 'CHAT_TEXT',
                'from' => [
                    'id' => $zaloUserId,
                    'display_name' => 'Report Tester',
                    'is_bot' => false,
                ],
                'chat' => [
                    'id' => $chatId,
                    'chat_type' => 'PRIVATE',
                ],
                'text' => $text,
            ],
        ]);

        app()->call([$job, 'handle']);
    }

    public function test_report_analytics_sends_fast_ack_before_claude_and_does_not_persist_fast_ack(): void
    {
        $user = $this->createMcpUser();
        $this->grantGlobalPermissions($user, [Permissions::PROJECT_VIEW]);
        $this->linkUser($user, 'zuser_fast_ack');

        $eventSequence = [];

        Http::fake([
            'https://bot-api.zaloplatforms.com/*' => function (HttpClientRequest $req) use (&$eventSequence) {
                if (str_contains($req->url(), 'sendMessage')) {
                    $eventSequence[] = [
                        'target' => 'zalo',
                        'text' => (string) ($req->data()['text'] ?? ''),
                    ];
                }

                return Http::response(['ok' => true], 200);
            },
            self::ANTHROPIC_URL => function () use (&$eventSequence) {
                $eventSequence[] = [
                    'target' => 'anthropic',
                    'text' => 'claude_call',
                ];

                return Http::response([
                    'id' => 'msg_fast_ack_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 110, 'output_tokens' => 40],
                    'content' => [
                        ['type' => 'text', 'text' => 'Báo cáo doanh thu tổng quan: 12,5 tỷ đ.'],
                    ],
                ], 200);
            },
        ]);

        $this->sendZaloText('Báo cáo doanh thu toàn công ty tháng này', 'zuser_fast_ack', 'zalo_fast_ack_chat');

        // Verify order: Zalo Fast Ack -> Anthropic -> Zalo Final Reply
        $this->assertGreaterThanOrEqual(3, count($eventSequence));
        $this->assertSame('zalo', $eventSequence[0]['target']);
        $this->assertStringContainsString('Đang tổng hợp dữ liệu', $eventSequence[0]['text']);
        $this->assertSame('anthropic', $eventSequence[1]['target']);
        $this->assertSame('zalo', $eventSequence[2]['target']);
        $this->assertStringContainsString('12,5 tỷ đ', $eventSequence[2]['text']);

        // Fast Ack must NOT be persisted in zalo_messages
        $messages = ZaloMessage::query()
            ->where('chat_id', 'zalo_fast_ack_chat')
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $messages);
        $this->assertSame('user', $messages[0]->role);
        $this->assertSame('assistant', $messages[1]->role);
        $this->assertStringContainsString('12,5 tỷ đ', $messages[1]->content);
        $this->assertStringNotContainsString('Đang tổng hợp dữ liệu', $messages[1]->content);
    }

    public function test_report_commands_add_list_toggle_and_owner_rbac_check(): void
    {
        $ownerUser = $this->createMcpUser(['owner' => false, 'name' => 'PM A']);
        $otherUser = $this->createMcpUser(['owner' => false, 'name' => 'PM B']);
        $adminUser = $this->createMcpUser(['owner' => true, 'name' => 'Admin Boss']);

        $this->linkUser($ownerUser, 'zuser_rep_owner');
        $this->linkUser($otherUser, 'zuser_rep_other');
        $this->linkUser($adminUser, 'zuser_rep_admin');

        $sentMessages = [];
        Http::fake([
            'https://bot-api.zaloplatforms.com/*' => function (HttpClientRequest $req) use (&$sentMessages) {
                $sentMessages[] = (string) ($req->data()['text'] ?? '');

                return Http::response(['ok' => true], 200);
            },
        ]);

        // 1. /report add preset
        $this->sendZaloText('/report add daily_briefing 0 8 * * 1-5', 'zuser_rep_owner');
        $this->assertStringContainsString('Đã tạo lịch báo cáo', (string) end($sentMessages));

        /** @var ZaloScheduledReport|null $report */
        $report = ZaloScheduledReport::query()->where('user_id', $ownerUser->id)->first();
        $this->assertInstanceOf(ZaloScheduledReport::class, $report);
        $this->assertSame(ZaloScheduledReport::REPORT_TYPE_DAILY_BRIEFING, $report->report_type);
        $this->assertSame('0 8 * * 1-5', $report->cron_expression);
        $this->assertTrue($report->is_active);

        // 2. /report list
        $this->sendZaloText('/report list', 'zuser_rep_owner');
        $listReply = (string) end($sentMessages);
        $this->assertStringContainsString("#{$report->id}", $listReply);
        $this->assertStringContainsString('[ON]', $listReply);

        // 3. Another non-admin user CANNOT toggle owner's report
        $this->sendZaloText("/report toggle {$report->id}", 'zuser_rep_other');
        $this->assertStringContainsString('chỉ có quyền bật/tắt', (string) end($sentMessages));
        $report->refresh();
        $this->assertTrue($report->is_active);

        // 4. Owner CAN toggle report off
        $this->sendZaloText("/report toggle {$report->id}", 'zuser_rep_owner');
        $this->assertStringContainsString('TẮT [OFF]', (string) end($sentMessages));
        $report->refresh();
        $this->assertFalse($report->is_active);

        // 5. Admin CAN toggle another user's report back on
        $this->sendZaloText("/report toggle {$report->id}", 'zuser_rep_admin');
        $this->assertStringContainsString('BẬT [ON]', (string) end($sentMessages));
        $report->refresh();
        $this->assertTrue($report->is_active);
    }

    public function test_scheduled_reports_dry_run_idempotency_and_strict_user_rbac_anchor(): void
    {
        $owner = $this->createMcpUser(['name' => 'GĐ Điều Hành']);
        $this->grantGlobalPermissions($owner, [Permissions::PROJECT_VIEW]);

        $dueReport = ZaloScheduledReport::query()->create([
            'user_id' => $owner->id,
            'zalo_chat_id' => 'zalo_due_chat_1',
            'name' => 'Báo cáo sáng hàng ngày',
            'report_type' => ZaloScheduledReport::REPORT_TYPE_DAILY_BRIEFING,
            'cron_expression' => '* * * * *',
            'timezone' => 'Asia/Ho_Chi_Minh',
            'is_active' => true,
        ]);

        // 1. --dry-run must NOT call Anthropic or Zalo and must NOT mutate last_run_at
        Http::fake();
        $exitDry = Artisan::call('zalo-bot:send-scheduled-reports', ['--dry-run' => true]);
        $this->assertSame(0, $exitDry);
        $this->assertStringContainsString('[DRY-RUN] DUE Report #'.$dueReport->id, Artisan::output());
        Http::assertNothingSent();
        $dueReport->refresh();
        $this->assertNull($dueReport->last_run_at);

        // 2. Real run executes under $report->user RBAC anchor and sends report
        $capturedSystemBlock = '';
        $zaloDelivered = [];

        Http::swap(new HttpClientFactory());
        Http::fake([
            self::ANTHROPIC_URL => function (HttpClientRequest $req) use (&$capturedSystemBlock) {
                $capturedSystemBlock = (string) ($req->data()['system'][1]['text'] ?? '');

                return Http::response([
                    'id' => 'msg_sched_run_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 100, 'output_tokens' => 45],
                    'content' => [
                        ['type' => 'text', 'text' => 'Tổng quan sáng nay: 3 dự án đúng tiến độ.'],
                    ],
                ], 200);
            },
            'https://bot-api.zaloplatforms.com/*' => function (HttpClientRequest $req) use (&$zaloDelivered) {
                $zaloDelivered[] = $req->data();

                return Http::response(['ok' => true], 200);
            },
        ]);

        $exitReal = Artisan::call('zalo-bot:send-scheduled-reports');
        $this->assertSame(0, $exitReal);
        $this->assertStringContainsString($owner->email, $capturedSystemBlock);
        $this->assertCount(1, $zaloDelivered);
        $this->assertSame('zalo_due_chat_1', $zaloDelivered[0]['chat_id'] ?? null);
        $this->assertStringContainsString('3 dự án đúng tiến độ', (string) ($zaloDelivered[0]['text'] ?? ''));

        $dueReport->refresh();
        $this->assertNotNull($dueReport->last_run_at);
        $this->assertSame('success', $dueReport->last_status);

        // 3. Idempotency: immediate second run within same minute skips already-sent report
        $exitSecond = Artisan::call('zalo-bot:send-scheduled-reports');
        $this->assertSame(0, $exitSecond);
        $this->assertCount(1, $zaloDelivered); // Still 1 — no duplicate send!
    }

    public function test_scheduled_report_sends_bi_photo_when_bi_enabled_even_if_charts_enabled_is_false(): void
    {
        config([
            'zalo_bot.charts_enabled' => false,
            'zalo_bot.bi_enabled' => true,
            'zalo_bot.bi_renderer.driver' => 'gd',
        ]);

        $owner = $this->createMcpUser(['name' => 'GĐ Tài Chính', 'owner' => true]);

        ZaloScheduledReport::query()->create([
            'user_id' => $owner->id,
            'zalo_chat_id' => 'zalo_bi_sched_chat',
            'name' => 'Báo cáo BI định kỳ',
            'report_type' => ZaloScheduledReport::REPORT_TYPE_CUSTOM_PROMPT,
            'custom_prompt' => 'Vẽ báo cáo tổng quan tài chính bằng biểu đồ',
            'cron_expression' => '* * * * *',
            'timezone' => 'Asia/Ho_Chi_Minh',
            'is_active' => true,
        ]);

        $sentPhotos = [];
        $sentMessages = [];

        Http::swap(new HttpClientFactory());
        Http::fake([
            self::ANTHROPIC_URL => Http::sequence()
                ->push([
                    'id' => 'msg_sched_bi_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'tool_use',
                    'usage' => ['input_tokens' => 150, 'output_tokens' => 80],
                    'content' => [
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_sched_bi_1',
                            'name' => 'zalo_render_bi_dashboard',
                            'input' => [
                                'custom_spec' => [
                                    'title' => 'Tổng quan Tài chính Định kỳ',
                                    'period_label' => 'Tháng 12/2026',
                                    'charts' => [
                                        [
                                            'type' => 'bar',
                                            'title' => 'Doanh thu vs Chi phí',
                                            'unit' => 'VNĐ',
                                            'labels' => ['Doanh thu', 'Chi phí'],
                                            'series' => [
                                                ['name' => 'Giá trị', 'data' => [1000000000, 750000000]],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_sched_bi_2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 210, 'output_tokens' => 90],
                    'content' => [
                        ['type' => 'text', 'text' => '📌 Điểm nhấn chính: Lợi nhuận đạt 250.000.000 đ (biên 25%).'],
                    ],
                ], 200),
            'https://bot-api.zaloplatforms.com/*' => function (HttpClientRequest $req) use (&$sentPhotos, &$sentMessages) {
                if (str_contains($req->url(), '/sendPhoto')) {
                    $sentPhotos[] = $req->data();
                } elseif (str_contains($req->url(), '/sendMessage')) {
                    $sentMessages[] = (string) ($req->data()['text'] ?? '');
                }

                return Http::response(['ok' => true], 200);
            },
        ]);

        $exit = Artisan::call('zalo-bot:send-scheduled-reports');
        $this->assertSame(0, $exit);
        $this->assertCount(1, $sentPhotos);
        $this->assertCount(1, $sentMessages);
        $this->assertStringContainsString('Điểm nhấn chính', $sentMessages[0]);
    }
}
