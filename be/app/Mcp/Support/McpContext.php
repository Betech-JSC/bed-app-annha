<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

class McpContext
{
    /**
     * @param  array<int, string>  $abilities
     */
    public function __construct(
        public readonly User $user,
        public readonly string $transport,
        public readonly ?int $tokenId = null,
        public readonly array $abilities = [],
    ) {}

    /**
     * Resolve the authenticated MCP actor for the given transport ('http' or 'stdio')
     * and bind the actor via Auth::setUser() so ActivityLogService & Auditable record the right user.
     *
     * @throws McpUnauthorizedException
     */
    public static function resolve(?string $transport = null): self
    {
        if (app()->bound('mcp.context_override')) {
            $override = app('mcp.context_override');
            if ($override instanceof self) {
                Auth::setUser($override->user);

                return $override;
            }
        }

        $resolvedTransport = $transport ?? (app()->bound('mcp.transport') ? (string) app('mcp.transport') : 'http');

        if ($resolvedTransport === 'http') {
            $user = request()->user('sanctum');

            if (! $user instanceof User) {
                throw new McpUnauthorizedException('Chưa xác thực MCP HTTP request (thiếu hoặc sai Sanctum token).');
            }

            $token = $user->currentAccessToken();
            $tokenId = ($token instanceof PersonalAccessToken && $token->exists)
                ? (int) $token->id
                : null;

            $abilities = self::extractHttpTokenAbilities($user);

            Auth::setUser($user);

            return new self(
                user: $user,
                transport: 'http',
                tokenId: $tokenId,
                abilities: $abilities,
            );
        }

        if ($resolvedTransport === 'stdio') {
            $userId = (int) config('mcp.actor_user_id');

            if ($userId <= 0) {
                throw new McpUnauthorizedException('MCP_ACTOR_USER_ID không hợp lệ.');
            }

            $user = User::find($userId);

            if (! $user instanceof User) {
                throw new McpUnauthorizedException('MCP_ACTOR_USER_ID không hợp lệ.');
            }

            Auth::setUser($user);

            return new self(
                user: $user,
                transport: 'stdio',
                tokenId: null,
                abilities: McpAuthorizer::VALID_ABILITIES,
            );
        }

        throw new McpUnauthorizedException("Transport MCP không hợp lệ: {$resolvedTransport}");
    }

    /**
     * @return array<int, string>
     */
    protected static function extractHttpTokenAbilities(User $user): array
    {
        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken && $token->exists && is_array($token->abilities)) {
            return array_values(array_filter($token->abilities, 'is_string'));
        }

        $abilities = [];
        foreach (McpAuthorizer::VALID_ABILITIES as $ability) {
            if (McpAuthorizer::hasExplicitTokenAbility($user, $ability)) {
                $abilities[] = $ability;
            }
        }

        return $abilities;
    }
}
