<?php

namespace App\Services;

use App\Models\Cost;
use App\Models\Setting;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class OperatingCostCategoryService
{
    public const SETTING_KEY = 'operating_cost_categories';

    private const FALLBACK_COLOR = '#6B7280';

    /**
     * Danh mục mặc định khi chưa cấu hình trong bảng settings.
     *
     * @return array<int, array{key: string, label: string, color: string, active: bool, sort_order: int}>
     */
    public function defaultCategories(): array
    {
        return [
            [
                'key' => 'opex',
                'label' => 'Chi phí vận hành (OPEX)',
                'color' => '#F97316',
                'active' => true,
                'sort_order' => 1,
            ],
            [
                'key' => 'capex',
                'label' => 'Mua tài sản / Thiết bị (CAPEX)',
                'color' => '#10B981',
                'active' => true,
                'sort_order' => 2,
            ],
        ];
    }

    /**
     * Lấy toàn bộ danh mục loại chi phí vận hành từ bảng settings (JSON),
     * fallback mặc định nếu chưa cấu hình.
     *
     * @return array<int, array{key: string, label: string, color: string, active: bool, sort_order: int}>
     */
    public function all(): array
    {
        $raw = null;

        try {
            $setting = Setting::where('key', self::SETTING_KEY)->first();
            if ($setting && is_string($setting->value) && trim($setting->value) !== '') {
                $decoded = json_decode($setting->value, true);
                if (is_array($decoded) && count($decoded) > 0) {
                    $raw = $decoded;
                }
            }
        } catch (Throwable $e) {
            // Fallback về danh mục mặc định khi bảng settings chưa sẵn sàng
            $raw = null;
        }

        if (!is_array($raw) || count($raw) === 0) {
            return $this->defaultCategories();
        }

        $normalized = [];
        $seen = [];

        foreach (array_values($raw) as $index => $item) {
            if (!is_array($item)) {
                continue;
            }

            $key = $this->normalizeSlug((string) ($item['key'] ?? ''));
            if ($key === '' || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $label = trim((string) ($item['label'] ?? ''));
            $color = $this->normalizeColor($item['color'] ?? null);

            $normalized[] = [
                'key' => $key,
                'label' => $label !== '' ? $label : strtoupper($key),
                'color' => $color,
                'active' => array_key_exists('active', $item) ? (bool) $item['active'] : true,
                'sort_order' => isset($item['sort_order']) && is_numeric($item['sort_order'])
                    ? (int) $item['sort_order']
                    : ($index + 1),
            ];
        }

        if (count($normalized) === 0) {
            return $this->defaultCategories();
        }

        usort($normalized, static fn (array $a, array $b): int => $a['sort_order'] <=> $b['sort_order']);

        return array_values($normalized);
    }

    /**
     * Lấy danh sách danh mục đang kích hoạt (loại trừ payroll).
     *
     * @return array<int, array{key: string, label: string, color: string, active: bool, sort_order: int}>
     */
    public function active(): array
    {
        $items = array_filter(
            $this->all(),
            static fn (array $item): bool => $item['active'] === true && $item['key'] !== 'payroll'
        );

        usort($items, static fn (array $a, array $b): int => $a['sort_order'] <=> $b['sort_order']);

        return array_values($items);
    }

    /**
     * Danh sách key của các danh mục đang kích hoạt.
     *
     * @return array<int, string>
     */
    public function activeKeys(): array
    {
        return array_values(array_map(
            static fn (array $item): string => $item['key'],
            $this->active()
        ));
    }

    /**
     * Map [key => label], bao gồm cả nhãn lịch sử cho 'payroll'.
     *
     * @return array<string, string>
     */
    public function labelMap(): array
    {
        $map = [];
        foreach ($this->all() as $item) {
            $map[$item['key']] = $item['label'];
        }

        if (!array_key_exists('payroll', $map)) {
            $map['payroll'] = 'Lương thưởng';
        }

        return $map;
    }

    /**
     * Map [key => color], bao gồm cả màu lịch sử cho 'payroll'.
     *
     * @return array<string, string>
     */
    public function colorMap(): array
    {
        $map = [];
        foreach ($this->all() as $item) {
            $map[$item['key']] = $item['color'];
        }

        if (!array_key_exists('payroll', $map)) {
            $map['payroll'] = '#3B82F6';
        }

        return $map;
    }

    /**
     * Lấy nhãn hiển thị cho một expense_category.
     */
    public function labelFor(?string $key): string
    {
        if ($key === null || trim($key) === '') {
            return 'Khác';
        }

        $normalized = strtolower(trim($key));
        $map = $this->labelMap();

        return $map[$normalized] ?? strtoupper($normalized);
    }

    /**
     * Lấy mã màu hiển thị cho một expense_category.
     */
    public function colorFor(?string $key): string
    {
        if ($key === null || trim($key) === '') {
            return self::FALLBACK_COLOR;
        }

        $normalized = strtolower(trim($key));
        $map = $this->colorMap();

        return $map[$normalized] ?? self::FALLBACK_COLOR;
    }

    /**
     * Danh sách các expense_category đã phát sinh trong bảng costs (chi phí công ty).
     *
     * @return array<int, string>
     */
    public function usedKeys(): array
    {
        try {
            return Cost::companyCosts()
                ->whereNotNull('expense_category')
                ->where('expense_category', '!=', '')
                ->distinct()
                ->pluck('expense_category')
                ->map(static fn ($key): string => strtolower(trim((string) $key)))
                ->filter(static fn (string $key): bool => $key !== '')
                ->unique()
                ->values()
                ->all();
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Số lượng chứng từ theo từng expense_category (chi phí công ty).
     *
     * @return array<string, int>
     */
    public function usageCounts(): array
    {
        try {
            $rows = Cost::companyCosts()
                ->whereNotNull('expense_category')
                ->where('expense_category', '!=', '')
                ->selectRaw('expense_category, COUNT(*) as cnt')
                ->groupBy('expense_category')
                ->get();

            $counts = [];
            foreach ($rows as $row) {
                $key = strtolower(trim((string) $row->expense_category));
                if ($key === '') {
                    continue;
                }
                $counts[$key] = ($counts[$key] ?? 0) + (int) $row->cnt;
            }

            return $counts;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Trả danh sách đầy đủ kèm used_count & is_used phục vụ trang Settings.
     *
     * @return array<int, array{key: string, label: string, color: string, active: bool, sort_order: int, used_count: int, is_used: bool}>
     */
    public function allWithUsage(): array
    {
        $counts = $this->usageCounts();

        return array_map(static function (array $item) use ($counts): array {
            $usedCount = $counts[$item['key']] ?? 0;

            return [
                ...$item,
                'used_count' => $usedCount,
                'is_used' => $usedCount > 0,
            ];
        }, $this->all());
    }

    /**
     * Chuẩn hóa và lưu danh mục loại chi phí vận hành vào bảng settings.
     * Chặn xóa cứng các key đang có chứng từ phát sinh (tự động giữ lại với active = false).
     *
     * @param  array<int, array<string, mixed>>  $categories
     * @return array<int, array{key: string, label: string, color: string, active: bool, sort_order: int}>
     *
     * @throws ValidationException
     */
    public function save(array $categories): array
    {
        $existingByKey = [];
        foreach ($this->all() as $existing) {
            $existingByKey[$existing['key']] = $existing;
        }

        $usedKeys = $this->usedKeys();
        $normalized = [];
        $seen = [];

        foreach (array_values($categories) as $index => $item) {
            if (!is_array($item)) {
                continue;
            }

            $label = trim((string) ($item['label'] ?? ''));
            if ($label === '') {
                throw ValidationException::withMessages([
                    "categories.{$index}.label" => ['Tên loại chi phí không được để trống.'],
                ]);
            }

            $rawKey = trim((string) ($item['key'] ?? ''));
            $slugSource = $rawKey !== '' ? $rawKey : Str::slug($label, '_');
            $key = $this->normalizeSlug($slugSource);

            if ($key === '') {
                throw ValidationException::withMessages([
                    "categories.{$index}.key" => ['Mã loại chi phí chỉ được chứa chữ thường, số và dấu gạch dưới (_).'],
                ]);
            }

            if ($key === 'payroll') {
                throw ValidationException::withMessages([
                    "categories.{$index}.key" => ['Không thể sử dụng mã "payroll" trong chi phí vận hành (Lương đã tách sang Nhân sự).'],
                ]);
            }

            if (isset($seen[$key])) {
                throw ValidationException::withMessages([
                    "categories.{$index}.key" => ["Mã loại chi phí '{$key}' bị trùng lặp."],
                ]);
            }

            $seen[$key] = true;

            $normalized[] = [
                'key' => $key,
                'label' => $label,
                'color' => $this->normalizeColor($item['color'] ?? null),
                'active' => array_key_exists('active', $item) ? (bool) $item['active'] : true,
                'sort_order' => isset($item['sort_order']) && is_numeric($item['sort_order'])
                    ? (int) $item['sort_order']
                    : ($index + 1),
            ];
        }

        // Bảo vệ dữ liệu lịch sử: các key đã phát sinh chứng từ không được xóa cứng -> giữ lại với active = false
        $maxSort = count($normalized) > 0
            ? max(array_column($normalized, 'sort_order'))
            : 0;

        foreach ($usedKeys as $usedKey) {
            if ($usedKey === 'payroll' || isset($seen[$usedKey])) {
                continue;
            }

            $preserved = $existingByKey[$usedKey] ?? [
                'key' => $usedKey,
                'label' => $this->labelFor($usedKey),
                'color' => $this->colorFor($usedKey),
                'sort_order' => ++$maxSort,
            ];

            $seen[$usedKey] = true;
            $normalized[] = [
                'key' => $usedKey,
                'label' => $preserved['label'],
                'color' => $this->normalizeColor($preserved['color'] ?? null),
                'active' => false,
                'sort_order' => (int) ($preserved['sort_order'] ?? ++$maxSort),
            ];
        }

        $hasActive = false;
        foreach ($normalized as $item) {
            if ($item['active'] === true) {
                $hasActive = true;
                break;
            }
        }

        if (!$hasActive) {
            throw ValidationException::withMessages([
                'categories' => ['Cần có ít nhất 1 loại chi phí vận hành đang kích hoạt.'],
            ]);
        }

        usort($normalized, static fn (array $a, array $b): int => $a['sort_order'] <=> $b['sort_order']);
        $normalized = array_values($normalized);

        $setting = Setting::firstOrNew(['key' => self::SETTING_KEY]);
        $setting->value = json_encode($normalized, JSON_UNESCAPED_UNICODE);
        $setting->type = 'json';
        $setting->group = 'operations';
        $setting->description = 'Danh mục loại chi phí vận hành công ty';
        $setting->save();

        return $normalized;
    }

    private function normalizeSlug(string $value): string
    {
        $slug = strtolower(trim($value));
        $slug = preg_replace('/[^a-z0-9_]+/', '_', $slug) ?? '';
        $slug = preg_replace('/_+/', '_', $slug) ?? '';

        return trim($slug, '_');
    }

    private function normalizeColor(mixed $color): string
    {
        if (is_string($color)) {
            $trimmed = trim($color);
            if (preg_match('/^#[0-9A-Fa-f]{6}$/', $trimmed) === 1) {
                return strtoupper($trimmed);
            }
        }

        return '#3B82F6';
    }
}
