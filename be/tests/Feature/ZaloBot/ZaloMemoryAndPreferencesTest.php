<?php

declare(strict_types=1);

namespace Tests\Feature\ZaloBot;

use App\Jobs\ProcessZaloBotUpdateJob;
use App\Models\User;
use App\Models\ZaloChatSummary;
use App\Models\ZaloLink;
use App\Models\ZaloMessage;
use App\Models\ZaloPendingAction;
use App\Models\ZaloUserPreference;
use App\Services\ZaloBot\ClaudeZaloAgentService;
use App\Services\ZaloBot\ZaloConversationSummaryService;
use App\Services\ZaloBot\ZaloUserPreferenceService;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Mcp\McpTestCase;

class ZaloMemoryAndPreferencesTest extends McpTestCase
{
    private const BOT_TOKEN = '123456:ZALO-MEM-TOKEN';

    private const CHAT_ID = 'zalo_mem_chat_01';

    private const ANTHROPIC_URL = 'https://api.anthropic.com/v1/messages';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'zalo_bot.enabled' => true,
            'zalo_bot.api_base_url' => 'https://bot-api.zaloplatforms.com',
            'zalo_bot.bot_token' => self::BOT_TOKEN,
            'zalo_bot.bot_name' => 'Bot AnNhaERP',
            'zalo_bot.anthropic_api_key' => 'sk-ant-test-mem-key',
            'zalo_bot.anthropic_model' => 'claude-sonnet-4-5',
            'zalo_bot.anthropic_version' => '2023-06-01',
            'zalo_bot.anthropic_max_tokens' => 2048,
            'zalo_bot.max_tool_rounds' => 6,
            'zalo_bot.history_limit' => 6,
            'zalo_bot.summary_batch_size' => 4,
            'zalo_bot.summary_model' => 'claude-haiku-4-5',
            'zalo_bot.charts_enabled' => false,
            'zalo_bot.allow_write' => false,
            'zalo_bot.allow_approve' => false,
        ]);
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

    private function runCommand(string $text, string $zaloUserId, string $chatId = self::CHAT_ID): void
    {
        $job = new ProcessZaloBotUpdateJob([
            'event_name' => 'message.text.received',
            'message' => [
                'message_id' => 'zmsg_mem_'.Str::lower(Str::random(12)),
                'date' => (int) (microtime(true) * 1000),
                'message_type' => 'CHAT_TEXT',
                'from' => [
                    'id' => $zaloUserId,
                    'display_name' => 'Lê Hoàng Nam',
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

    public function test_pref_commands_full_lifecycle_and_invalid_input_vietnamese_hint(): void
    {
        $user = $this->createMcpUser();
        $zaloUserId = 'zuser_pref_01';
        $this->linkUser($user, $zaloUserId);

        $sentTexts = [];
        Http::fake([
            'https://bot-api.zaloplatforms.com/*' => function (HttpClientRequest $req) use (&$sentTexts) {
                if (str_contains($req->url(), '/sendMessage')) {
                    $sentTexts[] = (string) ($req['text'] ?? '');
                }

                return Http::response(['ok' => true, 'result' => ['message_id' => 'zout']], 200);
            },
        ]);

        /** @var ZaloUserPreferenceService $prefService */
        $prefService = app(ZaloUserPreferenceService::class);

        // /pref show (defaults)
        $this->runCommand('/pref show', $zaloUserId);
        $this->assertStringContainsString('Tùy chọn cá nhân', end($sentTexts));

        // /pref set unit billion
        $this->runCommand('/pref set unit billion', $zaloUserId);
        $this->assertSame('billion', $prefService->getForUser($user)['currency_unit'] ?? null);

        // /pref set style executive
        $this->runCommand('/pref set style executive', $zaloUserId);
        $this->assertSame('executive', $prefService->getForUser($user)['response_style'] ?? null);

        // /pref set scope my_projects
        $this->runCommand('/pref set scope my_projects', $zaloUserId);
        $this->assertSame('my_projects', $prefService->getForUser($user)['default_scope'] ?? null);

        // /pref set chart text
        $this->runCommand('/pref set chart text', $zaloUserId);
        $this->assertSame('text', $prefService->getForUser($user)['chart_preference'] ?? null);

        // /pref note Luon bao cao theo ty dong
        $this->runCommand('/pref note Luon bao cao theo ty dong', $zaloUserId);
        $this->assertSame(['Luon bao cao theo ty dong'], $prefService->getForUser($user)['custom_notes'] ?? null);

        // /pref delnote 1
        $this->runCommand('/pref delnote 1', $zaloUserId);
        $this->assertArrayNotHasKey('custom_notes', $prefService->getForUser($user));

        // Invalid input returns helpful Vietnamese hint
        $this->runCommand('/pref set unit bitcoin', $zaloUserId);
        $invalidReply = end($sentTexts);
        $this->assertStringContainsString('không hợp lệ', mb_strtolower($invalidReply, 'UTF-8'));
        $this->assertStringContainsString('billion', $invalidReply);

        $this->runCommand('/pref unknowncmd', $zaloUserId);
        $this->assertStringContainsString('Cú pháp /pref', end($sentTexts));

        // /pref reset clears persisted record
        $this->runCommand('/pref reset', $zaloUserId);
        $this->assertSame([], $prefService->getForUser($user));
        $this->assertDatabaseMissing('zalo_user_preferences', ['user_id' => $user->id]);
    }

    public function test_virtual_tool_zalo_save_user_preference_executes_without_xn_confirmation(): void
    {
        $user = $this->createMcpUser();

        Http::fake([
            self::ANTHROPIC_URL => Http::sequence()
                ->push([
                    'id' => 'msg_pref_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'tool_use',
                    'usage' => ['input_tokens' => 110, 'output_tokens' => 65],
                    'content' => [
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_pref_1',
                            'name' => 'zalo_save_user_preference',
                            'input' => [
                                'currency_unit' => 'billion',
                                'response_style' => 'executive',
                                'add_note' => 'Ưu tiên nêu rủi ro chậm tiến độ trước',
                            ],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_pref_2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 180, 'output_tokens' => 45],
                    'content' => [
                        ['type' => 'text', 'text' => 'Đã ghi nhớ tùy chọn báo cáo theo tỷ đồng và phong cách điều hành cho bạn.'],
                    ],
                ], 200),
        ]);

        /** @var ClaudeZaloAgentService $agent */
        $agent = app(ClaudeZaloAgentService::class);
        $result = $agent->handleMessage(
            user: $user,
            chatId: 'zalo_pref_tool_chat',
            chatType: 'PRIVATE',
            zaloUserId: 'zuser_pref_tool',
            senderName: 'Lê Hoàng Nam',
            text: 'Từ nay hãy báo cáo theo đơn vị tỷ đồng và ngắn gọn kiểu điều hành nhé',
            zaloMessageId: 'zmsg_pref_tool_1'
        );

        // Must NOT require XN confirmation
        $this->assertSame([], $result['pending_actions']);
        $this->assertSame(0, ZaloPendingAction::query()->where('chat_id', 'zalo_pref_tool_chat')->count());
        $this->assertStringContainsString('tỷ đồng', $result['reply']);

        // Must be persisted in zalo_user_preferences
        /** @var ZaloUserPreference|null $record */
        $record = ZaloUserPreference::query()->where('user_id', $user->id)->first();
        $this->assertInstanceOf(ZaloUserPreference::class, $record);
        $this->assertSame('billion', $record->preferences['currency_unit'] ?? null);
        $this->assertSame('executive', $record->preferences['response_style'] ?? null);
        $this->assertContains('Ưu tiên nêu rủi ro chậm tiến độ trước', $record->preferences['custom_notes'] ?? []);
    }

    public function test_anthropic_request_uses_two_system_blocks_preserving_prompt_cache(): void
    {
        $user = $this->createMcpUser();
        $chatId = 'zalo_cache_blocks_chat';

        /** @var ZaloUserPreferenceService $prefService */
        $prefService = app(ZaloUserPreferenceService::class);
        $prefService->updateForUser($user, [
            'currency_unit' => 'billion',
            'response_style' => 'executive',
            'custom_notes' => ['MARKER_PREF_UNIQUE_98765'],
        ]);

        ZaloChatSummary::query()->create([
            'chat_id' => $chatId,
            'summary' => 'MARKER_SUMMARY_UNIQUE_54321: Đang theo dõi dự án DA-09.',
            'summarized_up_to_message_id' => 10,
            'message_count' => 8,
        ]);

        $capturedPayload = null;
        Http::fake([
            self::ANTHROPIC_URL => function (HttpClientRequest $req) use (&$capturedPayload) {
                $capturedPayload = $req->data();

                return Http::response([
                    'id' => 'msg_cache_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 100, 'output_tokens' => 30],
                    'content' => [
                        ['type' => 'text', 'text' => 'Xin chào, tôi đã nắm ngữ cảnh của bạn.'],
                    ],
                ], 200);
            },
        ]);

        /** @var ClaudeZaloAgentService $agent */
        $agent = app(ClaudeZaloAgentService::class);
        $agent->handleMessage(
            user: $user,
            chatId: $chatId,
            chatType: 'PRIVATE',
            zaloUserId: 'zuser_cache_1',
            senderName: $user->name,
            text: 'Chào bot',
            zaloMessageId: 'zmsg_cache_1'
        );

        $this->assertIsArray($capturedPayload);
        $system = $capturedPayload['system'] ?? null;
        $this->assertIsArray($system);
        $this->assertCount(2, $system, 'Anthropic request must have exactly 2 system blocks.');

        // Block 0: ephemeral cached, NO user preferences or chat summary
        $block0 = $system[0];
        $this->assertSame('text', $block0['type'] ?? null);
        $this->assertSame(['type' => 'ephemeral'], $block0['cache_control'] ?? null);
        $this->assertStringNotContainsString('MARKER_PREF_UNIQUE_98765', (string) ($block0['text'] ?? ''));
        $this->assertStringNotContainsString('MARKER_SUMMARY_UNIQUE_54321', (string) ($block0['text'] ?? ''));

        // Block 1: NO cache_control, DOES contain XML-wrapped user preferences + chat summary
        $block1 = $system[1];
        $this->assertSame('text', $block1['type'] ?? null);
        $this->assertArrayNotHasKey('cache_control', $block1);
        $block1Text = (string) ($block1['text'] ?? '');
        $this->assertStringContainsString('<user_preferences>', $block1Text);
        $this->assertStringContainsString('</user_preferences>', $block1Text);
        $this->assertStringContainsString('<conversation_summary>', $block1Text);
        $this->assertStringContainsString('</conversation_summary>', $block1Text);
        $this->assertStringContainsString('MARKER_PREF_UNIQUE_98765', $block1Text);
        $this->assertStringContainsString('MARKER_SUMMARY_UNIQUE_54321', $block1Text);
    }

    public function test_conversation_summary_service_summarizes_overflow_messages_and_clear_deletes_both(): void
    {
        $user = $this->createMcpUser();
        $zaloUserId = 'zuser_summary_01';
        $chatId = 'zalo_summary_chat_01';
        $this->linkUser($user, $zaloUserId);

        // history_limit = 6, summary_batch_size = 4 => threshold = 10; seed 12 messages
        $messages = [];
        for ($i = 1; $i <= 12; $i++) {
            $messages[] = ZaloMessage::query()->create([
                'chat_id' => $chatId,
                'chat_type' => 'PRIVATE',
                'zalo_message_id' => "zmsg_hist_{$i}",
                'user_id' => $user->id,
                'zalo_user_id' => $i % 2 === 1 ? $zaloUserId : null,
                'sender_name' => $i % 2 === 1 ? $user->name : 'Bot',
                'role' => $i % 2 === 1 ? 'user' : 'assistant',
                'content' => "Nội dung trao đổi số {$i} về dự án DA-0{$i}",
            ]);
        }

        Http::fake([
            self::ANTHROPIC_URL => Http::response([
                'id' => 'msg_sum_1',
                'type' => 'message',
                'role' => 'assistant',
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 120, 'output_tokens' => 40],
                'content' => [
                    ['type' => 'text', 'text' => 'Người dùng đã hỏi về các dự án DA-01 đến DA-06 và cần theo dõi tiến độ.'],
                ],
            ], 200),
            'https://bot-api.zaloplatforms.com/*' => Http::response(['ok' => true, 'result' => ['message_id' => 'zout']], 200),
        ]);

        /** @var ZaloConversationSummaryService $summaryService */
        $summaryService = app(ZaloConversationSummaryService::class);
        $summary = $summaryService->maybeSummarize($chatId);

        $this->assertInstanceOf(ZaloChatSummary::class, $summary);
        $this->assertStringContainsString('DA-01 đến DA-06', $summary->summary);
        // 12 total - 6 kept raw = 6 older messages summarized (up to message index 5)
        $this->assertSame(6, $summary->message_count);
        $this->assertSame($messages[5]->id, $summary->summarized_up_to_message_id);

        $this->assertDatabaseHas('zalo_chat_summaries', ['chat_id' => $chatId]);

        // Now run /clear -> MUST delete BOTH ZaloMessage rows AND ZaloChatSummary for that chat_id
        $this->runCommand('/clear', $zaloUserId, $chatId);

        $this->assertSame(0, ZaloMessage::query()->where('chat_id', $chatId)->count());
        $this->assertDatabaseMissing('zalo_chat_summaries', ['chat_id' => $chatId]);
    }

    public function test_custom_notes_strips_ascii_control_chars_and_unlinked_clear_is_rejected_and_project_none_unsets(): void
    {
        $user = $this->createMcpUser();
        $linkedZaloId = 'zuser_sec_linked_01';
        $unlinkedZaloId = 'zuser_sec_unlinked_99';
        $chatId = 'zalo_sec_chat_01';
        $this->linkUser($user, $linkedZaloId);

        /** @var ZaloUserPreferenceService $prefService */
        $prefService = app(ZaloUserPreferenceService::class);

        // 1) ASCII control characters are stripped from custom_notes
        $prefService->addNote($user, "Báo cáo\x00\x07\x1Btheo\r\nquý\x7F");
        $storedNotes = $prefService->getForUser($user)['custom_notes'] ?? [];
        $this->assertCount(1, $storedNotes);
        $this->assertSame('Báo cáo theo quý', $storedNotes[0]);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $storedNotes[0]);

        // 2) Unlinked user running /clear is rejected and cannot wipe chat history or summary
        ZaloMessage::query()->create([
            'chat_id' => $chatId,
            'chat_type' => 'GROUP',
            'zalo_message_id' => 'zmsg_keep_1',
            'user_id' => $user->id,
            'zalo_user_id' => $linkedZaloId,
            'sender_name' => $user->name,
            'role' => 'user',
            'content' => 'Tin nhắn quan trọng cần giữ lại',
        ]);
        ZaloChatSummary::query()->create([
            'chat_id' => $chatId,
            'summary' => 'Tóm tắt quan trọng không được xóa bởi người lạ.',
            'summarized_up_to_message_id' => 1,
            'message_count' => 5,
        ]);

        $sentTexts = [];
        Http::fake([
            'https://bot-api.zaloplatforms.com/*' => function (HttpClientRequest $req) use (&$sentTexts) {
                if (str_contains($req->url(), '/sendMessage')) {
                    $sentTexts[] = (string) ($req['text'] ?? '');
                }

                return Http::response(['ok' => true, 'result' => ['message_id' => 'zout']], 200);
            },
        ]);

        $this->runCommand('/clear', $unlinkedZaloId, $chatId);

        $this->assertStringContainsString('chưa liên kết ERP', (string) end($sentTexts));
        $this->assertSame(1, ZaloMessage::query()->where('chat_id', $chatId)->count());
        $this->assertDatabaseHas('zalo_chat_summaries', ['chat_id' => $chatId]);

        // 3) /pref set project <id> sets default_project_id, and /pref set project none unsets it
        $this->runCommand('/pref set project 42', $linkedZaloId, $chatId);
        $this->assertSame(42, $prefService->getForUser($user)['default_project_id'] ?? null);

        $this->runCommand('/pref set project none', $linkedZaloId, $chatId);
        $this->assertArrayNotHasKey('default_project_id', $prefService->getForUser($user));
    }
}
