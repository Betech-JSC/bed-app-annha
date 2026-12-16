<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class McpEnabledMiddleware
{
    /**
     * Reject incoming MCP HTTP requests when MCP_ENABLED is false.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('mcp.enabled', false)) {
            return response()->json([
                'success' => false,
                'message' => 'MCP server đang bị tắt (MCP_ENABLED=false).',
            ], 403);
        }

        return $next($request);
    }
}
