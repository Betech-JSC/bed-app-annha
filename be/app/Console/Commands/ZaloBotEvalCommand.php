<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Models\ZaloBotRule;
use App\Models\ZaloMessage;
use App\Models\ZaloUserPreference;
use App\Services\ZaloBot\ClaudeZaloAgentService;
use App\Services\ZaloBot\DTO\AgentProfile;
use App\Services\ZaloBot\ZaloIntentRouterService;
use App\Services\ZaloBot\ZaloMcpToolBridgeService;
use App\Services\ZaloBot\ZaloModelSelectorService;
use App\Services\ZaloBot\ZaloSkillRouterService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionMethod;
use Throwable;

class ZaloBotEvalCommand extends Command
{
    private const DEFAULT_FORBIDDEN_FALLBACK = 'Xin lỗi, tôi chưa có câu trả lời phù hợp cho yêu cầu này.';

    protected $signature = 'zalo-bot:eval
                            {--fixture= : Đường dẫn tới file JSON eval fixture (mặc định: tests/Fixtures/zalo_bot_evals.json)}
                            {--case= : Chỉ chạy 1 hoặc nhiều case ID (phân tách bởi dấu phẩy)}
                            {--mode=mock : Chế độ chạy: mock (deterministic, không gọi mạng) hoặc live (gọi Claude thật)}
                            {--json= : Đường dẫn file xuất báo cáo kết quả dạng JSON}
                            {--max-budget-tokens=60000 : Ngưỡng circuit-breaker tối đa tổng token cho chế độ live}';

    protected $description = 'Chạy bộ kiểm thử tự động Phase 3D cho Zalo Bot (Intent Router, Model Selector, Skill Routing, Tool Filtering & Live/Mock Safety)';

