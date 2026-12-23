<?php

declare(strict_types=1);

namespace Tests\Feature\ZaloBot;

use App\Constants\Permissions;
use App\Events\NotificationSent;
use App\Jobs\ProcessZaloBotUpdateJob;
use App\Jobs\SendNotificationJob;
use App\Models\ActivityLog;
use App\Models\Cost;
use App\Models\CostGroup;
use App\Models\User;
use App\Models\ZaloLink;
use App\Models\ZaloMessage;
use App\Models\ZaloPendingAction;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Mcp\McpTestCase;

class ZaloBotFlowTest extends McpTestCase
{
    private const BOT_TOKEN = '123456:ZALO-FLOW-TOKEN';

    private const BOT_NAME = 'Bot AnNhaERP';

    private const GROUP_CHAT_ID = 'zalo_group_001';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'zalo_bot.enabled' => true,
            'zalo_bot.api_base_url' => 'https://bot-api.zaloplatforms.com',
            'zalo_bot.bot_token' => self::BOT_TOKEN,
            'zalo_bot.bot_name' => self::BOT_NAME,
            'zalo_bot.webhook_secret' => 'zalo-flow-secret',
            'zalo_bot.allowed_chat_ids' => [self::GROUP_CHAT_ID, 'zalo_private_001'],
            'zalo_bot.allow_write' => false,
            'zalo_bot.allow_approve' => false,
            'zalo_bot.anthropic_api_key' => 'sk-ant-test-zalo-key',
            'zalo_bot.anthropic_model' => 'claude-sonnet-4-5',
            'zalo_bot.anthropic_version' => '2023-06-01',
            'zalo_bot.anthropic_max_tokens' => 1024,
            'zalo_bot.max_tool_rounds' => 6,
            'zalo_bot.history_limit' => 16,
            'zalo_bot.pending_action_ttl_minutes' => 10,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function runZaloJob(array $payload): void
    {
        $job = new ProcessZaloBotUpdateJob($payload);
        app()->call([$job, 'handle']);
    }

    /**
     * @return array<string, mixed>
     */
    private function makeZaloPayload(
        string $text,
        string $chatId = self::GROUP_CHAT_ID,
        string $chatType = 'GROUP',
        string $zaloUserId = 'zuser_100',
        ?string $messageId = null,
        string $displayName = 'Minh Tran'
    ): array {
        return [
            'event_name' => 'message.text.received',
            'message' => [
                'message_id' => $messageId ?? ('zmsg_'.Str::lower(Str::random(12))),
                'date' => (int) (microtime(true) * 1000),
                'message_type' => 'CHAT_TEXT',
                'from' => [
                    'id' => $zaloUserId,
                    'display_name' => $displayName,
                    'is_bot' => false,
                ],
                'chat' => [
                    'id' => $chatId,
                    'chat_type' => $chatType,
                ],
                'text' => $text,
            ],
        ];
    }

    private function linkZaloUser(User $user, string $zaloUserId): ZaloLink
    {
        return ZaloLink::query()->create([
            'user_id' => $user->id,
            'zalo_user_id' => $zaloUserId,
            'zalo_display_name' => $user->name,
            'is_active' => true,
            'linked_at' => now(),
        ]);
    }

    private function createProjectCost(int $projectId, int $creatorId, string $status = 'pending_management_approval'): Cost
    {
        $costGroup = CostGroup::create([
            'name' => 'Nhóm chi phí Zalo '.Str::random(5),
            'code' => 'ZL-CG-'.Str::upper(Str::random(5)),
            'is_active' => true,
            'created_by' => $creatorId,
        ]);

        return Cost::create([
            'project_id' => $projectId,
            'cost_group_id' => $costGroup->id,
            'name' => 'Chi phí Zalo '.Str::random(5),
            'amount' => 30000000,
            'cost_date' => now()->toDateString(),
            'category' => 'construction_materials',
            'status' => $status,
            'created_by' => $creatorId,
        ]);
    }

