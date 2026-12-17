<?php

declare(strict_types=1);

namespace App\Services\ZaloBot;

use App\Models\User;
use App\Services\ZaloBot\DTO\AgentProfile;
use InvalidArgumentException;
use Throwable;

class ZaloModelSelectorService
{
    public const ALIAS_AUTO = 'auto';

    public function __construct(
        private readonly ?ZaloUserPreferenceService $userPreferenceService = null
    ) {
    }

    /**
     * Ordered list of selectable AI models from config (with safe defaults).
     *
     * @return array<int, array{alias: string, id: ?string, label: string, description: string}>
     */
    public function availableModels(): array
    {
        $configured = config('zalo_bot.available_models');
        $rawMap = (is_array($configured) && $configured !== [])
            ? $configured
            : $this->defaultAvailableModelsMap();

        $models = [];

        foreach ($rawMap as $alias => $meta) {
            if (! is_string($alias) || ! is_array($meta)) {
                continue;
            }

            $canonicalAlias = strtolower(trim($alias));
            if ($canonicalAlias === '') {
                continue;
            }

            $rawId = $meta['id'] ?? null;
            $id = null;
            if ($canonicalAlias !== self::ALIAS_AUTO && is_string($rawId) && trim($rawId) !== '') {
                $id = trim($rawId);
            }

            if ($canonicalAlias !== self::ALIAS_AUTO && $id === null) {
                continue;
            }

            $label = is_string($meta['label'] ?? null) && trim($meta['label']) !== ''
                ? trim($meta['label'])
                : ($canonicalAlias === self::ALIAS_AUTO ? 'Tự động (Auto)' : (string) $id);

            $description = is_string($meta['description'] ?? null)
                ? trim($meta['description'])
                : '';

            $models[] = [
                'alias' => $canonicalAlias,
                'id' => $id,
                'label' => $label,
                'description' => $description,
            ];
        }

        if ($models === []) {
            return $this->availableModelsFromMap($this->defaultAvailableModelsMap());
        }

        return $models;
    }

    /**
     * Validate and normalize user selection to canonical alias, or null for auto/reset/default.
     *
     * @throws InvalidArgumentException
     */
    public function normalizeSelection(string $input): ?string
    {
        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $input) ?? $input;
        $normalized = strtolower(trim($cleaned));

        if ($normalized === '') {
            throw new InvalidArgumentException($this->invalidSelectionMessage());
        }

        if (in_array($normalized, [self::ALIAS_AUTO, 'reset', 'default'], true)) {
            return null;
        }

        $models = $this->availableModels();

        // 1-based numeric index
        if (preg_match('/^[1-9]\d*$/', $normalized) === 1) {
            $index = ((int) $normalized) - 1;
            if (array_key_exists($index, $models)) {
                $entry = $models[$index];

                return $entry['alias'] === self::ALIAS_AUTO ? null : $entry['alias'];
            }

            throw new InvalidArgumentException($this->invalidSelectionMessage());
        }

        // Exact alias or exact allowlisted model ID
        foreach ($models as $entry) {
            if ($entry['alias'] === $normalized) {
                return $entry['alias'] === self::ALIAS_AUTO ? null : $entry['alias'];
            }

            if ($entry['id'] !== null && strtolower($entry['id']) === $normalized) {
                return $entry['alias'];
            }
        }

