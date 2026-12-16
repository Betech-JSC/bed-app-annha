<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class TelegramApiService
{
    private const MAX_MESSAGE_LENGTH = 4000;

    private const TIMEOUT_SECONDS = 15;

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function sendMessage(string $chatId, string $text, array $options = []): array
    {
        $chunks = $this->splitMessage($text, self::MAX_MESSAGE_LENGTH);
        $lastIndex = count($chunks) - 1;
        $lastResponse = ['ok' => false, 'description' => 'Empty message'];

        foreach ($chunks as $index => $chunk) {
            $payload = array_merge($options, [
                'chat_id' => $chatId,
                'text' => $chunk,
            ]);

            if ($index > 0) {
                unset($payload['reply_to_message_id']);
            }

            if ($index < $lastIndex) {
                unset($payload['reply_markup']);
            }

            $payload = $this->normalizePayload($payload);

            $response = $this->request('sendMessage', $payload);

            if (! ($response['ok'] ?? false) && ($response['status'] ?? 0) === 400 && isset($payload['parse_mode'])) {
                unset($payload['parse_mode']);
                $response = $this->request('sendMessage', $payload);
            }

            $lastResponse = $response;
        }

        return $lastResponse;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function editMessageText(string $chatId, int|string $messageId, string $text, array $options = []): array
    {
        $truncated = mb_strlen($text, 'UTF-8') > self::MAX_MESSAGE_LENGTH
            ? mb_substr($text, 0, self::MAX_MESSAGE_LENGTH - 3, 'UTF-8').'...'
            : $text;

        $payload = $this->normalizePayload(array_merge($options, [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $truncated,
        ]));

        $response = $this->request('editMessageText', $payload);

        if (! ($response['ok'] ?? false) && ($response['status'] ?? 0) === 400 && isset($payload['parse_mode'])) {
            unset($payload['parse_mode']);
            $response = $this->request('editMessageText', $payload);
        }

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null, bool $showAlert = false): array
    {
        $payload = [
            'callback_query_id' => $callbackQueryId,
            'show_alert' => $showAlert,
        ];

        if ($text !== null && $text !== '') {
            $payload['text'] = mb_substr($text, 0, 200, 'UTF-8');
        }

        return $this->request('answerCallbackQuery', $payload);
    }

    public function sendChatAction(string $chatId, string $action = 'typing', ?string $threadId = null): void
    {
        $payload = [
            'chat_id' => $chatId,
            'action' => $action,
        ];

        if ($threadId !== null && $threadId !== '') {
            $payload['message_thread_id'] = (int) $threadId;
        }

        $this->request('sendChatAction', $payload);
    }

    /**
     * @param  array<int, string>  $allowedUpdates
     * @return array<string, mixed>
     */
    public function setWebhook(
        string $url,
        string $secretToken,
        array $allowedUpdates = ['message', 'callback_query']
    ): array {
        return $this->request('setWebhook', [
            'url' => $url,
            'secret_token' => $secretToken,
            'allowed_updates' => $allowedUpdates,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteWebhook(bool $dropPendingUpdates = false): array
    {
        return $this->request('deleteWebhook', [
            'drop_pending_updates' => $dropPendingUpdates,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getWebhookInfo(): array
    {
        return $this->request('getWebhookInfo');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function request(string $method, array $payload = []): array
    {
        $token = trim((string) config('telegram.bot_token', ''));

        if ($token === '') {
            Log::error('TelegramApiService: TELEGRAM_BOT_TOKEN is not configured.');

            return [
                'ok' => false,
                'status' => 0,
                'description' => 'TELEGRAM_BOT_TOKEN is not configured.',
            ];
        }

        $url = "https://api.telegram.org/bot{$token}/{$method}";

        try {
            $response = $this->httpClient()->post($url, $payload);
            $json = $response->json();

            if (! is_array($json)) {
                return [
                    'ok' => $response->successful(),
                    'status' => $response->status(),
                    'description' => $response->body(),
                ];
            }

            $json['status'] = $response->status();

            if (! ($json['ok'] ?? false)) {
                Log::warning('Telegram API returned error', [
                    'method' => $method,
                    'status' => $response->status(),
                    'description' => $json['description'] ?? null,
                ]);
            }

            return $json;
        } catch (Throwable $e) {
            Log::error('Telegram API request failed', [
                'method' => $method,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'status' => 0,
                'description' => $e->getMessage(),
            ];
        }
    }

    private function httpClient(): PendingRequest
    {
        return Http::timeout(self::TIMEOUT_SECONDS)->acceptJson()->asJson();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizePayload(array $payload): array
    {
        if (array_key_exists('message_thread_id', $payload)) {
            if ($payload['message_thread_id'] === null || $payload['message_thread_id'] === '') {
                unset($payload['message_thread_id']);
            } else {
                $payload['message_thread_id'] = (int) $payload['message_thread_id'];
            }
        }

        if (array_key_exists('reply_to_message_id', $payload)) {
            if ($payload['reply_to_message_id'] === null || $payload['reply_to_message_id'] === '') {
                unset($payload['reply_to_message_id']);
            } else {
                $payload['reply_to_message_id'] = (int) $payload['reply_to_message_id'];
            }
        }

        return $payload;
    }

    /**
     * @return array<int, string>
     */
    private function splitMessage(string $text, int $maxLength): array
    {
        $text = trim($text);
        if ($text === '') {
            return ['(Không có nội dung)'];
        }

        if (mb_strlen($text, 'UTF-8') <= $maxLength) {
            return [$text];
        }

        $chunks = [];
        $remaining = $text;

        while (mb_strlen($remaining, 'UTF-8') > $maxLength) {
            $slice = mb_substr($remaining, 0, $maxLength, 'UTF-8');

            $cutAt = mb_strrpos($slice, "\n", 0, 'UTF-8');
            if ($cutAt === false || $cutAt < (int) ($maxLength * 0.4)) {
                $cutAt = mb_strrpos($slice, ' ', 0, 'UTF-8');
            }
            if ($cutAt === false || $cutAt < (int) ($maxLength * 0.4)) {
                $cutAt = $maxLength;
            }

            $chunk = trim(mb_substr($remaining, 0, $cutAt, 'UTF-8'));
            if ($chunk !== '') {
                $chunks[] = $chunk;
            }

            $remaining = ltrim(mb_substr($remaining, $cutAt, null, 'UTF-8'));
        }

        if ($remaining !== '') {
            $chunks[] = $remaining;
        }

        return $chunks !== [] ? $chunks : ['(Không có nội dung)'];
    }
}
