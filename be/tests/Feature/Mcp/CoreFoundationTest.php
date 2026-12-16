<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Constants\Permissions;
use App\Events\NotificationSent;
use App\Jobs\SendNotificationJob;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Support\McpAuditLogger;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpDryRunSandbox;
use App\Mcp\Support\McpFieldWhitelist;
use App\Mcp\Support\McpRedactor;
use App\Mcp\Support\NullExpoPushService;
use App\Mcp\Support\NullNotificationService;
use App\Models\ActivityLog;
use App\Models\Cost;
use App\Models\Notification;
use App\Models\Setting;
use App\Services\ExpoPushService;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class CoreFoundationTest extends McpTestCase
{
    /**
     * 1. MCP_ENABLED=false → HTTP /mcp returns 403 even with a valid MCP token.
     */
    public function test_mcp_http_rejects_when_disabled(): void
    {
        $this->configureMcpFlags(enabled: false);

        $user = $this->createMcpUser();
        $token = $this->createMcpToken($user, ['mcp:read']);

        $response = $this->mcpJsonRpc('tools/list', [], $token->plainTextToken);

        $response->assertStatus(403)
            ->assertJson([
                'success' => false,
            ]);
    }

    /**
     * 2. Missing Bearer token or expired Sanctum token → HTTP /mcp returns 401.
     */
    public function test_mcp_http_rejects_unauthenticated_and_expired_token(): void
    {
        $this->configureMcpFlags(enabled: true);

        // Missing token -> 401
        $unauthenticated = $this->mcpJsonRpc('tools/list');
        $unauthenticated->assertStatus(401);

        // Expired token -> 401
        $user = $this->createMcpUser();
        $expiredToken = $this->createMcpToken($user, ['mcp:read'], now()->subMinute());

        $expiredResponse = $this->mcpJsonRpc('tools/list', [], $expiredToken->plainTextToken);
        $expiredResponse->assertStatus(401);
    }

    /**
     * 3. Token without required MCP ability (read-only calling write, or mobile MyApp ['*'] token) → 403.
     */
    public function test_mcp_http_rejects_token_without_required_ability(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true, allowApprove: true);

        $user = $this->createMcpUser();

        // Case A: Mobile app MyApp token with wildcard ['*'] must be rejected with 403 at HTTP middleware
        $mobileToken = $user->createToken('MyApp', ['*'], now()->addHour());
        $mobileResponse = $this->mcpJsonRpc('tools/list', [], $mobileToken->plainTextToken);
        $mobileResponse->assertStatus(403)
            ->assertJson([
                'success' => false,
            ]);

        // Case B: Token with only ['mcp:read'] calling an action requiring 'mcp:write' -> McpForbiddenException (403)
        $readOnlyToken = $this->createMcpToken($user, ['mcp:read']);
        $user->withAccessToken($readOnlyToken->accessToken);

        $ctx = new McpContext(
            user: $user,
            transport: 'http',
            tokenId: (int) $readOnlyToken->accessToken->id,
            abilities: ['mcp:read'],
        );

        $authorizer = app(McpAuthorizer::class);

        // Allowed for mcp:read
        $authorizer->authorize($ctx, 'mcp:read');

        // Rejected for mcp:write
        try {
            $authorizer->authorize($ctx, 'mcp:write');
            $this->fail('Expected McpForbiddenException for read-only token requesting mcp:write.');
        } catch (McpForbiddenException $e) {
            $this->assertSame(403, $e->getCode());
        }

        // Case C: Feature flag MCP_ALLOW_WRITE=false rejects even a token that has mcp:write
        $this->configureMcpFlags(enabled: true, allowWrite: false, allowApprove: false);
        $writeToken = $this->createMcpToken($user, ['mcp:read', 'mcp:write', 'mcp:approve']);
        $user->withAccessToken($writeToken->accessToken);

        $writeCtx = new McpContext(
            user: $user,
            transport: 'http',
            tokenId: (int) $writeToken->accessToken->id,
            abilities: ['mcp:read', 'mcp:write', 'mcp:approve'],
        );

        $this->expectException(McpForbiddenException::class);
        $authorizer->authorize($writeCtx, 'mcp:write');
    }

    /**
     * 4. McpAuthorizer enforces project-scoped RBAC via AuthorizationService.
     */
    public function test_mcp_authorizer_enforces_project_scoped_rbac(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);

        // User has global LOG_CREATE (NOT in $globalProjectPermissions), but is NOT assigned to $project
        $unassignedUser = $this->createMcpUser();
        $this->grantGlobalPermissions($unassignedUser, [Permissions::LOG_CREATE]);
        $unassignedToken = $this->createMcpToken($unassignedUser, ['mcp:read', 'mcp:write']);
        $unassignedUser->withAccessToken($unassignedToken->accessToken);

        $unassignedCtx = new McpContext(
            user: $unassignedUser,
            transport: 'http',
            tokenId: (int) $unassignedToken->accessToken->id,
            abilities: ['mcp:read', 'mcp:write'],
        );

        $authorizer = app(McpAuthorizer::class);

        try {
            $authorizer->authorize($unassignedCtx, 'mcp:write', Permissions::LOG_CREATE, $project);
            $this->fail('Expected McpForbiddenException for unassigned user on non-global project permission.');
        } catch (McpForbiddenException $e) {
            $this->assertSame(403, $e->getCode());
        }

        // User assigned via ProjectPersonnel with JSON permissions override -> PASS
        $assignedUser = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $assignedUser, [Permissions::LOG_CREATE], $creator);
        $assignedToken = $this->createMcpToken($assignedUser, ['mcp:read', 'mcp:write']);
        $assignedUser->withAccessToken($assignedToken->accessToken);

        $assignedCtx = new McpContext(
            user: $assignedUser,
            transport: 'http',
            tokenId: (int) $assignedToken->accessToken->id,
            abilities: ['mcp:read', 'mcp:write'],
        );

        $authorizer->authorize($assignedCtx, 'mcp:write', Permissions::LOG_CREATE, $project);

        // Unrelated permission NOT in JSON override and NOT in global role -> still rejected
        $this->expectException(McpForbiddenException::class);
        $authorizer->authorize($assignedCtx, 'mcp:write', Permissions::DEFECT_DELETE, $project);
    }

    /**
     * 5. php artisan mcp:token creates scoped expiring token in personal_access_tokens (and revokes cleanly).
     */
    public function test_mcp_token_artisan_command_creates_scoped_expiring_token(): void
    {
        $user = $this->createMcpUser();

        // Keep an existing mobile token to ensure --revoke-all only revokes MCP tokens
        $mobileToken = $user->createToken('MyApp', ['*']);

        $this->artisan('mcp:token', [
            'user_id' => $user->id,
            '--abilities' => 'mcp:read,mcp:write',
            '--expires' => '7d',
            '--name' => 'claude-code-test',
        ])
            ->expectsOutputToContain('Đã tạo MCP Sanctum token thành công')
            ->assertSuccessful();

        $tokenRecord = PersonalAccessToken::where('tokenable_id', $user->id)
            ->where('name', 'claude-code-test')
            ->first();

        $this->assertNotNull($tokenRecord);
        $this->assertSame(['mcp:read', 'mcp:write'], $tokenRecord->abilities);
        $this->assertNotNull($tokenRecord->expires_at);
        $this->assertTrue($tokenRecord->expires_at->greaterThan(now()->addDays(6)));

        // Invalid ability must fail
        $this->artisan('mcp:token', [
            'user_id' => $user->id,
            '--abilities' => 'mcp:read,admin:*',
        ])->assertFailed();

        // --revoke-all revokes MCP token but leaves mobile MyApp token untouched
        $this->artisan('mcp:token', [
            'user_id' => $user->id,
            '--revoke-all' => true,
        ])->assertSuccessful();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $tokenRecord->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $mobileToken->accessToken->id]);
    }

    /**
     * 6. McpDryRunSandbox rolls back DB mutations and suppresses CostObserver notifications/jobs/broadcasts/Expo.
     */
    public function test_mcp_dry_run_sandbox_rolls_back_db_and_suppresses_notifications(): void
    {
        $creator = $this->createMcpUser();
        $manager = $this->createMcpUser([
            'fcm_token' => 'ExponentPushToken[dryrun-test-token]',
        ]);
        $this->grantGlobalPermissions($manager, [Permissions::COST_APPROVE_MANAGEMENT]);

        $project = $this->createMcpProject($creator);

        // Seed a draft cost BEFORE entering the sandbox
        $existingCost = Cost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'name' => 'Draft Steel Purchase',
            'amount' => 15000000,
            'cost_date' => now()->toDateString(),
            'status' => 'draft',
            'created_by' => $creator->id,
        ]);

        $initialCostCount = Cost::count();
        $initialNotificationCount = Notification::count();

        $sandbox = app(McpDryRunSandbox::class);

        $dryRun = $sandbox->run(function () use ($project, $creator, $existingCost): array {
            // 1. Insert a brand new cost (must be rolled back)
            $newCost = Cost::create([
                'uuid' => (string) Str::uuid(),
                'project_id' => $project->id,
                'name' => 'Dry Run Ephemeral Cost',
                'amount' => 2500000,
                'cost_date' => now()->toDateString(),
                'status' => 'draft',
                'created_by' => $creator->id,
            ]);

            // 2. Transition existing draft cost -> pending_management_approval
            //    Triggers CostObserver::updated() -> NotificationService::sendToPermissionUsers()
            $existingCost->update(['status' => 'pending_management_approval']);

            // 3. Also invoke ExpoPushService directly to ensure NullExpoPushService intercepts it
            app(ExpoPushService::class)->sendNotification('ExponentPushToken[abc]', 'Test', 'Body');

            return [
                'created_cost_id' => $newCost->id,
                'updated_status' => $existingCost->status,
            ];
        });

        // Sandbox returned dry-run telemetry with suppressed notifications > 0
        $this->assertTrue($dryRun['dry_run']);
        $this->assertGreaterThan(0, $dryRun['notifications_suppressed']);
        $this->assertSame('pending_management_approval', $dryRun['result']['updated_status']);
        $this->assertSame(0, $dryRun['jobs_suppressed']);
        $this->assertSame(0, $dryRun['broadcasts_suppressed']);

        // DB state is 100% unchanged after rollback
        $this->assertSame($initialCostCount, Cost::count());
        $this->assertSame($initialNotificationCount, Notification::count());
        $this->assertSame('draft', $existingCost->fresh()->status);

        // Container bindings are properly restored after finally
        $this->assertNotInstanceOf(NullNotificationService::class, app(NotificationService::class));
        $this->assertNotInstanceOf(NullExpoPushService::class, app(ExpoPushService::class));
    }

    /**
     * 7. McpRedactor strips Setting secrets (allowlist + blocklist) and User PII fields.
     */
    public function test_mcp_redactor_strips_setting_secrets_and_user_pii(): void
    {
        // Settings allowlist + blocklist
        $this->assertTrue(McpRedactor::isSettingAllowed('app_name'));
        $this->assertTrue(McpRedactor::isSettingAllowed('company_name'));
        $this->assertFalse(McpRedactor::isSettingAllowed('gemini_api_key'));
        $this->assertFalse(McpRedactor::isSettingAllowed('openai_api_key'));
        $this->assertFalse(McpRedactor::isSettingAllowed('smtp_password'));
        $this->assertFalse(McpRedactor::isSettingAllowed('arbitrary_unlisted_key'));

        $filteredSettings = McpRedactor::filterSettings([
            new Setting(['key' => 'app_name', 'value' => 'BED CRM', 'type' => 'string']),
            new Setting(['key' => 'gemini_api_key', 'value' => 'AIza-secret', 'type' => 'string']),
            new Setting(['key' => 'openai_api_key', 'value' => 'sk-secret', 'type' => 'string']),
            new Setting(['key' => 'smtp_password', 'value' => 'mail-secret', 'type' => 'string']),
        ]);

        $this->assertCount(1, $filteredSettings);
        $this->assertSame('app_name', $filteredSettings[0]['key']);

        // User PII redaction (persisted columns + in-memory kyc_documents attribute)
        $user = $this->createMcpUser([
            'fcm_token' => 'ExponentPushToken[secret-device]',
            'provider_id' => 'google-oauth-123456',
        ]);
        $user->setAttribute('kyc_documents', ['cccd_front' => 'https://private/cccd.jpg']);

        $redactedUser = McpRedactor::redactUser($user);

        $this->assertSame($user->id, $redactedUser['id']);
        $this->assertSame($user->email, $redactedUser['email']);
        $this->assertArrayNotHasKey('password', $redactedUser);
        $this->assertArrayNotHasKey('remember_token', $redactedUser);
        $this->assertArrayNotHasKey('fcm_token', $redactedUser);
        $this->assertArrayNotHasKey('kyc_documents', $redactedUser);
        $this->assertArrayNotHasKey('provider_id', $redactedUser);

        // Recursive argument redaction
        $redactedArgs = McpRedactor::redactArguments([
            'name' => 'Public',
            'gemini_api_key' => 'secret-1',
            'openai_api_key' => 'secret-2',
            'smtp_password' => 'secret-3',
            'nested' => [
                'fcm_token' => 'tok-1',
                'kyc_documents' => ['id' => '123'],
                'provider_id' => 'prov-1',
                'safe' => 'ok',
            ],
        ]);

        $this->assertSame('Public', $redactedArgs['name']);
        $this->assertSame(McpRedactor::REDACTED_PLACEHOLDER, $redactedArgs['gemini_api_key']);
        $this->assertSame(McpRedactor::REDACTED_PLACEHOLDER, $redactedArgs['openai_api_key']);
        $this->assertSame(McpRedactor::REDACTED_PLACEHOLDER, $redactedArgs['smtp_password']);
        $this->assertSame(McpRedactor::REDACTED_PLACEHOLDER, $redactedArgs['nested']['fcm_token']);
        $this->assertSame(McpRedactor::REDACTED_PLACEHOLDER, $redactedArgs['nested']['kyc_documents']);
        $this->assertSame(McpRedactor::REDACTED_PLACEHOLDER, $redactedArgs['nested']['provider_id']);
        $this->assertSame('ok', $redactedArgs['nested']['safe']);
    }

    /**
     * 8. McpFieldWhitelist blocks unguarded mass-assignment (status='approved', owner=true).
     */
    public function test_mcp_field_whitelist_blocks_unguarded_mass_assignment(): void
    {
        $payload = [
            'name' => 'Xi mang PC40',
            'amount' => 5000000,
            'status' => 'approved',
            'owner' => true,
        ];

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0'],
        ];

        $allowed = ['name', 'amount'];

        // Mode 1: Strip disallowed fields silently
        $filtered = McpFieldWhitelist::validateAndFilter($payload, $rules, $allowed, false);
        $this->assertSame(['name' => 'Xi mang PC40', 'amount' => 5000000], $filtered);
        $this->assertArrayNotHasKey('status', $filtered);
        $this->assertArrayNotHasKey('owner', $filtered);

        // Mode 2: Reject disallowed fields with ValidationException
        try {
            McpFieldWhitelist::validateAndFilter($payload, $rules, $allowed, true);
            $this->fail('Expected ValidationException when rejectDisallowed=true with status & owner.');
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $this->assertArrayHasKey('status', $errors);
            $this->assertArrayHasKey('owner', $errors);
        }
    }

    /**
     * 9. McpAuditLogger writes activity_logs record with log_type='mcp_audit', actor & redacted args.
     */
    public function test_mcp_audit_logger_writes_mcp_audit_record(): void
    {
        $user = $this->createMcpUser();
        $project = $this->createMcpProject($user);
        $token = $this->createMcpToken($user, ['mcp:read', 'mcp:write']);

        $ctx = new McpContext(
            user: $user,
            transport: 'http',
            tokenId: (int) $token->accessToken->id,
            abilities: ['mcp:read', 'mcp:write'],
        );

        $log = McpAuditLogger::record(
            ctx: $ctx,
            toolName: 'cost_create',
            subject: $project,
            arguments: [
                'project_id' => $project->id,
                'smtp_password' => 'super-secret-mail',
                'fcm_token' => 'device-token-xyz',
            ],
            oldValues: null,
            newValues: ['amount' => 1000000],
            description: 'MCP test audit entry',
            projectId: $project->id,
        );

        $this->assertInstanceOf(ActivityLog::class, $log);

        $this->assertDatabaseHas('activity_logs', [
            'id' => $log->id,
            'log_type' => 'mcp_audit',
            'action' => 'mcp:cost_create',
            'user_id' => $user->id,
            'project_id' => $project->id,
        ]);

        $fresh = $log->fresh();
        $this->assertSame('http', $fresh->new_values['_mcp']['transport']);
        $this->assertSame((int) $token->accessToken->id, $fresh->new_values['_mcp']['token_id']);
        $this->assertSame(
            McpRedactor::REDACTED_PLACEHOLDER,
            $fresh->new_values['_mcp']['arguments']['smtp_password']
        );
        $this->assertSame(
            McpRedactor::REDACTED_PLACEHOLDER,
            $fresh->new_values['_mcp']['arguments']['fcm_token']
        );
    }

    /**
     * 10. mcp_whoami tool via HTTP JSON-RPC returns redacted actor, transport, abilities & flags.
     */
    public function test_mcp_whoami_tool_returns_redacted_actor_and_capabilities(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: false, allowApprove: false);

        $user = $this->createMcpUser([
            'fcm_token' => 'ExponentPushToken[whoami-secret]',
            'provider_id' => 'apple-sub-999',
        ]);
        $this->grantGlobalPermissions($user, [Permissions::PROJECT_VIEW]);

        $token = $this->createMcpToken($user, ['mcp:read']);

        $response = $this->mcpJsonRpc('tools/call', [
            'name' => 'mcp_whoami',
            'arguments' => (object) [],
        ], $token->plainTextToken);

        $response->assertStatus(200);

        $json = $response->json();
        $this->assertArrayNotHasKey('error', $json);
        $this->assertFalse($json['result']['isError'] ?? false);

        $textContent = $json['result']['content'][0]['text'] ?? '';
        $decoded = json_decode($textContent, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame($user->id, $decoded['actor']['id']);
        $this->assertSame($user->email, $decoded['actor']['email']);
        $this->assertArrayNotHasKey('password', $decoded['actor']);
        $this->assertArrayNotHasKey('remember_token', $decoded['actor']);
        $this->assertArrayNotHasKey('fcm_token', $decoded['actor']);
        $this->assertArrayNotHasKey('kyc_documents', $decoded['actor']);
        $this->assertArrayNotHasKey('provider_id', $decoded['actor']);

        $this->assertSame('http', $decoded['transport']);
        $this->assertSame((int) $token->accessToken->id, $decoded['token_id']);
        $this->assertSame(['mcp:read'], $decoded['token_abilities']);
        $this->assertSame([
            'enabled' => true,
            'allow_write' => false,
            'allow_approve' => false,
        ], $decoded['flags']);
        $this->assertContains(Permissions::PROJECT_VIEW, $decoded['permissions']);
    }
}
