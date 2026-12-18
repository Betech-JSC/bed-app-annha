<?php

declare(strict_types=1);

namespace App\Services\ZaloBot\Reports;

use App\Constants\Permissions;
use App\Models\Project;
use App\Models\User;
use Carbon\Carbon;

/**
 * Shared formatting, period resolution, delta math, and RBAC helpers
 * for BED CRM Power BI Zalo report builders.
 */
final class BiFormattingHelper
{
    /**
     * Format VND amount into concise Vietnamese notation:
     * e.g. 1,25 tỷ | 450,5 tr | 850 nghìn | 0 đ
     */
    public static function formatVnd(float $amount, bool $withSign = false): string
    {
        if (abs($amount) < 0.5) {
            return '0 đ';
        }

        $sign = $amount < 0 ? '-' : ($withSign ? '+' : '');
        $abs = abs($amount);

        if ($abs >= 1_000_000_000) {
            return $sign . self::trimTrailingZeros(number_format($abs / 1_000_000_000, 2, ',', '.')) . ' tỷ';
        }

        if ($abs >= 1_000_000) {
            return $sign . self::trimTrailingZeros(number_format($abs / 1_000_000, 1, ',', '.')) . ' tr';
        }

        if ($abs >= 1_000) {
            return $sign . number_format($abs / 1_000, 0, ',', '.') . ' nghìn';
        }

        return $sign . number_format($abs, 0, ',', '.') . ' đ';
    }

    /**
     * Format compact VND for table cells (no "đ" suffix on zero).
     */
    public static function formatVndTable(float $amount, bool $withSign = false): string
    {
        if (abs($amount) < 0.5) {
            return '0';
        }

        return self::formatVnd($amount, $withSign);
    }

    /**
     * Format percentage with Vietnamese decimal comma.
     */
    public static function formatPercent(?float $value, bool $withSign = false, int $decimals = 1): string
    {
        if ($value === null || is_nan($value) || is_infinite($value)) {
            return '—';
        }

        $sign = ($withSign && $value > 0) ? '+' : '';
        $formatted = number_format($value, $decimals, ',', '.');

        return $sign . $formatted . '%';
    }

    /**
     * Format plain numeric value cleanly.
     */
    public static function formatNumber(float $value, int $decimals = 1): string
    {
        if (abs($value - round($value)) < 0.001) {
            return number_format($value, 0, ',', '.');
        }

        return self::trimTrailingZeros(number_format($value, $decimals, ',', '.'));
    }

    /**
     * Choose optimal chart scale unit (tỷ / tr / nghìn / đ) so ECharts axes stay crisp.
     *
     * @param  array<int, float|int>  $values
     * @return array{divisor: float, unit: string, precision: int}
     */
    public static function chooseChartUnit(array $values): array
    {
        $maxAbs = 0.0;
        foreach ($values as $val) {
            $abs = abs((float) $val);
            if ($abs > $maxAbs) {
                $maxAbs = $abs;
            }
        }

        if ($maxAbs >= 1_000_000_000) {
            return ['divisor' => 1_000_000_000.0, 'unit' => 'tỷ VNĐ', 'precision' => 2];
        }

        if ($maxAbs >= 1_000_000) {
            return ['divisor' => 1_000_000.0, 'unit' => 'tr VNĐ', 'precision' => 1];
        }

        if ($maxAbs >= 1_000) {
            return ['divisor' => 1_000.0, 'unit' => 'nghìn VNĐ', 'precision' => 0];
        }

        return ['divisor' => 1.0, 'unit' => 'VNĐ', 'precision' => 0];
    }

    /**
     * Scale an array of raw VND numbers using a chosen chart unit.
     *
     * @param  array<int, float|int>  $values
     * @param  array{divisor: float, unit: string, precision: int}  $unitSpec
     * @return array<int, float>
     */
    public static function scaleSeries(array $values, array $unitSpec): array
    {
        $divisor = $unitSpec['divisor'] > 0 ? $unitSpec['divisor'] : 1.0;
        $precision = $unitSpec['precision'];

        return array_map(
            static fn ($v) => round(((float) $v) / $divisor, $precision),
            array_values($values)
        );
    }

