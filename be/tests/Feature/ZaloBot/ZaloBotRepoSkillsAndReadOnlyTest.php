<?php

declare(strict_types=1);

namespace Tests\Feature\ZaloBot;

use App\Console\Commands\ZaloBotSyncSkillsCommand;
use App\Models\ZaloBotRule;
use App\Models\ZaloPendingAction;
use App\Services\ZaloBot\ZaloMcpToolBridgeService;
use App\Services\ZaloBot\ZaloSkillImporterService;
use App\Services\ZaloBot\ZaloSkillRouterService;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Mcp\McpTestCase;

class ZaloBotRepoSkillsAndReadOnlyTest extends McpTestCase
{
    private const SKILLS = [
        'annha-business-context',
        'annha-data-dictionary',
        'annha-insight-rules',
        'annha-report-routing',
        'annha-report-templates',
    ];

    private const WRITE_TOOLS = [
        'cost_draft_upsert',
        'additional_cost_draft_upsert',
        'project_create_draft',
        'project_update',
        'approval_transition',
        'approval_submit',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'zalo_bot.enabled' => true,
            'zalo_bot.skills_path' => resource_path('zalo-bot/skills'),
            'zalo_bot.skills_source_base' => 'https://github.com/Betech-JSC/bed-app-annha/blob/main/be/resources/zalo-bot/skills',
            'zalo_bot.max_skill_prompt_chars' => 22000,
            'zalo_bot.charts_enabled' => false,
        ]);
    }

    public function test_repo_skill_files_have_valid_frontmatter_and_fit_limits(): void
    {
        $importer = app(ZaloSkillImporterService::class);

        foreach (self::SKILLS as $skill) {
            $file = resource_path("zalo-bot/skills/{$skill}/SKILL.md");
            $this->assertFileExists($file);

            $raw = (string) file_get_contents($file);
            $this->assertLessThanOrEqual(ZaloBotSyncSkillsCommand::MAX_CHARS, mb_strlen($raw, 'UTF-8'), $skill);

            $frontmatter = $importer->parseFrontmatter($raw);
            $this->assertNotNull($frontmatter['name'], $skill);
            $this->assertContains($frontmatter['scope'], ['always', 'on_demand'], $skill);

            if ($frontmatter['scope'] === 'on_demand') {
                $this->assertNotEmpty($frontmatter['triggers'], $skill);
                $this->assertNotEmpty($frontmatter['tags'], $skill);
            }

            $body = ZaloBotSyncSkillsCommand::stripFrontmatter($raw);
            $this->assertStringStartsNotWith('---', $body);
            if ($frontmatter['max_chars'] !== null) {
                $this->assertLessThanOrEqual($frontmatter['max_chars'], mb_strlen($body, 'UTF-8'), "{$skill} bị cắt bởi max_chars");
            }

            // No personal data in skills: no e-mail addresses or Vietnamese phone numbers.
            $this->assertDoesNotMatchRegularExpression('/[\w.+-]+@[\w-]+\.[\w.]+/u', $body, $skill);
            $this->assertDoesNotMatchRegularExpression('/(?<!\d)0\d{9}(?!\d)/', $body, $skill);
        }
    }

    public function test_skills_sync_command_dry_run_then_creates_and_updates_without_duplicates(): void
    {
        $this->assertSame(0, Artisan::call('zalo-bot:skills-sync', ['--dry-run' => true]));
        $this->assertSame(0, ZaloBotRule::query()->count());

        $this->assertSame(0, Artisan::call('zalo-bot:skills-sync'));
        $rules = ZaloBotRule::query()->where('type', 'skill')->get();
        $this->assertCount(count(self::SKILLS), $rules);

        foreach ($rules as $rule) {
            $this->assertTrue((bool) $rule->is_active);
            $this->assertStringStartsNotWith('---', (string) $rule->content);
            $this->assertStringStartsWith(
                'https://github.com/Betech-JSC/bed-app-annha/blob/main/be/resources/zalo-bot/skills/',
                (string) $rule->source_url
            );
        }

        $always = $rules->where('scope', 'always')->pluck('source_url')->implode(' ');
        $this->assertStringContainsString('annha-data-dictionary', $always);
        $this->assertStringContainsString('annha-report-routing', $always);

        // Admin turns one off, then a later sync updates the same rows (no duplicates) and re-activates it.
        $rules->first()->update(['is_active' => false, 'content' => 'cũ']);
        $this->assertSame(0, Artisan::call('zalo-bot:skills-sync'));
        $this->assertSame(count(self::SKILLS), ZaloBotRule::query()->count());
        $this->assertSame(0, ZaloBotRule::query()->where('is_active', false)->count());
        $this->assertNotSame('cũ', (string) $rules->first()->fresh()->content);
    }

    public function test_report_request_injects_all_five_skills_and_quick_lookup_keeps_always_skills(): void
    {
        Artisan::call('zalo-bot:skills-sync');
        $router = app(ZaloSkillRouterService::class);

        $report = $router->selectForRequest(
            'Báo cáo tuần này, có cảnh báo gì, vì sao dự án chậm',
            'report_analytics',
            ['report', 'analytics', 'finance', 'chart']
        );
        $this->assertCount(count(self::SKILLS), $report['injected_skill_ids']);
        $this->assertLessThanOrEqual(22000, mb_strlen($report['prompt'], 'UTF-8'));
        $this->assertStringContainsString('Chỉ phiếu ĐÃ DUYỆT', $report['prompt']);

        $lookup = $router->selectForRequest('DA-2026-001 còn phải thu bao nhiêu', 'quick_lookup', ['lookup', 'quick']);
        $alwaysIds = ZaloBotRule::query()->where('scope', 'always')->pluck('id')->map(fn ($id) => (int) $id)->all();
        foreach ($alwaysIds as $id) {
            $this->assertContains($id, $lookup['injected_skill_ids']);
        }
    }

    public function test_read_only_lock_hides_and_refuses_write_tools_even_when_writes_are_allowed(): void
    {
        config([
            'zalo_bot.read_only' => true,
            'zalo_bot.allow_write' => true,
            'zalo_bot.allow_approve' => true,
        ]);

        $user = $this->createMcpUser([], true);
        $bridge = app(ZaloMcpToolBridgeService::class);

        $names = array_column($bridge->anthropicToolsForUser($user), 'name');
        $this->assertContains('projects_list', $names);
        $this->assertContains('finance_summary_get', $names);
        foreach (self::WRITE_TOOLS as $writeTool) {
            $this->assertNotContains($writeTool, $names);
        }

        foreach ([false, true] as $confirmed) {
            $result = $bridge->executeTool(
                $user,
                'cost_draft_upsert',
                ['project_id' => 1, 'amount' => 1000000],
                'chat_read_only',
                'zuser_read_only',
                $confirmed
            );
            $this->assertTrue($result['is_error']);
            $this->assertStringContainsString('chỉ đọc', $result['content']);
        }
        $this->assertSame(0, ZaloPendingAction::query()->count());

        // The lock is explicit: only ZALO_BOT_READ_ONLY=false lets ALLOW_WRITE take effect again.
        config(['zalo_bot.read_only' => false]);
        $this->assertContains('cost_draft_upsert', array_column($bridge->anthropicToolsForUser($user), 'name'));
    }
}
