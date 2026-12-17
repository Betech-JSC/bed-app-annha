<?php

declare(strict_types=1);

namespace Tests\Feature\ZaloBot;

use App\Constants\Permissions;
use App\Jobs\ProcessZaloBotUpdateJob;
use App\Models\User;
use App\Models\ZaloLink;
use App\Models\ZaloMessage;
use App\Models\ZaloUserPreference;
use App\Services\ZaloBot\ClaudeZaloAgentService;
use App\Services\ZaloBot\ZaloIntentRouterService;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Mcp\McpTestCase;

class ZaloModelSelectionTest extends McpTestCase
{
    private const BOT_TOKEN = '123456:ZALO-MODEL-TOKEN';

    private const CHAT_ID = 'zalo_model_chat_01';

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
            'zalo_bot.model_selection_enabled' => true,
            'zalo_bot.anthropic_api_key' => 'sk-ant-test-model-key',
            'zalo_bot.anthropic_model' => 'claude-sonnet-4-5',
            'zalo_bot.models.fast' => 'claude-haiku-4-5',
            'zalo_bot.models.reasoning' => 'claude-sonnet-4-5',
            'zalo_bot.models.premium' => 'claude-opus-4-1',
            'zalo_bot.anthropic_version' => '2023-06-01',
            'zalo_bot.anthropic_max_tokens' => 2048,
            'zalo_bot.max_tool_rounds' => 6,
            'zalo_bot.history_limit' => 16,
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

