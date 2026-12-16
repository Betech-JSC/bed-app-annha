<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\TelegramLink;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class TelegramLinkUserCommand extends Command
{
    protected $signature = 'telegram:link-user
                            {user : User ID or email}
                            {--telegram-id= : Direct Telegram user ID}
                            {--code : Generate a one-time /link code (valid 15 min)}';

    protected $description = 'Liên kết tài khoản ERP với Telegram user trực tiếp hoặc sinh mã /link 1 lần';

    public function handle(): int
    {
        $identifier = trim((string) $this->argument('user'));

        /** @var User|null $user */
        $user = is_numeric($identifier)
            ? User::query()->find((int) $identifier)
            : User::query()->where('email', $identifier)->first();

        if (! $user instanceof User) {
            $this->error("Không tìm thấy người dùng với ID/email: {$identifier}");

            return self::FAILURE;
        }

        $telegramId = trim((string) ($this->option('telegram-id') ?? ''));
        $generateCode = (bool) $this->option('code');

        if ($telegramId === '' && ! $generateCode) {
            $this->error('Vui lòng truyền --telegram-id=<ID> hoặc --code.');

            return self::FAILURE;
        }

        if ($telegramId !== '') {
            // Deactivate any previous link using this telegram_user_id for another user.
            TelegramLink::query()
                ->where('telegram_user_id', $telegramId)
                ->where('user_id', '!=', $user->id)
                ->update(['is_active' => false]);

            TelegramLink::query()->updateOrCreate(
                ['user_id' => $user->id],
                [
                    'telegram_user_id' => $telegramId,
                    'link_code' => null,
                    'link_code_expires_at' => null,
                    'is_active' => true,
                    'linked_at' => now(),
                ]
            );

            $this->info("Đã liên kết trực tiếp user #{$user->id} ({$user->name} - {$user->email}) với Telegram ID: {$telegramId}.");

            return self::SUCCESS;
        }

        $code = strtoupper(Str::random(8));
        $expiresAt = now()->addMinutes(15);

        TelegramLink::query()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'link_code' => $code,
                'link_code_expires_at' => $expiresAt,
                'is_active' => true,
            ]
        );

        $this->info("Đã tạo mã liên kết cho user #{$user->id} ({$user->name} - {$user->email}):");
        $this->line("  Lệnh gửi cho bot: /link {$code}");
        $this->line('  Hiệu lực đến: '.$expiresAt->format('Y-m-d H:i:s').' (15 phút)');

        return self::SUCCESS;
    }
}
