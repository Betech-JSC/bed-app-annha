<?php

declare(strict_types=1);

namespace App\Mcp\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMcpRequest
{
    /**
     * Authenticate incoming MCP HTTP requests via Sanctum Bearer token.
     * When unauthenticated, return 401 with RFC 9728 WWW-Authenticate resource_metadata
     * so MCP clients (Claude App, Claude Desktop, Cursor, etc.) auto-discover OAuth 2.1.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum');

        if (! $user instanceof User) {
            $origin = rtrim($request->getSchemeAndHttpHost(), '/');
            $metadataUrl = $origin . '/.well-known/oauth-protected-resource';

            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401, [
                'WWW-Authenticate' => 'Bearer realm="BED CRM MCP", resource_metadata="' . $metadataUrl . '"',
            ]);
        }

        Auth::shouldUse('sanctum');
        Auth::setUser($user);

        return $next($request);
    }
}
