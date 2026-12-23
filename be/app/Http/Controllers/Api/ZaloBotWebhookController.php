<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessZaloBotUpdateJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ZaloBotWebhookController extends Controller
{
    public function handle(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->all();
        $eventName = trim((string) ($payload['event_name'] ?? ''));

        $message = is_array($payload['message'] ?? null) ? $payload['message'] : [];
        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        $from = is_array($message['from'] ?? null) ? $message['from'] : [];

        $chatIdRaw = $chat['id'] ?? null;
        $chatId = ($chatIdRaw !== null && trim((string) $chatIdRaw) !== '') ? trim((string) $chatIdRaw) : null;
        $chatType = isset($chat['chat_type']) && trim((string) $chat['chat_type']) !== ''
            ? strtoupper(trim((string) $chat['chat_type']))
            : null;
        $fromId = isset($from['id']) && trim((string) $from['id']) !== '' ? trim((string) $from['id']) : null;
        $displayName = isset($from['display_name']) && trim((string) $from['display_name']) !== ''
            ? trim((string) $from['display_name'])
            : null;

        $baseLogContext = [
            'event_name' => $eventName !== '' ? $eventName : null,
            'chat_id' => $chatId,
            'chat_type' => $chatType,
            'from_id' => $fromId,
            'display_name' => $displayName,
        ];

        if (! config('zalo_bot.enabled', false)) {
            Log::info('ZaloBotWebhook: ignored (disabled)', [
                ...$baseLogContext,
                'allowed_chat_check' => 'skipped',
            ]);

            return response()->json([
                'ok' => true,
                'ignored' => 'disabled',
            ]);
        }

        if ($eventName !== 'message.text.received') {
            Log::info('ZaloBotWebhook: ignored (unsupported_event)', [
                ...$baseLogContext,
                'allowed_chat_check' => 'skipped',
            ]);

            return response()->json([
                'ok' => true,
                'ignored' => 'unsupported_event',
            ]);
        }

        if ($chatId === null) {
            Log::warning('ZaloBotWebhook: ignored (no_chat)', [
                ...$baseLogContext,
                'allowed_chat_check' => 'skipped',
            ]);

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

        if ($allowed !== [] && ! in_array($chatId, $allowed, true)) {
            Log::warning('ZaloBotWebhook: ignored (chat_not_allowed)', [
                ...$baseLogContext,
                'allowed_chat_check' => 'denied',
            ]);

            return response()->json([
                'ok' => true,
                'ignored' => 'chat_not_allowed',
            ]);
        }

        $queue = trim((string) config('zalo_bot.queue', 'default'));
        $queueName = $queue !== '' ? $queue : 'default';
        $traceId = (string) Str::uuid();

        Log::info('ZaloBotWebhook: dispatched update job', [
            ...$baseLogContext,
            'allowed_chat_check' => $allowed === [] ? 'unrestricted' : 'allowed',
            'trace_id' => $traceId,
            'queue' => $queueName,
        ]);

        ProcessZaloBotUpdateJob::dispatch($payload, $traceId)->onQueue($queueName);

        return response()->json(['ok' => true]);
    }
}
