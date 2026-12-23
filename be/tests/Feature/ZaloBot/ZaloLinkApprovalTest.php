<?php

declare(strict_types=1);

namespace Tests\Feature\ZaloBot;

use App\Jobs\ProcessZaloBotUpdateJob;
use App\Models\User;
use App\Models\ZaloLink;
use App\Models\ZaloPendingAction;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Mcp\McpTestCase;

class ZaloLinkApprovalTest extends McpTestCase
{
    private const BOT_TOKEN = '123456:ZALO-LINK-APPROVAL-TOKEN';

    private const GROUP_CHAT_ID = 'zgr_annha_team_001';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'zalo_bot.enabled' => true,
            'zalo_bot.api_base_url' => 'https://bot-api.zaloplatforms.com',
            'zalo_bot.bot_token' => self::BOT_TOKEN,
            'zalo_bot.bot_name' => 'Bot AnNhaERP',
            'zalo_bot.admin_zalo_user_ids' => [],
            'zalo_bot.admin_erp_user_ids' => [],
            'zalo_bot.require_admin_approval' => true,
            'zalo_bot.link_approval_ttl_minutes' => 30,
            'zalo_bot.anthropic_api_key' => 'sk-ant-test-approval-key',
            'zalo_bot.anthropic_model' => 'claude-sonnet-4-5',
            'zalo_bot.intent_routing_enabled' => false,
        ]);
    }

    private function linkUser(User $user, string $zaloUserId, ?string $displayName = null, bool $active = true): ZaloLink
    {
        return ZaloLink::query()->create([
            'user_id' => $user->id,
            'zalo_user_id' => $zaloUserId,
            'zalo_display_name' => $displayName ?? $user->name,
            'is_active' => $active,
            'linked_at' => now(),
        ]);
    }

    /**
     * Dispatch a Zalo message and return all outgoing sendMessage payloads as [['chat_id' => ..., 'text' => ...]].
     *
     * @param  array<string, bool>  $failingChatIds  Optional map of chat_id => true to simulate Zalo DM failure.
     * @return array<int, array{chat_id: string, text: string}>
     */
    private function dispatchZaloText(
        string $text,
        string $zaloUserId,
        string $displayName = 'Tester',
        string $chatId = self::GROUP_CHAT_ID,
        string $chatType = 'GROUP',
        array $failingChatIds = []
    ): array {
        $sent = [];

        Http::fake([
            'https://bot-api.zaloplatforms.com/*' => function (HttpClientRequest $req) use (&$sent, $failingChatIds) {
                if (str_contains($req->url(), 'sendMessage')) {
                    $targetChatId = (string) ($req->data()['chat_id'] ?? '');
                    if (($failingChatIds[$targetChatId] ?? false) === true) {
                        return Http::response(['ok' => false, 'description' => 'User has not started bot chat'], 400);
                    }

                    $sent[] = [
                        'chat_id' => $targetChatId,
                        'text' => (string) ($req->data()['text'] ?? ''),
                    ];
                }

                return Http::response(['ok' => true], 200);
            },
            'https://api.anthropic.com/v1/messages' => Http::response([
                'id' => 'msg_approval_test',
                'type' => 'message',
                'role' => 'assistant',
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 40, 'output_tokens' => 15],
                'content' => [
                    ['type' => 'text', 'text' => 'Xin chào, đây là dữ liệu ERP An Nhà.'],
                ],
            ], 200),
        ]);

        $job = new ProcessZaloBotUpdateJob([
            'event_name' => 'message.text.received',
            'message' => [
                'message_id' => 'zmsg_appr_'.Str::lower(Str::random(12)),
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
        ]);

        app()->call([$job, 'handle']);

        return $sent;
    }

    public function test_unlinked_user_replies_raw_phone_creates_pending_request_pushes_admin_dm_and_bare_duyet_activates(): void
    {
        // Mimic production admin config: user_id listed in admin_erp_user_ids with 2 active Zalo accounts
        $admin = $this->createMcpUser([
            'owner' => false,
            'name' => 'Nguyễn Đức Thịnh',
            'email' => 'thinh.nd@annha.test',
            'phone' => '0982099947',
        ]);
        config(['zalo_bot.admin_erp_user_ids' => [$admin->id]]);
        $this->linkUser($admin, 'zuser_thinh_primary', 'Thịnh Nguyễn');
        $this->linkUser($admin, 'zuser_thinh_company', 'An Nhà');

        $teammate = $this->createMcpUser([
            'owner' => false,
            'name' => 'Phạm Lệ Chi',
            'email' => 'chi.pl@annha.test',
            'phone' => '0942129779',
        ]);

        // 1. Unlinked teammate asks a question -> 0-step guest onboarding notifies Admin DM and asks guest to wait
        $promptMsgs = $this->dispatchZaloText('Xem doanh thu tháng này', 'zuser_chi_hg', 'Kế toán HG');
        $this->assertGreaterThanOrEqual(2, count($promptMsgs));
        $this->assertSame(self::GROUP_CHAT_ID, $promptMsgs[0]['chat_id']);
        $this->assertStringContainsString('Bot đã báo cho quản trị viên', $promptMsgs[0]['text']);
        $this->assertDatabaseHas('zalo_pending_actions', [
            'tool_name' => '__zalo_guest_onboarding__',
            'zalo_user_id' => 'zuser_chi_hg',
            'status' => 'pending',
        ]);

        // 2. Teammate replies raw phone number (NO /link prefix) -> cancels stale guest onboarding, creates pending approval + pushes 1-1 DM to Admins
        // Also simulate 1 admin DM failing softly so we verify job never crashes
        $requestMsgs = $this->dispatchZaloText(
            text: '0942129779',
            zaloUserId: 'zuser_chi_hg',
            displayName: 'Kế toán HG',
            chatId: self::GROUP_CHAT_ID,
            chatType: 'GROUP',
            failingChatIds: ['zuser_thinh_company' => true]
        );

        // Stale guest onboarding row was cancelled when user submitted explicit phone
        $this->assertDatabaseHas('zalo_pending_actions', [
            'tool_name' => '__zalo_guest_onboarding__',
            'zalo_user_id' => 'zuser_chi_hg',
            'status' => 'cancelled',
        ]);

        // Must NOT be linked yet
        $this->assertDatabaseMissing('zalo_links', [
            'user_id' => $teammate->id,
            'zalo_user_id' => 'zuser_chi_hg',
        ]);

        $pending = ZaloPendingAction::query()
            ->where('tool_name', '__zalo_link_approval__')
            ->where('zalo_user_id', 'zuser_chi_hg')
            ->where('status', 'pending')
            ->first();
        $this->assertInstanceOf(ZaloPendingAction::class, $pending);
        $this->assertMatchesRegularExpression('/^[0-9]{4}$/', (string) $pending->confirm_code);
        $this->assertSame($teammate->id, (int) $pending->user_id);

        // 2 messages succeeded: requester group reply + 1-1 DM to zuser_thinh_primary (zuser_thinh_company soft-failed)
        $this->assertCount(2, $requestMsgs);
        $this->assertSame(self::GROUP_CHAT_ID, $requestMsgs[0]['chat_id']);
        $this->assertStringContainsString('Đã gửi yêu cầu liên kết', $requestMsgs[0]['text']);
        $this->assertStringContainsString((string) $pending->confirm_code, $requestMsgs[0]['text']);

        $this->assertSame('zuser_thinh_primary', $requestMsgs[1]['chat_id']);
        $this->assertStringContainsString('Yêu cầu liên kết Bot mới', $requestMsgs[1]['text']);
        $this->assertStringContainsString('Kế toán HG', $requestMsgs[1]['text']);
        $this->assertStringContainsString('Phạm Lệ Chi', $requestMsgs[1]['text']);
        $this->assertStringContainsString("DUYET {$pending->confirm_code}", $requestMsgs[1]['text']);

        // 3. Admin sends bare 1-word "DUYET" in 1-1 DM -> approves immediately & notifies BOTH Admin and Group chat!
        $approveMsgs = $this->dispatchZaloText(
            text: 'DUYET',
            zaloUserId: 'zuser_thinh_primary',
            displayName: 'Thịnh Nguyễn',
            chatId: 'zuser_thinh_primary',
            chatType: 'PRIVATE'
        );

        $this->assertCount(2, $approveMsgs);
        $this->assertSame('zuser_thinh_primary', $approveMsgs[0]['chat_id']);
        $this->assertStringContainsString('Đã duyệt liên kết', $approveMsgs[0]['text']);
        $this->assertStringContainsString('Phạm Lệ Chi', $approveMsgs[0]['text']);

        $this->assertSame(self::GROUP_CHAT_ID, $approveMsgs[1]['chat_id']);
        $this->assertStringContainsString('Quản trị viên đã duyệt liên kết', $approveMsgs[1]['text']);
        $this->assertStringContainsString('Phạm Lệ Chi', $approveMsgs[1]['text']);

        $pending->refresh();
        $this->assertSame('confirmed', $pending->status);
        $this->assertNotNull($pending->resolved_at);

        $this->assertDatabaseHas('zalo_links', [
            'user_id' => $teammate->id,
            'zalo_user_id' => 'zuser_chi_hg',
            'zalo_display_name' => 'Kế toán HG',
            'is_active' => true,
        ]);

        // 4. Teammate can immediately chat with Bot
        $chatMsgs = $this->dispatchZaloText('Cho xem tiến độ dự án', 'zuser_chi_hg', 'Kế toán HG');
        $this->assertCount(1, $chatMsgs);
        $this->assertStringContainsString('Xin chào, đây là dữ liệu ERP An Nhà.', $chatMsgs[0]['text']);

        // 5. Bare "DUYET" from Admin when 0 pending requests exist must NOT swallow normal AI chat
        $normalAdminMsgs = $this->dispatchZaloText(
            text: 'DUYET',
            zaloUserId: 'zuser_thinh_primary',
            displayName: 'Thịnh Nguyễn',
            chatId: 'zuser_thinh_primary',
            chatType: 'PRIVATE'
        );
        $this->assertCount(1, $normalAdminMsgs);
        $this->assertStringContainsString('Xin chào, đây là dữ liệu ERP An Nhà.', $normalAdminMsgs[0]['text']);
    }

    public function test_conflict_request_with_thay_replaces_old_zalo_cleanly_without_locking(): void
    {
        $owner = $this->createMcpUser([
            'owner' => true,
            'name' => 'Giám Đốc Thịnh',
            'email' => 'owner.thay@annha.test',
            'phone' => '0901000011',
        ]);
        $this->linkUser($owner, 'zuser_owner_thay', 'Thịnh Nguyễn');

        $employee = $this->createMcpUser([
            'owner' => false,
            'name' => 'Phạm Lệ Chi',
            'email' => 'chi.thay@annha.test',
            'phone' => '0942129779',
        ]);
        $this->linkUser($employee, 'zuser_chi_old_phone', 'Chi Máy Cũ');

        // New phone requests /link 0942129779 -> conflict detected, sends THAY/DUYET/TUCHOI to Admin
        $reqMsgs = $this->dispatchZaloText('/link 0942129779', 'zuser_chi_new_phone', 'Chi Máy Mới');
        $pending = ZaloPendingAction::query()
            ->where('tool_name', '__zalo_link_approval__')
            ->where('zalo_user_id', 'zuser_chi_new_phone')
            ->where('status', 'pending')
            ->firstOrFail();

        $code = (string) $pending->confirm_code;
        $this->assertStringContainsString('Chi Máy Cũ', $reqMsgs[0]['text']);
        $this->assertStringContainsString("THAY {$code}", $reqMsgs[0]['text']);
        $this->assertStringContainsString('Chi Máy Cũ', $reqMsgs[1]['text']);
        $this->assertStringContainsString("THAY {$code}", $reqMsgs[1]['text']);

        // Admin replies "THAY <code>" -> replaces old Zalo ID cleanly without triggering Security Layer 1
        $thayMsgs = $this->dispatchZaloText(
            text: "THAY {$code}",
            zaloUserId: 'zuser_owner_thay',
            displayName: 'Thịnh Nguyễn',
            chatId: 'zuser_owner_thay',
            chatType: 'PRIVATE'
        );

        $this->assertCount(2, $thayMsgs);
        $this->assertStringContainsString('Đã duyệt & thay thế liên kết', $thayMsgs[0]['text']);
        $this->assertStringContainsString('Quản trị viên đã duyệt liên kết', $thayMsgs[1]['text']);

        // Old Zalo ID was released (zalo_user_id = null, NOT locked), new Zalo ID is active
        $this->assertDatabaseMissing('zalo_links', [
            'user_id' => $employee->id,
            'zalo_user_id' => 'zuser_chi_old_phone',
        ]);
        $this->assertDatabaseHas('zalo_links', [
            'user_id' => $employee->id,
            'zalo_user_id' => 'zuser_chi_new_phone',
            'zalo_display_name' => 'Chi Máy Mới',
            'is_active' => true,
        ]);

        // Verify no Security Layer 1 locked row exists for employee
        $hasLockedRow = ZaloLink::query()
            ->where('user_id', $employee->id)
            ->whereNotNull('zalo_user_id')
            ->where('is_active', false)
            ->exists();
        $this->assertFalse($hasLockedRow);
    }

    public function test_admin_tuchoi_cancels_request_notifies_requester_and_leaves_unlinked(): void
    {
        $owner = $this->createMcpUser([
            'owner' => true,
            'name' => 'Giám Đốc Thịnh',
            'email' => 'owner.reject@annha.test',
        ]);
        $this->linkUser($owner, 'zuser_owner_reject', 'Thịnh Nguyễn');

        $employee = $this->createMcpUser([
            'owner' => false,
            'name' => 'Trần Văn Nam',
            'email' => 'nam.tv@annha.test',
            'phone' => '0911222333',
        ]);

        $this->dispatchZaloText('0911222333', 'zuser_stranger_nam', 'Stranger Nam');
        $pending = ZaloPendingAction::query()
            ->where('tool_name', '__zalo_link_approval__')
            ->where('zalo_user_id', 'zuser_stranger_nam')
            ->firstOrFail();

        $code = (string) $pending->confirm_code;
        $rejectMsgs = $this->dispatchZaloText(
            text: "TUCHOI {$code}",
            zaloUserId: 'zuser_owner_reject',
            displayName: 'Thịnh Nguyễn',
            chatId: 'zuser_owner_reject',
            chatType: 'PRIVATE'
        );

        $this->assertCount(2, $rejectMsgs);
        $this->assertStringContainsString('Đã từ chối yêu cầu liên kết', $rejectMsgs[0]['text']);
        $this->assertSame(self::GROUP_CHAT_ID, $rejectMsgs[1]['chat_id']);
        $this->assertStringContainsString('đã bị quản trị viên từ chối', $rejectMsgs[1]['text']);

        $pending->refresh();
        $this->assertSame('cancelled', $pending->status);
        $this->assertDatabaseMissing('zalo_links', [
            'user_id' => $employee->id,
            'zalo_user_id' => 'zuser_stranger_nam',
        ]);
    }

    public function test_multiple_pending_requests_require_explicit_code_and_security_isolation_blocks_non_admin_and_xn(): void
    {
        $owner = $this->createMcpUser([
            'owner' => true,
            'name' => 'Giám Đốc Thịnh',
            'email' => 'owner.multi@annha.test',
        ]);
        $this->linkUser($owner, 'zuser_owner_multi', 'Thịnh Nguyễn');

        $staff = $this->createMcpUser([
            'owner' => false,
            'name' => 'Nhân Viên Đã Link',
            'email' => 'staff.linked@annha.test',
        ]);
        $this->linkUser($staff, 'zuser_non_admin', 'Staff');

        $emp1 = $this->createMcpUser([
            'owner' => false,
            'name' => 'Nhân Viên Một',
            'email' => 'emp1@annha.test',
            'phone' => '0961000001',
        ]);
        $emp2 = $this->createMcpUser([
            'owner' => false,
            'name' => 'Nhân Viên Hai',
            'email' => 'emp2@annha.test',
            'phone' => '0961000002',
        ]);

        // Two different teammates submit phone numbers
        $this->dispatchZaloText('0961000001', 'zuser_emp1', 'Zalo Một');
        $this->dispatchZaloText('0961000002', 'zuser_emp2', 'Zalo Hai');

        $p1 = ZaloPendingAction::query()->where('zalo_user_id', 'zuser_emp1')->firstOrFail();
        $p2 = ZaloPendingAction::query()->where('zalo_user_id', 'zuser_emp2')->firstOrFail();

        // 1. Bare DUYET with 2+ pending requests lists both codes without approving either
        $ambiguousMsgs = $this->dispatchZaloText(
            text: 'DUYET',
            zaloUserId: 'zuser_owner_multi',
            displayName: 'Thịnh Nguyễn',
            chatId: 'zuser_owner_multi',
            chatType: 'PRIVATE'
        );
        $this->assertCount(1, $ambiguousMsgs);
        $this->assertStringContainsString('2 yêu cầu liên kết đang chờ duyệt', $ambiguousMsgs[0]['text']);
        $this->assertStringContainsString((string) $p1->confirm_code, $ambiguousMsgs[0]['text']);
        $this->assertStringContainsString((string) $p2->confirm_code, $ambiguousMsgs[0]['text']);
        $this->assertDatabaseMissing('zalo_links', ['zalo_user_id' => 'zuser_emp1']);
        $this->assertDatabaseMissing('zalo_links', ['zalo_user_id' => 'zuser_emp2']);

        // 2. Non-admin sending "DUYET <code>" is strictly blocked
        $nonAdminMsgs = $this->dispatchZaloText("DUYET {$p1->confirm_code}", 'zuser_non_admin', 'Staff');
        $this->assertCount(1, $nonAdminMsgs);
        $this->assertStringContainsString('Chỉ Admin/Owner mới có quyền duyệt', $nonAdminMsgs[0]['text']);

        // 3. Requester trying to self-approve with "XN <code>" is REJECTED (isolated from handlePendingActionConfirmation)
        $selfXnMsgs = $this->dispatchZaloText("XN {$p1->confirm_code}", 'zuser_emp1', 'Zalo Một');
        $this->assertCount(1, $selfXnMsgs);
        $this->assertStringContainsString('Không tìm thấy lệnh chờ xác nhận', $selfXnMsgs[0]['text']);
        $this->assertDatabaseMissing('zalo_links', ['zalo_user_id' => 'zuser_emp1']);

        // 4. Duplicate submit by same requester reuses existing code and does NOT spam Admin DMs
        $dupMsgs = $this->dispatchZaloText('0961000001', 'zuser_emp1', 'Zalo Một');
        $this->assertCount(1, $dupMsgs); // Only requester reply, NO duplicate Admin DM!
        $this->assertSame(self::GROUP_CHAT_ID, $dupMsgs[0]['chat_id']);
        $this->assertStringContainsString((string) $p1->confirm_code, $dupMsgs[0]['text']);
        $this->assertSame(1, ZaloPendingAction::query()->where('zalo_user_id', 'zuser_emp1')->where('status', 'pending')->count());

        // 5. Admin explicitly approves p1 by code -> only emp1 is linked
        $this->dispatchZaloText(
            text: "DUYET {$p1->confirm_code}",
            zaloUserId: 'zuser_owner_multi',
            displayName: 'Thịnh Nguyễn',
            chatId: 'zuser_owner_multi',
            chatType: 'PRIVATE'
        );
        $this->assertDatabaseHas('zalo_links', ['user_id' => $emp1->id, 'zalo_user_id' => 'zuser_emp1', 'is_active' => true]);
        $this->assertDatabaseMissing('zalo_links', ['user_id' => $emp2->id, 'zalo_user_id' => 'zuser_emp2']);
    }

    public function test_branch_1_admin_issued_code_remains_instant_even_when_require_admin_approval_is_true(): void
    {
        $owner = $this->createMcpUser([
            'owner' => true,
            'name' => 'Giám Đốc Thịnh',
            'email' => 'owner.code@annha.test',
        ]);
        $this->linkUser($owner, 'zuser_owner_code', 'Thịnh Nguyễn');

        $employee = $this->createMcpUser([
            'owner' => false,
            'name' => 'Kỹ Sư Quang',
            'email' => 'quang.ks@annha.test',
        ]);

        $codeMsgs = $this->dispatchZaloText('/member code quang.ks@annha.test', 'zuser_owner_code', 'Thịnh Nguyễn');
        preg_match('/\/link\s+([A-Z0-9]{8})/', $codeMsgs[0]['text'], $m);
        $this->assertNotEmpty($m[1] ?? '');

        $linkMsgs = $this->dispatchZaloText("/link {$m[1]}", 'zuser_quang_01', 'Kỹ Sư Quang');
        $this->assertStringContainsString('Liên kết thành công', $linkMsgs[0]['text']);
        $this->assertDatabaseHas('zalo_links', [
            'user_id' => $employee->id,
            'zalo_user_id' => 'zuser_quang_01',
            'is_active' => true,
        ]);
    }

    public function test_proactive_duyet_phone_auto_activates_employee_on_raw_phone_reply_and_is_one_time_use(): void
    {
        $admin = $this->createMcpUser([
            'owner' => true,
            'name' => 'Nguyễn Đức Thịnh',
            'email' => 'thinh.proactive@annha.test',
            'phone' => '0982099947',
        ]);
        $this->linkUser($admin, 'zuser_thinh_proactive', 'Thịnh Nguyễn');

        $teammate = $this->createMcpUser([
            'owner' => false,
            'name' => 'Phạm Lệ Chi',
            'email' => 'chi.proactive@annha.test',
            'phone' => '0942129779',
        ]);

        // 1. Admin proactively runs /duyet 0942129779 (before teammate has ever messaged Bot)
        $preMsgs = $this->dispatchZaloText(
            text: '/duyet 0942129779',
            zaloUserId: 'zuser_thinh_proactive',
            displayName: 'Thịnh Nguyễn',
            chatId: 'zuser_thinh_proactive',
            chatType: 'PRIVATE'
        );

        $this->assertCount(1, $preMsgs);
        $this->assertStringContainsString('Đã duyệt trước cho Phạm Lệ Chi', $preMsgs[0]['text']);
        $this->assertStringContainsString('24 giờ', $preMsgs[0]['text']);

        $preRow = ZaloPendingAction::query()
            ->where('tool_name', '__zalo_link_preapprove__')
            ->where('user_id', $teammate->id)
            ->where('status', 'pending')
            ->first();
        $this->assertInstanceOf(ZaloPendingAction::class, $preRow);

        // 2. Teammate sends raw 0942129779 -> instant activation WITHOUT second approval + Admin notified
        $activateMsgs = $this->dispatchZaloText(
            text: '0942129779',
            zaloUserId: 'zuser_chi_proactive',
            displayName: 'Kế toán HG',
            chatId: self::GROUP_CHAT_ID,
            chatType: 'GROUP'
        );

        $this->assertCount(2, $activateMsgs);
        $this->assertSame(self::GROUP_CHAT_ID, $activateMsgs[0]['chat_id']);
        $this->assertStringContainsString('Liên kết thành công (đã được Admin duyệt trước)', $activateMsgs[0]['text']);
        $this->assertStringContainsString('Phạm Lệ Chi', $activateMsgs[0]['text']);

        $this->assertSame('zuser_thinh_proactive', $activateMsgs[1]['chat_id']);
        $this->assertStringContainsString('đã tự động kích hoạt thành công theo lệnh /duyet trước', $activateMsgs[1]['text']);
        $this->assertStringContainsString('Kế toán HG', $activateMsgs[1]['text']);

        $this->assertDatabaseHas('zalo_links', [
            'user_id' => $teammate->id,
            'zalo_user_id' => 'zuser_chi_proactive',
            'zalo_display_name' => 'Kế toán HG',
            'is_active' => true,
        ]);

        // Pre-approve row is marked confirmed (one-time use!)
        $preRow->refresh();
        $this->assertSame('confirmed', $preRow->status);
        $this->assertNotNull($preRow->resolved_at);

        // 3. A second stranger trying 0942129779 afterwards MUST NOT auto-activate (pre-approve was consumed)
        $strangerMsgs = $this->dispatchZaloText('0942129779', 'zuser_stranger_second', 'Người Lạ');
        $this->assertStringContainsString('Đã gửi yêu cầu liên kết', $strangerMsgs[0]['text']);
        $this->assertDatabaseMissing('zalo_links', [
            'user_id' => $teammate->id,
            'zalo_user_id' => 'zuser_stranger_second',
        ]);
    }

    public function test_reactive_duyet_phone_immediately_approves_existing_pending_request(): void
    {
        $admin = $this->createMcpUser([
            'owner' => true,
            'name' => 'Nguyễn Đức Thịnh',
            'email' => 'thinh.reactive@annha.test',
        ]);
        $this->linkUser($admin, 'zuser_thinh_reactive', 'Thịnh Nguyễn');

        $teammate = $this->createMcpUser([
            'owner' => false,
            'name' => 'Phạm Lệ Chi',
            'email' => 'chi.reactive@annha.test',
            'phone' => '0942129779',
        ]);

        // 1. Employee submits phone first -> creates pending approval
        $this->dispatchZaloText('0942129779', 'zuser_chi_reactive', 'Kế toán HG');
        $pending = ZaloPendingAction::query()
            ->where('tool_name', '__zalo_link_approval__')
            ->where('user_id', $teammate->id)
            ->where('status', 'pending')
            ->firstOrFail();

        // 2. Admin runs /duyet 0942129779 -> immediately approves the pending request (Priority 1)
        $duyetMsgs = $this->dispatchZaloText(
            text: '/duyet 0942129779',
            zaloUserId: 'zuser_thinh_reactive',
            displayName: 'Thịnh Nguyễn',
            chatId: 'zuser_thinh_reactive',
            chatType: 'PRIVATE'
        );

        $this->assertCount(2, $duyetMsgs);
        $this->assertSame('zuser_thinh_reactive', $duyetMsgs[0]['chat_id']);
        $this->assertStringContainsString('Đã duyệt liên kết', $duyetMsgs[0]['text']);
        $this->assertSame(self::GROUP_CHAT_ID, $duyetMsgs[1]['chat_id']);
        $this->assertStringContainsString('Quản trị viên đã duyệt liên kết', $duyetMsgs[1]['text']);

        $pending->refresh();
        $this->assertSame('confirmed', $pending->status);
        $this->assertDatabaseHas('zalo_links', [
            'user_id' => $teammate->id,
            'zalo_user_id' => 'zuser_chi_reactive',
            'is_active' => true,
        ]);
    }

    public function test_huy_phone_cancels_active_preapproval_so_employee_must_wait_for_approval(): void
    {
        $admin = $this->createMcpUser([
            'owner' => true,
            'name' => 'Nguyễn Đức Thịnh',
            'email' => 'thinh.cancelpre@annha.test',
        ]);
        $this->linkUser($admin, 'zuser_thinh_cancelpre', 'Thịnh Nguyễn');

        $teammate = $this->createMcpUser([
            'owner' => false,
            'name' => 'Phạm Lệ Chi',
            'email' => 'chi.cancelpre@annha.test',
            'phone' => '0942129779',
        ]);

        // 1. Admin pre-approves via /duyet 0942129779
        $this->dispatchZaloText('/duyet 0942129779', 'zuser_thinh_cancelpre', 'Thịnh Nguyễn', 'zuser_thinh_cancelpre', 'PRIVATE');

        // 2. Admin cancels pre-approval via /huy 0942129779
        $huyMsgs = $this->dispatchZaloText('/huy 0942129779', 'zuser_thinh_cancelpre', 'Thịnh Nguyễn', 'zuser_thinh_cancelpre', 'PRIVATE');
        $this->assertCount(1, $huyMsgs);
        $this->assertStringContainsString('Đã hủy duyệt', $huyMsgs[0]['text']);
        $this->assertStringContainsString('lệnh duyệt trước', $huyMsgs[0]['text']);

        $this->assertDatabaseHas('zalo_pending_actions', [
            'tool_name' => '__zalo_link_preapprove__',
            'user_id' => $teammate->id,
            'status' => 'cancelled',
        ]);

        // 3. Employee trying 0942129779 afterwards is NOT auto-linked (goes back to waiting for approval)
        $tryMsgs = $this->dispatchZaloText('0942129779', 'zuser_chi_after_huy', 'Kế toán HG');
        $this->assertStringContainsString('Đã gửi yêu cầu liên kết', $tryMsgs[0]['text']);
        $this->assertDatabaseMissing('zalo_links', [
            'user_id' => $teammate->id,
            'zalo_user_id' => 'zuser_chi_after_huy',
        ]);
    }

    public function test_huy_phone_locks_active_member_and_cancels_pending_then_duyet_phone_unlocks_cleanly(): void
    {
        $admin = $this->createMcpUser([
            'owner' => true,
            'name' => 'Nguyễn Đức Thịnh',
            'email' => 'thinh.lockunlock@annha.test',
        ]);
        $this->linkUser($admin, 'zuser_thinh_lockunlock', 'Thịnh Nguyễn');

        $teammate = $this->createMcpUser([
            'owner' => false,
            'name' => 'Phạm Lệ Chi',
            'email' => 'chi.lockunlock@annha.test',
            'phone' => '0942129779',
        ]);
        $this->linkUser($teammate, 'zuser_chi_active_1', 'Kế toán HG');

        // Another device also had a pending approval request for the same employee
        $this->dispatchZaloText('0942129779', 'zuser_chi_device_2', 'Chi Máy 2');

        // 1. Admin runs /huy 0942129779 -> locks active link AND cancels pending approval + notifies requester
        $huyMsgs = $this->dispatchZaloText('/huy 0942129779', 'zuser_thinh_lockunlock', 'Thịnh Nguyễn', 'zuser_thinh_lockunlock', 'PRIVATE');
        $this->assertGreaterThanOrEqual(2, count($huyMsgs));
        $this->assertStringContainsString('Đã hủy duyệt & khóa quyền Bot của Phạm Lệ Chi', $huyMsgs[0]['text']);
        $this->assertStringContainsString('yêu cầu chờ duyệt', $huyMsgs[0]['text']);
        $this->assertStringContainsString('liên kết Zalo đang hoạt động', $huyMsgs[0]['text']);
        $this->assertStringContainsString('đã bị quản trị viên hủy', $huyMsgs[1]['text']);

        $this->assertDatabaseHas('zalo_links', [
            'user_id' => $teammate->id,
            'zalo_user_id' => 'zuser_chi_active_1',
            'is_active' => false,
        ]);
        $this->assertDatabaseHas('zalo_pending_actions', [
            'tool_name' => '__zalo_link_approval__',
            'zalo_user_id' => 'zuser_chi_device_2',
            'status' => 'cancelled',
        ]);

        // Locked employee cannot chat with Bot
        $blockedChat = $this->dispatchZaloText('Xem báo cáo', 'zuser_chi_active_1', 'Kế toán HG');
        $this->assertStringContainsString('đang bị quản trị viên khóa quyền dùng Bot', $blockedChat[0]['text']);

        // 2. Admin runs /duyet 0942129779 -> unlocks cleanly (Priority 2)
        $unlockMsgs = $this->dispatchZaloText('/duyet 0942129779', 'zuser_thinh_lockunlock', 'Thịnh Nguyễn', 'zuser_thinh_lockunlock', 'PRIVATE');
        $this->assertCount(1, $unlockMsgs);
        $this->assertStringContainsString('Đã mở lại quyền sử dụng Bot cho Phạm Lệ Chi', $unlockMsgs[0]['text']);

        $this->assertDatabaseHas('zalo_links', [
            'user_id' => $teammate->id,
            'zalo_user_id' => 'zuser_chi_active_1',
            'is_active' => true,
        ]);

        // Unlocked employee can immediately chat again
        $okChat = $this->dispatchZaloText('Xem báo cáo', 'zuser_chi_active_1', 'Kế toán HG');
        $this->assertStringContainsString('Xin chào, đây là dữ liệu ERP An Nhà.', $okChat[0]['text']);
    }

    public function test_vietnamese_accented_duyet_huy_non_admin_guard_and_xn_preapprove_isolation(): void
    {
        $admin = $this->createMcpUser([
            'owner' => true,
            'name' => 'Nguyễn Đức Thịnh',
            'email' => 'thinh.accent@annha.test',
        ]);
        $this->linkUser($admin, 'zuser_thinh_accent', 'Thịnh Nguyễn');

        $staff = $this->createMcpUser([
            'owner' => false,
            'name' => 'Nhân Viên Thường',
            'email' => 'staff.accent@annha.test',
        ]);
        $this->linkUser($staff, 'zuser_staff_accent', 'NV Thường');

        $teammate = $this->createMcpUser([
            'owner' => false,
            'name' => 'Lê Minh Tuấn',
            'email' => 'tuan.lm@annha.test',
            'phone' => '0977888999',
        ]);

        // 1. Non-admin is strictly blocked from /duyet, /duyệt, /huy, /hủy, /huỷ
        foreach (['/duyet 0977888999', '/duyệt 0977888999', '/huy 0977888999', '/hủy 0977888999', '/huỷ 0977888999'] as $cmd) {
            $res = $this->dispatchZaloText($cmd, 'zuser_staff_accent', 'NV Thường');
            $this->assertCount(1, $res);
            $this->assertStringContainsString('⛔ Chỉ Admin/Owner mới có quyền', $res[0]['text']);
        }

        // 2. Vietnamese accented /duyệt 0977888999 works identically
        $accentDuyet = $this->dispatchZaloText('/duyệt 0977888999', 'zuser_thinh_accent', 'Thịnh Nguyễn', self::GROUP_CHAT_ID, 'GROUP');
        $this->assertStringContainsString('Đã duyệt trước cho Lê Minh Tuấn', $accentDuyet[0]['text']);

        $preRow = ZaloPendingAction::query()
            ->where('tool_name', '__zalo_link_preapprove__')
            ->where('user_id', $teammate->id)
            ->where('status', 'pending')
            ->firstOrFail();

        // 3. XN <preapprove_code> is strictly isolated and rejected by handlePendingActionConfirmation
        $xnRes = $this->dispatchZaloText("XN {$preRow->confirm_code}", 'zuser_thinh_accent', 'Thịnh Nguyễn', self::GROUP_CHAT_ID, 'GROUP');
        $this->assertStringContainsString('Không tìm thấy lệnh chờ xác nhận', $xnRes[0]['text']);
        $preRow->refresh();
        $this->assertSame('pending', $preRow->status);

        // 4. Vietnamese accented /hủy 0977888999 cancels it identically
        $accentHuy = $this->dispatchZaloText('/hủy 0977888999', 'zuser_thinh_accent', 'Thịnh Nguyễn', self::GROUP_CHAT_ID, 'GROUP');
        $this->assertStringContainsString('Đã hủy duyệt', $accentHuy[0]['text']);
        $preRow->refresh();
        $this->assertSame('cancelled', $preRow->status);

        // 5. Bare /duyet and /huy with 0 pending requests show clear usage hints
        $bareDuyet = $this->dispatchZaloText('/duyet', 'zuser_thinh_accent', 'Thịnh Nguyễn', 'zuser_thinh_accent', 'PRIVATE');
        $this->assertStringContainsString('/duyet <SĐT hoặc email>', $bareDuyet[0]['text']);

        $bareHuy = $this->dispatchZaloText('/huỷ', 'zuser_thinh_accent', 'Thịnh Nguyễn', 'zuser_thinh_accent', 'PRIVATE');
        $this->assertStringContainsString('/huy <SĐT hoặc email>', $bareHuy[0]['text']);
    }

    public function test_zero_step_guest_onboarding_auto_binds_and_dispatches_auto_replay_in_group(): void
    {
        Queue::fake();

        $admin = $this->createMcpUser([
            'owner' => true,
            'name' => 'Nguyễn Đức Thịnh',
            'email' => 'thinh.guest1@annha.test',
            'phone' => '0982099947',
        ]);
        $this->linkUser($admin, 'zuser_thinh_guest1', 'Thịnh Nguyễn');

        $teammate = $this->createMcpUser([
            'owner' => false,
            'name' => 'Phạm Lệ Chi',
            'email' => 'chi.guest1@annha.test',
            'phone' => '0942129779',
        ]);

        // 1. Unlinked guest asks question in GROUP with @Bot mention (0 steps: no /link, no phone!)
        $guestMsgs = $this->dispatchZaloText(
            text: '@Bot AnNhaERP báo cáo dự án Y Ơn',
            zaloUserId: 'zuser_chi_guest1',
            displayName: 'Kế toán HG',
            chatId: self::GROUP_CHAT_ID,
            chatType: 'GROUP'
        );

        $guestAction = ZaloPendingAction::query()
            ->where('tool_name', '__zalo_guest_onboarding__')
            ->where('zalo_user_id', 'zuser_chi_guest1')
            ->where('status', 'pending')
            ->first();
        $this->assertInstanceOf(ZaloPendingAction::class, $guestAction);
        $this->assertMatchesRegularExpression('/^G[0-9]{3}$/', (string) $guestAction->confirm_code);
        $this->assertSame('báo cáo dự án Y Ơn', $guestAction->arguments['pending_question'] ?? null);

        // Guest receives warm waiting reply; Admin receives 1-1 DM with guest name, code, question & /duyet hint
        $this->assertCount(2, $guestMsgs);
        $this->assertSame(self::GROUP_CHAT_ID, $guestMsgs[0]['chat_id']);
        $this->assertStringContainsString('Chào Kế toán HG', $guestMsgs[0]['text']);
        $this->assertStringContainsString('Bot đã báo cho quản trị viên', $guestMsgs[0]['text']);

        $this->assertSame('zuser_thinh_guest1', $guestMsgs[1]['chat_id']);
        $this->assertStringContainsString((string) $guestAction->confirm_code, $guestMsgs[1]['text']);
        $this->assertStringContainsString('Kế toán HG', $guestMsgs[1]['text']);
        $this->assertStringContainsString('báo cáo dự án Y Ơn', $guestMsgs[1]['text']);
        $this->assertStringContainsString('/duyet <SĐT của người này>', $guestMsgs[1]['text']);

        // 2. Admin sends `/duyet 0942129779` -> binds guest to Phạm Lệ Chi, notifies both, and dispatches auto-replay job!
        $approveMsgs = $this->dispatchZaloText(
            text: '/duyet 0942129779',
            zaloUserId: 'zuser_thinh_guest1',
            displayName: 'Thịnh Nguyễn',
            chatId: 'zuser_thinh_guest1',
            chatType: 'PRIVATE'
        );

        $this->assertCount(2, $approveMsgs);
        $this->assertSame('zuser_thinh_guest1', $approveMsgs[0]['chat_id']);
        $this->assertStringContainsString('Đã kích hoạt Zalo "Kế toán HG (zuser_chi_guest1)" -> ERP Phạm Lệ Chi', $approveMsgs[0]['text']);
        $this->assertStringContainsString('tự động trả lời câu hỏi vừa rồi', $approveMsgs[0]['text']);

        $this->assertSame(self::GROUP_CHAT_ID, $approveMsgs[1]['chat_id']);
        $this->assertStringContainsString('Quản trị viên đã kích hoạt tài khoản Phạm Lệ Chi', $approveMsgs[1]['text']);

        $this->assertDatabaseHas('zalo_links', [
            'user_id' => $teammate->id,
            'zalo_user_id' => 'zuser_chi_guest1',
            'zalo_display_name' => 'Kế toán HG',
            'is_active' => true,
        ]);

        $guestAction->refresh();
        $this->assertSame('confirmed', $guestAction->status);

        $dispatchedReplayPayload = null;
        Queue::assertPushed(ProcessZaloBotUpdateJob::class, function (ProcessZaloBotUpdateJob $job) use ($guestAction, &$dispatchedReplayPayload): bool {
            $dispatchedReplayPayload = $job->payload;

            return ($job->payload['_auto_replay'] ?? false) === true
                && ($job->payload['message']['message_id'] ?? null) === 'auto_replay_'.$guestAction->id
                && ($job->payload['message']['text'] ?? null) === 'báo cáo dự án Y Ơn'
                && ($job->payload['message']['from']['id'] ?? null) === 'zuser_chi_guest1'
                && ($job->payload['message']['chat']['id'] ?? null) === self::GROUP_CHAT_ID
                && ($job->payload['message']['chat']['chat_type'] ?? null) === 'GROUP';
        });

        // 3. Execute the dispatched `_auto_replay` GROUP payload end-to-end (no @Bot prefix needed!) -> Bot answers immediately
        $this->assertIsArray($dispatchedReplayPayload);
        $replaySent = [];
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'https://bot-api.zaloplatforms.com/*' => function (HttpClientRequest $req) use (&$replaySent) {
                if (str_contains($req->url(), 'sendMessage')) {
                    $replaySent[] = (string) ($req->data()['text'] ?? '');
                }

                return Http::response(['ok' => true], 200);
            },
            'https://api.anthropic.com/v1/messages' => Http::response([
                'id' => 'msg_replay_ok',
                'type' => 'message',
                'role' => 'assistant',
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 45, 'output_tokens' => 20],
                'content' => [
                    ['type' => 'text', 'text' => 'Báo cáo dự án Y Ơn đã sẵn sàng cho chị Chi!'],
                ],
            ], 200),
        ]);

        app()->call([new ProcessZaloBotUpdateJob($dispatchedReplayPayload), 'handle']);
        $this->assertNotEmpty($replaySent);
        $this->assertStringContainsString('Báo cáo dự án Y Ơn đã sẵn sàng cho chị Chi!', end($replaySent));
    }

    public function test_multiple_waiting_guests_require_selector_and_bind_only_chosen_guest(): void
    {
        Queue::fake();

        $admin = $this->createMcpUser([
            'owner' => true,
            'name' => 'Nguyễn Đức Thịnh',
            'email' => 'thinh.guestmulti@annha.test',
        ]);
        $this->linkUser($admin, 'zuser_thinh_guestmulti', 'Thịnh Nguyễn');

        $teammate = $this->createMcpUser([
            'owner' => false,
            'name' => 'Phạm Lệ Chi',
            'email' => 'chi.guestmulti@annha.test',
            'phone' => '0942129779',
        ]);

        // Two unlinked guests ask questions
        $this->dispatchZaloText('@Bot AnNhaERP hỏi tiến độ A', 'zuser_guest_1', 'Khách Một');
        $this->dispatchZaloText('@Bot AnNhaERP hỏi công nợ B', 'zuser_guest_2', 'Khách Hai');

        $g1 = ZaloPendingAction::query()->where('zalo_user_id', 'zuser_guest_1')->firstOrFail();
        $g2 = ZaloPendingAction::query()->where('zalo_user_id', 'zuser_guest_2')->firstOrFail();

        // 1. 1-token `/duyet 0942129779` MUST refuse to guess and list numbered 1. and 2.
        $listMsgs = $this->dispatchZaloText('/duyet 0942129779', 'zuser_thinh_guestmulti', 'Thịnh Nguyễn', 'zuser_thinh_guestmulti', 'PRIVATE');
        $this->assertCount(1, $listMsgs);
        $this->assertStringContainsString('1. Khách Một', $listMsgs[0]['text']);
        $this->assertStringContainsString('2. Khách Hai', $listMsgs[0]['text']);
        $this->assertStringContainsString((string) $g1->confirm_code, $listMsgs[0]['text']);
        $this->assertStringContainsString((string) $g2->confirm_code, $listMsgs[0]['text']);
        $this->assertDatabaseMissing('zalo_links', ['user_id' => $teammate->id]);
        Queue::assertNothingPushed();

        // 2. Admin sends `/duyet 2 0942129779` -> binds guest #2 ONLY and dispatches replay for guest #2
        $bindMsgs = $this->dispatchZaloText('/duyet 2 0942129779', 'zuser_thinh_guestmulti', 'Thịnh Nguyễn', 'zuser_thinh_guestmulti', 'PRIVATE');
        $this->assertStringContainsString('Khách Hai', $bindMsgs[0]['text']);
        $this->assertDatabaseHas('zalo_links', [
            'user_id' => $teammate->id,
            'zalo_user_id' => 'zuser_guest_2',
            'is_active' => true,
        ]);
        $this->assertDatabaseMissing('zalo_links', ['zalo_user_id' => 'zuser_guest_1']);

        Queue::assertPushed(ProcessZaloBotUpdateJob::class, function (ProcessZaloBotUpdateJob $job): bool {
            return ($job->payload['_auto_replay'] ?? false) === true
                && ($job->payload['message']['from']['id'] ?? null) === 'zuser_guest_2'
                && ($job->payload['message']['text'] ?? null) === 'hỏi công nợ B';
        });
    }

    public function test_guest_dedup_huy_guest_code_locked_user_guard_and_xn_isolation(): void
    {
        $admin = $this->createMcpUser([
            'owner' => true,
            'name' => 'Nguyễn Đức Thịnh',
            'email' => 'thinh.guestedge@annha.test',
        ]);
        $this->linkUser($admin, 'zuser_thinh_guestedge', 'Thịnh Nguyễn');

        $lockedUser = $this->createMcpUser([
            'owner' => false,
            'name' => 'Nhân Viên Bị Khóa',
            'email' => 'locked.guest@annha.test',
        ]);
        $this->linkUser($lockedUser, 'zuser_locked_guest', 'Bị Khóa', false);

        // 1. Locked user asking Bot MUST NOT create guest onboarding or notify Admin
        $lockedMsgs = $this->dispatchZaloText('Cho xem chi phí', 'zuser_locked_guest', 'Bị Khóa');
        $this->assertCount(1, $lockedMsgs);
        $this->assertStringContainsString('đang bị quản trị viên khóa quyền dùng Bot', $lockedMsgs[0]['text']);
        $this->assertDatabaseMissing('zalo_pending_actions', [
            'tool_name' => '__zalo_guest_onboarding__',
            'zalo_user_id' => 'zuser_locked_guest',
        ]);

        // 2. Same guest sends 2 questions -> updates saved question WITHOUT duplicate Admin DM spam
        $firstMsgs = $this->dispatchZaloText('Câu hỏi đầu tiên', 'zuser_guest_dedup', 'Khách Dedup');
        $this->assertCount(2, $firstMsgs); // guest reply + 1 Admin DM

        $secondMsgs = $this->dispatchZaloText('Câu hỏi mới hơn', 'zuser_guest_dedup', 'Khách Dedup');
        $this->assertCount(1, $secondMsgs); // ONLY guest reply, ZERO duplicate Admin DM!
        $this->assertStringContainsString('đang chờ quản trị viên kích hoạt', $secondMsgs[0]['text']);

        $guestRow = ZaloPendingAction::query()
            ->where('tool_name', '__zalo_guest_onboarding__')
            ->where('zalo_user_id', 'zuser_guest_dedup')
            ->where('status', 'pending')
            ->firstOrFail();
        $this->assertSame('Câu hỏi mới hơn', $guestRow->arguments['pending_question'] ?? null);

        // 3. XN <Gxxx> is rejected (isolated from handlePendingActionConfirmation)
        $xnRes = $this->dispatchZaloText("XN {$guestRow->confirm_code}", 'zuser_guest_dedup', 'Khách Dedup');
        $this->assertStringContainsString('Không tìm thấy lệnh chờ xác nhận', $xnRes[0]['text']);
        $guestRow->refresh();
        $this->assertSame('pending', $guestRow->status);

        // 4. Admin sends `/huy Gxxx` -> cancels waiting guest cleanly
        $huyRes = $this->dispatchZaloText("/huy {$guestRow->confirm_code}", 'zuser_thinh_guestedge', 'Thịnh Nguyễn', 'zuser_thinh_guestedge', 'PRIVATE');
        $this->assertCount(1, $huyRes);
        $this->assertStringContainsString('Đã bỏ qua yêu cầu kích hoạt', $huyRes[0]['text']);
        $this->assertStringContainsString('Khách Dedup', $huyRes[0]['text']);

        $guestRow->refresh();
        $this->assertSame('cancelled', $guestRow->status);
    }
}
