<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Models\Permission;
use App\Models\PersonnelRole;
use App\Models\Project;
use App\Models\ProjectPersonnel;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\NewAccessToken;
use Tests\TestCase;

abstract class McpTestCase extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // Start every test with safe default MCP flags.
        config([
            'mcp.enabled' => false,
            'mcp.allow_write' => false,
            'mcp.allow_approve' => false,
            'mcp.actor_user_id' => null,
            'mcp.rate_limit' => 120,
        ]);
    }

    /**
     * Configure MCP feature flags for the current test.
     */
    protected function configureMcpFlags(
        bool $enabled = true,
        bool $allowWrite = false,
        bool $allowApprove = false,
        ?int $actorUserId = null
    ): void {
        config([
            'mcp.enabled' => $enabled,
            'mcp.allow_write' => $allowWrite,
            'mcp.allow_approve' => $allowApprove,
            'mcp.actor_user_id' => $actorUserId,
        ]);
    }

    /**
     * Create a fresh self-contained User without relying on seeded rows.
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function createMcpUser(array $overrides = [], bool $owner = false): User
    {
        $suffix = Str::lower(Str::random(8));

        $user = User::create(array_merge([
            'name' => "MCP User {$suffix}",
            'first_name' => 'MCP',
            'last_name' => "User {$suffix}",
            'email' => "mcp.{$suffix}@bedcrm.test",
            'password' => Hash::make('SecretPass123!'),
            'owner' => $owner,
        ], $overrides));

        return $user->fresh();
    }

    /**
     * Grant global permissions to a User via a fresh Role (self-contained).
     *
     * @param  array<int, string>  $permissionNames
     */
    protected function grantGlobalPermissions(User $user, array $permissionNames, ?string $roleName = null): Role
    {
        $role = Role::create([
            'name' => $roleName ?? 'mcp_role_' . Str::lower(Str::random(8)),
            'description' => 'Self-contained MCP test role',
        ]);

        $permissionIds = [];
        foreach ($permissionNames as $name) {
            $permission = Permission::firstOrCreate(
                ['name' => $name],
                ['description' => "Test permission {$name}"]
            );
            $permissionIds[] = $permission->id;
        }

        $role->permissions()->syncWithoutDetaching($permissionIds);
        $user->roles()->syncWithoutDetaching([$role->id]);

        return $role;
    }

    /**
     * Create a fresh Project for testing project-scoped RBAC and mutations.
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function createMcpProject(User $creator, array $overrides = []): Project
    {
        $suffix = Str::upper(Str::random(6));
        $customer = $overrides['customer_id'] ?? $this->createMcpUser()->id;

        return Project::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'name' => "MCP Test Project {$suffix}",
            'code' => "MCP-{$suffix}",
            'description' => 'Self-contained MCP test project',
            'customer_id' => $customer,
            'status' => 'in_progress',
            'created_by' => $creator->id,
            'updated_by' => $creator->id,
        ], $overrides));
    }

    /**
     * Assign a User to a Project with optional JSON permission overrides.
     *
     * @param  array<int, string>  $permissions
     */
    protected function assignProjectPersonnel(
        Project $project,
        User $user,
        array $permissions = [],
        ?User $assignedBy = null,
        string $roleCode = 'engineer'
    ): ProjectPersonnel {
        $personnelRole = PersonnelRole::firstOrCreate(
            ['code' => $roleCode],
            [
                'name' => ucfirst($roleCode),
                'description' => 'Test personnel role',
                'sort_order' => 1,
                'is_active' => true,
            ]
        );

        return ProjectPersonnel::create([
            'project_id' => $project->id,
            'user_id' => $user->id,
            'role_id' => $personnelRole->id,
            'permissions' => $permissions,
            'assigned_by' => ($assignedBy ?? $user)->id,
            'assigned_at' => now(),
        ]);
    }

    /**
     * Issue a Sanctum token with explicit abilities and expiration.
     *
     * @param  array<int, string>  $abilities
     */
    protected function createMcpToken(
        User $user,
        array $abilities = ['mcp:read'],
        ?CarbonInterface $expiresAt = null,
        string $name = 'mcp-test-client'
    ): NewAccessToken {
        return $user->createToken($name, $abilities, $expiresAt ?? now()->addHour());
    }

    /**
     * Send a JSON-RPC 2.0 request to the HTTP MCP endpoint (/mcp).
     *
     * @param  array<string, mixed>  $params
     */
    protected function mcpJsonRpc(
        string $method,
        array $params = [],
        ?string $bearerToken = null,
        int $id = 1
    ): TestResponse {
        // Reset cached auth guards between simulated HTTP requests in the same test
        // so each request authenticates purely from its own Bearer token (matching PHP-FPM).
        Auth::forgetGuards();

        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];

        if ($bearerToken !== null) {
            $headers['Authorization'] = "Bearer {$bearerToken}";
        }

        $payload = [
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
        ];

        if ($params !== []) {
            $payload['params'] = $params;
        }

        return $this->withHeaders($headers)->postJson('/mcp', $payload);
    }
}
