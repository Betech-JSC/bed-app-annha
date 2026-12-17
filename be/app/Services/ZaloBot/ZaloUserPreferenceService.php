<?php

declare(strict_types=1);

namespace App\Services\ZaloBot;

use App\Models\User;
use App\Models\ZaloUserPreference;
use InvalidArgumentException;

class ZaloUserPreferenceService
{
    public const ALLOWED_KEYS = [
        'default_scope',
        'response_style',
        'currency_unit',
        'chart_preference',
        'default_project_id',
        'custom_notes',
        'preferred_model',
    ];

    public const ALLOWED_SCOPES = ['all_projects', 'my_projects'];

    public const ALLOWED_RESPONSE_STYLES = ['concise', 'detailed', 'executive'];

    public const ALLOWED_CURRENCY_UNITS = ['vnd', 'million', 'billion'];

    public const ALLOWED_CHART_PREFERENCES = ['auto', 'image', 'text', 'none'];

    public const MAX_CUSTOM_NOTES = 5;

    public const MAX_NOTE_LENGTH = 160;

    /**
     * @return array<string, mixed>
     */
    public function getForUser(User $user): array
    {
        $record = ZaloUserPreference::query()
            ->where('user_id', $user->id)
            ->first();

        if (! $record instanceof ZaloUserPreference || ! is_array($record->preferences)) {
            return [];
        }

        return $this->sanitizeStoredPreferences($record->preferences);
    }

    /**
     * Validate and merge whitelisted preference keys for a user.
     * Unknown keys are silently ignored; invalid values for whitelisted keys throw InvalidArgumentException.
     *
     * @param  array<string, mixed>  $patch
     * @return array<string, mixed>
     */
    public function updateForUser(User $user, array $patch): array
    {
        $current = $this->getForUser($user);

        foreach ($patch as $key => $value) {
            if (! is_string($key) || ! in_array($key, self::ALLOWED_KEYS, true)) {
                continue;
            }

            if ($value === null || (is_string($value) && trim($value) === '')) {
                unset($current[$key]);

                continue;
            }

            $validated = $this->validateKeyValue($key, $value);
            if ($validated === null || ($key === 'custom_notes' && $validated === [])) {
                unset($current[$key]);
            } else {
                $current[$key] = $validated;
            }
        }

        ZaloUserPreference::query()->updateOrCreate(
            ['user_id' => $user->id],
            ['preferences' => $current]
        );

        return $current;
    }

