<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ZaloBot\ZaloBotApiService;
use App\Services\ZaloBot\ZaloChartGeneratorService;
use Illuminate\Console\Command;
use Throwable;

class ZaloBotTestPhotoCommand extends Command
{
    protected $signature = 'zalo-bot:test-photo
                            {chat_id : Target Zalo chat_id to receive the test chart photo}
                            {--mode= : Override photo_upload_mode (url|multipart)}
                            {--dry-run : Generate chart without calling Zalo API}';

    protected $description = 'Tạo biểu đồ PNG tiếng Việt mẫu và gửi thử qua Zalo Bot sendPhoto API';

    public function handle(ZaloChartGeneratorService $chartGenerator, ZaloBotApiService $zalo): int
    {
        $chatId = trim((string) $this->argument('chat_id'));
        if ($chatId === '') {
            $this->error('chat_id không được để trống.');

            return self::FAILURE;
        }

        $modeOption = $this->option('mode');
        $mode = is_string($modeOption) && trim($modeOption) !== ''
            ? strtolower(trim($modeOption))
            : strtolower(trim((string) config('zalo_bot.photo_upload_mode', 'url')));

        if (! in_array($mode, ['url', 'multipart'], true)) {
            $this->error("Mode không hợp lệ: \"{$mode}\". Chỉ hỗ trợ \"url\" hoặc \"multipart\".");

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        $this->info('Đang render biểu đồ PNG mẫu bằng ext-gd...');

        try {
            $chart = $chartGenerator->generate([
                'type' => 'bar',
                'title' => 'Báo cáo tổng quan dự án — Doanh thu mẫu',
                'subtitle' => 'Kiểm thử Zalo Bot sendPhoto',
                'unit' => 'Tỷ đồng',
                'labels' => ['DA-01 Biệt thự', 'DA-02 Nhà phố', 'DA-03 Văn phòng', 'DA-04 Nội thất'],
                'values' => [12.5, 8.2, 15.8, 6.4],
            ]);
        } catch (Throwable $e) {
            $this->error('Không thể tạo biểu đồ PNG: '.$e->getMessage());

            return self::FAILURE;
        }

        $fileSize = is_file($chart['path']) ? (int) filesize($chart['path']) : 0;

        $this->line('• UUID:   '.$chart['uuid']);
        $this->line('• Path:   '.$chart['path']." ({$fileSize} bytes)");
        $this->line('• Size:   '.$chart['width'].'x'.$chart['height'].' px');
        $this->line('• URL:    '.$chart['url']);
        $this->line('• Mode:   '.$mode);

        if ($dryRun) {
            $this->info('Chế độ --dry-run: đã tạo biểu đồ thành công, bỏ qua bước gọi Zalo Bot API.');

            return self::SUCCESS;
        }

        $token = trim((string) config('zalo_bot.bot_token', ''));
        if ($token === '') {
            $this->error('ZALO_BOT_TOKEN chưa được cấu hình trong .env.');

            return self::FAILURE;
        }

        if ($mode === 'url' && ! str_starts_with($chart['url'], 'https://')) {
            $this->warn('Zalo Bot Platform thường yêu cầu HTTPS công khai cho photo URL. URL hiện tại: '.$chart['url']);
        }

        $photoInput = $mode === 'multipart' ? $chart['path'] : $chart['url'];
        $caption = 'Biểu đồ kiểm thử từ An Nhà ERP ('.now()->format('d/m/Y H:i').')';

        $this->info("Đang gửi ảnh tới chat_id={$chatId} (mode={$mode})...");
        $response = $zalo->sendPhoto($chatId, $photoInput, $caption, $mode);

        $this->line('Phản hồi API:');
        $this->line(json_encode($response, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '{}');

        if (! ($response['ok'] ?? false)) {
            $this->error('Gửi ảnh thất bại: '.(string) ($response['description'] ?? 'Unknown error'));

            return self::FAILURE;
        }

        $this->info('Gửi ảnh biểu đồ qua Zalo Bot thành công!');

        return self::SUCCESS;
    }
}
