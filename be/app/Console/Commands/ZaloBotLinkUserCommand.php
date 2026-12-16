<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Models\ZaloLink;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class ZaloBotLinkUserCommand extends Command
{
    protected $signature = 'zalo-bot:link-user
                            {user : User ID or email}
                            {--zalo-id= : Direct Zalo user ID}
                            {--code : Generate a one-time /link code (valid 15 min)}';

    protected $description = 'Liên kết tài khoản ERP với Zalo user trực tiếp hoặc sinh mã /link 1 lần';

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

        $zaloId = trim((string) ($this->option('zalo-id') ?? ''));
        $generateCode = (bool) $this->option('code');

        if ($zaloId === '' && ! $generateCode) {
            $this->error('Vui lòng truyền --zalo-id=<ID> hoặc --code.');

            return self::FAILURE;
        }

        if ($zaloId !== '') {
            // Deactivate any previous link using this zalo_user_id for another user.
            ZaloLink::query()
                ->where('zalo_user_id', $zaloId)
                ->where('user_id', '!=', $user->id)
                ->update(['is_active' => false]);

            ZaloLink::query()->updateOrCreate(
                ['user_id' => $user->id],
                [
                    'zalo_user_id' => $zaloId,
                    'link_code' => null,
                    'link_code_expires_at' => null,
                    'is_active' => true,
                    'linked_at' => now(),
                ]
            );

            $this->info("Đã liên kết trực tiếp user #{$user->id} ({$user->name} - {$user->email}) với Zalo ID: {$zaloId}.");

            return self::SUCCESS;
        }

        $code = strtoupper(Str::random(8));
        $expiresAt = now()->addMinutes(15);

        ZaloLink::query()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'link_code' => $code,
                'link_code_expires_at' => $expiresAt,
                'is_active' => true,
            ]
        );

        $this->info("Đã tạo mã liên kết cho user #{$user->id} ({$user->name} - {$user->email}):");
        $this->line("  Lệnh gửi cho bot trên Zalo: /link {$code}");
        $this->line('  Hiệu lực đến: '.$expiresAt->format('Y-m-d H:i:s').' (15 phút)');

        return self::SUCCESS;
    }
}
