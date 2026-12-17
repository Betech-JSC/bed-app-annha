<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ZaloBotRule;
use App\Services\ZaloBot\ZaloSkillImporterService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Sync repo-managed Zalo bot skills (resources/zalo-bot/skills/<name>/SKILL.md) into zalo_bot_rules.
 *
 * Reads local files only (no network). Each folder becomes one `skill` row, matched by source_url,
 * so running it again updates the same rows instead of creating duplicates.
 */
class ZaloBotSyncSkillsCommand extends Command
{
    /** Same content limit as GitHub skill import. */
    public const MAX_CHARS = 15000;

    protected $signature = 'zalo-bot:skills-sync
                            {--path= : Thư mục chứa các skill (mặc định config zalo_bot.skills_path)}
                            {--dry-run : Chỉ in ra sẽ tạo/cập nhật gì, không ghi vào DB}';

    protected $description = 'Nạp các skill An Nhà trong repo (resources/zalo-bot/skills) vào bảng quy tắc/skill của Zalo Bot';

    public function handle(ZaloSkillImporterService $importer): int
    {
        $path = rtrim((string) ($this->option('path') ?: config('zalo_bot.skills_path', resource_path('zalo-bot/skills'))), '/');
        $dryRun = (bool) $this->option('dry-run');
        $sourceBase = rtrim((string) config('zalo_bot.skills_source_base', ''), '/');

        if (! is_dir($path)) {
            $this->error("Không tìm thấy thư mục skill: {$path}");

            return self::FAILURE;
        }

        $files = glob($path.'/*/SKILL.md') ?: [];
        sort($files);

        if ($files === []) {
            $this->warn("Không có file SKILL.md nào trong {$path}.");

            return self::SUCCESS;
        }

        $rows = [];
        $hasError = false;

        foreach ($files as $file) {
            $folder = basename(dirname($file));
            $raw = trim((string) file_get_contents($file));

            if ($raw === '') {
                $rows[] = [$folder, 'lỗi', 'file trống'];
                $hasError = true;

                continue;
            }

            if (mb_strlen($raw, 'UTF-8') > self::MAX_CHARS) {
                $rows[] = [$folder, 'lỗi', 'vượt '.self::MAX_CHARS.' ký tự'];
                $hasError = true;

                continue;
            }

            $frontmatter = $importer->parseFrontmatter($raw);
            $body = self::stripFrontmatter($raw);
            $title = $frontmatter['name'] ?? $folder;
            $sourceUrl = $sourceBase !== ''
                ? "{$sourceBase}/{$folder}/SKILL.md"
                : "repo://resources/zalo-bot/skills/{$folder}/SKILL.md";

            $existing = ZaloBotRule::query()
                ->where('type', 'skill')
                ->where('source_url', $sourceUrl)
                ->first();

            $action = $existing instanceof ZaloBotRule ? 'cập nhật' : 'tạo mới';
            $detail = sprintf(
                '%s, %d ký tự%s',
                $frontmatter['scope'],
                mb_strlen($body, 'UTF-8'),
                $frontmatter['triggers'] ? ', '.count($frontmatter['triggers']).' từ khoá' : ''
            );

            if (! $dryRun) {
                $rule = $importer->persistImportedRule([
                    'title' => $title,
                    'content' => $body,
                    'source_url' => $sourceUrl,
                    'scope' => $frontmatter['scope'],
                    'triggers' => $frontmatter['triggers'],
                    'tags' => $frontmatter['tags'],
                    'max_chars' => $frontmatter['max_chars'],
                ], null, $existing);

                $detail = "#{$rule->id} ".$detail;
            }

            $rows[] = [$folder, $dryRun ? "sẽ {$action}" : "đã {$action}", $detail];
        }

        $this->table(['Skill', 'Kết quả', 'Chi tiết'], $rows);

        if ($dryRun) {
            $this->info('Chạy thử (--dry-run): chưa ghi gì vào DB.');
        }

        return $hasError ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Remove a leading YAML frontmatter block; the router injects only the body into the prompt.
     */
    public static function stripFrontmatter(string $content): string
    {
        $stripped = preg_replace('/\A---\r?\n.*?\r?\n---(?:\r?\n|\z)/s', '', $content, 1);

        return Str::of((string) $stripped)->trim()->toString();
    }
}
