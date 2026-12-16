<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyZaloBotWebhookSecret
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('zalo_bot.webhook_secret', '');
        $provided = (string) $request->header('X-Bot-Api-Secret-Token', '');

        if ($expected === '' || $provided === '' || ! hash_equals($expected, $provided)) {
            return response()->json([
                'ok' => false,
                'error' => 'Invalid webhook secret',
            ], 403);
        }

        return $next($request);
    }
}
