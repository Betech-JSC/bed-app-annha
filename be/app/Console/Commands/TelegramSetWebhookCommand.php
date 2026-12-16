<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Telegram\TelegramApiService;
use Illuminate\Console\Command;

class TelegramSetWebhookCommand extends Command
{
    protected $signature = 'telegram:set-webhook
                            {--url= : Custom webhook URL (defaults to APP_URL/api/telegram/webhook)}
                            {--delete : Delete the current Telegram webhook}
                            {--info : Display current Telegram webhook info}';

    protected $description = 'Đăng ký, xóa hoặc kiểm tra thông tin Telegram Bot Webhook';

    public function handle(TelegramApiService $telegram): int
    {
        $token = trim((string) config('telegram.bot_token', ''));
        if ($token === '') {
            $this->error('TELEGRAM_BOT_TOKEN chưa được cấu hình trong .env.');

            return self::FAILURE;
        }

        if ($this->option('info')) {
            $response = $telegram->getWebhookInfo();

            if (! ($response['ok'] ?? false)) {
                $this->error('Không thể lấy thông tin webhook: '.(string) ($response['description'] ?? 'Unknown error'));

                return self::FAILURE;
            }

            $info = is_array($response['result'] ?? null) ? $response['result'] : [];
            $this->info('Thông tin Telegram Webhook:');
            $this->line(json_encode($info, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '{}');

            return self::SUCCESS;
        }

        if ($this->option('delete')) {
            $response = $telegram->deleteWebhook(false);

            if (! ($response['ok'] ?? false)) {
                $this->error('Xóa webhook thất bại: '.(string) ($response['description'] ?? 'Unknown error'));

                return self::FAILURE;
            }

            $this->info('Đã xóa Telegram webhook thành công.');

            return self::SUCCESS;
        }

        $secret = trim((string) config('telegram.webhook_secret', ''));
        if ($secret === '') {
            $this->error('TELEGRAM_WEBHOOK_SECRET chưa được cấu hình trong .env.');

            return self::FAILURE;
        }

        $customUrl = trim((string) ($this->option('url') ?? ''));
        $url = $customUrl !== ''
            ? $customUrl
            : rtrim((string) config('app.url'), '/').'/api/telegram/webhook';

        if (! str_starts_with($url, 'https://')) {
            $this->warn("Telegram yêu cầu HTTPS cho webhook URL. URL hiện tại: {$url}");
        }

        $this->info("Đang đăng ký webhook: {$url}");

        $response = $telegram->setWebhook($url, $secret, ['message', 'callback_query']);

        if (! ($response['ok'] ?? false)) {
            $this->error('Đăng ký webhook thất bại: '.(string) ($response['description'] ?? 'Unknown error'));

            return self::FAILURE;
        }

        $this->info('Đăng ký Telegram webhook thành công!');
        $this->line('Mô tả: '.(string) ($response['description'] ?? 'Webhook was set'));

        return self::SUCCESS;
    }
}