    private function sendZaloCommand(string $text, string $zaloUserId, string $chatId = self::CHAT_ID): void
    {
        $job = new ProcessZaloBotUpdateJob([
            'event_name' => 'message.text.received',
            'message' => [
                'message_id' => 'zmsg_model_'.Str::lower(Str::random(12)),
                'date' => (int) (microtime(true) * 1000),
                'message_type' => 'CHAT_TEXT',
                'from' => [
                    'id' => $zaloUserId,
                    'display_name' => 'Model Tester',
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

    public function test_model_command_full_lifecycle_menu_selection_reset_and_pref_display(): void
    {
        $user = $this->createMcpUser(['name' => 'Nguyễn Văn Minh']);
        $this->linkUser($user, 'zuser_model_1');

        $sentMessages = [];
        Http::fake([
            'https://bot-api.zaloplatforms.com/*' => function (HttpClientRequest $req) use (&$sentMessages) {
                $sentMessages[] = (string) ($req->data()['text'] ?? '');

                return Http::response(['ok' => true], 200);
            },
        ]);

        // 1. /model shows menu with Auto active
        $this->sendZaloCommand('/model', 'zuser_model_1');
        $menuText = end($sentMessages);
        $this->assertStringContainsString('Chọn model AI', $menuText);
        $this->assertStringContainsString('1. auto', $menuText);
        $this->assertStringContainsString('2. haiku', $menuText);
        $this->assertStringContainsString('3. sonnet', $menuText);
        $this->assertStringContainsString('4. opus', $menuText);
        $this->assertStringContainsString('✓', $menuText);

        // 2. /model 2 -> haiku
        $this->sendZaloCommand('/model 2', 'zuser_model_1');
        $this->assertStringContainsString('Haiku', (string) end($sentMessages));
        $this->assertSame(
            'haiku',
            ZaloUserPreference::query()->where('user_id', $user->id)->first()?->preferences['preferred_model'] ?? null
        );

        // 3. /model sonnet -> sonnet
        $this->sendZaloCommand('/model sonnet', 'zuser_model_1');
        $this->assertStringContainsString('Sonnet', (string) end($sentMessages));
        $this->assertSame(
            'sonnet',
            ZaloUserPreference::query()->where('user_id', $user->id)->first()?->preferences['preferred_model'] ?? null
        );

        // 4. /model opus -> opus
        $this->sendZaloCommand('/model opus', 'zuser_model_1');
        $this->assertStringContainsString('Opus', (string) end($sentMessages));
        $this->assertSame(
            'opus',
            ZaloUserPreference::query()->where('user_id', $user->id)->first()?->preferences['preferred_model'] ?? null
        );

        // 5. /pref shows current selected model
        $this->sendZaloCommand('/pref', 'zuser_model_1');
        $prefText = (string) end($sentMessages);
        $this->assertStringContainsString('Opus', $prefText);

        // 6. /model set haiku -> haiku
        $this->sendZaloCommand('/model set haiku', 'zuser_model_1');
        $this->assertStringContainsString('Haiku', (string) end($sentMessages));
        $this->assertSame(
            'haiku',
            ZaloUserPreference::query()->where('user_id', $user->id)->first()?->preferences['preferred_model'] ?? null
        );

        // 7. /model auto -> null (auto mode)
        $this->sendZaloCommand('/model auto', 'zuser_model_1');
        $this->assertStringContainsString('Tự động', (string) end($sentMessages));
        $this->assertNull(
            ZaloUserPreference::query()->where('user_id', $user->id)->first()?->preferences['preferred_model'] ?? null
        );

        // 8. /model opus then /model reset -> null (auto mode)
        $this->sendZaloCommand('/model opus', 'zuser_model_1');
        $this->assertSame('opus', ZaloUserPreference::query()->where('user_id', $user->id)->first()?->preferences['preferred_model'] ?? null);

        $this->sendZaloCommand('/model reset', 'zuser_model_1');
        $this->assertStringContainsString('Tự động', (string) end($sentMessages));
        $this->assertNull(
            ZaloUserPreference::query()->where('user_id', $user->id)->first()?->preferences['preferred_model'] ?? null
        );
    }

    public function test_invalid_or_unlisted_model_and_unlinked_user_are_rejected(): void
    {
        $user = $this->createMcpUser();
        $this->linkUser($user, 'zuser_model_sec');

        $sentMessages = [];
        Http::fake([
            'https://bot-api.zaloplatforms.com/*' => function (HttpClientRequest $req) use (&$sentMessages) {
                $sentMessages[] = (string) ($req->data()['text'] ?? '');

                return Http::response(['ok' => true], 200);
            },
        ]);

        // Unlinked user rejection
        $this->sendZaloCommand('/model sonnet', 'zuser_unlinked_999');
        $this->assertStringContainsString('chưa liên kết ERP', (string) end($sentMessages));

        // Security allowlist: reject arbitrary/unlisted model strings & out-of-range indices
        foreach (['/model gpt-4o', '/model claude-3-5-sonnet-20241022', '/model 99', '/model 0'] as $invalidCmd) {
            $this->sendZaloCommand($invalidCmd, 'zuser_model_sec');
            $this->assertStringContainsString('Model không hợp lệ', (string) end($sentMessages));
        }

        $pref = ZaloUserPreference::query()->where('user_id', $user->id)->first();
        $this->assertNull($pref?->preferences['preferred_model'] ?? null);
    }

    public function test_natural_language_save_user_preference_tool_sets_preferred_model(): void
    {
        $user = $this->createMcpUser();

        Http::fake([
            self::ANTHROPIC_URL => Http::sequence()
                ->push([
                    'id' => 'msg_nl_pref_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'tool_use',
                    'usage' => ['input_tokens' => 110, 'output_tokens' => 40],
                    'content' => [
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_pref_model_1',
                            'name' => 'zalo_save_user_preference',
                            'input' => [
                                'preferred_model' => 'opus',
                            ],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_nl_pref_2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 130, 'output_tokens' => 30],
                    'content' => [
                        ['type' => 'text', 'text' => 'Đã lưu lựa chọn model Claude Opus 4.1 cho bạn.'],
                    ],
                ], 200),
        ]);

        /** @var ClaudeZaloAgentService $agent */
        $agent = app(ClaudeZaloAgentService::class);
        $result = $agent->handleMessage(
            user: $user,
            chatId: 'zalo_nl_model_chat',
            chatType: 'PRIVATE',
            zaloUserId: 'zuser_nl_model',
            senderName: 'NL User',
            text: 'Từ giờ hãy dùng model Opus trả lời cho tôi'
        );

        $this->assertSame('Đã lưu lựa chọn model Claude Opus 4.1 cho bạn.', $result['reply']);
        $this->assertSame([], $result['pending_actions']);
        $this->assertSame(
            'opus',
            ZaloUserPreference::query()->where('user_id', $user->id)->first()?->preferences['preferred_model'] ?? null
        );
    }

    public function test_user_selected_model_overrides_intent_router_and_records_meta(): void
    {
        $user = $this->createMcpUser();
        $this->grantGlobalPermissions($user, [Permissions::PROJECT_VIEW]);

        ZaloUserPreference::query()->create([
            'user_id' => $user->id,
            'preferences' => ['preferred_model' => 'opus'],
        ]);

        $capturedPayload = null;
        Http::fake([
            self::ANTHROPIC_URL => function (HttpClientRequest $req) use (&$capturedPayload) {
                $capturedPayload = $req->data();

                return Http::response([
                    'id' => 'msg_override_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 100, 'output_tokens' => 30],
                    'content' => [
                        ['type' => 'text', 'text' => 'Danh sách dự án đã được tổng hợp bằng Opus.'],
                    ],
                ], 200);
            },
        ]);

        /** @var ClaudeZaloAgentService $agent */
        $agent = app(ClaudeZaloAgentService::class);
        // Prompt routes to quick_lookup (which normally uses claude-haiku-4-5),
        // but user preference 'opus' must override it to claude-opus-4-1.
        $result = $agent->handleMessage(
            user: $user,
            chatId: 'zalo_override_chat',
            chatType: 'PRIVATE',
            zaloUserId: 'zuser_override',
            senderName: 'Opus User',
            text: 'Danh sách dự án đang thi công'
        );

        $this->assertSame('Danh sách dự án đã được tổng hợp bằng Opus.', $result['reply']);
        $this->assertIsArray($capturedPayload);
        $this->assertSame('claude-opus-4-1', $capturedPayload['model'] ?? null);

        /** @var ZaloMessage|null $assistantMsg */
        $assistantMsg = ZaloMessage::query()
            ->where('chat_id', 'zalo_override_chat')
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ZaloMessage::class, $assistantMsg);
        $this->assertSame(ZaloIntentRouterService::PROFILE_QUICK_LOOKUP, $assistantMsg->meta['intent_profile'] ?? null);
        $this->assertSame('claude-opus-4-1', $assistantMsg->meta['selected_model'] ?? null);
        $this->assertSame('user_preference', $assistantMsg->meta['model_source'] ?? null);
    }
}
