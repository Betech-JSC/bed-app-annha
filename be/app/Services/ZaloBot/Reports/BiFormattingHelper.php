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
     * Format full VND amount in Vietnamese notation (no tr/tỷ abbreviation):
     * e.g. 316.132.335 đ | -74.523.800 đ | 0 đ
     */
    public static function formatVnd(float $amount, bool $withSign = false): string
    {
        if (abs($amount) < 0.5) {
            return '0 đ';
        }

        $sign = $amount < 0 ? '-' : ($withSign ? '+' : '');
        $abs = abs($amount);

        return $sign . number_format(round($abs), 0, ',', '.') . ' đ';
    }

    /**
     * Format full VND for table cells (consistent with formatVnd).
     */
    public static function formatVndTable(float $amount, bool $withSign = false): string
    {
        if (abs($amount) < 0.5) {
            return '0 đ';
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
     * Keep full VND values on charts (divisor = 1, unit = 'VNĐ', suffix = ' đ'),
     * never abbreviating into tr/tỷ.
     *
     * @param  array<int, float|int>  $values
     * @return array{divisor: float, unit: string, suffix: string, precision: int}
     */
    public static function chooseChartUnit(array $values): array
    {
        return ['divisor' => 1.0, 'unit' => 'VNĐ', 'suffix' => ' đ', 'precision' => 0];
    }

    /**
     * Return raw full VND numbers (rounded to integer when divisor is 1).
     *
     * @param  array<int, float|int>  $values
     * @param  array{divisor: float, unit: string, precision: int, suffix?: string}  $unitSpec
     * @return array<int, float>
     */
    public static function scaleSeries(array $values, array $unitSpec): array
    {
        $divisor = ($unitSpec['divisor'] ?? 1.0) > 0 ? (float) $unitSpec['divisor'] : 1.0;
        $precision = (int) ($unitSpec['precision'] ?? 0);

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
     * Preserve full UTF-8 labels (project / supplier / subcontractor / item names).
     * Only guards against abnormally long text (> 120 characters).
     */
    public static function truncate(string $text, int $maxLength = 120): string
    {
        $clean = trim($text);
        $limit = max($maxLength, 120);
        if (mb_strlen($clean) <= $limit) {
            return $clean;
        }

        return mb_substr($clean, 0, $limit - 1) . '…';
    }

    /**
     * Standard footer note with Vietnam timezone (Asia/Ho_Chi_Minh) timestamp.
     */
    public static function footerNote(?string $scopeNote = null): string
    {
        $ts = Carbon::now('Asia/Ho_Chi_Minh')->format('H:i d/m/Y');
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
