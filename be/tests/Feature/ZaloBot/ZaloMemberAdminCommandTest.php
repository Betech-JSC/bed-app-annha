<?php

declare(strict_types=1);

namespace Tests\Feature\ZaloBot;

use App\Jobs\ProcessZaloBotUpdateJob;
use App\Models\User;
use App\Models\ZaloLink;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Mcp\McpTestCase;

class ZaloMemberAdminCommandTest extends McpTestCase
{
    private const BOT_TOKEN = '123456:ZALO-MEMBER-ADMIN-TOKEN';

    private const CHAT_ID = 'zalo_member_admin_chat';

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
            'zalo_bot.anthropic_api_key' => 'sk-ant-test-member-key',
            'zalo_bot.anthropic_model' => 'claude-sonnet-4-5',
            'zalo_bot.intent_routing_enabled' => false,
        ]);
    }

    private function linkUser(User $user, string $zaloUserId, bool $active = true): ZaloLink
    {
        return ZaloLink::query()->create([
            'user_id' => $user->id,
            'zalo_user_id' => $zaloUserId,
            'zalo_display_name' => $user->name,
            'is_active' => $active,
            'linked_at' => now(),
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function dispatchZaloText(string $text, string $zaloUserId, string $displayName = 'Tester'): array
    {
        $sentMessages = [];

        Http::fake([
            'https://bot-api.zaloplatforms.com/*' => function (HttpClientRequest $req) use (&$sentMessages) {
                if (str_contains($req->url(), 'sendMessage')) {
                    $sentMessages[] = (string) ($req->data()['text'] ?? '');
                }

                return Http::response(['ok' => true], 200);
            },
            'https://api.anthropic.com/v1/messages' => Http::response([
                'id' => 'msg_member_test',
                'type' => 'message',
                'role' => 'assistant',
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 50, 'output_tokens' => 20],
                'content' => [
                    ['type' => 'text', 'text' => 'Xin chào, tôi đã nhận câu hỏi của bạn.'],
                ],
            ], 200),
        ]);

        $job = new ProcessZaloBotUpdateJob([
            'event_name' => 'message.text.received',
            'message' => [
                'message_id' => 'zmsg_mem_'.Str::lower(Str::random(12)),
                'date' => (int) (microtime(true) * 1000),
                'message_type' => 'CHAT_TEXT',
                'from' => [
                    'id' => $zaloUserId,
                    'display_name' => $displayName,
                    'is_bot' => false,
                ],
                'chat' => [
                    'id' => self::CHAT_ID,
                    'chat_type' => 'GROUP',
                ],
                'text' => $text,
            ],
        ]);

        app()->call([$job, 'handle']);

        return $sentMessages;
    }

    public function test_unlinked_and_non_admin_users_are_strictly_blocked_from_all_member_subcommands(): void
    {
        $staff = $this->createMcpUser([
            'owner' => false,
            'name' => 'Nhân Viên PM',
            'email' => 'pm.staff@annha.test',
        ]);
        $this->linkUser($staff, 'zuser_staff_01');

        $commands = [
            '/member',
            '/member help',
            '/member list',
            '/member code pm.staff@annha.test',
            '/member link pm.staff@annha.test zuser_999',
            '/member off pm.staff@annha.test',
            '/member on pm.staff@annha.test',
        ];

        // 1. Unlinked user blocked on every subcommand
        foreach ($commands as $cmd) {
            $sent = $this->dispatchZaloText($cmd, 'zuser_unlinked_stranger', 'Stranger');
            $this->assertNotEmpty($sent);
            $this->assertStringContainsString('⛔ Bạn không có quyền quản lý thành viên Bot', $sent[0]);
        }

        // 2. Linked non-admin staff blocked on every subcommand
        foreach ($commands as $cmd) {
            $sent = $this->dispatchZaloText($cmd, 'zuser_staff_01', 'Nhân Viên PM');
            $this->assertNotEmpty($sent);
            $this->assertStringContainsString('⛔ Bạn không có quyền quản lý thành viên Bot', $sent[0]);
        }

        // Verify no pending code was created by non-admin attempts
        $this->assertDatabaseMissing('zalo_links', [
            'user_id' => $staff->id,
            'zalo_user_id' => null,
        ]);
    }

    public function test_owner_can_generate_link_code_and_employee_can_link_successfully(): void
    {
        $owner = $this->createMcpUser([
            'owner' => true,
            'name' => 'Giám Đốc Thịnh',
            'email' => 'boss@annha.test',
        ]);
        $this->linkUser($owner, 'zuser_owner_01');

        $employee = $this->createMcpUser([
            'owner' => false,
            'name' => 'Kế Toán Lan',
            'email' => 'lan.kt@annha.test',
        ]);

        // 1. Admin generates code via /member code
        $codeReplies = $this->dispatchZaloText('/member code lan.kt@annha.test', 'zuser_owner_01', 'Giám Đốc Thịnh');
        $this->assertNotEmpty($codeReplies);
        $this->assertMatchesRegularExpression('/\/link\s+([A-Z0-9]{8})/', $codeReplies[0], 'Expected /link <8-char code>');

        preg_match('/\/link\s+([A-Z0-9]{8})/', $codeReplies[0], $m);
        $code = $m[1];

        // 2. Employee uses /link <CODE>
        $linkReplies = $this->dispatchZaloText("/link {$code}", 'zuser_lan_01', 'Kế Toán Lan');
        $this->assertNotEmpty($linkReplies);
        $this->assertStringContainsString('Liên kết thành công', $linkReplies[0]);
        $this->assertStringContainsString('lan.kt@annha.test', $linkReplies[0]);

        $this->assertDatabaseHas('zalo_links', [
            'user_id' => $employee->id,
            'zalo_user_id' => 'zuser_lan_01',
            'is_active' => true,
            'link_code' => null,
        ]);
    }

    public function test_owner_can_direct_link_list_lock_prevent_self_lock_and_unlock_members(): void
    {
        $owner = $this->createMcpUser([
            'owner' => true,
            'name' => 'Giám Đốc Thịnh',
            'email' => 'boss2@annha.test',
        ]);
        $this->linkUser($owner, 'zuser_owner_02');

        $employee = $this->createMcpUser([
            'owner' => false,
            'name' => 'Kỹ Sư Hùng',
            'email' => 'hung.ks@annha.test',
        ]);

        // 1. /member help
        $helpReplies = $this->dispatchZaloText('/member help', 'zuser_owner_02');
        $this->assertStringContainsString('/member code <SĐT|email>', $helpReplies[0]);
        $this->assertStringContainsString('/member off <SĐT|email>', $helpReplies[0]);

        // 2. /member link <email> <zalo_id>
        $directLinkReplies = $this->dispatchZaloText('/member link hung.ks@annha.test zuser_hung_01', 'zuser_owner_02');
        $this->assertStringContainsString('Đã liên kết trực tiếp thành viên Bot', $directLinkReplies[0]);
        $this->assertStringContainsString('zuser_hung_01', $directLinkReplies[0]);

        // 3. /member list shows both owner and employee
        $listReplies = $this->dispatchZaloText('/member list', 'zuser_owner_02');
        $this->assertStringContainsString('boss2@annha.test', $listReplies[0]);
        $this->assertStringContainsString('hung.ks@annha.test', $listReplies[0]);
        $this->assertStringContainsString('🟢 Hoạt động', $listReplies[0]);

        // 4. Generate a pending code for employee too, then lock via /member off
        $codeReplies = $this->dispatchZaloText('/member code hung.ks@annha.test', 'zuser_owner_02');
        preg_match('/\/link\s+([A-Z0-9]{8})/', $codeReplies[0], $m);
        $staleCode = $m[1];

        // 5. Self-lock prevention
        $selfLockReplies = $this->dispatchZaloText('/member off boss2@annha.test', 'zuser_owner_02');
        $this->assertStringContainsString('không thể tự khóa', $selfLockReplies[0]);
        $this->assertDatabaseHas('zalo_links', [
            'user_id' => $owner->id,
            'zalo_user_id' => 'zuser_owner_02',
            'is_active' => true,
        ]);

        // 6. Lock employee via /member off
        $offReplies = $this->dispatchZaloText('/member off hung.ks@annha.test', 'zuser_owner_02');
        $this->assertStringContainsString('Đã khóa quyền hỏi Bot', $offReplies[0]);

        // Locked employee cannot ask Bot
        $blockedAskReplies = $this->dispatchZaloText('Xin chào bot', 'zuser_hung_01', 'Kỹ Sư Hùng');
        $this->assertStringContainsString('đang bị quản trị viên khóa quyền dùng Bot', $blockedAskReplies[0]);

        // Stale /link code was revoked and cannot re-link
        $staleLinkReplies = $this->dispatchZaloText("/link {$staleCode}", 'zuser_hung_02', 'Kỹ Sư Hùng');
        $this->assertStringContainsString('không hợp lệ hoặc đã hết hạn', $staleLinkReplies[0]);

        // 7. Re-enable via /member on
        $onReplies = $this->dispatchZaloText('/member on hung.ks@annha.test', 'zuser_owner_02');
        $this->assertStringContainsString('Đã mở lại quyền hỏi Bot', $onReplies[0]);
        $this->assertDatabaseHas('zalo_links', [
            'user_id' => $employee->id,
            'zalo_user_id' => 'zuser_hung_01',
            'is_active' => true,
        ]);

        // Re-enabled employee can ask Bot again
        $okAskReplies = $this->dispatchZaloText('Xin chào bot', 'zuser_hung_01', 'Kỹ Sư Hùng');
        $this->assertStringContainsString('Xin chào, tôi đã nhận câu hỏi của bạn.', $okAskReplies[0]);
    }

    public function test_employee_one_step_self_link_by_phone_or_email_with_security_guards_and_admin_phone_controls(): void
    {
        $owner = $this->createMcpUser([
            'owner' => true,
            'name' => 'Giám Đốc Thịnh',
            'email' => 'boss3@annha.test',
            'phone' => '0901000001',
        ]);
        $this->linkUser($owner, 'zuser_owner_03');

        $empPhone = $this->createMcpUser([
            'owner' => false,
            'name' => 'Nguyễn Văn An',
            'email' => 'an.nv@annha.test',
            'phone' => '0912.345.678',
        ]);

        $empEmail = $this->createMcpUser([
            'owner' => false,
            'name' => 'Trần Thị Bình',
            'email' => 'binh.tt@annha.test',
            'phone' => '0987654321',
        ]);

        // 1. Unlinked user gets friendly 1-line /link 0912345678 prompt (no artisan CLI jargon)
        $unlinkedReplies = $this->dispatchZaloText('Xin chào', 'zuser_an_01', 'An');
        $this->assertStringContainsString('/link 0912345678', $unlinkedReplies[0]);
        $this->assertStringNotContainsString('php artisan', $unlinkedReplies[0]);

        // 2. Employee self-links in 1 step using formatted Vietnamese phone (+84 / spaces)
        $selfLinkPhone = $this->dispatchZaloText('/link +84 912 345 678', 'zuser_an_01', 'An');
        $this->assertStringContainsString('Đã liên kết thành công tài khoản Nguyễn Văn An', $selfLinkPhone[0]);
        $this->assertDatabaseHas('zalo_links', [
            'user_id' => $empPhone->id,
            'zalo_user_id' => 'zuser_an_01',
            'is_active' => true,
        ]);

        // Employee can immediately ask Bot
        $askOk = $this->dispatchZaloText('Xin chào bot', 'zuser_an_01', 'An');
        $this->assertStringContainsString('Xin chào, tôi đã nhận câu hỏi của bạn.', $askOk[0]);

        // 3. Another Zalo account CANNOT hijack an already-linked ERP account
        $hijackReplies = $this->dispatchZaloText('/link 0912345678', 'zuser_attacker_99', 'Attacker');
        $this->assertStringContainsString('đã được liên kết với một tài khoản Zalo khác', $hijackReplies[0]);

        // 4. Employee self-links in 1 step using Email
        $selfLinkEmail = $this->dispatchZaloText('/link binh.tt@annha.test', 'zuser_binh_01', 'Bình');
        $this->assertStringContainsString('Đã liên kết thành công tài khoản Trần Thị Bình', $selfLinkEmail[0]);
        $this->assertDatabaseHas('zalo_links', [
            'user_id' => $empEmail->id,
            'zalo_user_id' => 'zuser_binh_01',
            'is_active' => true,
        ]);

        // 5. Admin locks employee using phone number: /member off 0912345678
        $adminOff = $this->dispatchZaloText('/member off 0912345678', 'zuser_owner_03');
        $this->assertStringContainsString('Đã khóa quyền hỏi Bot của Nguyễn Văn An', $adminOff[0]);

        // Locked employee CANNOT self-unlock via /link 0912345678 or /link email
        $selfUnlockAttempt = $this->dispatchZaloText('/link 0912345678', 'zuser_an_01', 'An');
        $this->assertStringContainsString('đang bị quản trị viên khóa quyền dùng Bot', $selfUnlockAttempt[0]);

        // 6. Admin re-enables employee using phone number: /member on 0912345678
        $adminOn = $this->dispatchZaloText('/member on 0912345678', 'zuser_owner_03');
        $this->assertStringContainsString('Đã mở lại quyền hỏi Bot cho Nguyễn Văn An', $adminOn[0]);

        // /member list shows phone numbers alongside email
        $listReplies = $this->dispatchZaloText('/member list', 'zuser_owner_03');
        $this->assertStringContainsString('0912.345.678', $listReplies[0]);
    }
}