        throw new InvalidArgumentException($this->invalidSelectionMessage());
    }

    /**
     * Resolve the effective Anthropic model for a user turn.
     *
     * @return array{model: string, alias: string, label: string, source: 'user_preference'|'intent_profile'|'default'}
     */
    public function resolveEffectiveModel(User $user, AgentProfile $profile): array
    {
        if ((bool) config('zalo_bot.model_selection_enabled', true)) {
            $preferredAlias = $this->getUserPreferredAlias($user);

            if ($preferredAlias !== null) {
                $entry = $this->findByAlias($preferredAlias);
                if ($entry !== null && $entry['id'] !== null) {
                    return [
                        'model' => $entry['id'],
                        'alias' => $entry['alias'],
                        'label' => $entry['label'],
                        'source' => 'user_preference',
                    ];
                }
            }
        }

        $modelId = trim($profile->model);
        if ($modelId === '') {
            $configuredDefault = config('zalo_bot.anthropic_model', 'claude-sonnet-4-5');
            $modelId = is_string($configuredDefault) && trim($configuredDefault) !== ''
                ? trim($configuredDefault)
                : 'claude-sonnet-4-5';
        }

        $matched = $this->findByModelId($modelId);
        $source = (bool) config('zalo_bot.intent_routing_enabled', true)
            ? 'intent_profile'
            : 'default';

        return [
            'model' => $modelId,
            'alias' => $matched !== null ? $matched['alias'] : $modelId,
            'label' => $matched !== null ? $matched['label'] : $modelId,
            'source' => $source,
        ];
    }

    /**
     * Render a clean Vietnamese Zalo menu for /model command.
     */
    public function formatMenuForUser(User $user): string
    {
        $models = $this->availableModels();
        $activeAlias = $this->getUserPreferredAlias($user) ?? self::ALIAS_AUTO;
        $activeDescription = $this->describeAlias($activeAlias === self::ALIAS_AUTO ? null : $activeAlias);

        $lines = [
            "🤖 Chọn model AI cho {$user->name}:",
            "• Đang dùng: {$activeDescription}",
            '',
            'Danh sách model hỗ trợ:',
        ];

        foreach ($models as $index => $entry) {
            $num = $index + 1;
            $marker = $entry['alias'] === $activeAlias ? ' ✓' : '';
            $lines[] = "{$num}. {$entry['alias']} — {$entry['label']}{$marker}";
            if ($entry['description'] !== '') {
                $lines[] = "   {$entry['description']}";
            }
        }

        $lines[] = '';
        $lines[] = 'Cú pháp nhanh: /model 2 | /model sonnet | /model auto';

        return implode("\n", $lines);
    }

    /**
     * Human-readable Vietnamese description for a stored preferred_model alias (or null for auto).
     */
    public function describeAlias(?string $alias): string
    {
        if ($alias === null || trim($alias) === '' || strtolower(trim($alias)) === self::ALIAS_AUTO) {
            $autoEntry = $this->findByAlias(self::ALIAS_AUTO);

            return $autoEntry !== null ? $autoEntry['label'] : 'Tự động (Auto)';
        }

        $entry = $this->findByAlias(strtolower(trim($alias)));
        if ($entry !== null) {
            return "{$entry['label']} ({$entry['alias']})";
        }

        return $alias;
    }

    private function getUserPreferredAlias(User $user): ?string
    {
        if ($this->userPreferenceService === null && $user->getKey() === null) {
            return null;
        }

        try {
            $prefs = $this->userPreferenceService()->getForUser($user);
            $preferred = $prefs['preferred_model'] ?? null;

            if (is_string($preferred) && trim($preferred) !== '') {
                return strtolower(trim($preferred));
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * @return array{alias: string, id: ?string, label: string, description: string}|null
     */
    private function findByAlias(string $alias): ?array
    {
        foreach ($this->availableModels() as $entry) {
            if ($entry['alias'] === $alias) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * @return array{alias: string, id: ?string, label: string, description: string}|null
     */
    private function findByModelId(string $modelId): ?array
    {
        $needle = strtolower(trim($modelId));

        foreach ($this->availableModels() as $entry) {
            if ($entry['id'] !== null && strtolower($entry['id']) === $needle) {
                return $entry;
            }
        }

        return null;
    }

    private function invalidSelectionMessage(): string
    {
        $options = [];
        foreach ($this->availableModels() as $index => $entry) {
            $num = $index + 1;
            $options[] = "{$num} ({$entry['alias']})";
        }

        return 'Model không hợp lệ. Vui lòng chọn một trong các tùy chọn: '.implode(', ', $options).'.';
    }

    /**
     * @return array<string, array{id: ?string, label: string, description: string}>
     */
    private function defaultAvailableModelsMap(): array
    {
        $defaultModel = config('zalo_bot.anthropic_model', 'claude-sonnet-4-5');
        $defaultModelStr = is_string($defaultModel) && trim($defaultModel) !== ''
            ? trim($defaultModel)
            : 'claude-sonnet-4-5';

        $fast = config('zalo_bot.models.fast', 'claude-haiku-4-5');
        $fastStr = is_string($fast) && trim($fast) !== '' ? trim($fast) : 'claude-haiku-4-5';

        $reasoning = config('zalo_bot.models.reasoning', $defaultModelStr);
        $reasoningStr = is_string($reasoning) && trim($reasoning) !== '' ? trim($reasoning) : $defaultModelStr;

        $premium = config('zalo_bot.models.premium', 'claude-opus-4-1');
        $premiumStr = is_string($premium) && trim($premium) !== '' ? trim($premium) : 'claude-opus-4-1';

        return [
            self::ALIAS_AUTO => [
                'id' => null,
                'label' => 'Tự động (Auto)',
                'description' => 'Tự động chọn model nhanh cho tra cứu và model mạnh cho phân tích/báo cáo',
            ],
            'haiku' => [
                'id' => $fastStr,
                'label' => 'Claude Haiku 4.5 (Nhanh)',
                'description' => 'Phản hồi nhanh nhất, tiết kiệm, phù hợp tra cứu số liệu ngắn',
            ],
            'sonnet' => [
                'id' => $reasoningStr,
                'label' => 'Claude Sonnet 4.5 (Cân bằng)',
                'description' => 'Phân tích báo cáo, tổng hợp doanh thu & biểu đồ chuẩn xác',
            ],
            'opus' => [
                'id' => $premiumStr,
                'label' => 'Claude Opus 4.1 (Chuyên sâu)',
                'description' => 'Suy luận phức tạp, đối chiếu sâu nhiều dự án',
            ],
        ];
    }

    /**
     * @param  array<string, array{id: ?string, label: string, description: string}>  $map
     * @return array<int, array{alias: string, id: ?string, label: string, description: string}>
     */
    private function availableModelsFromMap(array $map): array
    {
        $result = [];
        foreach ($map as $alias => $meta) {
            $result[] = [
                'alias' => $alias,
                'id' => $meta['id'],
                'label' => $meta['label'],
                'description' => $meta['description'],
            ];
        }

        return $result;
    }

    private function userPreferenceService(): ZaloUserPreferenceService
    {
        return $this->userPreferenceService ?? app(ZaloUserPreferenceService::class);
    }
}
