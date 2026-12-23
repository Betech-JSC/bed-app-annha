<?php

declare(strict_types=1);

namespace Tests\Feature\ZaloBot;

use App\Constants\Permissions;
use App\Jobs\ProcessZaloBotUpdateJob;
use App\Models\ZaloLink;
use App\Models\ZaloMessage;
use App\Services\ZaloBot\ClaudeZaloAgentService;
use Illuminate\Http\Client\Factory as HttpClientFactory;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Mcp\McpTestCase;

class ClaudeZaloAgentReliabilityTest extends McpTestCase
{
    private const ANTHROPIC_URL = 'https://api.anthropic.com/v1/messages';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'zalo_bot.enabled' => true,
            'zalo_bot.anthropic_api_key' => 'sk-ant-test-reliability-key',
            'zalo_bot.anthropic_model' => 'claude-sonnet-4-5',
            'zalo_bot.anthropic_fallback_model' => '',
            'zalo_bot.anthropic_fallback_on_empty' => true,
            'zalo_bot.anthropic_version' => '2023-06-01',
            'zalo_bot.anthropic_max_tokens' => 2048,
            'zalo_bot.max_tool_rounds' => 6,
            'zalo_bot.history_limit' => 16,
            'zalo_bot.allow_write' => false,
            'zalo_bot.allow_approve' => false,
            'zalo_bot.intent_routing_enabled' => false,
        ]);
    }

    /**
     * Assert that Anthropic messages strictly alternate between user and assistant roles
     * and begin with a user message.
     *
     * @param  array<int, array<string, mixed>>  $messages
     */
    private function assertValidAnthropicRoleAlternation(array $messages): void
    {
        $this->assertNotEmpty($messages);
        $this->assertSame('user', $messages[0]['role'] ?? null);

        $previousRole = null;
        foreach ($messages as $index => $message) {
            $role = $message['role'] ?? null;
            $this->assertContains($role, ['user', 'assistant'], "Invalid role at message index {$index}");
            if ($previousRole !== null) {
                $this->assertNotSame(
                    $previousRole,
                    $role,
                    "Consecutive messages with same role '{$role}' at index {$index}"
                );
            }
            $previousRole = $role;
        }
    }

    public function test_assistant_message_meta_persists_full_observability_trace_without_breaking_existing_keys(): void
    {
        $user = $this->createMcpUser();
        $this->grantGlobalPermissions($user, [Permissions::PROJECT_VIEW]);
        $this->createMcpProject($user, [
            'name' => 'Dự án Observability Test',
            'code' => 'ZALO-OBS-01',
            'status' => 'in_progress',
        ]);

        Http::fake([
            self::ANTHROPIC_URL => Http::sequence()
                ->push([
                    'id' => 'msg_obs_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'tool_use',
                    'usage' => [
                        'input_tokens' => 120,
                        'output_tokens' => 45,
                        'cache_creation_input_tokens' => 50,
                        'cache_read_input_tokens' => 10,
                    ],
                    'content' => [
                        ['type' => 'text', 'text' => 'Để tôi kiểm tra danh sách dự án...'],
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_obs_1',
                            'name' => 'projects_list',
                            'input' => ['search' => 'ZALO-OBS-01'],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_obs_2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => [
                        'input_tokens' => 200,
                        'output_tokens' => 60,
                        'cache_creation_input_tokens' => 0,
                        'cache_read_input_tokens' => 100,
                    ],
                    'content' => [
                        ['type' => 'text', 'text' => 'Danh sách dự án gồm ZALO-OBS-01 đang thi công.'],
                    ],
                ], 200),
        ]);

        /** @var ClaudeZaloAgentService $agent */
        $agent = app(ClaudeZaloAgentService::class);
        $result = $agent->handleMessage(
            user: $user,
            chatId: 'zalo_obs_chat_1',
            chatType: 'PRIVATE',
            zaloUserId: 'zuser_obs_1',
            senderName: 'Test User',
            text: 'Xem dự án ZALO-OBS-01',
            zaloMessageId: 'zmsg_obs_1'
        );

        $this->assertSame('Danh sách dự án gồm ZALO-OBS-01 đang thi công.', $result['reply']);
        $this->assertSame([], $result['pending_actions']);

        /** @var ZaloMessage|null $assistantMsg */
        $assistantMsg = ZaloMessage::query()
            ->where('chat_id', 'zalo_obs_chat_1')
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ZaloMessage::class, $assistantMsg);
        $meta = $assistantMsg->meta;
        $this->assertIsArray($meta);

        // Existing keys preserved
        $this->assertSame(['projects_list'], $meta['tools'] ?? null);
        $this->assertSame([], $meta['pending_action_ids'] ?? null);

        // Full observability trace keys
        $this->assertSame('claude-sonnet-4-5', $meta['model'] ?? null);
        $this->assertSame('end_turn', $meta['stop_reason'] ?? null);
        $this->assertSame(2, $meta['rounds'] ?? null);
        $this->assertSame(['text'], $meta['content_block_types'] ?? null);
        $this->assertSame(320, $meta['usage']['input_tokens'] ?? null);
        $this->assertSame(105, $meta['usage']['output_tokens'] ?? null);
        $this->assertSame(50, $meta['usage']['cache_creation_input_tokens'] ?? null);
        $this->assertSame(110, $meta['usage']['cache_read_input_tokens'] ?? null);
        $this->assertArrayHasKey('latency_ms', $meta);
        $this->assertIsNumeric($meta['latency_ms']);
        $this->assertGreaterThanOrEqual(0, $meta['latency_ms']);
        $this->assertArrayHasKey('recovery_mode', $meta);
        $this->assertNull($meta['recovery_mode']);

        $this->assertIsArray($meta['round_traces'] ?? null);
        $this->assertCount(2, $meta['round_traces']);
        $this->assertSame('loop', $meta['round_traces'][0]['phase'] ?? null);
        $this->assertSame('tool_use', $meta['round_traces'][0]['stop_reason'] ?? null);
        $this->assertSame(['projects_list'], $meta['round_traces'][0]['tools'] ?? null);
        $this->assertSame('end_turn', $meta['round_traces'][1]['stop_reason'] ?? null);
    }

    public function test_empty_end_turn_after_tool_use_triggers_single_final_synthesis_call_without_tools(): void
    {
        $user = $this->createMcpUser();
        $this->grantGlobalPermissions($user, [Permissions::PROJECT_VIEW]);
        $this->createMcpProject($user, [
            'name' => 'Dự án Synthesis Test',
            'code' => 'ZALO-SYN-01',
            'status' => 'in_progress',
        ]);

        Http::fake([
            self::ANTHROPIC_URL => Http::sequence()
                ->push([
                    'id' => 'msg_syn_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'tool_use',
                    'usage' => ['input_tokens' => 100, 'output_tokens' => 30],
                    'content' => [
                        ['type' => 'text', 'text' => 'Để tôi kiểm tra số liệu các dự án...'],
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_syn_1',
                            'name' => 'projects_list',
                            'input' => [],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_syn_2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 180, 'output_tokens' => 5],
                    'content' => [],
                ], 200)
                ->push([
                    'id' => 'msg_syn_3',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 210, 'output_tokens' => 55],
                    'content' => [
                        ['type' => 'text', 'text' => 'Báo cáo tổng quan dự án ZALO-SYN-01: đang thi công đúng tiến độ.'],
                    ],
                ], 200),
        ]);

        /** @var ClaudeZaloAgentService $agent */
        $agent = app(ClaudeZaloAgentService::class);
        $result = $agent->handleMessage(
            user: $user,
            chatId: 'zalo_syn_chat_1',
            chatType: 'GROUP',
            zaloUserId: 'zuser_syn_1',
            senderName: 'Giam Doc',
            text: 'Báo cáo tổng quan theo biểu đồ cho tôi'
        );

        $capturedRequests = [];
        Http::assertSent(function (HttpClientRequest $req) use (&$capturedRequests): bool {
            if ($req->url() === self::ANTHROPIC_URL) {
                $capturedRequests[] = $req->data();
            }

            return true;
        });

        $this->assertCount(3, $capturedRequests);
        $this->assertArrayHasKey('tools', $capturedRequests[0]);
        $this->assertArrayHasKey('tools', $capturedRequests[1]);
        $this->assertArrayNotHasKey('tools', $capturedRequests[2]);

        // Verify Anthropic role alternation and sanitized tool-less messages on synthesis request
        $synthesisMessages = $capturedRequests[2]['messages'] ?? [];
        $this->assertValidAnthropicRoleAlternation($synthesisMessages);
        foreach ($synthesisMessages as $msg) {
            $this->assertIsString($msg['content'] ?? null, 'Tool-less synthesis messages must be flattened to plain text');
        }
        $lastMessage = end($synthesisMessages);
        $this->assertSame('user', $lastMessage['role'] ?? null);
        $this->assertStringContainsString('[Kết quả công cụ projects_list]:', (string) ($lastMessage['content'] ?? ''));
        $this->assertStringContainsString('ZALO-SYN-01', (string) ($lastMessage['content'] ?? ''));
        $this->assertStringContainsString('Không gọi thêm công cụ nào nữa.', (string) ($lastMessage['content'] ?? ''));

        $this->assertSame('Báo cáo tổng quan dự án ZALO-SYN-01: đang thi công đúng tiến độ.', $result['reply']);
        $this->assertStringNotContainsString('Xin lỗi, tôi chưa có câu trả lời phù hợp', $result['reply']);
        $this->assertStringNotContainsString('Để tôi kiểm tra số liệu', $result['reply']);

        /** @var ZaloMessage|null $assistantMsg */
        $assistantMsg = ZaloMessage::query()
            ->where('chat_id', 'zalo_syn_chat_1')
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ZaloMessage::class, $assistantMsg);
        $this->assertSame('final_synthesis:empty_end_turn', $assistantMsg->meta['recovery_mode'] ?? null);
        $this->assertSame(3, $assistantMsg->meta['rounds'] ?? null);
        $this->assertSame('final_synthesis', $assistantMsg->meta['round_traces'][2]['phase'] ?? null);
    }

    public function test_max_tool_rounds_reached_with_collected_results_runs_final_synthesis(): void
    {
        config(['zalo_bot.max_tool_rounds' => 1]);

        $user = $this->createMcpUser();
        $this->grantGlobalPermissions($user, [Permissions::PROJECT_VIEW]);
        $this->createMcpProject($user, [
            'name' => 'Dự án Max Rounds',
            'code' => 'ZALO-MAX-01',
            'status' => 'in_progress',
        ]);

        Http::fake([
            self::ANTHROPIC_URL => Http::sequence()
                ->push([
                    'id' => 'msg_maxr_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'tool_use',
                    'usage' => ['input_tokens' => 90, 'output_tokens' => 25],
                    'content' => [
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_maxr_1',
                            'name' => 'projects_list',
                            'input' => [],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_maxr_2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'tool_use',
                    'usage' => ['input_tokens' => 140, 'output_tokens' => 30],
                    'content' => [
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_maxr_2',
                            'name' => 'projects_list',
                            'input' => ['status' => 'in_progress'],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_maxr_3',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 170, 'output_tokens' => 45],
                    'content' => [
                        ['type' => 'text', 'text' => 'Tổng hợp từ dữ liệu đã thu thập: có dự án ZALO-MAX-01 đang triển khai.'],
                    ],
                ], 200),
        ]);

        /** @var ClaudeZaloAgentService $agent */
        $agent = app(ClaudeZaloAgentService::class);
        $result = $agent->handleMessage(
            user: $user,
            chatId: 'zalo_maxr_chat_1',
            chatType: 'PRIVATE',
            zaloUserId: 'zuser_maxr_1',
            senderName: 'PM User',
            text: 'Tổng hợp toàn bộ dự án'
        );

        $capturedRequests = [];
        Http::assertSent(function (HttpClientRequest $req) use (&$capturedRequests): bool {
            if ($req->url() === self::ANTHROPIC_URL) {
                $capturedRequests[] = $req->data();
            }

            return true;
        });

        $this->assertCount(3, $capturedRequests);
        $this->assertArrayNotHasKey('tools', $capturedRequests[2]);
        $this->assertValidAnthropicRoleAlternation($capturedRequests[2]['messages'] ?? []);

        $this->assertSame(
            'Tổng hợp từ dữ liệu đã thu thập: có dự án ZALO-MAX-01 đang triển khai.',
            $result['reply']
        );

        /** @var ZaloMessage|null $assistantMsg */
        $assistantMsg = ZaloMessage::query()
            ->where('chat_id', 'zalo_maxr_chat_1')
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ZaloMessage::class, $assistantMsg);
        $this->assertSame('final_synthesis:max_tool_rounds', $assistantMsg->meta['recovery_mode'] ?? null);
        $this->assertSame(3, $assistantMsg->meta['rounds'] ?? null);
    }

    public function test_max_tokens_stop_reason_handles_partial_and_empty_text(): void
    {
        $user = $this->createMcpUser();
        $this->grantGlobalPermissions($user, [Permissions::PROJECT_VIEW]);
        $this->createMcpProject($user, [
            'name' => 'Dự án Max Tokens',
            'code' => 'ZALO-MTK-01',
        ]);

        /** @var ClaudeZaloAgentService $agent */
        $agent = app(ClaudeZaloAgentService::class);

        // Case 1: max_tokens with partial text appends truncation notice
        Http::fake([
            self::ANTHROPIC_URL => Http::response([
                'id' => 'msg_mtk_partial',
                'type' => 'message',
                'role' => 'assistant',
                'stop_reason' => 'max_tokens',
                'usage' => ['input_tokens' => 100, 'output_tokens' => 2048],
                'content' => [
                    ['type' => 'text', 'text' => 'Báo cáo doanh thu quý 4: dự án ZALO-MTK-01 đạt 1,2 tỷ'],
                ],
            ], 200),
        ]);

        $partialResult = $agent->handleMessage(
            user: $user,
            chatId: 'zalo_mtk_chat_partial',
            chatType: 'PRIVATE',
            zaloUserId: 'zuser_mtk_1',
            senderName: 'User A',
            text: 'Báo cáo chi tiết toàn bộ doanh thu'
        );

        $this->assertStringContainsString('Báo cáo doanh thu quý 4: dự án ZALO-MTK-01 đạt 1,2 tỷ', $partialResult['reply']);
        $this->assertStringContainsString('(Phản hồi đã được rút gọn do chạm giới hạn độ dài.)', $partialResult['reply']);

        /** @var ZaloMessage|null $partialMsg */
        $partialMsg = ZaloMessage::query()
            ->where('chat_id', 'zalo_mtk_chat_partial')
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ZaloMessage::class, $partialMsg);
        $this->assertSame('max_tokens', $partialMsg->meta['stop_reason'] ?? null);
        $this->assertSame('max_tokens_notice', $partialMsg->meta['recovery_mode'] ?? null);

        // Case 2: max_tokens with empty text after tool_use triggers final synthesis
        Http::swap(new HttpClientFactory());
        Http::fake([
            self::ANTHROPIC_URL => Http::sequence()
                ->push([
                    'id' => 'msg_mtk_e1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'tool_use',
                    'usage' => ['input_tokens' => 100, 'output_tokens' => 30],
                    'content' => [
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_mtk_1',
                            'name' => 'projects_list',
                            'input' => [],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_mtk_e2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'max_tokens',
                    'usage' => ['input_tokens' => 150, 'output_tokens' => 2048],
                    'content' => [],
                ], 200)
                ->push([
                    'id' => 'msg_mtk_e3',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 180, 'output_tokens' => 40],
                    'content' => [
                        ['type' => 'text', 'text' => 'Tóm tắt ngắn gọn sau khi chạm giới hạn token: dự án ZALO-MTK-01.'],
                    ],
                ], 200),
        ]);

        $emptyResult = $agent->handleMessage(
            user: $user,
            chatId: 'zalo_mtk_chat_empty',
            chatType: 'PRIVATE',
            zaloUserId: 'zuser_mtk_1',
            senderName: 'User A',
            text: 'Tổng hợp dự án giúp tôi'
        );

        $this->assertSame(
            'Tóm tắt ngắn gọn sau khi chạm giới hạn token: dự án ZALO-MTK-01.',
            $emptyResult['reply']
        );

        /** @var ZaloMessage|null $emptyMsg */
        $emptyMsg = ZaloMessage::query()
            ->where('chat_id', 'zalo_mtk_chat_empty')
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ZaloMessage::class, $emptyMsg);
        $this->assertSame('final_synthesis:max_tokens_empty', $emptyMsg->meta['recovery_mode'] ?? null);
    }

    public function test_refusal_stop_reason_uses_fallback_model_or_vietnamese_notice(): void
    {
        $user = $this->createMcpUser();

        /** @var ClaudeZaloAgentService $agent */
        $agent = app(ClaudeZaloAgentService::class);

        // Case 1: Fallback model configured -> retries once with fallback model
        config([
            'zalo_bot.anthropic_model' => 'claude-haiku-4-5',
            'zalo_bot.anthropic_fallback_model' => 'claude-sonnet-4-5',
            'zalo_bot.anthropic_fallback_on_empty' => true,
        ]);

        $fallbackRequests = [];
        Http::fake([
            self::ANTHROPIC_URL => Http::sequence()
                ->push([
                    'id' => 'msg_ref_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'refusal',
                    'usage' => ['input_tokens' => 80, 'output_tokens' => 0],
                    'content' => [],
                ], 200)
                ->push([
                    'id' => 'msg_ref_2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 85, 'output_tokens' => 35],
                    'content' => [
                        ['type' => 'text', 'text' => 'Phản hồi hợp lệ từ mô hình dự phòng.'],
                    ],
                ], 200),
        ]);

        $fallbackResult = $agent->handleMessage(
            user: $user,
            chatId: 'zalo_ref_chat_fb',
            chatType: 'PRIVATE',
            zaloUserId: 'zuser_ref_1',
            senderName: 'User Ref',
            text: 'Báo cáo công nợ nhà thầu'
        );

        Http::assertSent(function (HttpClientRequest $req) use (&$fallbackRequests): bool {
            if ($req->url() === self::ANTHROPIC_URL) {
                $fallbackRequests[] = $req->data();
            }

            return true;
        });

        $this->assertCount(2, $fallbackRequests);
        $this->assertSame('claude-haiku-4-5', $fallbackRequests[0]['model'] ?? null);
        $this->assertSame('claude-sonnet-4-5', $fallbackRequests[1]['model'] ?? null);
        $this->assertSame('Phản hồi hợp lệ từ mô hình dự phòng.', $fallbackResult['reply']);

        /** @var ZaloMessage|null $fbMsg */
        $fbMsg = ZaloMessage::query()
            ->where('chat_id', 'zalo_ref_chat_fb')
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ZaloMessage::class, $fbMsg);
        $this->assertSame('claude-sonnet-4-5', $fbMsg->meta['model'] ?? null);

        // Case 2: No fallback model configured -> returns clear Vietnamese refusal notice
        config([
            'zalo_bot.anthropic_model' => 'claude-haiku-4-5',
            'zalo_bot.anthropic_fallback_model' => '',
        ]);

        Http::swap(new HttpClientFactory());
        Http::fake([
            self::ANTHROPIC_URL => Http::response([
                'id' => 'msg_ref_only',
                'type' => 'message',
                'role' => 'assistant',
                'stop_reason' => 'refusal',
                'usage' => ['input_tokens' => 80, 'output_tokens' => 0],
                'content' => [],
            ], 200),
        ]);

        $noticeResult = $agent->handleMessage(
            user: $user,
            chatId: 'zalo_ref_chat_notice',
            chatType: 'PRIVATE',
            zaloUserId: 'zuser_ref_1',
            senderName: 'User Ref',
            text: 'Yêu cầu bị từ chối'
        );

        $this->assertStringContainsString('từ chối xử lý', $noticeResult['reply']);
        $this->assertStringNotContainsString('Xin lỗi, tôi chưa có câu trả lời phù hợp', $noticeResult['reply']);

        /** @var ZaloMessage|null $noticeMsg */
        $noticeMsg = ZaloMessage::query()
            ->where('chat_id', 'zalo_ref_chat_notice')
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ZaloMessage::class, $noticeMsg);
        $this->assertSame('refusal', $noticeMsg->meta['stop_reason'] ?? null);
        $this->assertSame('refusal_notice', $noticeMsg->meta['recovery_mode'] ?? null);
    }

    public function test_pause_turn_continues_once_and_completes(): void
    {
        $user = $this->createMcpUser();

        Http::fake([
            self::ANTHROPIC_URL => Http::sequence()
                ->push([
                    'id' => 'msg_pause_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'pause_turn',
                    'usage' => ['input_tokens' => 110, 'output_tokens' => 25],
                    'content' => [
                        ['type' => 'text', 'text' => 'Đang xử lý phần 1...'],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_pause_2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 140, 'output_tokens' => 45],
                    'content' => [
                        ['type' => 'text', 'text' => 'Hoàn tất tổng hợp báo cáo sau pause_turn.'],
                    ],
                ], 200),
        ]);

        /** @var ClaudeZaloAgentService $agent */
        $agent = app(ClaudeZaloAgentService::class);
        $result = $agent->handleMessage(
            user: $user,
            chatId: 'zalo_pause_chat_1',
            chatType: 'PRIVATE',
            zaloUserId: 'zuser_pause_1',
            senderName: 'User Pause',
            text: 'Phân tích dài giúp tôi'
        );

        $capturedRequests = [];
        Http::assertSent(function (HttpClientRequest $req) use (&$capturedRequests): bool {
            if ($req->url() === self::ANTHROPIC_URL) {
                $capturedRequests[] = $req->data();
            }

            return true;
        });

        $this->assertCount(2, $capturedRequests);
        $secondMessages = $capturedRequests[1]['messages'] ?? [];
        $lastSecondMsg = end($secondMessages);
        $this->assertSame('assistant', $lastSecondMsg['role'] ?? null);

        $this->assertSame(
            "Đang xử lý phần 1...\nHoàn tất tổng hợp báo cáo sau pause_turn.",
            $result['reply']
        );

        /** @var ZaloMessage|null $assistantMsg */
        $assistantMsg = ZaloMessage::query()
            ->where('chat_id', 'zalo_pause_chat_1')
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ZaloMessage::class, $assistantMsg);
        $this->assertSame('end_turn', $assistantMsg->meta['stop_reason'] ?? null);
        $this->assertSame('pause_turn_continue', $assistantMsg->meta['recovery_mode'] ?? null);
        $this->assertSame(2, $assistantMsg->meta['rounds'] ?? null);
    }

    public function test_system_prompt_contains_chart_unicode_fallback_and_company_overview_default(): void
    {
        $user = $this->createMcpUser();

        $capturedPayloads = [];
        Http::fake([
            self::ANTHROPIC_URL => Http::response([
                'id' => 'msg_prompt_1',
                'type' => 'message',
                'role' => 'assistant',
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 90, 'output_tokens' => 20],
                'content' => [
                    ['type' => 'text', 'text' => 'OK'],
                ],
            ], 200),
        ]);

        /** @var ClaudeZaloAgentService $agent */
        $agent = app(ClaudeZaloAgentService::class);
        $agent->handleMessage(
            user: $user,
            chatId: 'zalo_prompt_chat_1',
            chatType: 'PRIVATE',
            zaloUserId: 'zuser_prompt_1',
            senderName: 'User Prompt',
            text: 'Chào bot'
        );

        Http::assertSent(function (HttpClientRequest $req) use (&$capturedPayloads): bool {
            if ($req->url() === self::ANTHROPIC_URL) {
                $capturedPayloads[] = $req->data();
            }

            return true;
        });

        $this->assertCount(1, $capturedPayloads);
        $systemBlocks = $capturedPayloads[0]['system'] ?? [];
        $this->assertCount(2, $systemBlocks);
        $this->assertSame(['type' => 'ephemeral'], $systemBlocks[0]['cache_control'] ?? null);
        $this->assertArrayNotHasKey('cache_control', $systemBlocks[1]);

        $staticSystemText = (string) ($systemBlocks[0]['text'] ?? '');
        $dynamicSystemText = (string) ($systemBlocks[1]['text'] ?? '');

        // Prompt cache stability: date lives in dynamic Block 1 and uses Y-m-d without H:i
        $this->assertStringNotContainsString('Thời gian hiện tại:', $staticSystemText);
        $this->assertStringContainsString('Thời gian hiện tại: '.now()->format('Y-m-d'), $dynamicSystemText);
        $this->assertDoesNotMatchRegularExpression('/Thời gian hiện tại:\s*\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}/', $dynamicSystemText);

        // Rule 6: Unicode bar chart fallback + project_code / include_payables / chart instructions
        $this->assertStringContainsString('█', $staticSystemText);
        $this->assertStringContainsString('░', $staticSystemText);
        $this->assertStringContainsString('biểu đồ cột ngang', $staticSystemText);
        $this->assertStringContainsString('include_payables=true', $staticSystemText);
        $this->assertStringContainsString('bằng biểu đồ', $staticSystemText);

        // Rule 7: Default company-wide overview when scope is unspecified
        $this->assertStringContainsString('MẶC ĐỊNH', $staticSystemText);
        $this->assertStringContainsString('company_overview_report', $staticSystemText);
    }

    public function test_final_synthesis_strips_thinking_blocks_and_flattens_tool_blocks_to_prevent_http_400(): void
    {
        $user = $this->createMcpUser();
        $this->grantGlobalPermissions($user, [Permissions::PROJECT_VIEW]);
        $this->createMcpProject($user, [
            'name' => 'Dự án Thinking Sanitize',
            'code' => 'DA-2026-006',
            'status' => 'in_progress',
        ]);

        Http::fake([
            self::ANTHROPIC_URL => Http::sequence()
                ->push([
                    'id' => 'msg_thk_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'tool_use',
                    'usage' => ['input_tokens' => 150, 'output_tokens' => 80],
                    'content' => [
                        [
                            'type' => 'thinking',
                            'thinking' => 'Internal reasoning bound to tools signature...',
                            'signature' => 'sig_bound_to_original_tools_list',
                        ],
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_thk_1',
                            'name' => 'projects_list',
                            'input' => ['search' => 'DA-2026-006'],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_thk_2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'max_tokens',
                    'usage' => ['input_tokens' => 300, 'output_tokens' => 3072],
                    'content' => [
                        [
                            'type' => 'thinking',
                            'thinking' => 'Thinking truncated before finishing tool call...',
                            'signature' => 'sig_round_2',
                        ],
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_thk_2',
                            'name' => 'projects_list',
                            'input' => [],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_thk_3',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 280, 'output_tokens' => 60],
                    'content' => [
                        ['type' => 'text', 'text' => 'Tổng hợp dự án DA-2026-006 đang thi công bình thường.'],
                    ],
                ], 200),
        ]);

        /** @var ClaudeZaloAgentService $agent */
        $agent = app(ClaudeZaloAgentService::class);
        $result = $agent->handleMessage(
            user: $user,
            chatId: 'zalo_thk_chat_1',
            chatType: 'PRIVATE',
            zaloUserId: 'zuser_thk_1',
            senderName: 'Boss',
            text: 'Báo cáo doanh thu dự án DA-2026-006'
        );

        $capturedRequests = [];
        Http::assertSent(function (HttpClientRequest $req) use (&$capturedRequests): bool {
            if ($req->url() === self::ANTHROPIC_URL) {
                $capturedRequests[] = $req->data();
            }

            return true;
        });

        $this->assertCount(3, $capturedRequests);
        $this->assertArrayNotHasKey('tools', $capturedRequests[2]);

        $synthesisMessages = $capturedRequests[2]['messages'] ?? [];
        $this->assertValidAnthropicRoleAlternation($synthesisMessages);
        $encoded = json_encode($synthesisMessages, JSON_UNESCAPED_UNICODE);
        $this->assertIsString($encoded);
        $this->assertStringNotContainsString('sig_bound_to_original_tools_list', $encoded);
        $this->assertStringNotContainsString('Internal reasoning bound to tools signature', $encoded);
        $this->assertStringNotContainsString('"type":"thinking"', $encoded);
        $this->assertStringNotContainsString('"type":"tool_use"', $encoded);
        $this->assertStringNotContainsString('"type":"tool_result"', $encoded);
        $this->assertStringContainsString('[Đã gọi công cụ projects_list:', $encoded);
        $this->assertStringContainsString('[Kết quả công cụ projects_list]:', $encoded);

        $this->assertSame('Tổng hợp dự án DA-2026-006 đang thi công bình thường.', $result['reply']);
    }

    public function test_retry_after_failed_attempt_delivers_reply_while_completed_message_is_skipped_and_failed_notifies_user(): void
    {
        config([
            'zalo_bot.api_base_url' => 'https://bot-api.zaloplatforms.com',
            'zalo_bot.bot_token' => '123456:ZALO-RETRY-TOKEN',
        ]);

        $user = $this->createMcpUser();
        ZaloLink::query()->create([
            'user_id' => $user->id,
            'zalo_user_id' => 'zuser_retry_1',
            'zalo_display_name' => 'Retry User',
            'is_active' => true,
            'linked_at' => now(),
        ]);

        $chatId = 'zalo_retry_chat_1';
        $messageId = 'zmsg_retry_001';
        $traceId = 'trace-retry-abc-123';

        // Simulate attempt #1 having persisted the incoming user message before crashing without an assistant reply.
        ZaloMessage::query()->create([
            'chat_id' => $chatId,
            'chat_type' => 'PRIVATE',
            'zalo_message_id' => $messageId,
            'zalo_user_id' => 'zuser_retry_1',
            'user_id' => $user->id,
            'role' => 'user',
            'sender_name' => 'Retry User',
            'content' => 'Kiểm tra tiến độ dự án',
        ]);

        $anthropicCalls = 0;
        $sentMessages = [];
        Http::fake([
            self::ANTHROPIC_URL => function () use (&$anthropicCalls) {
                $anthropicCalls++;

                return Http::response([
                    'id' => 'msg_retry_ok',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 80, 'output_tokens' => 25],
                    'content' => [
                        ['type' => 'text', 'text' => 'Đã xử lý thành công ở lần thử lại.'],
                    ],
                ], 200);
            },
            'https://bot-api.zaloplatforms.com/*' => function (HttpClientRequest $req) use (&$sentMessages) {
                if (str_contains($req->url(), '/sendMessage')) {
                    $sentMessages[] = (string) ($req['text'] ?? '');
                }

                return Http::response(['ok' => true, 'result' => ['message_id' => 'zout_retry']], 200);
            },
        ]);

        $payload = [
            'event_name' => 'message.text.received',
            'message' => [
                'message_id' => $messageId,
                'date' => (int) (microtime(true) * 1000),
                'message_type' => 'CHAT_TEXT',
                'from' => [
                    'id' => 'zuser_retry_1',
                    'display_name' => 'Retry User',
                    'is_bot' => false,
                ],
                'chat' => [
                    'id' => $chatId,
                    'chat_type' => 'PRIVATE',
                ],
                'text' => 'Kiểm tra tiến độ dự án',
            ],
        ];

        // Attempt #2 must run and deliver the reply without duplicating the user message row.
        $job = new ProcessZaloBotUpdateJob($payload, $traceId);
        app()->call([$job, 'handle']);

        $this->assertSame(1, $anthropicCalls);
        $this->assertCount(1, $sentMessages);
        $this->assertSame('Đã xử lý thành công ở lần thử lại.', $sentMessages[0]);
        $this->assertSame(
            1,
            ZaloMessage::query()->where('chat_id', $chatId)->where('role', 'user')->where('zalo_message_id', $messageId)->count()
        );

        /** @var ZaloMessage|null $assistantMsg */
        $assistantMsg = ZaloMessage::query()
            ->where('chat_id', $chatId)
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ZaloMessage::class, $assistantMsg);
        $this->assertSame($traceId, $assistantMsg->meta['trace_id'] ?? null);
        $this->assertSame($messageId, $assistantMsg->meta['reply_to_zalo_message_id'] ?? null);

        // Duplicate webhook after completion MUST be skipped (both via Cache and via DB fallback).
        Cache::forget("zalo_bot:completed:{$messageId}");
        $dupJob = new ProcessZaloBotUpdateJob($payload, 'trace-dup-002');
        app()->call([$dupJob, 'handle']);

        $this->assertSame(1, $anthropicCalls);
        $this->assertCount(1, $sentMessages);

        // Permanently failed job sends a friendly Vietnamese error notice with trace_id.
        $failedTraceId = 'trace-failed-xyz-999';
        $failedJob = new ProcessZaloBotUpdateJob($payload, $failedTraceId);
        $failedJob->failed(new \RuntimeException('Simulated fatal worker crash'));

        $this->assertCount(2, $sentMessages);
        $this->assertStringContainsString('hệ thống gặp sự cố', $sentMessages[1]);
        $this->assertStringContainsString($failedTraceId, $sentMessages[1]);
    }

    public function test_http_429_triggers_fallback_model_and_malformed_non_json_200_is_handled_cleanly(): void
    {
        $user = $this->createMcpUser();

        /** @var ClaudeZaloAgentService $agent */
        $agent = app(ClaudeZaloAgentService::class);

        // Case 1: HTTP 429 on primary model triggers 1-shot fallback model.
        config([
            'zalo_bot.anthropic_model' => 'claude-sonnet-4-5',
            'zalo_bot.anthropic_fallback_model' => 'claude-haiku-4-5',
        ]);

        Http::fake([
            self::ANTHROPIC_URL => Http::sequence()
                ->push(['type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => 'Rate limited']], 429)
                ->push([
                    'id' => 'msg_429_fb',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 70, 'output_tokens' => 30],
                    'content' => [
                        ['type' => 'text', 'text' => 'Phản hồi từ mô hình dự phòng sau lỗi 429.'],
                    ],
                ], 200),
        ]);

        $result429 = $agent->handleMessage(
            user: $user,
            chatId: 'zalo_429_chat_1',
            chatType: 'PRIVATE',
            zaloUserId: 'zuser_429_1',
            senderName: 'User 429',
            text: 'Tổng hợp nhanh dự án',
            zaloMessageId: 'zmsg_429_1',
            traceId: 'trace-429-01'
        );

        $captured = [];
        Http::assertSent(function (HttpClientRequest $req) use (&$captured): bool {
            if ($req->url() === self::ANTHROPIC_URL) {
                $captured[] = $req->data();
            }

            return true;
        });

        $this->assertCount(2, $captured);
        $this->assertSame('claude-sonnet-4-5', $captured[0]['model'] ?? null);
        $this->assertSame('claude-haiku-4-5', $captured[1]['model'] ?? null);
        $this->assertSame('Phản hồi từ mô hình dự phòng sau lỗi 429.', $result429['reply']);

        /** @var ZaloMessage|null $msg429 */
        $msg429 = ZaloMessage::query()
            ->where('chat_id', 'zalo_429_chat_1')
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ZaloMessage::class, $msg429);
        $this->assertSame('model_fallback:http_error', $msg429->meta['recovery_mode'] ?? null);
        $this->assertSame('claude-haiku-4-5', $msg429->meta['model'] ?? null);

        // Case 2: Malformed non-JSON HTTP 200 is handled cleanly without crashing.
        config(['zalo_bot.anthropic_fallback_model' => '']);
        Http::swap(new HttpClientFactory());
        Http::fake([
            self::ANTHROPIC_URL => Http::response('<html>502 Bad Gateway proxy page</html>', 200, ['Content-Type' => 'text/html']),
        ]);

        $malformedResult = $agent->handleMessage(
            user: $user,
            chatId: 'zalo_nonjson_chat_1',
            chatType: 'PRIVATE',
            zaloUserId: 'zuser_nonjson_1',
            senderName: 'User NonJson',
            text: 'Kiểm tra kết nối'
        );

        $this->assertStringContainsString('Không thể kết nối tới AI lúc này', $malformedResult['reply']);

        /** @var ZaloMessage|null $nonJsonMsg */
        $nonJsonMsg = ZaloMessage::query()
            ->where('chat_id', 'zalo_nonjson_chat_1')
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ZaloMessage::class, $nonJsonMsg);
        $this->assertSame('network_error', $nonJsonMsg->meta['stop_reason'] ?? null);
    }

    public function test_max_tokens_with_tool_use_does_not_leak_filler_text(): void
    {
        $user = $this->createMcpUser();
        $this->grantGlobalPermissions($user, [Permissions::PROJECT_VIEW]);
        $this->createMcpProject($user, [
            'name' => 'Dự án Filler Guard',
            'code' => 'ZALO-FIL-01',
        ]);

        /** @var ClaudeZaloAgentService $agent */
        $agent = app(ClaudeZaloAgentService::class);

        // Case 1: max_tokens + tool_use on Round 0 (no prior tool results) -> must NOT leak filler text.
        Http::fake([
            self::ANTHROPIC_URL => Http::response([
                'id' => 'msg_fill_1',
                'type' => 'message',
                'role' => 'assistant',
                'stop_reason' => 'max_tokens',
                'usage' => ['input_tokens' => 90, 'output_tokens' => 2048],
                'content' => [
                    ['type' => 'text', 'text' => 'Để tôi kiểm tra dữ liệu giúp bạn ngay nhé...'],
                    [
                        'type' => 'tool_use',
                        'id' => 'toolu_fill_1',
                        'name' => 'projects_list',
                        'input' => [],
                    ],
                ],
            ], 200),
        ]);

        $resNoTools = $agent->handleMessage(
            user: $user,
            chatId: 'zalo_fill_chat_1',
            chatType: 'PRIVATE',
            zaloUserId: 'zuser_fill_1',
            senderName: 'User Fill',
            text: 'Xem tất cả dự án'
        );

        $this->assertStringNotContainsString('Để tôi kiểm tra dữ liệu', $resNoTools['reply']);
        $this->assertStringContainsString('vượt quá giới hạn độ dài', $resNoTools['reply']);

        /** @var ZaloMessage|null $fillMsg1 */
        $fillMsg1 = ZaloMessage::query()
            ->where('chat_id', 'zalo_fill_chat_1')
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ZaloMessage::class, $fillMsg1);
        $this->assertSame('max_tokens_empty_notice', $fillMsg1->meta['recovery_mode'] ?? null);

        // Case 2: max_tokens + tool_use AFTER prior tool results -> triggers final synthesis without leaking filler text.
        Http::swap(new HttpClientFactory());
        Http::fake([
            self::ANTHROPIC_URL => Http::sequence()
                ->push([
                    'id' => 'msg_fill_2a',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'tool_use',
                    'usage' => ['input_tokens' => 100, 'output_tokens' => 30],
                    'content' => [
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_fill_2a',
                            'name' => 'projects_list',
                            'input' => [],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_fill_2b',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'max_tokens',
                    'usage' => ['input_tokens' => 160, 'output_tokens' => 2048],
                    'content' => [
                        ['type' => 'text', 'text' => 'Đang gọi thêm công cụ bị cắt nửa chừng...'],
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_fill_2b',
                            'name' => 'projects_list',
                            'input' => [],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_fill_2c',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 200, 'output_tokens' => 45],
                    'content' => [
                        ['type' => 'text', 'text' => 'Tổng hợp sạch từ dữ liệu dự án ZALO-FIL-01.'],
                    ],
                ], 200),
        ]);

        $resWithTools = $agent->handleMessage(
            user: $user,
            chatId: 'zalo_fill_chat_2',
            chatType: 'PRIVATE',
            zaloUserId: 'zuser_fill_1',
            senderName: 'User Fill',
            text: 'Tổng hợp danh sách dự án'
        );

        $this->assertSame('Tổng hợp sạch từ dữ liệu dự án ZALO-FIL-01.', $resWithTools['reply']);
        $this->assertStringNotContainsString('bị cắt nửa chừng', $resWithTools['reply']);

        /** @var ZaloMessage|null $fillMsg2 */
        $fillMsg2 = ZaloMessage::query()
            ->where('chat_id', 'zalo_fill_chat_2')
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ZaloMessage::class, $fillMsg2);
        $this->assertSame('final_synthesis:max_tokens_with_tool_use', $fillMsg2->meta['recovery_mode'] ?? null);
    }

    public function test_max_tokens_with_chart_tool_use_retries_once_with_tools_and_delivers_chart_attachment(): void
    {
        config([
            'zalo_bot.charts_enabled' => true,
            'zalo_bot.intent_routing_enabled' => true,
        ]);

        $user = $this->createMcpUser();
        $this->grantGlobalPermissions($user, [Permissions::PROJECT_VIEW]);
        $this->createMcpProject($user, [
            'name' => 'Công trình Y Ơn',
            'code' => 'DA-YON-01',
        ]);

        $capturedBodies = [];
        $sequence = [
            // Round 0: fetch project list
            [
                'id' => 'msg_chart_r0',
                'type' => 'message',
                'role' => 'assistant',
                'stop_reason' => 'tool_use',
                'usage' => ['input_tokens' => 200, 'output_tokens' => 60],
                'content' => [
                    [
                        'type' => 'tool_use',
                        'id' => 'toolu_proj_0',
                        'name' => 'projects_list',
                        'input' => [],
                    ],
                ],
            ],
            // Round 1: truncated max_tokens while emitting 3 parallel chart calls
            [
                'id' => 'msg_chart_r1',
                'type' => 'message',
                'role' => 'assistant',
                'stop_reason' => 'max_tokens',
                'usage' => ['input_tokens' => 500, 'output_tokens' => 16384],
                'content' => [
                    ['type' => 'thinking', 'thinking' => 'Đang tính toán 3 biểu đồ lớn...'],
                    ['type' => 'tool_use', 'id' => 'toolu_c1', 'name' => 'zalo_render_chart', 'input' => ['title' => 'NTP']],
                    ['type' => 'tool_use', 'id' => 'toolu_c2', 'name' => 'zalo_render_chart', 'input' => ['title' => 'NCC']],
                    ['type' => 'tool_use', 'id' => 'toolu_c3', 'name' => 'zalo_render_chart', 'input' => ['title' => 'Chi phí']],
                ],
            ],
            // Round 2 (tool-enabled retry): emits 1 compact chart call -> executes & creates PNG
            [
                'id' => 'msg_chart_r2',
                'type' => 'message',
                'role' => 'assistant',
                'stop_reason' => 'tool_use',
                'usage' => ['input_tokens' => 550, 'output_tokens' => 240],
                'content' => [
                    [
                        'type' => 'tool_use',
                        'id' => 'toolu_compact_chart',
                        'name' => 'zalo_render_chart',
                        'input' => [
                            'chart_type' => 'bar',
                            'title' => 'Tổng hợp chi phí Công trình Y Ơn',
                            'unit' => 'VNĐ',
                            'labels' => ['Nhà thầu phụ', 'Nhà cung cấp', 'Chi phí khác'],
                            'series' => [
                                [
                                    'name' => 'Chi phí',
                                    'values' => [350000000, 210000000, 95000000],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            // Round 3: clean 1-line caption
            [
                'id' => 'msg_chart_r3',
                'type' => 'message',
                'role' => 'assistant',
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 620, 'output_tokens' => 40],
                'content' => [
                    ['type' => 'text', 'text' => 'Báo cáo Chi phí — Công trình Y Ơn'],
                ],
            ],
        ];
        $callIdx = 0;

        Http::swap(new HttpClientFactory());
        Http::fake([
            self::ANTHROPIC_URL => function (HttpClientRequest $req) use (&$capturedBodies, $sequence, &$callIdx) {
                $capturedBodies[] = $req->data();
                $payload = $sequence[$callIdx] ?? end($sequence);
                $callIdx++;

                return Http::response($payload, 200);
            },
        ]);

        /** @var ClaudeZaloAgentService $agent */
        $agent = app(ClaudeZaloAgentService::class);
        $res = $agent->handleMessage(
            user: $user,
            chatId: 'zalo_chart_retry_chat',
            chatType: 'GROUP',
            zaloUserId: 'zuser_chart_retry',
            senderName: 'Thịnh Nguyễn',
            text: 'Báo cáo chi tiết chi phí nhà thầu phụ, nhà cung cấp và chi phí dự án bằng biểu đồ công trình Y Ơn'
        );

        $this->assertSame('Báo cáo Chi phí — Công trình Y Ơn', $res['reply']);
        $this->assertCount(1, $res['attachments']);
        $this->assertSame('photo', $res['attachments'][0]['type'] ?? null);
        $this->assertNotEmpty($res['attachments'][0]['url'] ?? '');

        // Verify Round 2 (index 2) was called WITH tools enabled and 16384 max_tokens, without invalid truncated assistant turn
        $this->assertCount(4, $capturedBodies);
        $this->assertSame(16384, $capturedBodies[0]['max_tokens'] ?? null);
        $this->assertNotEmpty($capturedBodies[2]['tools'] ?? []);
        $retryMessages = $capturedBodies[2]['messages'] ?? [];
        $lastRetryMsg = end($retryMessages);
        $this->assertSame('user', $lastRetryMsg['role'] ?? null);
        $serializedRetry = json_encode($lastRetryMsg, JSON_UNESCAPED_UNICODE) ?: '';
        $this->assertStringContainsString('max_tokens', $serializedRetry);
        $this->assertStringNotContainsString('toolu_c1', json_encode($retryMessages, JSON_UNESCAPED_UNICODE) ?: '');

        /** @var ZaloMessage|null $savedMsg */
        $savedMsg = ZaloMessage::query()
            ->where('chat_id', 'zalo_chart_retry_chat')
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ZaloMessage::class, $savedMsg);
        $this->assertSame('max_tokens_tool_retry', $savedMsg->meta['recovery_mode'] ?? null);
    }
}
