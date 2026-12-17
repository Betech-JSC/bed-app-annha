<?php

declare(strict_types=1);

namespace Tests\Feature\ZaloBot;

use App\Jobs\ProcessZaloBotUpdateJob;
use App\Models\ZaloBotRule;
use App\Models\ZaloLink;
use App\Services\ZaloBot\ZaloSkillImporterService;
use App\Services\ZaloBot\ZaloSkillRouterService;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Mcp\McpTestCase;

class ZaloSkillRoutingTest extends McpTestCase
{
    private const BOT_TOKEN = '123456:ZALO-SKILL-ROUTE-TOKEN';

    private const CHAT_ID = 'zalo_skill_route_chat_01';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'zalo_bot.enabled' => true,
            'zalo_bot.api_base_url' => 'https://bot-api.zaloplatforms.com',
            'zalo_bot.bot_token' => self::BOT_TOKEN,
            'zalo_bot.bot_name' => 'Bot AnNhaERP',
            'zalo_bot.max_skill_prompt_chars' => 8000,
        ]);
    }

    public function test_always_vs_on_demand_trigger_tag_scoring_and_isolation(): void
    {
        $owner = $this->createMcpUser(['owner' => true]);

        $alwaysRule = ZaloBotRule::query()->create([
            'type' => 'rule',
            'title' => 'Global Format Rule',
            'content' => 'ALWAYS_RULE_MARKER: Luôn ghi đơn vị VNĐ.',
            'scope' => 'always',
            'is_active' => true,
            'priority' => 10,
            'created_by' => $owner->id,
        ]);

        $tagOnlySkill = ZaloBotRule::query()->create([
            'type' => 'skill',
            'title' => 'Finance Tag Skill',
            'content' => 'TAG_SKILL_MARKER: Kiểm tra tỷ suất lợi nhuận gộp.',
            'scope' => 'on_demand',
            'triggers' => ['khong_khop_tu_khoa'],
            'tags' => ['finance'],
            'is_active' => true,
            'priority' => 5,
            'created_by' => $owner->id,
        ]);

        $triggerAndTagSkill = ZaloBotRule::query()->create([
            'type' => 'skill',
            'title' => 'EVM Trigger Skill',
            'content' => 'TRIGGER_SKILL_MARKER: Tính CPI và SPI theo chuẩn EVM.',
            'scope' => 'on_demand',
            'triggers' => ['evm', 'phan tich tien do'],
            'tags' => ['report_analytics', 'finance'],
            'is_active' => true,
            'priority' => 20,
            'created_by' => $owner->id,
        ]);

        $unrelatedSkill = ZaloBotRule::query()->create([
            'type' => 'skill',
            'title' => 'HR Onboarding Skill',
            'content' => 'UNRELATED_HR_MARKER: Quy trình thử việc nhân sự.',
            'scope' => 'on_demand',
            'triggers' => ['tuyen dung', 'thu viec'],
            'tags' => ['hr_onboarding'],
            'is_active' => true,
            'priority' => 1,
            'created_by' => $owner->id,
        ]);

        /** @var ZaloSkillRouterService $router */
        $router = app(ZaloSkillRouterService::class);

        // Case 1: Prompt matches trigger ('phân tích tiến độ') + profile ('report_analytics') + tag ('finance')
        $matched = $router->selectForRequest(
            userMessage: 'Hãy phân tích tiến độ EVM của dự án DA-01',
            profileName: 'report_analytics',
            profileSkillTags: ['report', 'finance']
        );

        $this->assertStringContainsString('ALWAYS_RULE_MARKER', $matched['prompt']);
        $this->assertStringContainsString('TRIGGER_SKILL_MARKER', $matched['prompt']);
        $this->assertStringContainsString('TAG_SKILL_MARKER', $matched['prompt']);
        $this->assertStringNotContainsString('UNRELATED_HR_MARKER', $matched['prompt']);

        // Order: always first, then higher-scored trigger+profile+tag skill before tag-only skill
        $this->assertSame(
            [$alwaysRule->id, $triggerAndTagSkill->id, $tagOnlySkill->id],
            $matched['injected_skill_ids']
        );
        $this->assertSame(1, $matched['skipped_count']);

        // Case 2: Unrelated prompt & profile -> only 'always' rule injected, all on_demand isolated
        $isolated = $router->selectForRequest(
            userMessage: 'Xin chào buổi sáng',
            profileName: 'general',
            profileSkillTags: ['general']
        );

        $this->assertSame([$alwaysRule->id], $isolated['injected_skill_ids']);
        $this->assertStringContainsString('ALWAYS_RULE_MARKER', $isolated['prompt']);
        $this->assertStringNotContainsString('TRIGGER_SKILL_MARKER', $isolated['prompt']);
        $this->assertStringNotContainsString('TAG_SKILL_MARKER', $isolated['prompt']);
        $this->assertStringNotContainsString('UNRELATED_HR_MARKER', $isolated['prompt']);
        $this->assertSame(3, $isolated['skipped_count']);
    }

    public function test_max_skill_prompt_chars_budget_and_per_rule_max_chars_enforcement(): void
    {
        $owner = $this->createMcpUser(['owner' => true]);

        $skillA = ZaloBotRule::query()->create([
            'type' => 'skill',
            'title' => 'Short Skill A',
            'content' => str_repeat('A', 200),
            'scope' => 'always',
            'max_chars' => 40,
            'is_active' => true,
            'priority' => 1,
            'created_by' => $owner->id,
        ]);

        ZaloBotRule::query()->create([
            'type' => 'skill',
            'title' => 'Large Skill B',
            'content' => str_repeat('B', 500),
            'scope' => 'always',
            'is_active' => true,
            'priority' => 2,
            'created_by' => $owner->id,
        ]);

        /** @var ZaloSkillRouterService $router */
        $router = app(ZaloSkillRouterService::class);
        $selected = $router->selectForRequest(
            userMessage: 'Xin chào',
            profileName: 'general',
            profileSkillTags: ['general'],
            maxChars: 150
        );

        $this->assertSame([$skillA->id], $selected['injected_skill_ids']);
        $this->assertSame(1, $selected['skipped_count']);
        $this->assertLessThanOrEqual(150, mb_strlen($selected['prompt'], 'UTF-8'));
        $this->assertStringContainsString('...', $selected['prompt']);
        $this->assertStringNotContainsString('Large Skill B', $selected['prompt']);
    }

    public function test_yaml_frontmatter_import_parses_and_persists_routing_metadata(): void
    {
        $owner = $this->createMcpUser(['owner' => true]);

        $markdown = <<<'MD'
---
name: Construction EVM Audit
scope: on_demand
triggers:
  - evm
  - chi phi vuot ngan sach
tags: [finance, report_analytics]
max_chars: 1200
---
# Construction EVM Audit

Hướng dẫn phân tích CPI/SPI và cảnh báo vượt ngân sách dự án.
MD;

        Http::fake([
            'https://raw.githubusercontent.com/example-org/erp-skills/main/evm/SKILL.md' => Http::response($markdown, 200),
        ]);

        /** @var ZaloSkillImporterService $importer */
        $importer = app(ZaloSkillImporterService::class);
        $rule = $importer->importAndPersist(
            'https://github.com/example-org/erp-skills/blob/main/evm/SKILL.md',
            $owner->id
        );

        $this->assertSame('Construction EVM Audit', $rule->title);
        $this->assertSame('on_demand', $rule->scope);
        $this->assertSame(['evm', 'chi phi vuot ngan sach'], $rule->triggers);
        $this->assertSame(['finance', 'report_analytics'], $rule->tags);
        $this->assertSame(1200, $rule->max_chars);
        $this->assertTrue($rule->is_active);
    }

    public function test_admin_skill_route_command_updates_routing_metadata_and_blocks_non_admin(): void
    {
        $admin = $this->createMcpUser(['owner' => true]);
        $regularUser = $this->createMcpUser(['owner' => false]);

        ZaloLink::query()->create([
            'user_id' => $admin->id,
            'zalo_user_id' => 'zuser_skill_admin',
            'zalo_display_name' => $admin->name,
            'is_active' => true,
            'linked_at' => now(),
        ]);
        ZaloLink::query()->create([
            'user_id' => $regularUser->id,
            'zalo_user_id' => 'zuser_skill_regular',
            'zalo_display_name' => $regularUser->name,
            'is_active' => true,
            'linked_at' => now(),
        ]);

        $skill = ZaloBotRule::query()->create([
            'type' => 'skill',
            'title' => 'Budget Alert Skill',
            'content' => 'Cảnh báo vượt ngân sách.',
            'scope' => 'always',
            'is_active' => true,
            'priority' => 10,
            'created_by' => $admin->id,
        ]);

        $sentMessages = [];
        Http::fake([
            'https://bot-api.zaloplatforms.com/*' => function (HttpClientRequest $req) use (&$sentMessages) {
                $sentMessages[] = (string) ($req->data()['text'] ?? '');

                return Http::response(['ok' => true], 200);
            },
        ]);

        // Non-admin blocked
        $this->runZaloCommand("/skill route {$skill->id} on_demand | ngan sach, chi phi | finance", 'zuser_skill_regular');
        $this->assertStringContainsString('Quản trị viên', (string) end($sentMessages));
        $skill->refresh();
        $this->assertSame('always', $skill->scope);

        // Admin succeeds
        $this->runZaloCommand("/skill route {$skill->id} on_demand | ngan sach, chi phi | finance, report", 'zuser_skill_admin');
        $lastReply = (string) end($sentMessages);
        $this->assertStringContainsString('on_demand', $lastReply);

        $skill->refresh();
        $this->assertSame('on_demand', $skill->scope);
        $this->assertSame(['ngan sach', 'chi phi'], $skill->triggers);
        $this->assertSame(['finance', 'report'], $skill->tags);
    }

    private function runZaloCommand(string $text, string $zaloUserId): void
    {
        $job = new ProcessZaloBotUpdateJob([
            'event_name' => 'message.text.received',
            'message' => [
                'message_id' => 'zmsg_sr_'.Str::lower(Str::random(12)),
                'date' => (int) (microtime(true) * 1000),
                'message_type' => 'CHAT_TEXT',
                'from' => [
                    'id' => $zaloUserId,
                    'display_name' => 'Tester',
                    'is_bot' => false,
                ],
                'chat' => [
                    'id' => self::CHAT_ID,
                    'chat_type' => 'PRIVATE',
                ],
                'text' => $text,
            ],
        ]);

        app()->call([$job, 'handle']);
    }
}
