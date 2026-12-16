<?php

declare(strict_types=1);

namespace App\Services\ZaloBot;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ZaloBotApiService
{
    private const MAX_MESSAGE_LENGTH = 1900;

    private const TIMEOUT_SECONDS = 15;

    /**
     * Send a text message to a Zalo chat, automatically splitting long texts into chunks <= 1900 chars.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function sendMessage(string $chatId, string $text, array $options = []): array
    {
        $chunks = $this->splitMessage($text, self::MAX_MESSAGE_LENGTH);
        $lastResponse = ['ok' => false, 'description' => 'Empty message'];

        foreach ($chunks as $chunk) {
            $payload = array_merge($options, [
                'chat_id' => $chatId,
                'text' => $chunk,
            ]);

            $response = $this->request('sendMessage', $payload);

            if (! ($response['ok'] ?? false) && isset($payload['parse_mode'])) {
                unset($payload['parse_mode']);
                $response = $this->request('sendMessage', $payload);
            }

            $lastResponse = $response;
        }

        return $lastResponse;
    }

    public function sendChatAction(string $chatId, string $action = 'typing'): void
    {
        $this->request('sendChatAction', [
            'chat_id' => $chatId,
            'action' => $action,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getMe(): array
    {
        return $this->request('getMe');
    }

    /**
     * @return array<string, mixed>
     */
    public function setWebhook(string $url, string $secretToken): array
    {
        return $this->request('setWebhook', [
            'url' => $url,
            'secret_token' => $secretToken,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteWebhook(): array
    {
        return $this->request('deleteWebhook');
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
        $token = trim((string) config('zalo_bot.bot_token', ''));

        if ($token === '') {
            Log::error('ZaloBotApiService: ZALO_BOT_TOKEN is not configured.');

            return [
                'ok' => false,
                'status' => 0,
                'description' => 'ZALO_BOT_TOKEN is not configured.',
            ];
        }

        $baseUrl = rtrim((string) config('zalo_bot.api_base_url', 'https://bot-api.zaloplatforms.com'), '/');
        $url = "{$baseUrl}/bot{$token}/{$method}";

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
                Log::warning('Zalo Bot API returned error', [
                    'method' => $method,
                    'status' => $response->status(),
                    'error_code' => $json['error_code'] ?? null,
                    'description' => $json['description'] ?? null,
                ]);
            }

            return $json;
        } catch (Throwable $e) {
            Log::error('Zalo Bot API request failed', [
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
