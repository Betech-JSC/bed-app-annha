<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessZaloBotUpdateJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ZaloBotWebhookController extends Controller
{
    public function handle(Request $request): JsonResponse
    {
        if (! config('zalo_bot.enabled', false)) {
            return response()->json([
                'ok' => true,
                'ignored' => 'disabled',
            ]);
        }

        /** @var array<string, mixed> $payload */
        $payload = $request->all();
        $eventName = (string) ($payload['event_name'] ?? '');

        if ($eventName !== 'message.text.received') {
            return response()->json([
                'ok' => true,
                'ignored' => 'unsupported_event',
            ]);
        }

        $chatId = $payload['message']['chat']['id'] ?? null;

        if ($chatId === null || trim((string) $chatId) === '') {
            return response()->json([
                'ok' => true,
                'ignored' => 'no_chat',
            ]);
        }

        $allowed = array_values(array_filter(
            array_map(
                static fn (mixed $id): string => trim((string) $id),
                (array) config('zalo_bot.allowed_chat_ids', [])
            ),
            static fn (string $id): bool => $id !== ''
        ));

        if ($allowed !== [] && ! in_array((string) $chatId, $allowed, true)) {
            return response()->json([
                'ok' => true,
                'ignored' => 'chat_not_allowed',
            ]);
        }

        $queue = trim((string) config('zalo_bot.queue', 'default'));
        $traceId = (string) Str::uuid();

        ProcessZaloBotUpdateJob::dispatch($payload, $traceId)->onQueue($queue !== '' ? $queue : 'default');

        return response()->json(['ok' => true]);
    }
}
