<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ZaloBotRule;
use App\Services\ZaloBot\ZaloBiSkillBlueprint;
use Illuminate\Console\Command;
use Throwable;

class ZaloBotSyncBiSkillCommand extends Command
{
    protected $signature = 'zalo-bot:sync-bi-skill
        {--dry-run : Hiển thị thông tin skill sẽ đồng bộ mà không ghi vào cơ sở dữ liệu}';

    protected $description = 'Đồng bộ (upsert idempotent) kỹ năng Executive BI Visualization & CFO Financial Analysis vào bảng zalo_bot_rules';

    public function handle(): int
    {
        $attrs = ZaloBiSkillBlueprint::attributes();
        $isDryRun = (bool) $this->option('dry-run');
        $charCount = mb_strlen((string) $attrs['content'], 'UTF-8');

        if ($isDryRun) {
            try {
                $existing = ZaloBotRule::query()
                    ->where('type', 'skill')
                    ->where('title', ZaloBiSkillBlueprint::SKILL_TITLE)
                    ->first();
                $action = $existing instanceof ZaloBotRule ? 'update' : 'create';
            } catch (Throwable) {
                $action = 'upsert (chưa kết nối DB)';
            }

            $this->info(sprintf(
                '[DRY-RUN] Sẽ %s skill "%s" (scope=%s, priority=%d, chars=%d, triggers=%d, tags=%d).',
                $action,
                $attrs['title'],
                $attrs['scope'],
                $attrs['priority'],
                $charCount,
                count($attrs['triggers']),
                count($attrs['tags'])
            ));

            return self::SUCCESS;
        }

        $existing = ZaloBotRule::query()
            ->where('type', 'skill')
            ->where('title', ZaloBiSkillBlueprint::SKILL_TITLE)
            ->first();
        $action = $existing instanceof ZaloBotRule ? 'update' : 'create';

        if ($existing instanceof ZaloBotRule) {
            $existing->update($attrs);
            $skill = $existing->fresh();
        } else {
            $skill = ZaloBotRule::query()->create($attrs);
        }

        $this->info(sprintf(
            'Đã đồng bộ skill #%d "%s" (%s, scope=%s, priority=%d, chars=%d).',
            (int) $skill->id,
            (string) $skill->title,
            $action,
            (string) $skill->scope,
            (int) $skill->priority,
            $charCount
        ));

        return self::SUCCESS;
    }
}
