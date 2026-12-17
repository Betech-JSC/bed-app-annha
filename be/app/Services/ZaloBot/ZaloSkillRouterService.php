<?php

declare(strict_types=1);

namespace App\Services\ZaloBot;

use App\Models\ZaloBotRule;
use Illuminate\Support\Str;

class ZaloSkillRouterService
{
    private const RULES_HEADER = "## QUY TẮC BẮT BUỘC (RULES)\n";

    private const SKILLS_HEADER = "## KỸ NĂNG CHUYÊN BIỆT (SKILLS)\n\n";

    private const SECTION_SEPARATOR = "\n\n---\n";

    /**
     * Select active ZaloBotRule rows relevant to the current request using progressive disclosure
     * and enforce per-rule and total character budgets.
     *
     * @param  array<int, string>  $profileSkillTags
     * @return array{prompt: string, injected_skill_ids: array<int, int>, skipped_count: int}
     */
    public function selectForRequest(
        string $userMessage,
        string $profileName,
        array $profileSkillTags = [],
        ?int $maxChars = null
    ): array {
        $budget = max(0, $maxChars ?? (int) config('zalo_bot.max_skill_prompt_chars', 8000));

        $activeItems = ZaloBotRule::query()
            ->where('is_active', true)
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        if ($activeItems->isEmpty()) {
            return [
                'prompt' => '',
                'injected_skill_ids' => [],
                'skipped_count' => 0,
            ];
        }

        if ($budget === 0) {
            return [
                'prompt' => '',
                'injected_skill_ids' => [],
                'skipped_count' => $activeItems->count(),
            ];
        }

        $normalizedMessage = $this->normalizeText($userMessage);
        $normalizedProfile = $this->normalizeText($profileName);
        $normalizedProfileTags = array_values(array_unique(array_filter(
            array_map(fn (mixed $tag): string => is_scalar($tag) ? $this->normalizeText((string) $tag) : '', $profileSkillTags),
            static fn (string $tag): bool => $tag !== ''
        )));

        /** @var array<int, ZaloBotRule> $alwaysItems */
        $alwaysItems = [];
        /** @var array<int, array{rule: ZaloBotRule, score: int}> $scoredItems */
        $scoredItems = [];
        $skippedCount = 0;

        foreach ($activeItems as $item) {
            $scope = strtolower(trim((string) ($item->scope ?? 'always')));
            $triggers = $this->normalizeList($item->triggers);
            $tags = $this->normalizeList($item->tags);

            $isAlways = ($scope === '' || $scope === 'always') && $triggers === [] && $tags === [];

            if ($isAlways) {
                $alwaysItems[] = $item;

                continue;
            }

            $score = $this->scoreOnDemandItem(
                normalizedMessage: $normalizedMessage,
                normalizedProfile: $normalizedProfile,
                normalizedProfileTags: $normalizedProfileTags,
                triggers: $triggers,
                tags: $tags
            );

            if ($score > 0) {
                $scoredItems[] = [
                    'rule' => $item,
                    'score' => $score,
                ];
            } else {
                $skippedCount++;
            }
        }

        usort($scoredItems, static function (array $a, array $b): int {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }

            $priorityCmp = ((int) $a['rule']->priority) <=> ((int) $b['rule']->priority);
            if ($priorityCmp !== 0) {
                return $priorityCmp;
            }

            return ((int) $a['rule']->id) <=> ((int) $b['rule']->id);
        });

        /** @var array<int, ZaloBotRule> $orderedCandidates */
        $orderedCandidates = array_merge(
            $alwaysItems,
            array_map(static fn (array $entry): ZaloBotRule => $entry['rule'], $scoredItems)
        );

        /** @var array<int, string> $selectedRules */
        $selectedRules = [];
        /** @var array<int, string> $selectedSkills */
        $selectedSkills = [];
        /** @var array<int, int> $injectedIds */
        $injectedIds = [];

