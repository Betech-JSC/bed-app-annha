<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Constants\Permissions;
use App\Mcp\Support\McpAuditLogger;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpFieldWhitelist;
use App\Mcp\Support\McpRedactor;
use App\Models\Cost;
use App\Models\ProjectPhase;
use App\Models\ProjectTask;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Process;

class SecurityHardeningTest extends McpTestCase
{
    /**
     * Decode JSON payload from a successful MCP tools/call response.
     *
     * @return array<string, mixed>
     */
    private function decodeToolJson(TestResponse $response): array
    {
        $response->assertStatus(200);
        $json = $response->json();
        $this->assertArrayNotHasKey('error', $json, 'Unexpected JSON-RPC error: '.json_encode($json));
        $this->assertFalse($json['result']['isError'] ?? false, 'Unexpected MCP tool error: '.json_encode($json));
        $text = $json['result']['content'][0]['text'] ?? '';
        $this->assertIsString($text);
        $this->assertNotSame('', $text);

        return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Assert an MCP tools/call returned an error (isError=true) and return the error text.
     */
    private function assertToolError(TestResponse $response): string
    {
        $response->assertStatus(200);
        $json = $response->json();
        $this->assertArrayNotHasKey('error', $json, 'Unexpected top-level JSON-RPC error: '.json_encode($json));
        $this->assertTrue(
            ($json['result']['isError'] ?? false) === true,
            'Expected MCP tool call to return isError=true, got: '.json_encode($json)
        );

        $text = $json['result']['content'][0]['text'] ?? '';
        $this->assertIsString($text);
        $this->assertNotSame('', $text);

        return $text;
    }

    /**
     * 1. Rate limiting: exceeding MCP_RATE_LIMIT requests/min to POST /mcp returns HTTP 429 Too Many Requests.
     */
    public function test_rate_limiting_returns_429_when_exceeding_mcp_rate_limit(): void
    {
        $this->configureMcpFlags(enabled: true);
        config(['mcp.rate_limit' => 3]);

        $user = $this->createMcpUser();
        $token = $this->createMcpToken($user, ['mcp:read']);

        for ($i = 1; $i <= 3; $i++) {
            $response = $this->mcpJsonRpc('tools/list', [], $token->plainTextToken, $i);
            $response->assertStatus(200);
        }

        $throttled = $this->mcpJsonRpc('tools/list', [], $token->plainTextToken, 4);
        $throttled->assertStatus(429);
    }

    /**
     * 2. Mass-assignment injection: attempting to inject forbidden fields (status: approved,
     *    approved_by, is_admin, role, id, etc.) through write tools is blocked or stripped.
     */
    public function test_mass_assignment_injection_is_blocked_across_write_tools(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true);

        $actor = $this->createMcpUser();
        $this->grantGlobalPermissions($actor, [
            Permissions::PROJECT_CREATE,
            Permissions::COST_CREATE,
            Permissions::PROJECT_TASK_CREATE,
        ]);
        $project = $this->createMcpProject($actor);
        $this->assignProjectPersonnel($project, $actor, [
            Permissions::COST_CREATE,
            Permissions::PROJECT_TASK_CREATE,
        ], $actor);

        $token = $this->createMcpToken($actor, ['mcp:read', 'mcp:write']);

        // Case A: cost_draft_upsert rejects status='approved' and approved_by injection
        $costsBefore = Cost::count();
        $costInjectRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'cost_draft_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'name' => 'Injected Approved Cost',
                'amount' => 5000000,
                'cost_date' => now()->toDateString(),
                'status' => 'approved',
                'approved_by' => $actor->id,
                'id' => 999999,
            ],
        ], $token->plainTextToken, 1);

        $costError = $this->assertToolError($costInjectRes);
        $this->assertStringContainsString('status', $costError);
        $this->assertStringContainsString('approved_by', $costError);
        $this->assertSame($costsBefore, Cost::count());

        // Case B: project_create_draft rejects status, is_admin, role, id injection
        $projectInjectRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'project_create_draft',
            'arguments' => [
                'name' => 'Injected Admin Project',
                'status' => 'completed',
                'is_admin' => true,
                'role' => 'super_admin',
                'id' => 999999,
            ],
        ], $token->plainTextToken, 2);

        $projectError = $this->assertToolError($projectInjectRes);
        $this->assertStringContainsString('status', $projectError);
        $this->assertStringContainsString('is_admin', $projectError);
        $this->assertStringContainsString('role', $projectError);
        $this->assertStringContainsString('id', $projectError);

        // Case C: wbs_task_upsert rejects id & created_by injection
        $tasksBefore = ProjectTask::count();
        $taskInjectRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'wbs_task_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'name' => 'Injected WBS Task',
                'id' => 888888,
                'created_by' => 1,
                'approved_by' => $actor->id,
            ],
        ], $token->plainTextToken, 3);

        $taskError = $this->assertToolError($taskInjectRes);
        $this->assertStringContainsString('id', $taskError);
        $this->assertSame($tasksBefore, ProjectTask::count());

        // Case D: McpFieldWhitelist::validateAndFilter strips disallowed fields when rejectDisallowed=false
        $filtered = McpFieldWhitelist::validateAndFilter(
            input: [
                'name' => 'Safe Name',
                'status' => 'approved',
                'approved_by' => 1,
                'is_admin' => true,
                'role' => 'admin',
                'id' => 12345,
            ],
            rules: [
                'name' => ['required', 'string'],
            ],
            allowedFields: ['name'],
            rejectDisallowed: false
        );

        $this->assertSame(['name' => 'Safe Name'], $filtered);
    }

    /**
     * 3. Redaction audit: responses from MCP Tools and Resources NEVER leak gemini_api_key,
     *    openai_api_key, smtp_password, fcm_token, kyc_documents, provider_id, password, remember_token.
     */
    public function test_redaction_audit_never_leaks_secrets_or_pii_across_tools_and_resources(): void
    {
        $this->configureMcpFlags(enabled: true);

        $canarySecrets = [
            'gemini_api_key' => 'AIzaSy-CANARY-GEMINI-KEY-987654321',
            'openai_api_key' => 'sk-proj-CANARY-OPENAI-KEY-987654321',
            'smtp_password' => 'CANARY-SMTP-SECRET-PASS-987654321',
            'fcm_token' => 'ExponentPushToken[CANARY-FCM-987654321]',
            'kyc_documents' => 'CANARY-KYC-PASSPORT-987654321',
            'provider_id' => 'google-oauth-CANARY-PROVIDER-987654321',
            'remember_token' => 'CANARY-REMEMBER-TOKEN-987654321',
        ];

        $passwordHash = Hash::make('CanaryPassword!987');

        $userOverrides = [
            'password' => $passwordHash,
            'remember_token' => $canarySecrets['remember_token'],
            'fcm_token' => $canarySecrets['fcm_token'],
            'provider_id' => $canarySecrets['provider_id'],
        ];
        if (Schema::hasColumn('users', 'kyc_documents')) {
            $userOverrides['kyc_documents'] = ['cccd' => $canarySecrets['kyc_documents']];
        }

        $actor = $this->createMcpUser($userOverrides);

        $this->grantGlobalPermissions($actor, [
            Permissions::SETTINGS_VIEW,
            Permissions::HR_EMPLOYEE_VIEW,
            Permissions::SETTINGS_MANAGE,
        ]);

        // Seed sensitive Settings + one safe public Setting
        Setting::updateOrCreate(
            ['key' => 'gemini_api_key'],
            ['value' => $canarySecrets['gemini_api_key'], 'type' => 'string', 'description' => 'Gemini key']
        );
        Setting::updateOrCreate(
            ['key' => 'openai_api_key'],
            ['value' => $canarySecrets['openai_api_key'], 'type' => 'string', 'description' => 'OpenAI key']
        );
        Setting::updateOrCreate(
            ['key' => 'smtp_password'],
            ['value' => $canarySecrets['smtp_password'], 'type' => 'string', 'description' => 'SMTP password']
        );
        Setting::updateOrCreate(
            ['key' => 'app_name'],
            ['value' => 'BED CRM Public Safe', 'type' => 'string', 'description' => 'Public app name']
        );

        $token = $this->createMcpToken($actor, ['mcp:read']);

        // Record an audit log containing all sensitive keys to verify McpAuditLogger redacts arguments
        $actor->withAccessToken($token->accessToken);
        $ctx = new McpContext(
            user: $actor,
            transport: 'http',
            tokenId: (int) $token->accessToken->id,
            abilities: ['mcp:read'],
        );
        McpAuditLogger::record(
            ctx: $ctx,
            toolName: 'security_audit_probe',
            subject: $actor,
            arguments: array_merge($canarySecrets, ['password' => 'CanaryPassword!987']),
            description: 'Security redaction audit probe'
        );

        $responsesToAudit = [
            'public_settings_resource' => $this->mcpJsonRpc('resources/read', [
                'uri' => 'bedcrm://settings/public',
            ], $token->plainTextToken, 1),
            'hr_directory_resource' => $this->mcpJsonRpc('resources/read', [
                'uri' => 'bedcrm://hr/directory',
            ], $token->plainTextToken, 2),
            'mcp_whoami_tool' => $this->mcpJsonRpc('tools/call', [
                'name' => 'mcp_whoami',
                'arguments' => [],
            ], $token->plainTextToken, 3),
            'activity_log_query_tool' => $this->mcpJsonRpc('tools/call', [
                'name' => 'activity_log_query',
                'arguments' => ['log_type' => 'mcp_audit', 'limit' => 10],
            ], $token->plainTextToken, 4),
        ];

        $forbiddenKeys = [
            'gemini_api_key',
            'openai_api_key',
            'smtp_password',
            'fcm_token',
            'kyc_documents',
            'provider_id',
            'password',
            'remember_token',
        ];

        foreach ($responsesToAudit as $label => $response) {
            $response->assertStatus(200);
            $rawBody = (string) $response->getContent();

            // Secret canary values must NEVER appear anywhere in any response
            foreach ($canarySecrets as $secretKey => $secretValue) {
                $this->assertStringNotContainsString(
                    $secretValue,
                    $rawBody,
                    "Response '{$label}' leaked secret value for '{$secretKey}'."
                );
            }
            $this->assertStringNotContainsString(
                $passwordHash,
                $rawBody,
                "Response '{$label}' leaked password hash."
            );
            $this->assertStringNotContainsString(
                'CanaryPassword!987',
                $rawBody,
                "Response '{$label}' leaked plaintext password."
            );

            // For settings, HR directory, and whoami, even the sensitive field keys must not appear
            if ($label !== 'activity_log_query_tool') {
                foreach ($forbiddenKeys as $forbiddenKey) {
                    $this->assertStringNotContainsString(
                        '"'.$forbiddenKey.'"',
                        $rawBody,
                        "Response '{$label}' exposed forbidden key '{$forbiddenKey}'."
                    );
                }
            }
        }

        // Verify McpRedactor::redactUser strips all PII/secret fields including kyc_documents
        $redactedUser = McpRedactor::redactUser([
            'id' => $actor->id,
            'name' => $actor->name,
            'password' => $passwordHash,
            'remember_token' => $canarySecrets['remember_token'],
            'fcm_token' => $canarySecrets['fcm_token'],
            'kyc_documents' => ['cccd' => $canarySecrets['kyc_documents']],
            'provider_id' => $canarySecrets['provider_id'],
        ]);
        foreach (['password', 'remember_token', 'fcm_token', 'kyc_documents', 'provider_id'] as $userField) {
            $this->assertArrayNotHasKey($userField, $redactedUser);
        }

        // Verify McpRedactor::redactArguments masks all sensitive keys
        $redactedArgs = McpRedactor::redactArguments(array_merge($canarySecrets, [
            'password' => 'CanaryPassword!987',
            'safe_field' => 'visible',
        ]));

        foreach ($forbiddenKeys as $key) {
            $this->assertSame(McpRedactor::REDACTED_PLACEHOLDER, $redactedArgs[$key]);
        }
        $this->assertSame('visible', $redactedArgs['safe_field']);
    }

    /**
     * 4. Token hygiene: Sanctum tokens lacking explicit mcp:* abilities (wildcard ['*'], empty [],
     *    or non-MCP abilities) return HTTP 403 on POST /mcp.
     */
    public function test_token_hygiene_rejects_tokens_without_explicit_mcp_ability(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true, allowApprove: true);

        $user = $this->createMcpUser();
        $this->grantGlobalPermissions($user, [Permissions::PROJECT_CREATE]);

        // Mobile app token with wildcard ['*'] -> 403
        $wildcardToken = $user->createToken('MyApp', ['*'], now()->addHour());
        $this->mcpJsonRpc('tools/list', [], $wildcardToken->plainTextToken, 1)
            ->assertStatus(403)
            ->assertJson(['success' => false]);

        // Token with empty abilities [] -> 403
        $emptyAbilityToken = $user->createToken('empty-token', [], now()->addHour());
        $this->mcpJsonRpc('tools/list', [], $emptyAbilityToken->plainTextToken, 2)
            ->assertStatus(403)
            ->assertJson(['success' => false]);

        // Token with non-MCP abilities -> 403
        $nonMcpToken = $user->createToken('mobile-sync', ['api:read', 'mobile:sync'], now()->addHour());
        $this->mcpJsonRpc('tools/list', [], $nonMcpToken->plainTextToken, 3)
            ->assertStatus(403)
            ->assertJson(['success' => false]);

        // Valid mcp:read token succeeds on tools/list, but is blocked from write tool
        $readOnlyToken = $this->createMcpToken($user, ['mcp:read']);
        $this->mcpJsonRpc('tools/list', [], $readOnlyToken->plainTextToken, 4)
            ->assertStatus(200);

        $writeAttempt = $this->mcpJsonRpc('tools/call', [
            'name' => 'project_create_draft',
            'arguments' => ['name' => 'Should Fail ReadOnly'],
        ], $readOnlyToken->plainTextToken, 5);

        $this->assertToolError($writeAttempt);
    }

    /**
     * 5. forceDelete blocked: verify no MCP tool exposes forceDelete or revertPurchaseToDraft,
     *    and destructive tools (cost_draft_delete, wbs_task_delete) only soft-delete.
     */
    public function test_force_delete_and_revert_purchase_are_blocked_and_destructive_tools_soft_delete_only(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true);

        $actor = $this->createMcpUser();
        $project = $this->createMcpProject($actor);
        $this->assignProjectPersonnel($project, $actor, [
            Permissions::COST_DELETE,
            Permissions::PROJECT_TASK_DELETE,
        ], $actor);

        $token = $this->createMcpToken($actor, ['mcp:read', 'mcp:write']);

        // Part A: tools/list must not expose any forceDelete or revertPurchaseToDraft tool
        $toolsListRes = $this->mcpJsonRpc('tools/list', [], $token->plainTextToken, 1);
        $toolsListRes->assertStatus(200);
        $tools = $toolsListRes->json('result.tools') ?? [];
        $this->assertNotEmpty($tools);

        foreach ($tools as $tool) {
            $toolName = strtolower((string) ($tool['name'] ?? ''));
            $this->assertStringNotContainsString('force_delete', $toolName);
            $this->assertStringNotContainsString('forcedelete', $toolName);
            $this->assertStringNotContainsString('hard_delete', $toolName);
            $this->assertStringNotContainsString('revert_purchase', $toolName);
            $this->assertStringNotContainsString('revertpurchasetodraft', $toolName);
        }

        // Part B: Static code check across app/Mcp/Tools — no call to ->forceDelete( or ->revertPurchaseToDraft(
        $toolFiles = File::allFiles(app_path('Mcp/Tools'));
        $this->assertNotEmpty($toolFiles);

        foreach ($toolFiles as $file) {
            $contents = (string) File::get($file->getPathname());
            $this->assertDoesNotMatchRegularExpression(
                '/->\s*forceDelete\s*\(/i',
                $contents,
                "Forbidden forceDelete() call detected in {$file->getRelativePathname()}"
            );
            $this->assertDoesNotMatchRegularExpression(
                '/->\s*revertPurchaseToDraft\s*\(/i',
                $contents,
                "Forbidden revertPurchaseToDraft() call detected in {$file->getRelativePathname()}"
            );
        }

        // Part C: cost_draft_delete performs soft-delete ONLY
        $cost = Cost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'name' => 'Soft Delete Audit Cost',
            'amount' => 1200000,
            'cost_date' => now()->toDateString(),
            'status' => 'draft',
            'created_by' => $actor->id,
        ]);

        $costDeleteRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'cost_draft_delete',
            'arguments' => [
                'cost_id' => $cost->id,
                'dry_run' => false,
            ],
        ], $token->plainTextToken, 2);

        $costDeleteData = $this->decodeToolJson($costDeleteRes);
        $this->assertTrue($costDeleteData['soft_delete']);
        $this->assertNull(Cost::find($cost->id));
        $trashedCost = Cost::withTrashed()->find($cost->id);
        $this->assertNotNull($trashedCost);
        $this->assertNotNull($trashedCost->deleted_at);

        // Part D: wbs_task_delete performs soft-delete ONLY
        $phase = ProjectPhase::create([
            'project_id' => $project->id,
            'name' => 'Security Audit Phase',
            'order' => 1,
            'status' => 'in_progress',
            'created_by' => $actor->id,
        ]);

        $task = ProjectTask::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'phase_id' => $phase->id,
            'name' => 'Soft Delete Audit Task',
            'status' => 'not_started',
            'created_by' => $actor->id,
        ]);

        $taskDeleteRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'wbs_task_delete',
            'arguments' => [
                'project_id' => $project->id,
                'task_id' => $task->id,
                'dry_run' => false,
            ],
        ], $token->plainTextToken, 3);

        $taskDeleteData = $this->decodeToolJson($taskDeleteRes);
        $this->assertTrue($taskDeleteData['soft_delete']);
        $this->assertNull(ProjectTask::find($task->id));
        $trashedTask = ProjectTask::withTrashed()->find($task->id);
        $this->assertNotNull($trashedTask);
        $this->assertNotNull($trashedTask->deleted_at);
    }

    /**
     * 6. Clean stdio JSON-RPC framing: spawn `php artisan mcp:start bed-crm` with a JSON-RPC
     *    initialize payload and assert stdout contains ONLY valid JSON-RPC (no PHP warnings,
     *    no BOM, no stray echo).
     */
    public function test_stdio_transport_outputs_only_clean_json_rpc_framing(): void
    {
        $actorId = (int) (User::query()->value('id') ?? 1);

        $initializePayload = json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-03-26',
                'capabilities' => (object) [],
                'clientInfo' => [
                    'name' => 'security-hardening-test',
                    'version' => '1.0.0',
                ],
            ],
        ], JSON_THROW_ON_ERROR)."\n";

        $process = new Process(
            [PHP_BINARY, 'artisan', 'mcp:start', 'bed-crm'],
            base_path(),
            [
                'APP_ENV' => 'testing',
                'MCP_ENABLED' => 'true',
                'MCP_ACTOR_USER_ID' => (string) $actorId,
            ],
            $initializePayload,
            30
        );

        $process->run();

        $stdout = $process->getOutput();
        $stderr = $process->getErrorOutput();

        $this->assertSame(
            0,
            $process->getExitCode(),
            "mcp:start exited with code {$process->getExitCode()}. STDERR: {$stderr}. STDOUT: {$stdout}"
        );
        $this->assertNotSame('', trim($stdout), 'Expected non-empty JSON-RPC response on stdout.');

        // Must NOT start with UTF-8 BOM
        $this->assertFalse(
            str_starts_with($stdout, "\xEF\xBB\xBF"),
            'stdout must not contain a UTF-8 BOM.'
        );

        // Must NOT contain PHP notices/warnings/deprecations or HTML
        $this->assertStringNotContainsString('Deprecated:', $stdout);
        $this->assertStringNotContainsString('Warning:', $stdout);
        $this->assertStringNotContainsString('Notice:', $stdout);
        $this->assertStringNotContainsString('<br', $stdout);

        $lines = array_values(array_filter(
            preg_split('/\r\n|\r|\n/', trim($stdout)) ?: [],
            static fn (string $line): bool => $line !== ''
        ));

        $this->assertNotEmpty($lines, 'Expected at least one JSON-RPC line on stdout.');

        $foundInitializeResponse = false;
        foreach ($lines as $line) {
            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
            $this->assertSame('2.0', $decoded['jsonrpc'] ?? null, 'Every stdout line must be JSON-RPC 2.0.');

            if (($decoded['id'] ?? null) === 1 && isset($decoded['result']['serverInfo'])) {
                $foundInitializeResponse = true;
                $this->assertSame('bed-crm', $decoded['result']['serverInfo']['name'] ?? null);
            }
        }

        $this->assertTrue(
            $foundInitializeResponse,
            'Expected JSON-RPC initialize response for server bed-crm on stdout. Got: '.$stdout
        );
    }
}
