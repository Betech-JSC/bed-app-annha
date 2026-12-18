<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use App\Mcp\Exceptions\McpForbiddenException;
use App\Models\Project;
use App\Models\User;
use App\Services\AuthorizationService;
use App\Services\ZaloBot\ZaloMcpToolBridgeService;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\TransientToken;

class McpAuthorizer
{
    /**
     * @var array<int, string>
     */
    public const VALID_ABILITIES = [
        'mcp:read',
        'mcp:write',
        'mcp:approve',
    ];

    /**
     * Enforce MCP feature flags, Sanctum token abilities, and project-scoped RBAC.
     *
     * @throws McpForbiddenException
     */
    public function authorize(
        McpContext $ctx,
        string $ability,
        ?string $permission = null,
        Project|int|null $project = null
    ): void {
        if ($ctx->transport === 'zalo') {
            if (! config('zalo_bot.enabled', false)) {
                throw new McpForbiddenException('Zalo Bot đang bị tắt (ZALO_BOT_ENABLED=false).');
            }

            if (
                in_array($ability, ['mcp:write', 'mcp:approve'], true)
                && ZaloMcpToolBridgeService::readOnlyLockEnabled()
            ) {
                throw new McpForbiddenException('Zalo Bot đang ở chế độ chỉ đọc (ZALO_BOT_READ_ONLY=true).');
            }

            if ($ability === 'mcp:write' && ! config('zalo_bot.allow_write', false)) {
                throw new McpForbiddenException('Quyền ghi qua Zalo Bot đang bị tắt (ZALO_BOT_ALLOW_WRITE=false).');
            }

            if ($ability === 'mcp:approve' && ! config('zalo_bot.allow_approve', false)) {
                throw new McpForbiddenException('Quyền phê duyệt qua Zalo Bot đang bị tắt (ZALO_BOT_ALLOW_APPROVE=false).');
            }

            if (! in_array($ability, $ctx->abilities, true)) {
                throw new McpForbiddenException("Phiên Zalo Bot không có ability '{$ability}'.");
            }
        } else {
            if (! config('mcp.enabled', false)) {
                throw new McpForbiddenException('MCP server đang bị tắt (MCP_ENABLED=false).');
            }

            if ($ability === 'mcp:write' && ! config('mcp.allow_write', false)) {
                throw new McpForbiddenException('Quyền ghi MCP đang bị tắt (MCP_ALLOW_WRITE=false).');
            }

            if ($ability === 'mcp:approve' && ! config('mcp.allow_approve', false)) {
                throw new McpForbiddenException('Quyền phê duyệt MCP đang bị tắt (MCP_ALLOW_APPROVE=false).');
            }

            if ($ctx->transport === 'http' && ! self::hasExplicitTokenAbility($ctx->user, $ability)) {
                throw new McpForbiddenException("Sanctum token không có ability '{$ability}'.");
            }
        }

        if ($permission !== null) {
            /** @var AuthorizationService $authz */
            $authz = app(AuthorizationService::class);

            if (! $authz->can($ctx->user, $permission, $project)) {
                $scope = $project instanceof Project ? " cho dự án #{$project->id}" : ($project !== null ? " cho dự án #{$project}" : '');

                throw new McpForbiddenException("Người dùng không có quyền '{$permission}'{$scope}.");
            }
        }
    }

    /**
     * Verify that the user's current Sanctum token explicitly grants the given MCP ability.
     * Wildcard mobile tokens (e.g. createToken('MyApp') with abilities=['*']) are strictly rejected.
     */
    public static function hasExplicitTokenAbility(User $user, string $ability): bool
    {
        $token = $user->currentAccessToken();

        if ($token === null || $token instanceof TransientToken) {
            return false;
        }

        if ($token instanceof PersonalAccessToken && $token->exists) {
            $abilities = is_array($token->abilities) ? $token->abilities : [];

            return in_array($ability, $abilities, true);
        }

        return $user->tokenCan($ability);
    }

    /**
     * Check whether the user's current Sanctum token explicitly carries at least one mcp:* ability.
     */
    public static function hasAnyMcpTokenAbility(User $user): bool
    {
        foreach (self::VALID_ABILITIES as $ability) {
            if (self::hasExplicitTokenAbility($user, $ability)) {
                return true;
            }
        }

        return false;
    }
}