    /**
     * Compute safe period-over-period delta & percentage (never divides by zero).
     *
     * @return array{
     *     delta: float,
     *     delta_pct: ?float,
     *     delta_label: string,
     *     pct_label: string,
     *     trend: string
     * }
     */
    public static function computeDelta(float $current, float $previous): array
    {
        $delta = $current - $previous;

        if (abs($delta) < 0.0001) {
            return [
                'delta' => 0.0,
                'delta_pct' => 0.0,
                'delta_label' => '0',
                'pct_label' => '0,0%',
                'trend' => 'neutral',
            ];
        }

        $trend = $delta > 0 ? 'up' : 'down';

        if (abs($previous) < 0.0001) {
            return [
                'delta' => $delta,
                'delta_pct' => null,
                'delta_label' => self::formatVndTable($delta, true),
                'pct_label' => $delta > 0 ? 'Mới' : '-100%',
                'trend' => $trend,
            ];
        }

        $pct = round(($delta / abs($previous)) * 100, 1);

        return [
            'delta' => $delta,
            'delta_pct' => $pct,
            'delta_label' => self::formatVndTable($delta, true),
            'pct_label' => self::formatPercent($pct, true, 1),
            'trend' => $trend,
        ];
    }

    /**
     * Resolve period argument: YYYY-MM, MM/YYYY, quy/quarter/q1..q4, nam/year/YYYY, or default current month.
     *
     * @return array{
     *     mode: string,
     *     start: Carbon,
     *     end: Carbon,
     *     prev_start: Carbon,
     *     prev_end: Carbon,
     *     label: string,
     *     prev_label: string,
     *     comparison_label: string
     * }
     */
    public static function resolvePeriod(?string $periodArg = null): array
    {
        $now = Carbon::now();
        $arg = strtolower(trim((string) $periodArg));

        // 1. YYYY-MM (e.g. 2026-03)
        if (preg_match('/^(\d{4})-(\d{1,2})$/', $arg, $m)) {
            $year = (int) $m[1];
            $month = max(1, min(12, (int) $m[2]));
            $start = Carbon::create($year, $month, 1)->startOfMonth();
            $end = $start->copy()->endOfMonth();
            $prevStart = $start->copy()->subMonth()->startOfMonth();
            $prevEnd = $prevStart->copy()->endOfMonth();

            return [
                'mode' => 'month',
                'start' => $start,
                'end' => $end,
                'prev_start' => $prevStart,
                'prev_end' => $prevEnd,
                'label' => 'T' . $start->format('m/Y'),
                'prev_label' => 'T' . $prevStart->format('m/Y'),
                'comparison_label' => 'T' . $start->format('m/Y') . ' vs T' . $prevStart->format('m/Y'),
            ];
        }

        // 2. MM/YYYY (e.g. 03/2026)
        if (preg_match('/^(\d{1,2})\/(\d{4})$/', $arg, $m)) {
            $month = max(1, min(12, (int) $m[1]));
            $year = (int) $m[2];
            $start = Carbon::create($year, $month, 1)->startOfMonth();
            $end = $start->copy()->endOfMonth();
            $prevStart = $start->copy()->subMonth()->startOfMonth();
            $prevEnd = $prevStart->copy()->endOfMonth();

            return [
                'mode' => 'month',
                'start' => $start,
                'end' => $end,
                'prev_start' => $prevStart,
                'prev_end' => $prevEnd,
                'label' => 'T' . $start->format('m/Y'),
                'prev_label' => 'T' . $prevStart->format('m/Y'),
                'comparison_label' => 'T' . $start->format('m/Y') . ' vs T' . $prevStart->format('m/Y'),
            ];
        }

        // 3. Quarter: quy, quarter, q1..q4
        if (in_array($arg, ['quy', 'quý', 'quarter'], true) || preg_match('/^q([1-4])$/', $arg, $qm)) {
            if (! empty($qm)) {
                $q = (int) $qm[1];
                $start = Carbon::create($now->year, (($q - 1) * 3) + 1, 1)->startOfDay();
                $end = $start->copy()->addMonths(2)->endOfMonth();
            } else {
                $start = $now->copy()->startOfQuarter();
                $end = $now->copy()->endOfQuarter();
            }
            $prevStart = $start->copy()->subQuarter()->startOfQuarter();
            $prevEnd = $prevStart->copy()->endOfQuarter();

            $label = 'Q' . $start->quarter . '/' . $start->year;
            $prevLabel = 'Q' . $prevStart->quarter . '/' . $prevStart->year;

            return [
                'mode' => 'quarter',
                'start' => $start,
                'end' => $end,
                'prev_start' => $prevStart,
                'prev_end' => $prevEnd,
                'label' => $label,
                'prev_label' => $prevLabel,
                'comparison_label' => "{$label} vs {$prevLabel}",
            ];
        }

        // 4. Year: nam, year, YYYY
        if (in_array($arg, ['nam', 'năm', 'year'], true) || preg_match('/^(\d{4})$/', $arg, $ym)) {
            $year = ! empty($ym) ? (int) $ym[1] : $now->year;
            $start = Carbon::create($year, 1, 1)->startOfYear();
            $end = $start->copy()->endOfYear();
            $prevStart = $start->copy()->subYear()->startOfYear();
            $prevEnd = $prevStart->copy()->endOfYear();

            $label = 'Năm ' . $start->year;
            $prevLabel = 'Năm ' . $prevStart->year;

            return [
                'mode' => 'year',
                'start' => $start,
                'end' => $end,
                'prev_start' => $prevStart,
                'prev_end' => $prevEnd,
                'label' => $label,
                'prev_label' => $prevLabel,
                'comparison_label' => "{$label} vs {$prevLabel}",
            ];
        }

        // Default: current month vs previous month (also handles 'thang', 'month', '')
        $start = $now->copy()->startOfMonth();
        $end = $now->copy()->endOfMonth();
        $prevStart = $start->copy()->subMonth()->startOfMonth();
        $prevEnd = $prevStart->copy()->endOfMonth();

        return [
            'mode' => 'month',
            'start' => $start,
            'end' => $end,
            'prev_start' => $prevStart,
            'prev_end' => $prevEnd,
            'label' => 'T' . $start->format('m/Y'),
            'prev_label' => 'T' . $prevStart->format('m/Y'),
            'comparison_label' => 'T' . $start->format('m/Y') . ' vs T' . $prevStart->format('m/Y'),
        ];
    }

