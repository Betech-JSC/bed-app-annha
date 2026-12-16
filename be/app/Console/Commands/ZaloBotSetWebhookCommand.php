<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ZaloBot\ZaloBotApiService;
use Illuminate\Console\Command;

class ZaloBotSetWebhookCommand extends Command
{
    protected $signature = 'zalo-bot:set-webhook
                            {--url= : Custom webhook URL (defaults to APP_URL/api/zalo-bot/webhook)}
                            {--delete : Delete the current Zalo Bot webhook}
                            {--info : Display current Zalo Bot webhook info}';

    protected $description = 'Đăng ký, xóa hoặc kiểm tra thông tin Zalo Bot Webhook (bot.zaloplatforms.com)';

    public function handle(ZaloBotApiService $zalo): int
    {
        $token = trim((string) config('zalo_bot.bot_token', ''));
        if ($token === '') {
            $this->error('ZALO_BOT_TOKEN chưa được cấu hình trong .env.');

            return self::FAILURE;
        }

        if ($this->option('info')) {
            $response = $zalo->getWebhookInfo();

            if (! ($response['ok'] ?? false)) {
                $this->error('Không thể lấy thông tin webhook: '.(string) ($response['description'] ?? 'Unknown error'));

                return self::FAILURE;
            }

            $info = is_array($response['result'] ?? null) ? $response['result'] : $response;
            $this->info('Thông tin Zalo Bot Webhook:');
            $this->line(json_encode($info, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '{}');

            return self::SUCCESS;
        }

        if ($this->option('delete')) {
            $response = $zalo->deleteWebhook();

            if (! ($response['ok'] ?? false)) {
                $this->error('Xóa webhook thất bại: '.(string) ($response['description'] ?? 'Unknown error'));

                return self::FAILURE;
            }

            $this->info('Đã xóa Zalo Bot webhook thành công.');

            return self::SUCCESS;
        }

        $secret = trim((string) config('zalo_bot.webhook_secret', ''));
        if ($secret === '') {
            $this->error('ZALO_BOT_WEBHOOK_SECRET chưa được cấu hình trong .env.');

            return self::FAILURE;
        }

        $customUrl = trim((string) ($this->option('url') ?? ''));
        $url = $customUrl !== ''
            ? $customUrl
            : rtrim((string) config('app.url'), '/').'/api/zalo-bot/webhook';

        if (! str_starts_with($url, 'https://')) {
            $this->warn("Zalo Bot Platform yêu cầu HTTPS cho webhook URL. URL hiện tại: {$url}");
        }

        $this->info("Đang đăng ký Zalo Bot webhook: {$url}");

        $response = $zalo->setWebhook($url, $secret);

        if (! ($response['ok'] ?? false)) {
            $this->error('Đăng ký webhook thất bại: '.(string) ($response['description'] ?? 'Unknown error'));

            return self::FAILURE;
        }

        $this->info('Đăng ký Zalo Bot webhook thành công!');
        $this->line('Mô tả: '.(string) ($response['description'] ?? 'Webhook was set'));

        return self::SUCCESS;
    }
}
