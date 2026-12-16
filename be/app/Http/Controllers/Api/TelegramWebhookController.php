<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessTelegramUpdateJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TelegramWebhookController extends Controller
{
    public function handle(Request $request): JsonResponse
    {
        if (! config('telegram.enabled', false)) {
            return response()->json([
                'ok' => true,
                'ignored' => 'disabled',
            ]);
        }

        /** @var array<string, mixed> $update */
        $update = $request->all();

        $chatId = $update['message']['chat']['id']
            ?? $update['callback_query']['message']['chat']['id']
            ?? null;

        if ($chatId === null) {
            return response()->json([
                'ok' => true,
                'ignored' => 'no_chat',
            ]);
        }

        $allowed = array_values(array_filter(
            array_map(
                static fn (mixed $id): string => trim((string) $id),
                (array) config('telegram.allowed_chat_ids', [])
            ),
            static fn (string $id): bool => $id !== ''
        ));

        if ($allowed !== [] && ! in_array((string) $chatId, $allowed, true)) {
            return response()->json([
                'ok' => true,
                'ignored' => 'chat_not_allowed',
            ]);
        }

        $queue = (string) config('telegram.queue', 'default');

        ProcessTelegramUpdateJob::dispatch($update)->onQueue($queue !== '' ? $queue : 'default');

        return response()->json(['ok' => true]);
    }
}