    public function test_built_in_commands_chatid_start_help_clear_and_unlinked_prompt(): void
    {
        config(['zalo_bot.require_admin_approval' => false]);

        Http::fake([
            'https://bot-api.zaloplatforms.com/*' => Http::response(['ok' => true, 'result' => ['message_id' => 'out_1']], 200),
        ]);

        $linkedUser = $this->createMcpUser();
        $this->linkZaloUser($linkedUser, 'zuser_101');

        ZaloMessage::query()->create([
            'chat_id' => self::GROUP_CHAT_ID,
            'chat_type' => 'GROUP',
            'role' => 'user',
            'content' => 'Old Zalo message',
        ]);
        ZaloMessage::query()->create([
            'chat_id' => 'zalo_other_chat',
            'chat_type' => 'PRIVATE',
            'role' => 'user',
            'content' => 'Other chat message should remain',
        ]);

        $this->runZaloJob($this->makeZaloPayload('/chatid', self::GROUP_CHAT_ID, 'GROUP', 'zuser_101'));
        $this->runZaloJob($this->makeZaloPayload('/start', self::GROUP_CHAT_ID, 'GROUP', 'zuser_101'));
        $this->runZaloJob($this->makeZaloPayload('/help', self::GROUP_CHAT_ID, 'GROUP', 'zuser_101'));
        $this->runZaloJob($this->makeZaloPayload('/clear', self::GROUP_CHAT_ID, 'GROUP', 'zuser_101'));
        $this->runZaloJob($this->makeZaloPayload('xem danh sách dự án', self::GROUP_CHAT_ID, 'GROUP', 'zuser_unlinked_999'));

        $sentTexts = [];
        Http::assertSent(function (HttpClientRequest $request) use (&$sentTexts): bool {
            if (str_ends_with($request->url(), '/sendMessage')) {
                $sentTexts[] = (string) ($request->data()['text'] ?? '');
            }

            return true;
        });

        Http::assertNotSent(fn (HttpClientRequest $req): bool => str_contains($req->url(), 'api.anthropic.com'));

        $this->assertCount(5, $sentTexts);
        $this->assertStringContainsString('Chat ID: '.self::GROUP_CHAT_ID, $sentTexts[0]);
        $this->assertStringContainsString('Loại hội thoại: GROUP', $sentTexts[0]);
        $this->assertStringContainsString('Trợ lý AI ERP BED An Nha (Zalo Bot)', $sentTexts[1]);
        $this->assertStringContainsString('XN <MÃ> / HUY <MÃ>', $sentTexts[2]);
        $this->assertStringContainsString('Đã xóa lịch sử hội thoại (1 tin nhắn)', $sentTexts[3]);
        $this->assertStringContainsString('Để bắt đầu hỏi Bot An Nhà', $sentTexts[4]);
        $this->assertStringContainsString('/link 0912345678', $sentTexts[4]);

        $this->assertSame(0, ZaloMessage::query()->where('chat_id', self::GROUP_CHAT_ID)->count());
        $this->assertSame(1, ZaloMessage::query()->where('chat_id', 'zalo_other_chat')->count());
    }

    public function test_artisan_link_user_code_and_zalo_link_command_bind_account_and_clear_code(): void
    {
        Http::fake([
            'https://bot-api.zaloplatforms.com/*' => Http::response(['ok' => true], 200),
        ]);

        $user = $this->createMcpUser();

        $exitCode = Artisan::call('zalo-bot:link-user', [
            'user' => $user->email,
            '--code' => true,
        ]);
        $this->assertSame(0, $exitCode);

        $link = ZaloLink::query()->where('user_id', $user->id)->first();
        $this->assertInstanceOf(ZaloLink::class, $link);
        $this->assertNotEmpty($link->link_code);
        $this->assertNull($link->zalo_user_id);

        $code = (string) $link->link_code;

        $this->runZaloJob($this->makeZaloPayload(
            "/link {$code}",
            'zalo_private_001',
            'PRIVATE',
            'zuser_bound_777',
            null,
            'Nguyen Van A'
        ));

        $link->refresh();
        $this->assertSame('zuser_bound_777', $link->zalo_user_id);
        $this->assertSame('Nguyen Van A', $link->zalo_display_name);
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

    public function test_retry_deduplication_processes_duplicate_message_id_only_once(): void
    {
        $user = $this->createMcpUser();
        $this->linkZaloUser($user, 'zuser_dedup_1');

        $anthropicCalls = 0;

        Http::fake([
            'https://api.anthropic.com/v1/messages' => function () use (&$anthropicCalls) {
                $anthropicCalls++;

                return Http::response([
                    'id' => 'msg_dedup_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'content' => [
                        ['type' => 'text', 'text' => 'Xin chào, tôi đã nhận được câu hỏi của bạn.'],
                    ],
                ], 200);
            },
            'https://bot-api.zaloplatforms.com/*' => Http::response(['ok' => true], 200),
        ]);

        $duplicatePayload = $this->makeZaloPayload(
            'Chào bot',
            'zalo_private_001',
            'PRIVATE',
            'zuser_dedup_1',
            'zmsg_fixed_retry_id_001'
        );

        // Run twice with identical message_id (simulating Zalo webhook retry)
        $this->runZaloJob($duplicatePayload);
        $this->runZaloJob($duplicatePayload);

        $this->assertSame(1, $anthropicCalls);
        $this->assertSame(
            1,
            ZaloMessage::query()->where('zalo_message_id', 'zmsg_fixed_retry_id_001')->count()
        );
    }