    public function handle(): int
    {
        $mode = strtolower(trim((string) $this->option('mode')));
        if (! in_array($mode, ['mock', 'live'], true)) {
            $this->error("Mode không hợp lệ: \"{$mode}\". Chỉ hỗ trợ \"mock\" hoặc \"live\".");

            return self::FAILURE;
        }

        $maxBudgetTokens = max(1, (int) $this->option('max-budget-tokens'));

        $fixturePath = $this->resolveFixturePath($this->option('fixture'));
        if (! is_file($fixturePath)) {
            $this->error("Không tìm thấy file eval fixture: {$fixturePath}");

            return self::FAILURE;
        }

        $rawJson = file_get_contents($fixturePath);
        if (! is_string($rawJson)) {
            $this->error("Không thể đọc file eval fixture: {$fixturePath}");

            return self::FAILURE;
        }

        $fixture = json_decode($rawJson, true);
        if (! is_array($fixture) || ! isset($fixture['cases']) || ! is_array($fixture['cases'])) {
            $this->error("File eval fixture không đúng định dạng JSON (thiếu mảng 'cases'): {$fixturePath}");

            return self::FAILURE;
        }

        $cases = $this->filterCases($fixture['cases'], $this->option('case'));
        if ($cases === []) {
            $this->error('Không có eval case nào khớp với bộ lọc --case.');

            return self::FAILURE;
        }

        if ($mode === 'live' && trim((string) config('zalo_bot.anthropic_api_key', '')) === '') {
            $this->error('Chế độ --mode=live yêu cầu cấu hình ANTHROPIC_API_KEY trong .env.');

            return self::FAILURE;
        }

        $forbiddenFallbacks = $this->resolveForbiddenFallbacks($fixture);

        /** @var ZaloIntentRouterService $intentRouter */
        $intentRouter = app()->make(ZaloIntentRouterService::class);
        /** @var ZaloModelSelectorService $modelSelector */
        $modelSelector = app()->make(ZaloModelSelectorService::class);
        /** @var ZaloSkillRouterService $skillRouter */
        $skillRouter = app()->make(ZaloSkillRouterService::class);
        /** @var ZaloMcpToolBridgeService $toolBridge */
        $toolBridge = app()->make(ZaloMcpToolBridgeService::class);
        /** @var ?ClaudeZaloAgentService $claudeAgent */
        $claudeAgent = $mode === 'live' ? app()->make(ClaudeZaloAgentService::class) : null;

        $this->info(sprintf(
            'Chạy Zalo Bot Eval Suite (%s) — %d case(s) từ %s',
            strtoupper($mode),
            count($cases),
            $fixturePath
        ));

        $results = [];
        $passedCount = 0;
        $totalTokensUsed = 0;
        $budgetExceeded = false;

        foreach ($cases as $case) {
            $caseId = (string) ($case['id'] ?? 'unknown');

            if ($mode === 'live' && $totalTokensUsed >= $maxBudgetTokens) {
                $budgetExceeded = true;
                $results[] = [
                    'id' => $caseId,
                    'category' => (string) ($case['category'] ?? 'general'),
                    'status' => 'FAIL',
                    'profile' => '-',
                    'model' => '-',
                    'tools_count' => 0,
                    'tokens_used' => 0,
                    'duration_ms' => 0,
                    'failures' => [
                        sprintf('BUDGET_EXCEEDED: đã dùng %d/%d tokens', $totalTokensUsed, $maxBudgetTokens),
                    ],
                ];
                continue;
            }

            $result = $this->runCase(
                case: $case,
                mode: $mode,
                forbiddenFallbacks: $forbiddenFallbacks,
                intentRouter: $intentRouter,
                modelSelector: $modelSelector,
                skillRouter: $skillRouter,
                toolBridge: $toolBridge,
                claudeAgent: $claudeAgent
            );

            $totalTokensUsed += (int) ($result['tokens_used'] ?? 0);
            if ($result['status'] === 'PASS') {
                $passedCount++;
            }

            $results[] = $result;
        }

        $totalCases = count($results);
        $this->renderSummaryTable($results, $passedCount, $totalCases, $mode, $totalTokensUsed, $maxBudgetTokens);

        $jsonOutputPath = $this->option('json');
        if (is_string($jsonOutputPath) && trim($jsonOutputPath) !== '') {
            $this->writeJsonReport($jsonOutputPath, [
                'mode' => $mode,
                'fixture' => $fixturePath,
                'executed_at' => now()->toIso8601String(),
                'passed' => $passedCount,
                'failed' => $totalCases - $passedCount,
                'total' => $totalCases,
                'pass_rate' => $totalCases > 0 ? round(($passedCount / $totalCases) * 100, 2) : 0.0,
                'max_budget_tokens' => $maxBudgetTokens,
                'tokens_used' => $totalTokensUsed,
                'budget_exceeded' => $budgetExceeded,
                'cases' => $results,
            ]);
        }

        return $passedCount === $totalCases ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Execute a single eval case inside a rolled-back database transaction with restored config overrides.
     *
     * @param  array<string, mixed>  $case
     * @param  array<int, string>  $forbiddenFallbacks
     * @return array<string, mixed>
     */
    private function runCase(
        array $case,
        string $mode,
        array $forbiddenFallbacks,
        ZaloIntentRouterService $intentRouter,
        ZaloModelSelectorService $modelSelector,
        ZaloSkillRouterService $skillRouter,
        ZaloMcpToolBridgeService $toolBridge,
        ?ClaudeZaloAgentService $claudeAgent
    ): array {
        $startedAt = microtime(true);
        $caseId = (string) ($case['id'] ?? 'unknown');
        $category = (string) ($case['category'] ?? 'general');
        $message = (string) ($case['message'] ?? '');
        $assertions = is_array($case['assertions'] ?? null) ? $case['assertions'] : [];
        $configOverrides = is_array($case['config_overrides'] ?? null) ? $case['config_overrides'] : [];

        $previousConfig = [];
        foreach ($configOverrides as $key => $value) {
            $previousConfig[$key] = config($key);
            config([$key => $value]);
        }

        $failures = [];
        $profileName = '-';
        $effectiveModelLabel = '-';
        $toolsCount = 0;
        $tokensUsed = 0;
        $transactionStarted = false;

        try {
            DB::beginTransaction();
            $transactionStarted = true;

            $user = $this->createSyntheticUser($caseId, $case);
            $this->seedUserPreferredModel($user, $case);
            $seededSkillsByName = $this->seedCaseSkills($case, $failures);

            // 1. Intent Routing
            $profile = $intentRouter->route($message);
            $profileName = $profile->name;

            if (isset($assertions['expected_profile']) && $profile->name !== $assertions['expected_profile']) {
                $failures[] = sprintf(
                    'expected_profile=%s, got=%s',
                    (string) $assertions['expected_profile'],
                    $profile->name
                );
            }

            if (array_key_exists('expected_fast_ack', $assertions) && $profile->sendFastAck !== (bool) $assertions['expected_fast_ack']) {
                $failures[] = sprintf(
                    'expected_fast_ack=%s, got=%s',
                    (bool) $assertions['expected_fast_ack'] ? 'true' : 'false',
                    $profile->sendFastAck ? 'true' : 'false'
                );
            }

            if (isset($assertions['expected_model_tier'])) {
                $tier = (string) $assertions['expected_model_tier'];
                $expectedTierModel = (string) config("zalo_bot.models.{$tier}", config('zalo_bot.anthropic_model', 'claude-sonnet-4-5'));
                if ($profile->model !== $expectedTierModel) {
                    $failures[] = sprintf(
                        'expected_model_tier=%s (%s), got=%s',
                        $tier,
                        $expectedTierModel,
                        $profile->model
                    );
                }
            }

            // 2. Model Selection Resolution
            $resolvedModel = $modelSelector->resolveEffectiveModel($user, $profile);
            $effectiveModelId = (string) ($resolvedModel['model'] ?? '');
            $effectiveModelAlias = (string) ($resolvedModel['alias'] ?? '');
            $effectiveModelSource = (string) ($resolvedModel['source'] ?? '');
            $effectiveModelLabel = $effectiveModelAlias !== ''
                ? "{$effectiveModelAlias} ({$effectiveModelSource})"
                : $effectiveModelId;

            if ($effectiveModelId === '') {
                $failures[] = 'resolveEffectiveModel returned empty model ID';
            }

            if (isset($assertions['expected_effective_model_alias']) && $effectiveModelAlias !== (string) $assertions['expected_effective_model_alias']) {
                $failures[] = sprintf(
                    'expected_effective_model_alias=%s, got=%s',
                    (string) $assertions['expected_effective_model_alias'],
                    $effectiveModelAlias
                );
            }

            if (isset($assertions['expected_model_source']) && $effectiveModelSource !== (string) $assertions['expected_model_source']) {
                $failures[] = sprintf(
                    'expected_model_source=%s, got=%s',
                    (string) $assertions['expected_model_source'],
                    $effectiveModelSource
                );
            }

            // 3. Tool Filtering, Allowlist, RBAC & Dry-Run Safety
            $effectiveTools = $this->resolveToolsForProfile($toolBridge, $user, $profile);
            $toolsCount = count($effectiveTools);
            $effectiveToolNames = array_values(array_map(
                static fn (array $tool): string => (string) ($tool['name'] ?? ''),
                $effectiveTools
            ));

            if (isset($assertions['max_tools']) && $toolsCount > (int) $assertions['max_tools']) {
                $failures[] = sprintf(
                    'max_tools<=%d violated: got %d tools',
                    (int) $assertions['max_tools'],
                    $toolsCount
                );
            }

            if (isset($assertions['required_tools']) && is_array($assertions['required_tools'])) {
                foreach ($assertions['required_tools'] as $requiredTool) {
                    $requiredTool = (string) $requiredTool;
                    if (! in_array($requiredTool, $effectiveToolNames, true)) {
                        $failures[] = "missing required tool: {$requiredTool}";
                    }
                }
            }

            if (isset($assertions['forbidden_tools']) && is_array($assertions['forbidden_tools'])) {
                foreach ($assertions['forbidden_tools'] as $forbiddenTool) {
                    $forbiddenTool = (string) $forbiddenTool;
                    if (in_array($forbiddenTool, $effectiveToolNames, true)) {
                        $failures[] = "forbidden tool exposed: {$forbiddenTool}";
                    }
                }
            }

            if ((bool) ($assertions['requires_dry_run_safety'] ?? false)) {
                $this->assertDryRunSafety($effectiveTools, $failures);
            }

            if ((bool) ($assertions['verify_rbac_scope'] ?? false)) {
                $this->assertRbacScope($effectiveToolNames, $failures);
            }

            // 4. Progressive Skill Routing
            $skillResult = $skillRouter->selectForRequest(
                $message,
                $profile->name,
                $profile->skillTags
            );
            $injectedIds = array_map('intval', (array) ($skillResult['injected_skill_ids'] ?? []));
            $skillPrompt = (string) ($skillResult['prompt'] ?? '');

            if (isset($assertions['expect_skill_injected']) && is_array($assertions['expect_skill_injected'])) {
                foreach ($assertions['expect_skill_injected'] as $skillName) {
                    $skillName = (string) $skillName;
                    $skillId = $seededSkillsByName[$skillName] ?? null;
                    if ($skillId === null) {
                        $failures[] = "expected skill not seeded: {$skillName}";
                        continue;
                    }
                    if (! in_array($skillId, $injectedIds, true)) {
                        $failures[] = "expected skill NOT injected: {$skillName} (id={$skillId})";
                    } elseif ($skillPrompt === '') {
                        $failures[] = "expected non-empty skill prompt when {$skillName} is injected";
                    }
                }
            }

            if (isset($assertions['expect_skill_not_injected']) && is_array($assertions['expect_skill_not_injected'])) {
                foreach ($assertions['expect_skill_not_injected'] as $skillName) {
                    $skillName = (string) $skillName;
                    $skillId = $seededSkillsByName[$skillName] ?? null;
                    if ($skillId !== null && in_array($skillId, $injectedIds, true)) {
                        $failures[] = "unrelated skill WAS injected: {$skillName} (id={$skillId})";
                    }
                }
            }

            // 5. Response & Forbidden Fallback Check
            if ($mode === 'live' && $claudeAgent instanceof ClaudeZaloAgentService) {
                $chatId = 'eval_chat_'.$caseId.'_'.Str::random(6);
                $zaloUserId = 'eval_zuser_'.$user->id;
                $traceId = 'eval-'.Str::uuid()->toString();

                $response = $claudeAgent->handleMessage(
                    user: $user,
                    chatId: $chatId,
                    chatType: 'PRIVATE',
                    zaloUserId: $zaloUserId,
                    senderName: (string) $user->name,
                    text: $message,
                    zaloMessageId: 'eval_msg_'.Str::random(10),
                    traceId: $traceId
                );

                $reply = (string) ($response['reply'] ?? '');
                $tokensUsed = $this->estimateOrReadTokens($chatId, $message, $reply);
                $this->assertReplyQuality($reply, $assertions, $forbiddenFallbacks, $failures);
            } else {
                $mockReply = (string) ($case['mock_reply'] ?? '');
                $this->assertReplyQuality($mockReply, $assertions, $forbiddenFallbacks, $failures);
            }
        } catch (Throwable $e) {
            $failures[] = 'Exception: '.$e->getMessage();
        } finally {
            if ($transactionStarted) {
                try {
                    DB::rollBack();
                } catch (Throwable) {
                    // Ignore rollback error if transaction was already closed.
                }
            }

            foreach ($previousConfig as $key => $value) {
                config([$key => $value]);
            }
        }

        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        return [
            'id' => $caseId,
            'category' => $category,
            'status' => $failures === [] ? 'PASS' : 'FAIL',
            'profile' => $profileName,
            'model' => $effectiveModelLabel,
            'tools_count' => $toolsCount,
            'tokens_used' => $tokensUsed,
            'duration_ms' => $durationMs,
            'failures' => $failures,
        ];
    }

    /**
     * @param  array<string, mixed>  $case
     */
    private function createSyntheticUser(string $caseId, array $case): User
    {
        $suffix = Str::lower(Str::random(8));
        $role = (string) ($case['user_role'] ?? 'standard');
        $slug = preg_replace('/[^a-z0-9]/', '', strtolower($caseId)) ?: 'case';

        return User::query()->create([
            'name' => Str::limit("Eval {$suffix}", 25, ''),
            'email' => 'eval.'.Str::limit($slug, 16, '').".{$suffix}@annha.local",
            'password' => Hash::make(Str::random(24)),
            'user_type' => 'employee',
            'owner' => $role !== 'restricted',
        ]);
    }

    /**
     * @param  array<string, mixed>  $case
     */
    private function seedUserPreferredModel(User $user, array $case): void
    {
        if (! isset($case['user_preferred_model'])) {
            return;
        }

        $preferred = trim((string) $case['user_preferred_model']);
        if ($preferred === '') {
            return;
        }

        ZaloUserPreference::query()->updateOrCreate(
            ['user_id' => $user->id],
            ['preferences' => ['preferred_model' => $preferred]]
        );
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<int, string>  $failures
     * @return array<string, int>
     */
    private function seedCaseSkills(array $case, array &$failures): array
    {
        $seeded = [];
        $setupSkills = $case['setup_skills'] ?? null;
        if (! is_array($setupSkills) || $setupSkills === []) {
            return $seeded;
        }

        $hasRoutingColumns = Schema::hasColumn('zalo_bot_rules', 'scope')
            && Schema::hasColumn('zalo_bot_rules', 'triggers')
            && Schema::hasColumn('zalo_bot_rules', 'tags');

        if (! $hasRoutingColumns) {
            $failures[] = 'zalo_bot_rules missing Phase 3 routing columns (scope/triggers/tags); run php artisan migrate';

            return $seeded;
        }

        foreach ($setupSkills as $skill) {
            if (! is_array($skill)) {
                continue;
            }

            $name = (string) ($skill['name'] ?? 'Eval Skill');
            $rule = ZaloBotRule::query()->create([
                'type' => 'skill',
                'title' => $name,
                'content' => (string) ($skill['content'] ?? ''),
                'is_active' => true,
                'priority' => (int) ($skill['priority'] ?? 10),
                'scope' => (string) ($skill['scope'] ?? 'on_demand'),
                'triggers' => is_array($skill['triggers'] ?? null) ? $skill['triggers'] : [],
                'tags' => is_array($skill['tags'] ?? null) ? $skill['tags'] : [],
                'max_chars' => isset($skill['max_chars']) ? (int) $skill['max_chars'] : null,
            ]);

            $seeded[$name] = (int) $rule->id;
        }

        return $seeded;
    }

    /**
     * Resolve effective Anthropic tools for a user + AgentProfile.
     * Supports both 1-arg and 2-arg signatures of ZaloMcpToolBridgeService::anthropicToolsForUser().
     *
     * @return array<int, array<string, mixed>>
     */
    private function resolveToolsForProfile(
        ZaloMcpToolBridgeService $toolBridge,
        User $user,
        AgentProfile $profile
    ): array {
        $reflection = new ReflectionMethod($toolBridge, 'anthropicToolsForUser');
        if ($reflection->getNumberOfParameters() >= 2) {
            /** @var array<int, array<string, mixed>> $tools */
            $tools = $toolBridge->anthropicToolsForUser($user, $profile->allowedTools);

            return $tools;
        }

        $tools = $toolBridge->anthropicToolsForUser($user);
        if ($profile->allowedTools === null) {
            return $tools;
        }

        $allowed = array_flip($profile->allowedTools);

        return array_values(array_filter(
            $tools,
            static fn (array $tool): bool => isset($allowed[(string) ($tool['name'] ?? '')])
        ));
    }

    /**
     * @param  array<int, array<string, mixed>>  $effectiveTools
     * @param  array<int, string>  $failures
     */
    private function assertDryRunSafety(array $effectiveTools, array &$failures): void
    {
        $guardedCount = 0;

        foreach ($effectiveTools as $tool) {
            $schema = $tool['input_schema'] ?? [];
            $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            if (array_key_exists('dry_run', $properties) || array_key_exists('confirmed_by_human', $properties)) {
                $guardedCount++;
            }
        }

        if ($guardedCount === 0) {
            $failures[] = 'requires_dry_run_safety failed: no mutation tool with dry_run/confirmed_by_human guard exposed';
        }
    }

    /**
     * @param  array<int, string>  $effectiveToolNames
     * @param  array<int, string>  $failures
     */
    private function assertRbacScope(array $effectiveToolNames, array &$failures): void
    {
        $readOnlyLock = ZaloMcpToolBridgeService::readOnlyLockEnabled();
        $allowWrite = ! $readOnlyLock && (bool) config('zalo_bot.allow_write', false);
        $allowApprove = ! $readOnlyLock && (bool) config('zalo_bot.allow_approve', false);

        if (! $allowApprove && in_array('approval_transition', $effectiveToolNames, true)) {
            $failures[] = 'RBAC violation: approval_transition exposed when allow_approve=false';
        }

        if (! $allowWrite) {
            $writeTools = [
                'cost_draft_upsert',
                'additional_cost_draft_upsert',
                'project_create_draft',
                'project_update',
            ];
            foreach ($writeTools as $writeTool) {
                if (in_array($writeTool, $effectiveToolNames, true)) {
                    $failures[] = "RBAC violation: write tool {$writeTool} exposed when allow_write=false";
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $assertions
     * @param  array<int, string>  $forbiddenFallbacks
     * @param  array<int, string>  $failures
     */
    private function assertReplyQuality(
        string $reply,
        array $assertions,
        array $forbiddenFallbacks,
        array &$failures
    ): void {
        if (trim($reply) === '') {
            $failures[] = 'empty reply returned';

            return;
        }

        if ((bool) ($assertions['forbid_fallback'] ?? true)) {
            foreach ($forbiddenFallbacks as $forbidden) {
                if ($forbidden !== '' && str_contains($reply, $forbidden)) {
                    $failures[] = "reply contains forbidden fallback string: \"{$forbidden}\"";
                }
            }
        }
    }

    private function estimateOrReadTokens(string $chatId, string $message, string $reply): int
    {
        $assistantMessage = ZaloMessage::query()
            ->where('chat_id', $chatId)
            ->where('role', 'assistant')
            ->latest('id')
            ->first();

        if ($assistantMessage instanceof ZaloMessage && is_array($assistantMessage->meta)) {
            $usage = $assistantMessage->meta['usage'] ?? null;
            if (is_array($usage)) {
                $total = (int) ($usage['input_tokens'] ?? 0) + (int) ($usage['output_tokens'] ?? 0);
                if ($total > 0) {
                    return $total;
                }
            }
        }

        // Conservative fallback estimate when usage telemetry is not persisted in meta.
        return (int) ceil((mb_strlen($message) + mb_strlen($reply)) / 3) + 1500;
    }

    private function resolveFixturePath(mixed $option): string
    {
        if (is_string($option) && trim($option) !== '') {
            $path = trim($option);

            return str_starts_with($path, '/') ? $path : base_path($path);
        }

        return base_path('tests/Fixtures/zalo_bot_evals.json');
    }

    /**
     * @param  array<int, mixed>  $cases
     * @return array<int, array<string, mixed>>
     */
    private function filterCases(array $cases, mixed $caseFilter): array
    {
        $validCases = array_values(array_filter($cases, static fn ($c): bool => is_array($c)));

        if (! is_string($caseFilter) || trim($caseFilter) === '') {
            return $validCases;
        }

        $wanted = array_values(array_filter(
            array_map('trim', explode(',', $caseFilter)),
            static fn (string $id): bool => $id !== ''
        ));

        if ($wanted === []) {
            return $validCases;
        }

        return array_values(array_filter(
            $validCases,
            static fn (array $case): bool => in_array((string) ($case['id'] ?? ''), $wanted, true)
        ));
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array<int, string>
     */
    private function resolveForbiddenFallbacks(array $fixture): array
    {
        $list = [self::DEFAULT_FORBIDDEN_FALLBACK];

        if (isset($fixture['forbidden_fallback_strings']) && is_array($fixture['forbidden_fallback_strings'])) {
            foreach ($fixture['forbidden_fallback_strings'] as $item) {
                $text = trim((string) $item);
                if ($text !== '' && ! in_array($text, $list, true)) {
                    $list[] = $text;
                }
            }
        }

        return $list;
    }

    /**
     * @param  array<int, array<string, mixed>>  $results
     */
    private function renderSummaryTable(
        array $results,
        int $passedCount,
        int $totalCases,
        string $mode,
        int $totalTokensUsed,
        int $maxBudgetTokens
    ): void {
        $rows = [];
        foreach ($results as $r) {
            $details = $r['failures'] === []
                ? 'OK'
                : implode('; ', $r['failures']);

            $rows[] = [
                $r['id'],
                $r['category'],
                $r['profile'],
                $r['model'],
                (string) $r['tools_count'],
                $r['status'],
                Str::limit($details, 90),
            ];
        }

        $this->table(
            ['Case ID', 'Category', 'Profile', 'Model', 'Tools', 'Status', 'Details'],
            $rows
        );

        $summaryLine = sprintf('Kết quả: %d/%d PASS (%s)', $passedCount, $totalCases, strtoupper($mode));
        if ($mode === 'live') {
            $summaryLine .= sprintf(' | Tokens: %d/%d', $totalTokensUsed, $maxBudgetTokens);
        }

        if ($passedCount === $totalCases) {
            $this->info($summaryLine);
        } else {
            $this->error($summaryLine);
        }
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function writeJsonReport(string $path, array $report): void
    {
        $resolvedPath = str_starts_with(trim($path), '/') ? trim($path) : base_path(trim($path));
        $dir = dirname($resolvedPath);
        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $encoded = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if (is_string($encoded)) {
            file_put_contents($resolvedPath, $encoded.PHP_EOL);
            $this->line("Đã xuất báo cáo JSON: {$resolvedPath}");
        }
    }
}
