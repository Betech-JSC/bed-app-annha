<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use App\Services\ExpoPushService;

class NullExpoPushService extends ExpoPushService
{
    protected static int $suppressedCount = 0;

    /**
     * @var array<int, array<string, mixed>>
     */
    protected static array $suppressedEvents = [];

    /**
     * No-op replacement for ExpoPushService::sendNotification() during MCP dry-run.
     *
     * @param  string|array<int, string>  $token
     * @param  array<string, mixed>  $data
     * @return array<int, mixed>|null
     */
    public static function sendNotification($token, string $title, string $body, array $data = []): ?array
    {
        self::$suppressedCount++;
        self::$suppressedEvents[] = [
            'service' => 'ExpoPushService',
            'method' => 'sendNotification',
            'token_count' => is_array($token) ? count($token) : ($token !== '' ? 1 : 0),
            'title' => $title,
            'body' => $body,
        ];

        return null;
    }

    public static function suppressedCount(): int
    {
        return self::$suppressedCount;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function suppressedEvents(): array
    {
        return self::$suppressedEvents;
    }

    public static function reset(): void
    {
        self::$suppressedCount = 0;
        self::$suppressedEvents = [];
    }
}