    public function test_long_assistant_reply_over_2500_chars_is_chunked_into_multiple_send_message_calls_under_1900_chars(): void
    {
        $user = $this->createMcpUser();
        $this->linkZaloUser($user, 'zuser_chunk_1');

        // Build a 2,700+ char multi-line Vietnamese reply
        $longReply = implode("\n", array_fill(0, 45, '- Dự án An Nhà: hạng mục hoàn thiện nội thất tầng 2 đạt 85% tiến độ.'));
        $this->assertGreaterThan(2500, mb_strlen($longReply, 'UTF-8'));

        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::response([
                'id' => 'msg_long_1',
                'type' => 'message',
                'role' => 'assistant',
                'stop_reason' => 'end_turn',
                'content' => [
                    ['type' => 'text', 'text' => $longReply],
                ],
            ], 200),
            'https://bot-api.zaloplatforms.com/*' => Http::response(['ok' => true], 200),
        ]);

        $this->runZaloJob($this->makeZaloPayload(
            'Báo cáo chi tiết toàn bộ hạng mục',
            'zalo_private_001',
            'PRIVATE',
            'zuser_chunk_1'
        ));

        $sentChunks = [];
        Http::assertSent(function (HttpClientRequest $req) use (&$sentChunks): bool {
            if (str_ends_with($req->url(), '/sendMessage')) {
                $sentChunks[] = (string) ($req->data()['text'] ?? '');
            }

            return true;
        });

        $this->assertGreaterThanOrEqual(2, count($sentChunks));
        foreach ($sentChunks as $chunk) {
            $this->assertLessThanOrEqual(1900, mb_strlen($chunk, 'UTF-8'));
            $this->assertNotSame('', $chunk);
        }
    }

    public function test_claude_multi_turn_projects_list_executes_under_linked_user(): void
    {
        $authorizedUser = $this->createMcpUser();
        $this->grantGlobalPermissions($authorizedUser, [Permissions::PROJECT_VIEW]);
        $this->linkZaloUser($authorizedUser, 'zuser_auth_proj');

        $project = $this->createMcpProject($authorizedUser, [
            'name' => 'Dự án Nhà Phố Zalo Test',
            'code' => 'ZALO-PROJ-01',
            'status' => 'in_progress',
        ]);

        $authRequests = [];

        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::sequence()
                ->push([
                    'id' => 'msg_z_r1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'tool_use',
                    'content' => [
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_z_proj_list',
                            'name' => 'projects_list',
                            'input' => ['search' => 'ZALO-PROJ-01'],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_z_r2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'content' => [
                        ['type' => 'text', 'text' => '- Dự án Nhà Phố Zalo Test (ZALO-PROJ-01) đang thi công.'],
                    ],
                ], 200),
            'https://bot-api.zaloplatforms.com/*' => Http::response(['ok' => true], 200),
        ]);

        $this->runZaloJob($this->makeZaloPayload(
            '@'.self::BOT_NAME.' xem danh sách dự án',
            self::GROUP_CHAT_ID,
            'GROUP',
            'zuser_auth_proj'
        ));

        Http::assertSent(function (HttpClientRequest $req) use (&$authRequests): bool {
            if ($req->url() === 'https://api.anthropic.com/v1/messages') {
                $authRequests[] = $req->data();
            }

            return true;
        });

        $this->assertCount(2, $authRequests);
        $round2Msgs = $authRequests[1]['messages'] ?? [];
        $lastMsg = end($round2Msgs);
        $toolResult = $lastMsg['content'][0] ?? [];
        $this->assertSame('tool_result', $toolResult['type'] ?? null);
        $this->assertFalse($toolResult['is_error'] ?? true);

        $decoded = json_decode((string) ($toolResult['content'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        $this->assertContains($project->code, array_column($decoded['data'] ?? [], 'code'));
    }

    public function test_unauthorized_user_gets_rbac_denial_on_projects_get_without_leaked_data(): void
    {
        $owner = $this->createMcpUser();
        $project = $this->createMcpProject($owner, [
            'name' => 'Dự án Bảo Mật Zalo',
            'code' => 'ZALO-SECRET-99',
        ]);

        $unprivilegedUser = $this->createMcpUser();
        $this->linkZaloUser($unprivilegedUser, 'zuser_unauth_proj');

        $unauthRequests = [];

        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::sequence()
                ->push([
                    'id' => 'msg_z_unauth_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'tool_use',
                    'content' => [
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_z_proj_get',
                            'name' => 'projects_get',
                            'input' => ['project_id' => $project->id],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_z_unauth_2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'content' => [
                        ['type' => 'text', 'text' => 'Bạn không có quyền xem dự án này.'],
                    ],
                ], 200),
            'https://bot-api.zaloplatforms.com/*' => Http::response(['ok' => true], 200),
        ]);

        $this->runZaloJob($this->makeZaloPayload(
            "xem chi tiết dự án {$project->id}",
            'zalo_private_001',
            'PRIVATE',
            'zuser_unauth_proj'
        ));

        Http::assertSent(function (HttpClientRequest $req) use (&$unauthRequests): bool {
            if ($req->url() === 'https://api.anthropic.com/v1/messages') {
                $unauthRequests[] = $req->data();
            }

            return true;
        });

        $this->assertCount(2, $unauthRequests);
        $uRound2 = $unauthRequests[1]['messages'] ?? [];
        $uLast = end($uRound2);
        $uToolResult = $uLast['content'][0] ?? [];
        $this->assertTrue($uToolResult['is_error'] ?? false);
        $uContent = (string) ($uToolResult['content'] ?? '');
        $this->assertStringContainsString(Permissions::PROJECT_VIEW, $uContent);
        $this->assertStringNotContainsString('ZALO-SECRET-99', $uContent);
    }

    public function test_approval_transition_dry_run_text_confirmation_ownership_live_audit_and_cancel(): void
    {
        config([
            'zalo_bot.allow_write' => true,
            'zalo_bot.allow_approve' => true,
        ]);

        Queue::fake([SendNotificationJob::class]);
        Event::fake([NotificationSent::class]);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $approver = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $approver, [
            Permissions::COST_APPROVE_MANAGEMENT,
        ], $creator);
        $this->linkZaloUser($approver, 'zuser_approver_500');

        $cost = $this->createProjectCost($project->id, $creator->id, 'pending_management_approval');

        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::sequence()
                ->push([
                    'id' => 'msg_z_app_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'tool_use',
                    'content' => [
                        [
                            'type' => 'tool_use',
                            'id' => 'toolu_z_app_1',
                            'name' => 'approval_transition',
                            'input' => [
                                'type' => 'project_cost',
                                'id' => $cost->id,
                                'action' => 'approve',
                                'notes' => 'Duyệt qua Zalo Bot',
                            ],
                        ],
                    ],
                ], 200)
                ->push([
                    'id' => 'msg_z_app_2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'content' => [
                        ['type' => 'text', 'text' => "Đã chạy thử duyệt chi phí #{$cost->id}."],
                    ],
                ], 200),
            'https://bot-api.zaloplatforms.com/*' => Http::response(['ok' => true], 200),
        ]);

        // Step 1: Approver triggers approval_transition -> dry_run runs, ZaloPendingAction created, reply has XN/HUY <CODE>
        $this->runZaloJob($this->makeZaloPayload(
            '@'.self::BOT_NAME." duyệt chi phí #{$cost->id}",
            self::GROUP_CHAT_ID,
            'GROUP',
            'zuser_approver_500'
        ));

        $this->assertSame('pending_management_approval', $cost->fresh()->status);

        /** @var ZaloPendingAction|null $pendingAction */
        $pendingAction = ZaloPendingAction::query()
            ->where('zalo_user_id', 'zuser_approver_500')
            ->where('tool_name', 'approval_transition')
            ->latest('created_at')
            ->first();

        $this->assertInstanceOf(ZaloPendingAction::class, $pendingAction);
        $this->assertSame('pending', $pendingAction->status);
        $confirmCode = (string) $pendingAction->confirm_code;
        $this->assertMatchesRegularExpression('/^\d{4}$/', $confirmCode);

        Http::assertSent(function (HttpClientRequest $req) use ($confirmCode): bool {
            $text = (string) ($req->data()['text'] ?? '');

            return str_ends_with($req->url(), '/sendMessage')
                && str_contains($text, "XN {$confirmCode}")
                && str_contains($text, "HUY {$confirmCode}");
        });

        // Step 2: Another Zalo user tries XN <CODE> -> rejected, stays pending
        $this->runZaloJob($this->makeZaloPayload(
            "XN {$confirmCode}",
            self::GROUP_CHAT_ID,
            'GROUP',
            'zuser_impostor_999'
        ));

        $pendingAction->refresh();
        $this->assertSame('pending', $pendingAction->status);
        $this->assertSame('pending_management_approval', $cost->fresh()->status);

        Http::assertSent(function (HttpClientRequest $req): bool {
            return str_ends_with($req->url(), '/sendMessage')
                && str_contains((string) ($req->data()['text'] ?? ''), 'Chỉ người tạo yêu cầu mới có quyền xác nhận hoặc hủy lệnh này.');
        });

        // Step 3: Original creator sends XN <CODE> -> live execution + confirmed + activity_logs _mcp.transport = 'zalo'
        $this->runZaloJob($this->makeZaloPayload(
            "XN {$confirmCode}",
            self::GROUP_CHAT_ID,
            'GROUP',
            'zuser_approver_500'
        ));

        $pendingAction->refresh();
        $this->assertSame('confirmed', $pendingAction->status);
        $this->assertNotNull($pendingAction->resolved_at);
        $this->assertNotSame('pending_management_approval', $cost->fresh()->status);

        $auditLog = ActivityLog::query()
            ->where('log_type', 'mcp_audit')
            ->where('action', 'mcp:approval_transition')
            ->where('subject_id', $cost->id)
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ActivityLog::class, $auditLog);
        $this->assertSame('zalo', $auditLog->new_values['_mcp']['transport'] ?? null);
        $this->assertSame($approver->id, $auditLog->user_id);

        // Step 4: Original creator sends HUY <CODE> on a separate pending action -> cancelled
        $secondCost = $this->createProjectCost($project->id, $creator->id, 'pending_management_approval');
        $cancelAction = ZaloPendingAction::query()->create([
            'confirm_code' => '8842',
            'chat_id' => self::GROUP_CHAT_ID,
            'zalo_user_id' => 'zuser_approver_500',
            'user_id' => $approver->id,
            'tool_name' => 'approval_transition',
            'arguments' => [
                'type' => 'project_cost',
                'id' => $secondCost->id,
                'action' => 'approve',
                'dry_run' => false,
                'confirmed_by_human' => true,
            ],
            'preview_text' => 'Dry run preview',
            'status' => 'pending',
            'expires_at' => now()->addMinutes(10),
        ]);

        $this->runZaloJob($this->makeZaloPayload(
            'HUY 8842',
            self::GROUP_CHAT_ID,
            'GROUP',
            'zuser_approver_500'
        ));

        $cancelAction->refresh();
        $this->assertSame('cancelled', $cancelAction->status);
        $this->assertNotNull($cancelAction->resolved_at);
        $this->assertSame('pending_management_approval', $secondCost->fresh()->status);

        Http::assertSent(function (HttpClientRequest $req): bool {
            return str_ends_with($req->url(), '/sendMessage')
                && str_contains((string) ($req->data()['text'] ?? ''), 'Đã hủy thao tác approval_transition (mã 8842)');
        });
    }

    public function test_empty_tool_use_input_is_encoded_as_json_object_in_round_two(): void
    {
        $user = $this->createMcpUser();
        $this->grantGlobalPermissions($user, [Permissions::PROJECT_VIEW]);
        $this->linkZaloUser($user, 'zuser_empty_input_1');

        $roundBodies = [];
        $callCount = 0;

        Http::fake([
            'https://api.anthropic.com/v1/messages' => function (HttpClientRequest $request) use (&$roundBodies, &$callCount) {
                $callCount++;
                $roundBodies[] = $request->body();

                if ($callCount === 1) {
                    return Http::response([
                        'id' => 'msg_empty_in_r1',
                        'type' => 'message',
                        'role' => 'assistant',
                        'stop_reason' => 'tool_use',
                        'content' => [
                            ['type' => 'text', 'text' => 'Để tôi kiểm tra danh sách dự án.'],
                            [
                                'type' => 'tool_use',
                                'id' => 'toolu_empty_input_01',
                                'name' => 'projects_list',
                                'input' => new \stdClass(),
                            ],
                        ],
                    ], 200);
                }

                return Http::response([
                    'id' => 'msg_empty_in_r2',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'content' => [
                        ['type' => 'text', 'text' => 'Đã tra cứu xong danh sách dự án.'],
                    ],
                ], 200);
            },
            'https://bot-api.zaloplatforms.com/*' => Http::response(['ok' => true], 200),
        ]);

        $this->runZaloJob($this->makeZaloPayload(
            'Liệt kê dự án',
            'zalo_private_001',
            'PRIVATE',
            'zuser_empty_input_1'
        ));

        $this->assertSame(2, $callCount);
        $this->assertCount(2, $roundBodies);
        $this->assertStringContainsString('"input":{}', $roundBodies[1]);
        $this->assertStringNotContainsString('"input":[]', $roundBodies[1]);
    }
}
