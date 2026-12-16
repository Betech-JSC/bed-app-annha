<?php

declare(strict_types=1);

namespace Tests\Feature\Telegram;

use App\Jobs\ProcessTelegramUpdateJob;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TelegramWebhookTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'telegram.enabled' => true,
            'telegram.bot_token' => '123456:TEST-TELEGRAM-TOKEN',
            'telegram.bot_username' => 'bed_annha_bot',
            'telegram.webhook_secret' => 'super-secret-webhook-token-2026',
            'telegram.allowed_chat_ids' => ['-1001234567890', '99887766'],
            'telegram.queue' => 'default',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function sampleMessageUpdate(string|int $chatId = '-1001234567890', string $text = '/chatid'): array
    {
        return [
            'update_id' => 100001,
            'message' => [
                'message_id' => 42,
                'from' => [
                    'id' => 555001,
                    'is_bot' => false,
                    'first_name' => 'An',
                    'last_name' => 'Nguyen',
                    'username' => 'an_nguyen',
                ],
                'chat' => [
                    'id' => $chatId,
                    'type' => 'supergroup',
                    'title' => 'BED ERP Group',
                ],
                'date' => time(),
                'text' => $text,
            ],
        ];
    }

    public function test_webhook_rejects_missing_or_wrong_secret_with_403_and_does_not_dispatch_job(): void
    {
        Queue::fake();

        $payload = $this->sampleMessageUpdate();

        // Missing secret header
        $missingRes = $this->postJson('/api/telegram/webhook', $payload);
        $missingRes->assertStatus(403)
            ->assertJson([
                'ok' => false,
                'error' => 'Invalid webhook secret',
            ]);

        // Wrong secret header
        $wrongRes = $this->withHeaders([
            'X-Telegram-Bot-Api-Secret-Token' => 'wrong-secret-value',
        ])->postJson('/api/telegram/webhook', $payload);

        $wrongRes->assertStatus(403)
            ->assertJson([
                'ok' => false,
                'error' => 'Invalid webhook secret',
            ]);

        Queue::assertNotPushed(ProcessTelegramUpdateJob::class);
    }

    public function test_webhook_ignores_request_when_bot_is_disabled(): void
    {
        Queue::fake();
        config(['telegram.enabled' => false]);

        $response = $this->withHeaders([
            'X-Telegram-Bot-Api-Secret-Token' => 'super-secret-webhook-token-2026',
        ])->postJson('/api/telegram/webhook', $this->sampleMessageUpdate());

        $response->assertStatus(200)
            ->assertExactJson([
                'ok' => true,
                'ignored' => 'disabled',
            ]);

        Queue::assertNotPushed(ProcessTelegramUpdateJob::class);
    }

    public function test_webhook_ignores_request_when_chat_id_is_not_allowed(): void
    {
        Queue::fake();

        $response = $this->withHeaders([
            'X-Telegram-Bot-Api-Secret-Token' => 'super-secret-webhook-token-2026',
        ])->postJson('/api/telegram/webhook', $this->sampleMessageUpdate('-1009999999999'));

        $response->assertStatus(200)
            ->assertExactJson([
                'ok' => true,
                'ignored' => 'chat_not_allowed',
            ]);

        Queue::assertNotPushed(ProcessTelegramUpdateJob::class);
    }

    public function test_webhook_dispatches_job_for_valid_secret_and_allowed_chat_id(): void
    {
        Queue::fake();

        $payload = $this->sampleMessageUpdate('-1001234567890', '@bed_annha_bot xem dự án');

        $response = $this->withHeaders([
            'X-Telegram-Bot-Api-Secret-Token' => 'super-secret-webhook-token-2026',
        ])->postJson('/api/telegram/webhook', $payload);

        $response->assertStatus(200)
            ->assertExactJson([
                'ok' => true,
            ]);

        Queue::assertPushed(ProcessTelegramUpdateJob::class, function (ProcessTelegramUpdateJob $job) use ($payload): bool {
            return ($job->update['update_id'] ?? null) === $payload['update_id']
                && (string) ($job->update['message']['chat']['id'] ?? '') === '-1001234567890';
        });
    }

    public function test_artisan_set_webhook_info_succeeds_with_faked_telegram_api(): void
    {
        Http::fake([
            'https://api.telegram.org/bot123456:TEST-TELEGRAM-TOKEN/getWebhookInfo' => Http::response([
                'ok' => true,
                'result' => [
                    'url' => 'https://erp.annha.test/api/telegram/webhook',
                    'has_custom_certificate' => false,
                    'pending_update_count' => 0,
                ],
            ], 200),
        ]);

        $this->artisan('telegram:set-webhook', ['--info' => true])
            ->expectsOutputToContain('Thông tin Telegram Webhook:')
            ->expectsOutputToContain('erp.annha.test')
            ->assertExitCode(0);

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->url() === 'https://api.telegram.org/bot123456:TEST-TELEGRAM-TOKEN/getWebhookInfo';
        });
    }
}
