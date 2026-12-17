<?php

declare(strict_types=1);

namespace Tests\Feature\ZaloBot;

use App\Jobs\ProcessZaloBotUpdateJob;
use App\Models\User;
use App\Models\ZaloBotRule;
use App\Models\ZaloLink;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Mcp\McpTestCase;

class ZaloBotRulesAndSkillsTest extends McpTestCase
{
    private const BOT_TOKEN = '123456:ZALO-RULES-TOKEN';

    private const BOT_NAME = 'Bot AnNhaERP';

    private const CHAT_ID = 'zalo_rules_chat_001';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'zalo_bot.enabled' => true,
            'zalo_bot.api_base_url' => 'https://bot-api.zaloplatforms.com',
            'zalo_bot.bot_token' => self::BOT_TOKEN,
            'zalo_bot.bot_name' => self::BOT_NAME,
            'zalo_bot.webhook_secret' => 'zalo-rules-secret',
            'zalo_bot.allowed_chat_ids' => [self::CHAT_ID],
            'zalo_bot.allow_write' => false,
            'zalo_bot.allow_approve' => false,
            'zalo_bot.anthropic_api_key' => 'sk-ant-test-rules-key',
            'zalo_bot.anthropic_model' => 'claude-sonnet-4-5',
            'zalo_bot.anthropic_version' => '2023-06-01',
            'zalo_bot.anthropic_max_tokens' => 1024,
            'zalo_bot.max_tool_rounds' => 6,
            'zalo_bot.history_limit' => 16,
            'zalo_bot.pending_action_ttl_minutes' => 10,
        ]);
    }

    private function runZaloText(string $text, string $zaloUserId, string $chatId = self::CHAT_ID, string $chatType = 'GROUP'): void
    {
        $payload = [
            'event_name' => 'message.text.received',
            'message' => [
                'message_id' => 'zmsg_'.Str::lower(Str::random(12)),
                'date' => (int) (microtime(true) * 1000),
                'message_type' => 'CHAT_TEXT',
                'from' => [
                    'id' => $zaloUserId,
                    'display_name' => 'Tester '.$zaloUserId,
                    'is_bot' => false,
                ],
                'chat' => [
                    'id' => $chatId,
                    'chat_type' => $chatType,
                ],
                'text' => $text,
            ],
        ];

        $job = new ProcessZaloBotUpdateJob($payload);
        app()->call([$job, 'handle']);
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

    public function test_non_admin_linked_user_cannot_add_rule_or_install_skill(): void
    {
        Http::fake([
            'https://bot-api.zaloplatforms.com/*' => Http::response(['ok' => true], 200),
        ]);

        $regularUser = $this->createMcpUser([], owner: false);
        $this->linkUser($regularUser, 'zuser_non_admin');

        $countBefore = ZaloBotRule::query()->count();

        $this->runZaloText('/rule add Luôn trả lời ngắn gọn dưới 5 dòng', 'zuser_non_admin');
        $this->runZaloText('/skill install https://github.com/org/repo/blob/main/SKILL.md', 'zuser_non_admin');

        $this->assertSame($countBefore, ZaloBotRule::query()->count());

        // Zero external GitHub requests
        Http::assertNotSent(fn (HttpClientRequest $req): bool => str_contains($req->url(), 'github'));
    }

    public function test_admin_owner_can_manage_rules_lifecycle_add_list_off_on_del(): void
    {
        Http::fake([
            'https://bot-api.zaloplatforms.com/*' => Http::response(['ok' => true], 200),
        ]);

        $owner = $this->createMcpUser([], owner: true);
        $this->linkUser($owner, 'zuser_owner_rules');

        // Add
        $this->runZaloText('/rule add Luôn xưng hô lịch sự và nêu rõ mã dự án', 'zuser_owner_rules');

        $rule = ZaloBotRule::query()
            ->where('type', 'rule')
            ->where('created_by', $owner->id)
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ZaloBotRule::class, $rule);
        $this->assertTrue($rule->is_active);
        $this->assertStringContainsString('Luôn xưng hô lịch sự', $rule->content);

        // List
        $this->runZaloText('/rule list', 'zuser_owner_rules');

        // Off
        $this->runZaloText("/rule off {$rule->id}", 'zuser_owner_rules');
        $this->assertFalse($rule->fresh()->is_active);

        // On
        $this->runZaloText("/rule on {$rule->id}", 'zuser_owner_rules');
        $this->assertTrue($rule->fresh()->is_active);

        // Del
        $this->runZaloText("/rule del {$rule->id}", 'zuser_owner_rules');
        $this->assertNull(ZaloBotRule::query()->find($rule->id));

        $sentTexts = [];
        Http::assertSent(function (HttpClientRequest $req) use (&$sentTexts): bool {
            if (str_ends_with($req->url(), '/sendMessage')) {
                $sentTexts[] = (string) ($req->data()['text'] ?? '');
            }

            return true;
        });

        $this->assertCount(5, $sentTexts);
        $this->assertStringContainsString("Đã thêm Rule #{$rule->id}", $sentTexts[0]);
        $this->assertStringContainsString("#{$rule->id} [ON]", $sentTexts[1]);
        $this->assertStringContainsString("TẮT [OFF] Rule #{$rule->id}", $sentTexts[2]);
        $this->assertStringContainsString("BẬT [ON] Rule #{$rule->id}", $sentTexts[3]);
        $this->assertStringContainsString("Đã xóa Rule #{$rule->id}", $sentTexts[4]);
    }

    public function test_admin_can_add_skill_and_install_and_sync_from_github_blob_url(): void
    {
        $owner = $this->createMcpUser([], owner: true);
        $this->linkUser($owner, 'zuser_owner_skills');

        $rawUrl = 'https://raw.githubusercontent.com/org/repo/main/skills/finance/SKILL.md';
        $githubUrl = 'https://github.com/org/repo/blob/main/skills/finance/SKILL.md';

        $v1Markdown = "---\nname: Finance Audit Skill\ndescription: Kiểm tra dòng tiền\n---\n\n# Finance Audit\nLuôn đối chiếu công nợ trước khi báo cáo.";
        $v2Markdown = "---\nname: Finance Audit Skill V2\ndescription: Bản cập nhật\n---\n\n# Finance Audit V2\nBổ sung cảnh báo vượt ngân sách 10%.";

        Http::fake([
            $rawUrl => Http::sequence()
                ->push($v1Markdown, 200)
                ->push($v2Markdown, 200),
            'https://bot-api.zaloplatforms.com/*' => Http::response(['ok' => true], 200),
        ]);

        // Manual /skill add
        $this->runZaloText('/skill add Báo cáo tiến độ | Luôn liệt kê % hoàn thành và hạng mục trễ hạn.', 'zuser_owner_skills');

        $manualSkill = ZaloBotRule::query()
            ->where('type', 'skill')
            ->where('title', 'Báo cáo tiến độ')
            ->first();
        $this->assertInstanceOf(ZaloBotRule::class, $manualSkill);
        $this->assertNull($manualSkill->source_url);
        $this->assertStringContainsString('hạng mục trễ hạn', $manualSkill->content);

        // GitHub /skill install
        $this->runZaloText("/skill install {$githubUrl}", 'zuser_owner_skills');

        $ghSkill = ZaloBotRule::query()
            ->where('type', 'skill')
            ->where('source_url', $githubUrl)
            ->first();
        $this->assertInstanceOf(ZaloBotRule::class, $ghSkill);
        $this->assertSame('Finance Audit Skill', $ghSkill->title);
        $this->assertStringContainsString('đối chiếu công nợ', $ghSkill->content);

        // /skill sync <id>
        $this->runZaloText("/skill sync {$ghSkill->id}", 'zuser_owner_skills');

        $ghSkill->refresh();
        $this->assertSame('Finance Audit Skill V2', $ghSkill->title);
        $this->assertStringContainsString('cảnh báo vượt ngân sách 10%', $ghSkill->content);
    }

    public function test_skill_install_blocks_ssrf_urls_with_zero_outbound_http_requests(): void
    {
        Http::fake([
            'https://bot-api.zaloplatforms.com/*' => Http::response(['ok' => true], 200),
        ]);

        $owner = $this->createMcpUser([], owner: true);
        $this->linkUser($owner, 'zuser_owner_ssrf');

        $countBefore = ZaloBotRule::query()->count();

        $this->runZaloText('/skill install http://127.0.0.1/secret.md', 'zuser_owner_ssrf');
        $this->runZaloText('/skill install https://evil.example.com/SKILL.md', 'zuser_owner_ssrf');

        $this->assertSame($countBefore, ZaloBotRule::query()->count());

        // Strictly zero outbound HTTP requests to any host other than Zalo Bot API
        Http::assertNotSent(function (HttpClientRequest $req): bool {
            return ! str_starts_with($req->url(), 'https://bot-api.zaloplatforms.com/');
        });
    }

    public function test_claude_request_enables_prompt_caching_and_injects_only_active_rules_and_skills(): void
    {
        $owner = $this->createMcpUser([], owner: true);
        $this->linkUser($owner, 'zuser_cache_test');

        ZaloBotRule::query()->create([
            'type' => 'rule',
            'title' => 'Active Rule',
            'content' => 'RULE_ACTIVE_MARKER_2026: Luôn dùng đơn vị triệu đồng.',
            'is_active' => true,
            'priority' => 10,
            'created_by' => $owner->id,
        ]);
        ZaloBotRule::query()->create([
            'type' => 'rule',
            'title' => 'Inactive Rule',
            'content' => 'RULE_INACTIVE_MARKER_9999: Không được xuất hiện.',
            'is_active' => false,
            'priority' => 20,
            'created_by' => $owner->id,
        ]);
        ZaloBotRule::query()->create([
            'type' => 'skill',
            'title' => 'Active Skill',
            'content' => 'SKILL_ACTIVE_MARKER_2026: Phân tích EVM CPI/SPI.',
            'is_active' => true,
            'priority' => 10,
            'created_by' => $owner->id,
        ]);
        ZaloBotRule::query()->create([
            'type' => 'skill',
            'title' => 'Inactive Skill',
            'content' => 'SKILL_INACTIVE_MARKER_9999: Không được xuất hiện.',
            'is_active' => false,
            'priority' => 20,
            'created_by' => $owner->id,
        ]);

        $capturedPayload = null;

        Http::fake([
            'https://api.anthropic.com/v1/messages' => function (HttpClientRequest $req) use (&$capturedPayload) {
                $capturedPayload = $req->data();

                return Http::response([
                    'id' => 'msg_cache_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'stop_reason' => 'end_turn',
                    'content' => [
                        ['type' => 'text', 'text' => 'Đã nhận yêu cầu.'],
                    ],
                ], 200);
            },
            'https://bot-api.zaloplatforms.com/*' => Http::response(['ok' => true], 200),
        ]);

        $this->runZaloText('Tóm tắt tình hình hôm nay', 'zuser_cache_test', self::CHAT_ID, 'PRIVATE');

        $this->assertIsArray($capturedPayload);

        // Verify system is 2-block content array: Block 0 static cached, Block 1 dynamic with routed rules/skills
        $system = $capturedPayload['system'] ?? null;
        $this->assertIsArray($system);
        $this->assertCount(2, $system);
        $this->assertSame('text', $system[0]['type'] ?? null);
        $this->assertSame(['type' => 'ephemeral'], $system[0]['cache_control'] ?? null);
        $this->assertSame('text', $system[1]['type'] ?? null);
        $this->assertArrayNotHasKey('cache_control', $system[1]);

        $staticText = (string) ($system[0]['text'] ?? '');
        $dynamicText = (string) ($system[1]['text'] ?? '');
        $this->assertStringNotContainsString('RULE_ACTIVE_MARKER_2026', $staticText);
        $this->assertStringContainsString('QUY TẮC BẮT BUỘC (RULES)', $dynamicText);
        $this->assertStringContainsString('KỸ NĂNG CHUYÊN BIỆT (SKILLS)', $dynamicText);
        $this->assertStringContainsString('RULE_ACTIVE_MARKER_2026', $dynamicText);
        $this->assertStringContainsString('SKILL_ACTIVE_MARKER_2026', $dynamicText);
        $this->assertStringNotContainsString('RULE_INACTIVE_MARKER_9999', $dynamicText);
        $this->assertStringNotContainsString('SKILL_INACTIVE_MARKER_9999', $dynamicText);

        // Verify last tool in tools[] has ephemeral cache_control
        $tools = $capturedPayload['tools'] ?? [];
        $this->assertNotEmpty($tools);
        $lastTool = end($tools);
        $this->assertSame(['type' => 'ephemeral'], $lastTool['cache_control'] ?? null);
    }

    public function test_multi_zalo_id_linking_keeps_all_three_ids_active_for_same_user(): void
    {
        Http::fake([
            'https://bot-api.zaloplatforms.com/*' => Http::response(['ok' => true], 200),
        ]);

        $user = $this->createMcpUser();

        // 1. Direct link id_1
        $this->assertSame(0, Artisan::call('zalo-bot:link-user', [
            'user' => $user->email,
            '--zalo-id' => 'zalo_multi_id_1',
        ]));

        // 2. Direct link id_2
        $this->assertSame(0, Artisan::call('zalo-bot:link-user', [
            'user' => $user->email,
            '--zalo-id' => 'zalo_multi_id_2',
        ]));

        // 3. Generate --code and link from id_3 via /link <CODE>
        $this->assertSame(0, Artisan::call('zalo-bot:link-user', [
            'user' => $user->email,
            '--code' => true,
        ]));

        $codeRow = ZaloLink::query()
            ->where('user_id', $user->id)
            ->whereNull('zalo_user_id')
            ->whereNotNull('link_code')
            ->first();

        $this->assertInstanceOf(ZaloLink::class, $codeRow);
        $code = (string) $codeRow->link_code;

        $this->runZaloText("/link {$code}", 'zalo_multi_id_3', self::CHAT_ID, 'GROUP');

        $activeZaloIds = ZaloLink::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->pluck('zalo_user_id')
            ->all();

        $this->assertCount(3, $activeZaloIds);
        $this->assertContains('zalo_multi_id_1', $activeZaloIds);
        $this->assertContains('zalo_multi_id_2', $activeZaloIds);
        $this->assertContains('zalo_multi_id_3', $activeZaloIds);
    }

    public function test_non_admin_erp_user_can_manage_rules_when_listed_in_admin_zalo_or_erp_ids(): void
    {
        Http::fake([
            'https://bot-api.zaloplatforms.com/*' => Http::response(['ok' => true], 200),
        ]);

        // 1. Designated via zalo_bot.admin_zalo_user_ids
        $zaloDesignatedUser = $this->createMcpUser([], owner: false);
        $this->linkUser($zaloDesignatedUser, 'zuser_designated_zalo_admin');

        config()->set('zalo_bot.admin_zalo_user_ids', ['zuser_designated_zalo_admin']);
        config()->set('zalo_bot.admin_erp_user_ids', []);

        $this->runZaloText('/rule add Luôn ghi rõ đơn vị tính VNĐ', 'zuser_designated_zalo_admin');

        $ruleFromZaloConfig = ZaloBotRule::query()
            ->where('type', 'rule')
            ->where('created_by', $zaloDesignatedUser->id)
            ->first();

        $this->assertInstanceOf(ZaloBotRule::class, $ruleFromZaloConfig);
        $this->assertSame('Luôn ghi rõ đơn vị tính VNĐ', $ruleFromZaloConfig->content);

        // 2. Designated via zalo_bot.admin_erp_user_ids
        $erpDesignatedUser = $this->createMcpUser([], owner: false);
        $this->linkUser($erpDesignatedUser, 'zuser_designated_erp_admin');

        config()->set('zalo_bot.admin_zalo_user_ids', []);
        config()->set('zalo_bot.admin_erp_user_ids', [(int) $erpDesignatedUser->id]);

        $this->runZaloText('/rule add Tóm tắt tiến độ theo từng tuần', 'zuser_designated_erp_admin');

        $ruleFromErpConfig = ZaloBotRule::query()
            ->where('type', 'rule')
            ->where('created_by', $erpDesignatedUser->id)
            ->first();

        $this->assertInstanceOf(ZaloBotRule::class, $ruleFromErpConfig);
        $this->assertSame('Tóm tắt tiến độ theo từng tuần', $ruleFromErpConfig->content);
    }
}