        foreach ($orderedCandidates as $candidate) {
            $content = trim((string) $candidate->content);
            if ($content === '') {
                $skippedCount++;

                continue;
            }

            $ruleMaxChars = is_numeric($candidate->max_chars) ? (int) $candidate->max_chars : null;
            if ($ruleMaxChars !== null && $ruleMaxChars > 0) {
                $content = $this->truncateToMaxChars($content, $ruleMaxChars);
            }

            $type = strtolower(trim((string) ($candidate->type ?? 'skill')));
            $candidateRules = $selectedRules;
            $candidateSkills = $selectedSkills;

            if ($type === 'rule') {
                $num = count($candidateRules) + 1;
                $candidateRules[] = "{$num}. {$content}";
            } else {
                $title = trim((string) $candidate->title);
                $candidateSkills[] = $title !== ''
                    ? "### {$title}\n{$content}"
                    : $content;
            }

            $candidatePrompt = $this->renderSections($candidateRules, $candidateSkills);
            if (mb_strlen($candidatePrompt, 'UTF-8') > $budget) {
                $skippedCount++;

                continue;
            }

            $selectedRules = $candidateRules;
            $selectedSkills = $candidateSkills;
            $injectedIds[] = (int) $candidate->id;
        }

        return [
            'prompt' => $this->renderSections($selectedRules, $selectedSkills),
            'injected_skill_ids' => $injectedIds,
            'skipped_count' => $skippedCount,
        ];
    }

    /**
     * @param  array<int, string>  $normalizedProfileTags
     * @param  array<int, string>  $triggers
     * @param  array<int, string>  $tags
     */
    private function scoreOnDemandItem(
        string $normalizedMessage,
        string $normalizedProfile,
        array $normalizedProfileTags,
        array $triggers,
        array $tags
    ): int {
        $score = 0;

        if ($normalizedMessage !== '') {
            foreach ($triggers as $trigger) {
                $normalizedTrigger = $this->normalizeText($trigger);
                if ($normalizedTrigger !== '' && str_contains($normalizedMessage, $normalizedTrigger)) {
                    $score += 3;
                }
            }
        }

        $normalizedItemTags = array_values(array_unique(array_filter(
            array_map(fn (string $tag): string => $this->normalizeText($tag), $tags),
            static fn (string $tag): bool => $tag !== ''
        )));

        if ($normalizedItemTags !== []) {
            if ($normalizedProfile !== '' && in_array($normalizedProfile, $normalizedItemTags, true)) {
                $score += 2;
            }

            foreach ($normalizedProfileTags as $profileTag) {
                if (in_array($profileTag, $normalizedItemTags, true)) {
                    $score += 1;
                }
            }
        }

        return $score;
    }

    /**
     * @param  array<int, string>  $ruleLines
     * @param  array<int, string>  $skillBlocks
     */
    private function renderSections(array $ruleLines, array $skillBlocks): string
    {
        $sections = [];

        if ($ruleLines !== []) {
            $sections[] = self::RULES_HEADER.implode("\n", $ruleLines);
        }

        if ($skillBlocks !== []) {
            $sections[] = self::SKILLS_HEADER.implode("\n\n", $skillBlocks);
        }

        return implode(self::SECTION_SEPARATOR, $sections);
    }

    private function normalizeText(string $text): string
    {
        $lower = mb_strtolower($text, 'UTF-8');
        $ascii = Str::ascii($lower);

        return trim((string) preg_replace('/\s+/u', ' ', $ascii));
    }

    /**
     * @return array<int, string>
     */
    private function normalizeList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $items = [];
        foreach ($raw as $entry) {
            if (! is_scalar($entry)) {
                continue;
            }
            $trimmed = trim((string) $entry);
            if ($trimmed !== '') {
                $items[] = $trimmed;
            }
        }

        return array_values(array_unique($items));
    }

    private function truncateToMaxChars(string $content, int $maxChars): string
    {
        if (mb_strlen($content, 'UTF-8') <= $maxChars) {
            return $content;
        }

        if ($maxChars <= 3) {
            return mb_substr($content, 0, $maxChars, 'UTF-8');
        }

        return rtrim(mb_substr($content, 0, $maxChars - 3, 'UTF-8')).'...';
    }
}
