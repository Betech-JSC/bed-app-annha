<?php

declare(strict_types=1);

namespace Tests\Feature\ZaloBot;

use App\Jobs\ProcessZaloBotUpdateJob;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ZaloBotWebhookTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'zalo_bot.enabled' => true,
            'zalo_bot.api_base_url' => 'https://bot-api.zaloplatforms.com',
            'zalo_bot.bot_token' => '123456:ZALO-TEST-TOKEN',
            'zalo_bot.bot_name' => 'Bot AnNhaERP',
            'zalo_bot.webhook_secret' => 'zalo-super-secret-token-2026',
            'zalo_bot.allowed_chat_ids' => ['group-chat-001', 'private-chat-001'],
            'zalo_bot.queue' => 'default',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function sampleZaloWebhookPayload(
        string $chatId = 'group-chat-001',
        string $text = '/chatid',
        string $eventName = 'message.text.received',
        string $chatType = 'GROUP'
    ): array {
        return [
            'event_name' => $eventName,
            'message' => [
                'message_id' => 'zmsg_'.bin2hex(random_bytes(6)),
                'date' => (int) (microtime(true) * 1000),
                'message_type' => 'CHAT_TEXT',
                'from' => [
                    'id' => 'zuser_555001',
                    'display_name' => 'An Nguyen',
                    'is_bot' => false,
                ],
                'chat' => [
                    'id' => $chatId,
                    'chat_type' => $chatType,
                ],
                'text' => $text,
            ],
        ];
    }

    public function test_webhook_rejects_missing_or_wrong_secret_with_403_and_does_not_dispatch_job(): void
    {
        Queue::fake();

        $payload = $this->sampleZaloWebhookPayload();

        // Missing header
        $missingRes = $this->postJson('/api/zalo-bot/webhook', $payload);
        $missingRes->assertStatus(403)
            ->assertJson([
                'ok' => false,
                'error' => 'Invalid webhook secret',
            ]);

        // Wrong header
        $wrongRes = $this->withHeaders([
            'X-Bot-Api-Secret-Token' => 'wrong-secret',
        ])->postJson('/api/zalo-bot/webhook', $payload);

        $wrongRes->assertStatus(403)
            ->assertJson([
                'ok' => false,
                'error' => 'Invalid webhook secret',
            ]);

        Queue::assertNotPushed(ProcessZaloBotUpdateJob::class);
    }

    public function test_webhook_ignores_request_when_zalo_bot_is_disabled(): void
    {
        Queue::fake();
        config(['zalo_bot.enabled' => false]);

        $response = $this->withHeaders([
            'X-Bot-Api-Secret-Token' => 'zalo-super-secret-token-2026',
        ])->postJson('/api/zalo-bot/webhook', $this->sampleZaloWebhookPayload());

        $response->assertStatus(200)
            ->assertExactJson([
                'ok' => true,
                'ignored' => 'disabled',
            ]);

        Queue::assertNotPushed(ProcessZaloBotUpdateJob::class);
    }

    public function test_webhook_ignores_unsupported_event_name(): void
    {
        Queue::fake();

        $payload = $this->sampleZaloWebhookPayload(
            chatId: 'group-chat-001',
            text: '',
            eventName: 'message.image.received'
        );

        $response = $this->withHeaders([
            'X-Bot-Api-Secret-Token' => 'zalo-super-secret-token-2026',
        ])->postJson('/api/zalo-bot/webhook', $payload);

        $response->assertStatus(200)
            ->assertExactJson([
                'ok' => true,
                'ignored' => 'unsupported_event',
            ]);

        Queue::assertNotPushed(ProcessZaloBotUpdateJob::class);
    }

    public function test_webhook_ignores_disallowed_chat_id(): void
    {
        Queue::fake();

        $response = $this->withHeaders([
            'X-Bot-Api-Secret-Token' => 'zalo-super-secret-token-2026',
        ])->postJson('/api/zalo-bot/webhook', $this->sampleZaloWebhookPayload('unauthorized-chat-999'));

        $response->assertStatus(200)
            ->assertExactJson([
                'ok' => true,
                'ignored' => 'chat_not_allowed',
            ]);

        Queue::assertNotPushed(ProcessZaloBotUpdateJob::class);
    }

    public function test_webhook_dispatches_job_for_valid_message_text_received(): void
    {
        Queue::fake();

        $payload = $this->sampleZaloWebhookPayload('group-chat-001', '@Bot AnNhaERP xem dự án');

        $response = $this->withHeaders([
            'X-Bot-Api-Secret-Token' => 'zalo-super-secret-token-2026',
        ])->postJson('/api/zalo-bot/webhook', $payload);

        $response->assertStatus(200)
            ->assertExactJson([
                'ok' => true,
            ]);

        Queue::assertPushed(ProcessZaloBotUpdateJob::class, function (ProcessZaloBotUpdateJob $job) use ($payload): bool {
            return ($job->payload['event_name'] ?? null) === 'message.text.received'
                && ($job->payload['message']['chat']['id'] ?? null) === 'group-chat-001'
                && ($job->payload['message']['message_id'] ?? null) === $payload['message']['message_id'];
        });
    }

    public function test_artisan_zalo_bot_set_webhook_info_succeeds_with_faked_api(): void
    {
        Http::fake([
            'https://bot-api.zaloplatforms.com/bot123456:ZALO-TEST-TOKEN/getWebhookInfo' => Http::response([
                'ok' => true,
                'result' => [
                    'url' => 'https://crm.annha.vn/api/zalo-bot/webhook',
                    'updated_at' => 1765900000,
                    'verification' => ['ok' => true, 'outcome' => 'verified'],
                ],
            ], 200),
        ]);

        $this->artisan('zalo-bot:set-webhook', ['--info' => true])
            ->expectsOutputToContain('Thông tin Zalo Bot Webhook:')
            ->expectsOutputToContain('crm.annha.vn')
            ->assertExitCode(0);

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->url() === 'https://bot-api.zaloplatforms.com/bot123456:ZALO-TEST-TOKEN/getWebhookInfo';
        });
    }

    public function test_webhook_logs_structured_metadata_without_leaking_secret_or_message_text(): void
    {
        Queue::fake();
        Log::spy();

        $sensitiveText = 'Bí mật doanh thu dự án XYZ 99 tỷ';
        $payload = $this->sampleZaloWebhookPayload('group-chat-001', $sensitiveText, 'message.text.received', 'GROUP');

        $response = $this->withHeaders([
            'X-Bot-Api-Secret-Token' => 'zalo-super-secret-token-2026',
        ])->postJson('/api/zalo-bot/webhook', $payload);

        $response->assertStatus(200)->assertExactJson(['ok' => true]);

        Log::shouldHaveReceived('info')
            ->once()
            ->withArgs(function (string $message, array $context) use ($sensitiveText): bool {
                $serialized = json_encode($context, JSON_UNESCAPED_UNICODE) ?: '';

                return str_contains($message, 'dispatched update job')
                    && ($context['event_name'] ?? null) === 'message.text.received'
                    && ($context['chat_id'] ?? null) === 'group-chat-001'
                    && ($context['chat_type'] ?? null) === 'GROUP'
                    && ($context['from_id'] ?? null) === 'zuser_555001'
                    && ($context['display_name'] ?? null) === 'An Nguyen'
                    && ($context['allowed_chat_check'] ?? null) === 'allowed'
                    && ! str_contains($serialized, 'zalo-super-secret-token-2026')
                    && ! str_contains($serialized, '123456:ZALO-TEST-TOKEN')
                    && ! str_contains($serialized, $sensitiveText);
            });
    }
}
