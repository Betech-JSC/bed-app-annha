<?php

declare(strict_types=1);

namespace Tests\Feature\Telegram;

use App\Constants\Permissions;
use App\Events\NotificationSent;
use App\Jobs\ProcessTelegramUpdateJob;
use App\Jobs\SendNotificationJob;
use App\Models\ActivityLog;
use App\Models\Cost;
use App\Models\CostGroup;
use App\Models\TelegramLink;
use App\Models\TelegramMessage;
use App\Models\TelegramPendingAction;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Mcp\McpTestCase;

class TelegramBotFlowTest extends McpTestCase
{
    private const BOT_TOKEN = '123456:TEST-BOT-TOKEN';

    private const BOT_USERNAME = 'bed_annha_bot';

    private const GROUP_CHAT_ID = '-1001234567890';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'telegram.enabled' => true,
            'telegram.bot_token' => self::BOT_TOKEN,
            'telegram.bot_username' => self::BOT_USERNAME,
            'telegram.webhook_secret' => 'test-secret-token',
            'telegram.allowed_chat_ids' => [self::GROUP_CHAT_ID, '770001'],
            'telegram.allow_write' => false,
            'telegram.allow_approve' => false,
            'telegram.anthropic_api_key' => 'sk-ant-test-key-12345',
            'telegram.anthropic_model' => 'claude-sonnet-4-5',
            'telegram.anthropic_version' => '2023-06-01',
            'telegram.anthropic_max_tokens' => 1024,
            'telegram.max_tool_rounds' => 6,
            'telegram.history_limit' => 16,
            'telegram.pending_action_ttl_minutes' => 10,
        ]);
    }

    /**
     * Execute ProcessTelegramUpdateJob synchronously through the container.
     *
     * @param  array<string, mixed>  $update
     */
    private function runUpdateJob(array $update): void
    {
        $job = new ProcessTelegramUpdateJob($update);
        app()->call([$job, 'handle']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function makeMessageUpdate(
        string $text,
        string|int $chatId = self::GROUP_CHAT_ID,
        string $chatType = 'supergroup',
        string|int $telegramUserId = '555100',
        ?int $messageId = 101,
        ?int $threadId = null,
        array $overrides = []
    ): array {
        $message = array_merge([
            'message_id' => $messageId,
            'from' => [
                'id' => $telegramUserId,
                'is_bot' => false,
                'first_name' => 'Minh',
                'last_name' => 'Tran',
                'username' => 'minh_tran',
            ],
            'chat' => [
                'id' => $chatId,
                'type' => $chatType,
            ],
            'date' => time(),
            'text' => $text,
        ], $overrides);

        if ($threadId !== null) {
            $message['message_thread_id'] = $threadId;
        }

        return [
            'update_id' => random_int(1000, 999999),
            'message' => $message,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function makeCallbackUpdate(
        string $callbackData,
        string|int $fromUserId,
        string $callbackQueryId = 'cbq-001',
        string|int $chatId = self::GROUP_CHAT_ID,
        int $messageId = 202
    ): array {
        return [
            'update_id' => random_int(1000, 999999),
            'callback_query' => [
                'id' => $callbackQueryId,
                'from' => [
                    'id' => $fromUserId,
                    'is_bot' => false,
                    'first_name' => 'Approver',
                ],
                'message' => [
                    'message_id' => $messageId,
                    'chat' => [
                        'id' => $chatId,
                        'type' => 'supergroup',
                    ],
                ],
                'data' => $callbackData,
            ],
        ];
    }

    private function linkUserDirectly(User $user, string $telegramUserId): TelegramLink
    {
        return TelegramLink::query()->create([
            'user_id' => $user->id,
            'telegram_user_id' => $telegramUserId,
            'telegram_username' => 'tg_'.$user->id,
            'telegram_display_name' => $user->name,
            'is_active' => true,
            'linked_at' => now(),
        ]);
    }

    private function createProjectCost(int $projectId, int $creatorId, string $status = 'pending_management_approval'): Cost
    {
        $costGroup = CostGroup::create([
            'name' => 'Nhóm chi phí TG '.Str::random(5),
            'code' => 'TG-CG-'.Str::upper(Str::random(5)),
            'is_active' => true,
            'created_by' => $creatorId,
        ]);

        return Cost::create([
            'project_id' => $projectId,
            'cost_group_id' => $costGroup->id,
            'name' => 'Chi phí Telegram '.Str::random(5),
            'amount' => 25000000,
            'cost_date' => now()->toDateString(),
            'category' => 'construction_materials',
            'status' => $status,
            'created_by' => $creatorId,
        ]);
    }

    public function test_built_in_commands_chatid_start_help_and_clear_work(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 999]], 200),
        ]);

        // Seed history messages to verify /clear deletes only this chat+thread
        TelegramMessage::query()->create([
            'chat_id' => self::GROUP_CHAT_ID,
            'thread_id' => '77',
            'role' => 'user',
            'content' => 'Old message in topic 77',
        ]);
        TelegramMessage::query()->create([
            'chat_id' => self::GROUP_CHAT_ID,
            'thread_id' => '88',
            'role' => 'user',
            'content' => 'Message in topic 88 should remain',
        ]);

        $this->runUpdateJob($this->makeMessageUpdate('/chatid', self::GROUP_CHAT_ID, 'supergroup', '555101', 10, 77));
        $this->runUpdateJob($this->makeMessageUpdate('/start', self::GROUP_CHAT_ID, 'supergroup', '555101', 11, 77));
        $this->runUpdateJob($this->makeMessageUpdate('/help', self::GROUP_CHAT_ID, 'supergroup', '555101', 12, 77));
        $this->runUpdateJob($this->makeMessageUpdate('/clear', self::GROUP_CHAT_ID, 'supergroup', '555101', 13, 77));

        $sentTexts = [];
        Http::assertSent(function (HttpClientRequest $request) use (&$sentTexts): bool {
            if (str_ends_with($request->url(), '/sendMessage')) {
                $sentTexts[] = (string) ($request->data()['text'] ?? '');
            }

            return true;
        });

        // No Anthropic calls for built-in commands
        Http::assertNotSent(fn (HttpClientRequest $req): bool => str_contains($req->url(), 'api.anthropic.com'));

        $this->assertCount(4, $sentTexts);
        $this->assertStringContainsString('Chat ID: '.self::GROUP_CHAT_ID, $sentTexts[0]);
        $this->assertStringContainsString('Telegram User ID: 555101', $sentTexts[0]);
        $this->assertStringContainsString('Thread (Topic) ID: 77', $sentTexts[0]);
        $this->assertStringContainsString('Trợ lý AI ERP BED An Nha', $sentTexts[1]);
        $this->assertStringContainsString('/link <MÃ>', $sentTexts[2]);
        $this->assertStringContainsString('Đã xóa lịch sử hội thoại (1 tin nhắn)', $sentTexts[3]);

        $this->assertSame(0, TelegramMessage::query()->where('chat_id', self::GROUP_CHAT_ID)->where('thread_id', '77')->count());
        $this->assertSame(1, TelegramMessage::query()->where('chat_id', self::GROUP_CHAT_ID)->where('thread_id', '88')->count());
    }

    public function test_artisan_link_user_code_and_telegram_link_command_bind_account_and_clear_code(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 999]], 200),
        ]);

        $user = $this->createMcpUser();

        $exitCode = Artisan::call('telegram:link-user', [
            'user' => $user->email,
            '--code' => true,
        ]);
        $this->assertSame(0, $exitCode);

        $link = TelegramLink::query()->where('user_id', $user->id)->first();
        $this->assertInstanceOf(TelegramLink::class, $link);
        $this->assertNotEmpty($link->link_code);
        $this->assertNull($link->telegram_user_id);

        $code = (string) $link->link_code;

        $this->runUpdateJob($this->makeMessageUpdate("/link {$code}", self::GROUP_CHAT_ID, 'supergroup', '88990011'));

        $link->refresh();
        $this->assertSame('88990011', $link->telegram_user_id);
        $this->assertNull($link->link_code);
        $this->assertNull($link->link_code_expires_at);
        $this->assertNotNull($link->linked_at);
        $this->assertTrue((bool) $link->is_active);

        Http::assertSent(function (HttpClientRequest $request) use ($user): bool {
            return str_ends_with($request->url(), '/sendMessage')
                && str_contains((string) ($request->data()['text'] ?? ''), 'Liên kết thành công')
                && str_contains((string) ($request->data()['text'] ?? ''), $user->email);
        });
    }

    public function test_group_message_without_mention_prefix_or_reply_is_ignored_with_zero_outbound_calls(): void
    {
        Http::fake();

        $user = $this->createMcpUser();
        $this->linkUserDirectly($user, '555200');

        $this->runUpdateJob($this->makeMessageUpdate(
            'Chào cả nhóm, hôm nay họp lúc 14h nhé',
            self::GROUP_CHAT_ID,
            'supergroup',
            '555200'
        ));

        Http::assertNothingSent();
    }

    public function test_group_message_with_mention_from_unlinked_user_replies_with_link_instructions_and_zero_anthropic_calls(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 999]], 200),
        ]);

        $this->runUpdateJob($this->makeMessageUpdate(
            '@'.self::BOT_USERNAME.' xem danh sách dự án',
            self::GROUP_CHAT_ID,
            'supergroup',
            '999888777'
        ));

        Http::assertNotSent(fn (HttpClientRequest $req): bool => str_contains($req->url(), 'api.anthropic.com'));

        Http::assertSent(function (HttpClientRequest $request): bool {
            $text = (string) ($request->data()['text'] ?? '');

            return str_ends_with($request->url(), '/sendMessage')
                && str_contains($text, 'chưa được liên kết')
                && str_contains($text, '/link <MÃ_LIÊN_KẾT>');
        });
    }

    public function test_claude_multi_turn_tool_use_executes_projects_list_saves_history_and_replies(): void
    {
        $user = $this->createMcpUser();
        $this->grantGlobalPermissions($user, [Permissions::PROJECT_VIEW]);
        $this->linkUserDirectly($user, '555300');

        $project = $this->createMcpProject($user, [
            'name' => 'Dự án Biệt Thự An Nhà TG',
            'code' => 'TG-PROJ-001',
            'status' => 'in_progress',
        ]);

        $anthropicRequests = [];

        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::sequence()
                ->push([
                    'id' => 'msg_round_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'tool_use',
                    'content' => [
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_projects_1',
                            'name' => 'projects_list',
                            'input' => [
                                'search' => 'TG-PROJ-001',
                            ],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_round_2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => "• Dự án Biệt Thự An Nhà TG (TG-PROJ-001) — Đang thi công.",
                        ],
                    ],
                ], 200),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 500]], 200),
        ]);

        $this->runUpdateJob($this->makeMessageUpdate(
            '@'.self::BOT_USERNAME.' xem danh sách dự án',
            self::GROUP_CHAT_ID,
            'supergroup',
            '555300',
            301
        ));

        Http::assertSent(function (HttpClientRequest $request) use (&$anthropicRequests): bool {
            if ($request->url() === 'https://api.anthropic.com/v1/messages') {
                $anthropicRequests[] = $request->data();
            }

            return true;
        });

        // Must have called Anthropic twice (round 1 tool_use, round 2 final summary)
        $this->assertCount(2, $anthropicRequests);

        // Round 2 messages must include the tool_result from actual McpToolBridgeService execution
        $round2Messages = $anthropicRequests[1]['messages'] ?? [];
        $lastMessage = end($round2Messages);
        $this->assertSame('user', $lastMessage['role'] ?? null);
        $toolResultBlock = $lastMessage['content'][0] ?? [];
        $this->assertSame('tool_result', $toolResultBlock['type'] ?? null);
        $this->assertSame('toolu_projects_1', $toolResultBlock['tool_use_id'] ?? null);
        $this->assertFalse($toolResultBlock['is_error'] ?? true);
        $decodedToolContent = json_decode((string) ($toolResultBlock['content'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        $returnedCodes = array_column($decodedToolContent['data'] ?? [], 'code');
        $returnedNames = array_column($decodedToolContent['data'] ?? [], 'name');
        $this->assertContains($project->code, $returnedCodes);
        $this->assertContains($project->name, $returnedNames);

        // Conversation history saved (user + assistant)
        $savedMessages = TelegramMessage::query()
            ->where('chat_id', self::GROUP_CHAT_ID)
            ->orderBy('id')
            ->get();
        $this->assertCount(2, $savedMessages);
        $this->assertSame('user', $savedMessages[0]->role);
        $this->assertSame('xem danh sách dự án', $savedMessages[0]->content);
        $this->assertSame('assistant', $savedMessages[1]->role);
        $this->assertStringContainsString('TG-PROJ-001', $savedMessages[1]->content);
        $this->assertContains('projects_list', $savedMessages[1]->meta['tools'] ?? []);

        // Telegram API received sendChatAction + sendMessage with final Vietnamese summary
        Http::assertSent(fn (HttpClientRequest $req): bool => str_ends_with($req->url(), '/sendChatAction'));
        Http::assertSent(function (HttpClientRequest $req): bool {
            return str_ends_with($req->url(), '/sendMessage')
                && str_contains((string) ($req->data()['text'] ?? ''), 'Dự án Biệt Thự An Nhà TG');
        });
    }

    public function test_unauthorized_user_gets_authorization_error_in_tool_result_without_leaked_data(): void
    {
        $owner = $this->createMcpUser();
        $secretProject = $this->createMcpProject($owner, [
            'name' => 'Secret Confidential Project XYZ',
            'code' => 'SECRET-999',
        ]);

        // Unprivileged user with NO project.view permission and NOT assigned to $secretProject
        $unprivilegedUser = $this->createMcpUser();
        $this->linkUserDirectly($unprivilegedUser, '555400');

        $anthropicRequests = [];

        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::sequence()
                ->push([
                    'id' => 'msg_unauth_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'tool_use',
                    'content' => [
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_proj_get_1',
                            'name' => 'projects_get',
                            'input' => [
                                'project_id' => $secretProject->id,
                            ],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_unauth_2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => 'Bạn không có quyền xem dự án này.',
                        ],
                    ],
                ], 200),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 501]], 200),
        ]);

        $this->runUpdateJob($this->makeMessageUpdate(
            '@'.self::BOT_USERNAME." xem chi tiết dự án {$secretProject->id}",
            self::GROUP_CHAT_ID,
            'supergroup',
            '555400'
        ));

        Http::assertSent(function (HttpClientRequest $request) use (&$anthropicRequests): bool {
            if ($request->url() === 'https://api.anthropic.com/v1/messages') {
                $anthropicRequests[] = $request->data();
            }

            return true;
        });

        $this->assertCount(2, $anthropicRequests);
        $round2Messages = $anthropicRequests[1]['messages'] ?? [];
        $lastMessage = end($round2Messages);
        $toolResultBlock = $lastMessage['content'][0] ?? [];

        $this->assertSame('tool_result', $toolResultBlock['type'] ?? null);
        $this->assertTrue($toolResultBlock['is_error'] ?? false);
        $toolContent = (string) ($toolResultBlock['content'] ?? '');
        $this->assertStringContainsString(Permissions::PROJECT_VIEW, $toolContent);
        $this->assertStringNotContainsString('Secret Confidential Project XYZ', $toolContent);
        $this->assertStringNotContainsString('SECRET-999', $toolContent);
    }

    public function test_approval_tool_dry_run_creates_pending_action_inline_keyboard_and_live_confirm_writes_telegram_audit(): void
    {
        config([
            'telegram.allow_write' => true,
            'telegram.allow_approve' => true,
        ]);

        Queue::fake([SendNotificationJob::class]);
        Event::fake([NotificationSent::class]);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $approver = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $approver, [
            Permissions::COST_APPROVE_MANAGEMENT,
        ], $creator);
        $this->linkUserDirectly($approver, '555500');

        $cost = $this->createProjectCost($project->id, $creator->id, 'pending_management_approval');

        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::sequence()
                ->push([
                    'id' => 'msg_approve_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'tool_use',
                    'content' => [
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_approve_1',
                            'name' => 'approval_transition',
                            'input' => [
                                'type' => 'project_cost',
                                'id' => $cost->id,
                                'action' => 'approve',
                                'notes' => 'Duyệt qua Telegram Bot',
                            ],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_approve_2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => "Đã chạy thử duyệt chi phí #{$cost->id}. Vui lòng bấm nút ✅ Xác nhận để thực thi.",
                        ],
                    ],
                ], 200),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 700]], 200),
        ]);

        // Step 1: Approver asks bot to approve cost -> dry_run runs, pending action created, inline keyboard attached
        $this->runUpdateJob($this->makeMessageUpdate(
            '@'.self::BOT_USERNAME." duyệt chi phí #{$cost->id}",
            self::GROUP_CHAT_ID,
            'supergroup',
            '555500'
        ));

        // Dry run must NOT have mutated cost status yet
        $this->assertSame('pending_management_approval', $cost->fresh()->status);

        /** @var TelegramPendingAction|null $pendingAction */
        $pendingAction = TelegramPendingAction::query()
            ->where('telegram_user_id', '555500')
            ->where('tool_name', 'approval_transition')
            ->latest('created_at')
            ->first();

        $this->assertInstanceOf(TelegramPendingAction::class, $pendingAction);
        $this->assertSame('pending', $pendingAction->status);
        $this->assertSame($approver->id, $pendingAction->user_id);
        $this->assertTrue((bool) ($pendingAction->arguments['confirmed_by_human'] ?? false));
        $this->assertFalse((bool) ($pendingAction->arguments['dry_run'] ?? true));

        // Verify sendMessage attached inline_keyboard with confirm:<id> and cancel:<id>
        Http::assertSent(function (HttpClientRequest $req) use ($pendingAction): bool {
            if (! str_ends_with($req->url(), '/sendMessage')) {
                return false;
            }
            $keyboard = $req->data()['reply_markup']['inline_keyboard'] ?? [];
            if (! isset($keyboard[0][0]['callback_data'], $keyboard[0][1]['callback_data'])) {
                return false;
            }

            return $keyboard[0][0]['callback_data'] === "confirm:{$pendingAction->id}"
                && $keyboard[0][1]['callback_data'] === "cancel:{$pendingAction->id}";
        });

        // Step 2: Another Telegram user tries to click confirm:<id> -> rejected with show_alert=true, still pending
        $this->runUpdateJob($this->makeCallbackUpdate(
            "confirm:{$pendingAction->id}",
            '999999', // different user
            'cbq-wrong-user',
            self::GROUP_CHAT_ID,
            700
        ));

        $pendingAction->refresh();
        $this->assertSame('pending', $pendingAction->status);
        $this->assertSame('pending_management_approval', $cost->fresh()->status);

        Http::assertSent(function (HttpClientRequest $req): bool {
            return str_ends_with($req->url(), '/answerCallbackQuery')
                && ($req->data()['callback_query_id'] ?? null) === 'cbq-wrong-user'
                && ($req->data()['show_alert'] ?? false) === true;
        });

        // Step 3: Original creator clicks confirm:<id> -> live execution, status confirmed, editMessageText, audit log
        $this->runUpdateJob($this->makeCallbackUpdate(
            "confirm:{$pendingAction->id}",
            '555500',
            'cbq-confirm-ok',
            self::GROUP_CHAT_ID,
            700
        ));

        $pendingAction->refresh();
        $this->assertSame('confirmed', $pendingAction->status);
        $this->assertNotNull($pendingAction->resolved_at);

        // Cost status transitioned from pending_management_approval -> pending_accountant_approval
        $this->assertNotSame('pending_management_approval', $cost->fresh()->status);

        // Message was edited with success confirmation
        Http::assertSent(function (HttpClientRequest $req): bool {
            return str_ends_with($req->url(), '/editMessageText')
                && ($req->data()['message_id'] ?? null) === 700
                && str_contains((string) ($req->data()['text'] ?? ''), 'Đã thực thi `approval_transition` thành công');
        });

        // Verify activity_logs captured _mcp.transport = 'telegram'
        $auditLog = ActivityLog::query()
            ->where('log_type', 'mcp_audit')
            ->where('action', 'mcp:approval_transition')
            ->where('subject_id', $cost->id)
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ActivityLog::class, $auditLog);
        $this->assertSame('telegram', $auditLog->new_values['_mcp']['transport'] ?? null);
        $this->assertSame($approver->id, $auditLog->user_id);
    }

    public function test_original_creator_can_cancel_pending_action_via_inline_keyboard(): void
    {
        config([
            'telegram.allow_write' => true,
            'telegram.allow_approve' => true,
        ]);

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 701]], 200),
        ]);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $approver = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $approver, [
            Permissions::COST_APPROVE_MANAGEMENT,
        ], $creator);
        $this->linkUserDirectly($approver, '555600');

        $cost = $this->createProjectCost($project->id, $creator->id, 'pending_management_approval');

        $pendingAction = TelegramPendingAction::query()->create([
            'chat_id' => self::GROUP_CHAT_ID,
            'thread_id' => null,
            'telegram_user_id' => '555600',
            'user_id' => $approver->id,
            'tool_name' => 'approval_transition',
            'arguments' => [
                'type' => 'project_cost',
                'id' => $cost->id,
                'action' => 'approve',
                'dry_run' => false,
                'confirmed_by_human' => true,
            ],
            'preview_text' => 'Dry run preview',
            'status' => 'pending',
            'expires_at' => now()->addMinutes(10),
        ]);

        $this->runUpdateJob($this->makeCallbackUpdate(
            "cancel:{$pendingAction->id}",
            '555600',
            'cbq-cancel-1',
            self::GROUP_CHAT_ID,
            701
        ));

        $pendingAction->refresh();
        $this->assertSame('cancelled', $pendingAction->status);
        $this->assertNotNull($pendingAction->resolved_at);
        $this->assertSame('pending_management_approval', $cost->fresh()->status);

        Http::assertSent(function (HttpClientRequest $req): bool {
            return str_ends_with($req->url(), '/editMessageText')
                && ($req->data()['message_id'] ?? null) === 701
                && str_contains((string) ($req->data()['text'] ?? ''), 'Đã hủy thao tác `approval_transition`');
        });
    }
}
