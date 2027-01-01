<?php

declare(strict_types=1);

namespace App\Services\ZaloBot\Reports;

use App\Constants\Permissions;
use App\Models\Kpi;
use App\Models\Project;
use App\Models\User;
use App\Services\AuthorizationService;
use App\Services\OperatingCostCategoryService;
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
     * Check whether the user has global admin bypass matching AuthorizationService::can().
     */
    public static function isAdminBypass(User $user): bool
    {
        if ((bool) ($user->owner ?? false)) {
            return true;
        }

        if (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) {
            return true;
        }

        if (method_exists($user, 'hasPermission')) {
            return $user->hasPermission(Permissions::PROJECT_MANAGE)
                || $user->hasPermission(Permissions::SETTINGS_MANAGE);
        }

        return false;
    }

    /**
     * Delegate permission check to CRM AuthorizationService (1:1 parity).
     */
    public static function can(User $user, string $permission, Project|int|null $project = null): bool
    {
        /** @var AuthorizationService $authz */
        $authz = app(AuthorizationService::class);

        return $authz->can($user, $permission, $project);
    }

    /**
     * Check whether the user holds at least one of the given permissions (global or project-scoped).
     *
     * @param  array<int, string>  $permissions
     */
    public static function canAny(User $user, array $permissions, Project|int|null $project = null): bool
    {
        if ($permissions === []) {
            return false;
        }

        /** @var AuthorizationService $authz */
        $authz = app(AuthorizationService::class);

        foreach ($permissions as $permission) {
            if ($authz->can($user, $permission, $project)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether the user holds at least one permission globally OR on any visible project.
     *
     * @param  array<int, string>  $permissions
     * @param  array<int, int>|null  $visibleProjectIds
     */
    public static function canAnyOnAnyVisibleProject(User $user, array $permissions, ?array $visibleProjectIds = null): bool
    {
        if (self::canAny($user, $permissions, null)) {
            return true;
        }

        $projectIds = $visibleProjectIds ?? self::getVisibleProjectIds($user, false);
        if ($projectIds === []) {
            return false;
        }

        /** @var AuthorizationService $authz */
        $authz = app(AuthorizationService::class);

        foreach ($projectIds as $pid) {
            foreach ($permissions as $permission) {
                if ($authz->can($user, $permission, $pid)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Filter project IDs to those where the user holds at least one of the given permissions.
     *
     * @param  array<int, int>  $projectIds
     * @param  array<int, string>  $permissions
     * @return array<int, int>
     */
    public static function filterProjectIdsByPermissions(User $user, array $projectIds, array $permissions): array
    {
        if ($projectIds === [] || $permissions === []) {
            return [];
        }

        if (self::isAdminBypass($user)) {
            return array_values(array_map('intval', $projectIds));
        }

        /** @var AuthorizationService $authz */
        $authz = app(AuthorizationService::class);
        $allowed = [];

        foreach ($projectIds as $pid) {
            $intPid = (int) $pid;
            foreach ($permissions as $permission) {
                if ($authz->can($user, $permission, $intPid)) {
                    $allowed[] = $intPid;
                    break;
                }
            }
        }

        return $allowed;
    }

    /**
     * Check whether the user has global company-wide finance visibility (strict CRM parity; never DASHBOARD_VIEW).
     */
    public static function hasGlobalFinanceAccess(User $user): bool
    {
        if (self::isAdminBypass($user)) {
            return true;
        }

        if (method_exists($user, 'hasPermission')) {
            return $user->hasPermission(Permissions::COMPANY_FINANCIAL_VIEW)
                || $user->hasPermission(Permissions::FINANCE_VIEW)
                || $user->hasPermission(Permissions::COMPANY_COST_VIEW);
        }

        return false;
    }

    /**
     * Check whether the user can view company-level operating / overhead costs (`project_id IS NULL`).
     */
    public static function hasCompanyCostAccess(User $user): bool
    {
        if (self::isAdminBypass($user)) {
            return true;
        }

        if (method_exists($user, 'hasPermission')) {
            return $user->hasPermission(Permissions::COMPANY_COST_VIEW)
                || $user->hasPermission(Permissions::COMPANY_FINANCIAL_VIEW);
        }

        return false;
    }

    /**
     * Resolve project IDs visible to the user (respecting BED CRM RBAC; never unlocked by DASHBOARD_VIEW).
     *
     * @return array<int, int>
     */
    public static function getVisibleProjectIds(User $user, bool $excludeCancelled = true): array
    {
        $query = Project::query();

        if ($excludeCancelled) {
            $query->where('status', '!=', 'cancelled');
        }

        $canViewAll = self::isAdminBypass($user) || (
            method_exists($user, 'hasPermission')
            && $user->hasPermission(Permissions::PROJECT_VIEW)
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
     * Strict 1:1 CRM permission matrix for Zalo Power BI presets.
     */
    public static function canAccessBiReport(User $user, string $reportType, Project|int|null $project = null): bool
    {
        $normalized = mb_strtolower(trim($reportType));

        if (self::isAdminBypass($user)) {
            return in_array($normalized, ZaloBiReportDispatcher::SUPPORTED_TYPES, true);
        }

        return match ($normalized) {
            'vanhanh' => self::canAny($user, [
                Permissions::COMPANY_COST_VIEW,
                Permissions::COMPANY_FINANCIAL_VIEW,
                Permissions::OPERATIONS_DASHBOARD_VIEW,
            ]),
            'taichinh' => $project !== null
                ? self::canAny($user, [
                    Permissions::FINANCE_VIEW,
                    Permissions::COST_VIEW,
                    Permissions::REVENUE_VIEW,
                ], $project)
                : self::canAny($user, [
                    Permissions::FINANCE_VIEW,
                    Permissions::COMPANY_FINANCIAL_VIEW,
                    Permissions::REVENUE_VIEW,
                    Permissions::REPORT_FINANCIAL,
                ]),
            'chiphi' => self::hasCompanyCostAccess($user)
                || self::canAnyOnAnyVisibleProject($user, [
                    Permissions::COST_VIEW,
                    Permissions::FINANCE_VIEW,
                ]),
            'dongtien' => self::canAny($user, [
                Permissions::OPERATIONS_DASHBOARD_VIEW,
                Permissions::FINANCE_VIEW,
                Permissions::COMPANY_FINANCIAL_VIEW,
            ]),
            'congno' => self::canAnyOnAnyVisibleProject($user, [
                Permissions::FINANCE_VIEW,
                Permissions::PAYMENT_VIEW,
                Permissions::SUBCONTRACTOR_PAYMENT_VIEW,
                Permissions::SUPPLIER_VIEW,
                Permissions::SUPPLIER_CONTRACT_VIEW,
            ]),
            'duan' => $project !== null
                ? self::can($user, Permissions::PROJECT_VIEW, $project)
                : self::canAnyOnAnyVisibleProject($user, [Permissions::PROJECT_VIEW]),
            'kpi' => self::can($user, Permissions::KPI_VIEW)
                || (
                    (! method_exists($user, 'isCustomer') || ! $user->isCustomer())
                    && $user->getKey() !== null
                    && Kpi::query()->where('user_id', $user->id)->exists()
                ),
            default => false,
        };
    }

    /**
     * Return list of BI preset types allowed for the given user.
     *
     * @return array<int, string>
     */
    public static function allowedBiReportTypes(User $user): array
    {
        $allowed = [];
        foreach (ZaloBiReportDispatcher::SUPPORTED_TYPES as $type) {
            if (self::canAccessBiReport($user, $type)) {
                $allowed[] = $type;
            }
        }

        return $allowed;
    }

    /**
     * Resolve dynamic operating cost category metadata (label & color) from OperatingCostCategoryService
     * with safe defaults when service or key is absent.
     *
     * @return array{key: string, label: string, color: string}
     */
    public static function resolveOperatingCostCategoryMeta(?string $key): array
    {
        $normalizedKey = ($key !== null && trim($key) !== '') ? trim($key) : 'uncategorized';

        $fallbackLabels = [
            'opex' => 'Vận hành (OPEX)',
            'capex' => 'Mua tài sản / Thiết bị (CAPEX)',
            'payroll' => 'Lương (lịch sử)',
            'uncategorized' => 'Chưa phân loại',
        ];
        $fallbackColors = [
            'opex' => '#2563EB',
            'capex' => '#F59E0B',
            'payroll' => '#8B5CF6',
            'uncategorized' => '#64748B',
        ];

        if (class_exists(OperatingCostCategoryService::class)) {
            try {
                /** @var OperatingCostCategoryService $service */
                $service = app(OperatingCostCategoryService::class);
                $label = (string) $service->labelFor($normalizedKey === 'uncategorized' ? null : $normalizedKey);
                $color = (string) $service->colorFor($normalizedKey === 'uncategorized' ? null : $normalizedKey);

                return [
                    'key' => $normalizedKey,
                    'label' => trim($label) !== '' ? trim($label) : ($fallbackLabels[$normalizedKey] ?? ucfirst($normalizedKey)),
                    'color' => trim($color) !== '' ? trim($color) : ($fallbackColors[$normalizedKey] ?? '#0EA5E9'),
                ];
            } catch (\Throwable) {
                // Fall back to static defaults below
            }
        }

        return [
            'key' => $normalizedKey,
            'label' => $fallbackLabels[$normalizedKey] ?? ucfirst($normalizedKey),
            'color' => $fallbackColors[$normalizedKey] ?? '#0EA5E9',
        ];
    }

    /**
     * Summarize the user's effective CRM read/query permission groups (reflecting live CRM role & direct permissions).
     *
     * @return array<int, string>
     */
    public static function summarizeCrmPermissionGroups(User $user): array
    {
        if (self::isAdminBypass($user)) {
            return ['Toàn quyền CRM (Admin/Owner)'];
        }

        $groups = [];
        $matrix = [
            'Dự án' => [Permissions::PROJECT_VIEW],
            'Tài chính DA' => [Permissions::FINANCE_VIEW, Permissions::REVENUE_VIEW, Permissions::REPORT_FINANCIAL],
            'Chi phí DA' => [Permissions::COST_VIEW],
            'CP vận hành CT' => [Permissions::COMPANY_COST_VIEW, Permissions::COMPANY_FINANCIAL_VIEW],
            'Vận hành/Quỹ' => [Permissions::OPERATIONS_DASHBOARD_VIEW],
            'Cổ đông' => [Permissions::SHAREHOLDER_VIEW],
            'Thu KH' => [Permissions::PAYMENT_VIEW],
            'Ngân sách/EVM' => [Permissions::BUDGET_VIEW, Permissions::EVM_VIEW],
            'Thầu phụ' => [Permissions::SUBCONTRACTOR_VIEW, Permissions::SUBCONTRACTOR_PAYMENT_VIEW],
            'NCC/Vật tư' => [Permissions::SUPPLIER_VIEW, Permissions::SUPPLIER_CONTRACT_VIEW, Permissions::MATERIAL_VIEW],
            'Thiết bị/Tài sản' => [Permissions::EQUIPMENT_VIEW, Permissions::COMPANY_ASSET_VIEW],
            'Nhân sự' => [Permissions::HR_EMPLOYEE_VIEW, Permissions::ATTENDANCE_VIEW],
            'Bảng lương' => [Permissions::HR_SALARY_VIEW],
            'KPI' => [Permissions::KPI_VIEW],
            'Nhật ký HT' => [Permissions::SETTINGS_VIEW],
            'Phê duyệt' => [
                Permissions::COST_APPROVE_MANAGEMENT,
                Permissions::COST_APPROVE_ACCOUNTANT,
                Permissions::COMPANY_COST_APPROVE_MANAGEMENT,
                Permissions::COMPANY_COST_APPROVE_ACCOUNTANT,
                Permissions::MATERIAL_APPROVE_MANAGEMENT,
                Permissions::MATERIAL_APPROVE_ACCOUNTANT,
                Permissions::SUBCONTRACTOR_PAYMENT_APPROVE,
                Permissions::ADDITIONAL_COST_APPROVE,
                Permissions::PAYMENT_CONFIRM,
                Permissions::BUDGET_APPROVE,
                Permissions::ACCEPTANCE_APPROVE_LEVEL_1,
                Permissions::ACCEPTANCE_APPROVE_LEVEL_2,
                Permissions::ACCEPTANCE_APPROVE_LEVEL_3,
                Permissions::CHANGE_REQUEST_APPROVE,
            ],
        ];

        $visibleProjectIds = null;
        foreach ($matrix as $label => $perms) {
            if (self::canAny($user, $perms, null)) {
                $groups[] = $label;
                continue;
            }

            if (in_array($label, ['Dự án', 'Tài chính DA', 'Chi phí DA', 'Thu KH', 'Ngân sách/EVM', 'Thầu phụ', 'NCC/Vật tư', 'Thiết bị/Tài sản', 'Phê duyệt'], true)) {
                $visibleProjectIds ??= self::getVisibleProjectIds($user, false);
                if ($visibleProjectIds !== [] && self::canAnyOnAnyVisibleProject($user, $perms, $visibleProjectIds)) {
                    $groups[] = "{$label} (theo DA)";
                }
            }
        }

        if ($groups === []) {
            return ['Chưa được cấp quyền tra cứu phân hệ CRM'];
        }

        return $groups;
    }

    /**
     * Format concise one-line CRM permission summary string for prompts and admin commands.
     */
    public static function formatCrmPermissionSummary(User $user): string
    {
        return implode(', ', self::summarizeCrmPermissionGroups($user));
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
