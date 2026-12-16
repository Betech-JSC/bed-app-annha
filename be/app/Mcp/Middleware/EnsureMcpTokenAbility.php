<?php

declare(strict_types=1);

namespace App\Mcp\Middleware;

use App\Mcp\Support\McpAuthorizer;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMcpTokenAbility
{
    /**
     * Reject Sanctum tokens that do not carry an explicit mcp:* ability
     * (for example mobile app MyApp tokens with wildcard or empty abilities).
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum');

        if (! $user instanceof User || ! McpAuthorizer::hasAnyMcpTokenAbility($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Token không có ability MCP hợp lệ (yêu cầu mcp:read, mcp:write hoặc mcp:approve).',
            ], 403);
        }

        return $next($request);
    }
}
