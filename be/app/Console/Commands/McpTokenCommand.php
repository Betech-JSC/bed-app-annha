<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Mcp\Support\McpAuthorizer;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Laravel\Sanctum\PersonalAccessToken;

class McpTokenCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'mcp:token
        {user_id : ID của User}
        {--abilities=mcp:read : Danh sách abilities phân cách bằng dấu phẩy (mcp:read,mcp:write,mcp:approve)}
        {--expires= : Thời hạn (vd: 7d, 24h, 60m; mặc định từ config)}
        {--name=mcp-client : Tên token}
        {--revoke-all : Thu hồi toàn bộ MCP token của user}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Phát hành hoặc thu hồi Sanctum token scoped & có thời hạn cho MCP Server';

    public function handle(): int
    {
        $userId = (int) $this->argument('user_id');
        $user = User::find($userId);

        if (! $user instanceof User) {
            $this->error("Không tìm thấy User với ID [{$userId}].");

            return self::FAILURE;
        }

        if ((bool) $this->option('revoke-all')) {
            return $this->revokeAllMcpTokens($user);
        }

        $rawAbilities = (string) $this->option('abilities');
        $abilities = array_values(array_unique(array_filter(
            array_map('trim', explode(',', $rawAbilities)),
            fn (string $v): bool => $v !== ''
        )));

        if ($abilities === []) {
            $this->error('Phải chỉ định ít nhất 1 ability hợp lệ (mcp:read, mcp:write, mcp:approve).');

            return self::FAILURE;
        }

        $invalidAbilities = array_diff($abilities, McpAuthorizer::VALID_ABILITIES);
        if ($invalidAbilities !== []) {
            $this->error('Ability không hợp lệ: ' . implode(', ', $invalidAbilities) . '. Chỉ chấp nhận: ' . implode(', ', McpAuthorizer::VALID_ABILITIES));

            return self::FAILURE;
        }

        $expiresOption = $this->option('expires');
        $expiresAt = $this->parseExpiration(is_string($expiresOption) ? $expiresOption : null);
        if ($expiresAt === null) {
            $this->error('Định dạng --expires không hợp lệ. Ví dụ hợp lệ: 7d, 24h, 60m hoặc số phút nguyên dương.');

            return self::FAILURE;
        }

        $tokenName = trim((string) $this->option('name'));
        if ($tokenName === '') {
            $tokenName = 'mcp-client';
        }

        $newToken = $user->createToken($tokenName, $abilities, $expiresAt);

        $this->info('Đã tạo MCP Sanctum token thành công:');
        $this->line("  User:      #{$user->id} ({$user->email})");
        $this->line("  Name:      {$tokenName}");
        $this->line('  Abilities: ' . implode(', ', $abilities));
        $this->line("  Expires:   {$expiresAt->toIso8601String()}");
        $this->newLine();
        $this->line("  Token:     {$newToken->plainTextToken}");
        $this->newLine();
        $this->warn('CẢNH BÁO BẢO MẬT: Token chỉ hiển thị duy nhất 1 lần này. Tuyệt đối KHÔNG commit vào git hoặc lưu vào .mcp.json.');

        return self::SUCCESS;
    }

    protected function revokeAllMcpTokens(User $user): int
    {
        $tokens = $user->tokens()->get();
        $revoked = 0;

        foreach ($tokens as $token) {
            if (! $token instanceof PersonalAccessToken) {
                continue;
            }

            $abilities = is_array($token->abilities) ? $token->abilities : [];
            $isMcpToken = count(array_intersect($abilities, McpAuthorizer::VALID_ABILITIES)) > 0;

            if ($isMcpToken) {
                $token->delete();
                $revoked++;
            }
        }

        $this->info("Đã thu hồi {$revoked} MCP token của User #{$user->id} ({$user->email}).");

        return self::SUCCESS;
    }

    protected function parseExpiration(?string $expires): ?CarbonInterface
    {
        if ($expires === null || trim($expires) === '') {
            $minutes = max(1, (int) config('mcp.token_expiration_minutes', 10080));

            return now()->addMinutes($minutes);
        }

        $normalized = strtolower(trim($expires));

        if (preg_match('/^(\d+)d$/', $normalized, $matches) === 1) {
            $days = (int) $matches[1];

            return $days > 0 ? now()->addDays($days) : null;
        }

        if (preg_match('/^(\d+)h$/', $normalized, $matches) === 1) {
            $hours = (int) $matches[1];

            return $hours > 0 ? now()->addHours($hours) : null;
        }

        if (preg_match('/^(\d+)m$/', $normalized, $matches) === 1) {
            $minutes = (int) $matches[1];

            return $minutes > 0 ? now()->addMinutes($minutes) : null;
        }

        if (ctype_digit($normalized)) {
            $minutes = (int) $normalized;

            return $minutes > 0 ? now()->addMinutes($minutes) : null;
        }

        return null;
    }
}
