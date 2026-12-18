<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ZaloBot\Reports\ZaloBiReportDispatcher;
use Illuminate\Console\Command;
use Throwable;

class ZaloBotTestBiCommand extends Command
{
    /**
     * @var array<int, string>
     */
    private const SUPPORTED_TYPES = [
        'taichinh',
        'congno',
        'dongtien',
        'duan',
        'kpi',
        'chiphi',
    ];

    protected $signature = 'zalo-bot:test-bi
                            {type=all : Report type to render (all|taichinh|congno|dongtien|duan|kpi|chiphi)}
                            {--user= : ERP user ID or email to run report with}';

    protected $description = 'Kiểm thử render Power BI Dashboard preset cho Zalo Bot (taichinh, congno, dongtien, duan, kpi, chiphi)';

    public function handle(ZaloBiReportDispatcher $dispatcher): int
    {
        $rawType = strtolower(trim((string) $this->argument('type')));
        if ($rawType === '' || $rawType === 'all') {
            $types = self::SUPPORTED_TYPES;
        } elseif (in_array($rawType, self::SUPPORTED_TYPES, true)) {
            $types = [$rawType];
        } else {
            $this->error(
                "Loại báo cáo không hợp lệ: \"{$rawType}\". "
                .'Hỗ trợ: all, '.implode(', ', self::SUPPORTED_TYPES).'.'
            );

            return self::FAILURE;
        }

        $user = $this->resolveUser();
        if (! $user instanceof User) {
            return self::FAILURE;
        }

        $this->info("Chạy kiểm thử Power BI Dashboard với user #{$user->id} ({$user->name} <{$user->email}>)");
        $this->newLine();

        $passed = 0;
        $failed = 0;

        foreach ($types as $type) {
            $this->line("▶ Rendering preset: {$type} ...");
            $startedAt = microtime(true);

            try {
                $result = $dispatcher->renderPresetDashboard($type, $user);
                $elapsedMs = (int) round((microtime(true) - $startedAt) * 1000);

                /** @var array<string, mixed> $render */
                $render = is_array($result['render'] ?? null) ? $result['render'] : [];
                /** @var array<string, mixed> $attachment */
                $attachment = is_array($result['attachment'] ?? null) ? $result['attachment'] : [];

                $driver = (string) ($render['driver'] ?? $attachment['driver'] ?? 'unknown');
                $path = (string) ($render['path'] ?? $attachment['path'] ?? '');
                $caption = trim((string) ($result['caption'] ?? $attachment['caption'] ?? $render['caption'] ?? ''));
                $error = isset($render['error']) && is_string($render['error']) ? trim($render['error']) : '';
                $fileExists = $path !== '' && is_file($path);
                $fileSize = $fileExists ? (int) filesize($path) : 0;

                $isSuccess = ($render['success'] ?? true) !== false && $fileExists && $fileSize > 0;

                if (! $isSuccess) {
                    $failed++;
                    $reason = $error !== '' ? $error : 'File ảnh không tồn tại hoặc dung lượng 0 bytes';
                    $this->error("  ✗ FAILED [{$type}] ({$elapsedMs}ms): {$reason}");
                    $this->line("    • Driver:  {$driver}");
                    $this->line("    • Path:    ".($path !== '' ? $path : '(empty)'));
                    $this->line("    • Caption: ".($caption !== '' ? $caption : '(empty)'));

                    continue;
                }

                $passed++;
                $sizeKb = number_format($fileSize / 1024, 1);
                $this->info("  ✓ OK [{$type}] ({$elapsedMs}ms)");
                $this->line("    • Driver:  {$driver}");
                $this->line("    • Path:    {$path}");
                $this->line("    • Size:    {$fileSize} bytes ({$sizeKb} KB)");
                $this->line("    • Caption: {$caption}");
            } catch (Throwable $e) {
                $failed++;
                $elapsedMs = (int) round((microtime(true) - $startedAt) * 1000);
                $this->error("  ✗ EXCEPTION [{$type}] ({$elapsedMs}ms): ".$e->getMessage());
            }
        }

        $this->newLine();
        $total = count($types);
        $this->line("Tổng kết: {$passed}/{$total} thành công, {$failed} thất bại.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function resolveUser(): ?User
    {
        $userOption = $this->option('user');
        if (is_string($userOption) && trim($userOption) !== '') {
            $needle = trim($userOption);
            $user = ctype_digit($needle)
                ? User::query()->find((int) $needle)
                : User::query()->where('email', $needle)->first();

            if (! $user instanceof User) {
                $this->error("Không tìm thấy user ERP khớp với --user={$needle}.");

                return null;
            }

            return $user;
        }

        $adminIds = config('zalo_bot.admin_erp_user_ids', []);
        if (is_array($adminIds) && $adminIds !== []) {
            $admin = User::query()->whereIn('id', $adminIds)->orderBy('id')->first();
            if ($admin instanceof User) {
                return $admin;
            }
        }

        try {
            $roleAdmin = User::query()
                ->whereHas('roles', static function ($query): void {
                    $query->whereIn('name', ['super_admin', 'admin', 'Super Admin', 'Admin']);
                })
                ->orderBy('id')
                ->first();

            if ($roleAdmin instanceof User) {
                return $roleAdmin;
            }
        } catch (Throwable) {
            // Fall through to attribute / first user lookup if roles relation is unavailable.
        }

        $firstUser = User::query()->orderBy('id')->first();
        if (! $firstUser instanceof User) {
            $this->error('Không tìm thấy user nào trong bảng users để chạy kiểm thử Power BI.');

            return null;
        }

        return $firstUser;
    }
}