    /**
     * @return array<string, mixed>
     */
    public function addNote(User $user, string $note): array
    {
        $normalized = $this->normalizeNote($note);
        if ($normalized === '') {
            throw new InvalidArgumentException('Ghi chú không được để trống.');
        }

        $current = $this->getForUser($user);
        /** @var array<int, string> $notes */
        $notes = is_array($current['custom_notes'] ?? null) ? array_values($current['custom_notes']) : [];

        if (in_array($normalized, $notes, true)) {
            return $current;
        }

        if (count($notes) >= self::MAX_CUSTOM_NOTES) {
            throw new InvalidArgumentException(
                'Đã đạt tối đa '.self::MAX_CUSTOM_NOTES.' ghi chú cá nhân. Vui lòng xóa bớt bằng /pref delnote <1..'.self::MAX_CUSTOM_NOTES.'>.'
            );
        }

        $notes[] = $normalized;

        return $this->updateForUser($user, ['custom_notes' => $notes]);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteNote(User $user, int $oneBasedIndex): array
    {
        $current = $this->getForUser($user);
        /** @var array<int, string> $notes */
        $notes = is_array($current['custom_notes'] ?? null) ? array_values($current['custom_notes']) : [];

        $zeroBasedIndex = $oneBasedIndex - 1;
        if ($zeroBasedIndex < 0 || ! array_key_exists($zeroBasedIndex, $notes)) {
            throw new InvalidArgumentException("Không tìm thấy ghi chú số {$oneBasedIndex}.");
        }

        unset($notes[$zeroBasedIndex]);
        $notes = array_values($notes);

        return $this->updateForUser($user, ['custom_notes' => $notes]);
    }

    public function resetForUser(User $user): void
    {
        ZaloUserPreference::query()
            ->where('user_id', $user->id)
            ->delete();
    }

    public function formatForSystemPrompt(User $user): string
    {
        $prefs = $this->getForUser($user);
        if ($prefs === []) {
            return '';
        }

        $lines = ['TÙY CHỌN CÁ NHÂN CỦA NGƯỜI DÙNG:'];

        if (isset($prefs['default_scope']) && is_string($prefs['default_scope'])) {
            $lines[] = '- Phạm vi mặc định: '.$this->describeScope($prefs['default_scope']);
        }

        if (isset($prefs['default_project_id']) && is_int($prefs['default_project_id'])) {
            $lines[] = '- Dự án mặc định: ID '.$prefs['default_project_id'];
        }

        if (isset($prefs['response_style']) && is_string($prefs['response_style'])) {
            $lines[] = '- Phong cách trả lời: '.$this->describeStyle($prefs['response_style']);
        }

        if (isset($prefs['currency_unit']) && is_string($prefs['currency_unit'])) {
            $lines[] = '- Đơn vị tiền tệ ưu tiên: '.$this->describeCurrencyUnit($prefs['currency_unit']);
        }

        if (isset($prefs['chart_preference']) && is_string($prefs['chart_preference'])) {
            $lines[] = '- Ưu tiên biểu đồ: '.$this->describeChartPreference($prefs['chart_preference']);
        }

        /** @var array<int, string> $notes */
        $notes = is_array($prefs['custom_notes'] ?? null) ? $prefs['custom_notes'] : [];
        if ($notes !== []) {
            $lines[] = '- Ghi chú cá nhân:';
            foreach (array_values($notes) as $index => $note) {
                $num = $index + 1;
                $lines[] = "  {$num}. {$note}";
            }
        }

        if (count($lines) === 1) {
            return '';
        }

        return implode("\n", $lines);
    }

    public function formatForDisplay(User $user): string
    {
        $prefs = $this->getForUser($user);

        $scope = isset($prefs['default_scope']) && is_string($prefs['default_scope'])
            ? $this->describeScope($prefs['default_scope'])
            : 'Mặc định (toàn bộ dự án trong quyền)';
        $style = isset($prefs['response_style']) && is_string($prefs['response_style'])
            ? $this->describeStyle($prefs['response_style'])
            : 'Mặc định (concise)';
        $unit = isset($prefs['currency_unit']) && is_string($prefs['currency_unit'])
            ? $this->describeCurrencyUnit($prefs['currency_unit'])
            : 'Mặc định (vnd)';
        $chart = isset($prefs['chart_preference']) && is_string($prefs['chart_preference'])
            ? $this->describeChartPreference($prefs['chart_preference'])
            : 'Mặc định (auto)';
        $project = isset($prefs['default_project_id']) && is_int($prefs['default_project_id'])
            ? '#'.$prefs['default_project_id']
            : 'Chưa đặt';
        $preferredModel = isset($prefs['preferred_model']) && is_string($prefs['preferred_model'])
            ? $prefs['preferred_model']
            : null;
        $modelDisplay = $this->modelSelector()->describeAlias($preferredModel);

        $lines = [
            "⚙️ Tùy chọn cá nhân của {$user->name}:",
            "• Phạm vi (scope): {$scope}",
            "• Phong cách (style): {$style}",
            "• Đơn vị tiền (unit): {$unit}",
            "• Biểu đồ (chart): {$chart}",
            "• Dự án mặc định (project): {$project}",
            "• Model AI (model): {$modelDisplay}",
        ];

        /** @var array<int, string> $notes */
        $notes = is_array($prefs['custom_notes'] ?? null) ? array_values($prefs['custom_notes']) : [];
        if ($notes === []) {
            $lines[] = '• Ghi chú cá nhân: (chưa có)';
        } else {
            $lines[] = '• Ghi chú cá nhân:';
            foreach ($notes as $index => $note) {
                $num = $index + 1;
                $lines[] = "  {$num}. {$note}";
            }
        }

        $lines[] = '';
        $lines[] = 'Cú pháp nhanh: /pref set <unit|style|scope|chart|project> <giá_trị> | /pref note <nội_dung> | /pref delnote <1..5> | /pref reset';

        return implode("\n", $lines);
    }

    private function validateKeyValue(string $key, mixed $value): mixed
    {
        return match ($key) {
            'default_scope' => $this->validateDefaultScope($value),
            'response_style' => $this->validateEnum($key, $value, self::ALLOWED_RESPONSE_STYLES),
            'currency_unit' => $this->validateEnum($key, $value, self::ALLOWED_CURRENCY_UNITS),
            'chart_preference' => $this->validateEnum($key, $value, self::ALLOWED_CHART_PREFERENCES),
            'default_project_id' => $this->validateDefaultProjectId($value),
            'custom_notes' => $this->validateCustomNotes($value),
            'preferred_model' => $this->validatePreferredModel($value),
            default => null,
        };
    }

    private function validateDefaultScope(mixed $value): string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            throw new InvalidArgumentException('default_scope không hợp lệ. Chấp nhận: all_projects, my_projects, hoặc project:<id>.');
        }

        $normalized = strtolower(trim($this->stripControlChars((string) $value)));
        if (in_array($normalized, self::ALLOWED_SCOPES, true) || preg_match('/^project:[1-9]\d*$/', $normalized) === 1) {
            return $normalized;
        }