    /**
     * Check whether the user has global company-wide finance visibility.
     */
    public static function hasGlobalFinanceAccess(User $user): bool
    {
        if (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) {
            return true;
        }

        if ((bool) ($user->owner ?? false)) {
            return true;
        }

        if (method_exists($user, 'hasPermission')) {
            return $user->hasPermission(Permissions::DASHBOARD_VIEW)
                || $user->hasPermission(Permissions::COMPANY_COST_VIEW)
                || $user->hasPermission(Permissions::PROJECT_MANAGE);
        }

        return false;
    }

    /**
     * Resolve project IDs visible to the user (respecting BED CRM RBAC).
     *
     * @return array<int, int>
     */
    public static function getVisibleProjectIds(User $user, bool $excludeCancelled = true): array
    {
        $query = Project::query();

        if ($excludeCancelled) {
            $query->where('status', '!=', 'cancelled');
        }

        $isGlobalAdmin = (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin())
            || (bool) ($user->owner ?? false);

        $canViewAll = $isGlobalAdmin || (
            method_exists($user, 'hasPermission') && (
                $user->hasPermission(Permissions::PROJECT_MANAGE)
                || $user->hasPermission(Permissions::PROJECT_VIEW)
                || $user->hasPermission(Permissions::DASHBOARD_VIEW)
            )
        );

        if (! $canViewAll) {
            $query->where(function ($q) use ($user) {
                $q->where('customer_id', $user->id)
                    ->orWhere('project_manager_id', $user->id)
                    ->orWhere('supervisor_id', $user->id)
                    ->orWhereHas('personnel', function ($p) use ($user) {
                        $p->where('user_id', $user->id);
                    });
            });
        }

        return $query->pluck('id')->map(static fn ($id) => (int) $id)->all();
    }

    /**
     * Truncate UTF-8 label cleanly for chart axes & tables.
     */
    public static function truncate(string $text, int $maxLength = 24): string
    {
        $clean = trim($text);
        if (mb_strlen($clean) <= $maxLength) {
            return $clean;
        }

        return mb_substr($clean, 0, max(1, $maxLength - 1)) . '…';
    }

    /**
     * Standard footer note with timestamp.
     */
    public static function footerNote(?string $scopeNote = null): string
    {
        $ts = Carbon::now()->format('H:i d/m/Y');
        $base = "BED CRM • An Nhà ERP • Cập nhật {$ts}";

        return $scopeNote ? "{$base} • {$scopeNote}" : $base;
    }

    private static function trimTrailingZeros(string $formatted): string
    {
        if (! str_contains($formatted, ',')) {
            return $formatted;
        }

        return rtrim(rtrim($formatted, '0'), ',');
    }
}