        throw new InvalidArgumentException('default_scope không hợp lệ. Chấp nhận: all_projects, my_projects, hoặc project:<id>.');
    }

    /**
     * @param  array<int, string>  $allowed
     */
    private function validateEnum(string $key, mixed $value, array $allowed): string
    {
        if (! is_string($value)) {
            throw new InvalidArgumentException("{$key} không hợp lệ. Chấp nhận: ".implode(', ', $allowed).'.');
        }

        $normalized = strtolower(trim($this->stripControlChars($value)));
        if (! in_array($normalized, $allowed, true)) {
            throw new InvalidArgumentException("{$key} không hợp lệ. Chấp nhận: ".implode(', ', $allowed).'.');
        }

        return $normalized;
    }

    private function validateDefaultProjectId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            if ($value <= 0) {
                throw new InvalidArgumentException('default_project_id phải là số nguyên dương (hoặc none/clear để xóa).');
            }

            return $value;
        }

        if (is_string($value)) {
            $cleaned = strtolower(trim($this->stripControlChars($value)));
            if ($cleaned === '' || in_array($cleaned, ['none', 'clear'], true)) {
                return null;
            }

            if (preg_match('/^[1-9]\d*$/', $cleaned) === 1) {
                return (int) $cleaned;
            }
        }

        throw new InvalidArgumentException('default_project_id phải là số nguyên dương (hoặc none/clear để xóa).');
    }

    /**
     * @return array<int, string>
     */
    private function validateCustomNotes(mixed $value): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException('custom_notes phải là danh sách chuỗi.');
        }

        $notes = [];
        foreach ($value as $item) {
            if (! is_string($item) && ! is_numeric($item)) {
                continue;
            }

            $normalized = $this->normalizeNote((string) $item);
            if ($normalized === '' || in_array($normalized, $notes, true)) {
                continue;
            }

            $notes[] = $normalized;
            if (count($notes) >= self::MAX_CUSTOM_NOTES) {
                break;
            }
        }

        return $notes;
    }

    private function validatePreferredModel(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            throw new InvalidArgumentException('preferred_model không hợp lệ. Vui lòng dùng /model để xem danh sách model hỗ trợ.');
        }

        return $this->modelSelector()->normalizeSelection((string) $value);
    }

    private function modelSelector(): ZaloModelSelectorService
    {
        if (app()->bound(ZaloModelSelectorService::class)) {
            return app(ZaloModelSelectorService::class);
        }

        return new ZaloModelSelectorService($this);
    }

    private function normalizeNote(string $note): string
    {
        $sanitized = $this->stripControlChars($note);
        $trimmed = trim(preg_replace('/\s+/u', ' ', $sanitized) ?? $sanitized);
        if ($trimmed === '') {
            return '';
        }

        if (mb_strlen($trimmed, 'UTF-8') > self::MAX_NOTE_LENGTH) {
            return rtrim(mb_substr($trimmed, 0, self::MAX_NOTE_LENGTH, 'UTF-8'));
        }

        return $trimmed;
    }

    private function stripControlChars(string $value): string
    {
        return preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? $value;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function sanitizeStoredPreferences(array $raw): array
    {
        $sanitized = [];

        foreach (self::ALLOWED_KEYS as $key) {
            if (! array_key_exists($key, $raw) || $raw[$key] === null) {
                continue;
            }

            try {
                $validated = $this->validateKeyValue($key, $raw[$key]);
                if ($validated !== null && ! ($key === 'custom_notes' && $validated === [])) {
                    $sanitized[$key] = $validated;
                }
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return $sanitized;
    }

    private function describeScope(string $scope): string
    {
        return match ($scope) {
            'all_projects' => 'Toàn bộ dự án (all_projects)',
            'my_projects' => 'Dự án của tôi (my_projects)',
            default => str_starts_with($scope, 'project:')
                ? 'Dự án #'.substr($scope, 8)." ({$scope})"
                : $scope,
        };
    }

    private function describeStyle(string $style): string
    {
        return match ($style) {
            'concise' => 'Ngắn gọn (concise)',
            'detailed' => 'Chi tiết (detailed)',
            'executive' => 'Điều hành / tóm tắt lãnh đạo (executive)',
            default => $style,
        };
    }

    private function describeCurrencyUnit(string $unit): string
    {
        return match ($unit) {
            'vnd' => 'VNĐ đầy đủ (vnd)',
            'million' => 'Triệu đồng (million)',
            'billion' => 'Tỷ đồng (billion)',
            default => $unit,
        };
    }

    private function describeChartPreference(string $chart): string
    {
        return match ($chart) {
            'auto' => 'Tự động (auto)',
            'image' => 'Ưu tiên ảnh biểu đồ (image)',
            'text' => 'Biểu đồ chữ Unicode (text)',
            'none' => 'Không vẽ biểu đồ (none)',
            default => $chart,
        };
    }
}
