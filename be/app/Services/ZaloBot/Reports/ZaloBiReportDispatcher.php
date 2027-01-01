<?php

declare(strict_types=1);

namespace App\Services\ZaloBot\Reports;

use App\Models\User;
use App\Services\ZaloBot\ZaloBiRendererService;

/**
 * Central dispatcher for Power BI `/bc` Zalo quick commands and AI-agent preset BI reports.
 */
class ZaloBiReportDispatcher
{
    public const SUPPORTED_TYPES = [
        'taichinh',
        'congno',
        'dongtien',
        'duan',
        'kpi',
        'chiphi',
        'vanhanh',
    ];

    private const ALIASES = [
        'tc' => 'taichinh',
        'tai_chinh' => 'taichinh',
        'finance' => 'taichinh',
        'cn' => 'congno',
        'cong_no' => 'congno',
        'debt' => 'congno',
        'dt' => 'dongtien',
        'dong_tien' => 'dongtien',
        'cashflow' => 'dongtien',
        'da' => 'duan',
        'du_an' => 'duan',
        'project' => 'duan',
        'evm' => 'duan',
        'cp' => 'chiphi',
        'chi_phi' => 'chiphi',
        'cost' => 'chiphi',
        'vh' => 'vanhanh',
        'van_hanh' => 'vanhanh',
        'chiphi_vanhanh' => 'vanhanh',
        'chi_phi_van_hanh' => 'vanhanh',
        'cpvh' => 'vanhanh',
        'opex' => 'vanhanh',
        'congty' => 'vanhanh',
        'chi_phi_cong_ty' => 'vanhanh',
    ];

    public function __construct(
        private readonly ZaloBiRendererService $renderer,
        private readonly CompanyFinanceBiReport $companyFinanceReport,
        private readonly CashflowDebtBiReport $cashflowDebtReport,
        private readonly ProjectBudgetEvmBiReport $projectBudgetEvmReport,
        private readonly KpiCostBiReport $kpiCostReport,
        private readonly ?ZaloBiCommentaryService $commentaryService = null
    ) {}

    /**
     * Returns true ONLY if the message invokes `/bc` help or a known deterministic preset
     * (`/bc taichinh`, `/bc duan ...`, etc.). Natural-language sentences prefixed with `/bc`
     * (e.g. `/bc bằng biểu đồ doanh thu tính đến hiện tại`) return false so they pass through
     * to the AI Agent (`zalo_render_bi_dashboard`).
     */
    public function canHandleCommand(string $text): bool
    {
        $trimmed = trim($text);
        if ($trimmed === '' || ! preg_match('/^\/bc(?:\s+.*)?$/iu', $trimmed)) {
            return false;
        }

        $parts = preg_split('/\s+/u', $trimmed) ?: [];
        $sub = isset($parts[1]) ? mb_strtolower(trim($parts[1])) : '';

        if ($sub === '' || in_array($sub, ['help', 'h', '?'], true)) {
            return true;
        }

        return $this->normalizeReportType($sub) !== null;
    }

    /**
     * Parse and execute a `/bc` command for the authenticated user.
     *
     * @return array{
     *     type: 'help'|'dashboard'|'error',
     *     text?: string,
     *     caption?: string,
     *     attachment?: array{type: string, url: string, path: string, caption: string},
     *     spec?: array<string, mixed>
     * }
     */
    public function handleCommand(string $text, User $user): array
    {
        $trimmed = trim($text);
        $parts = preg_split('/\s+/u', $trimmed) ?: [];
        $sub = isset($parts[1]) ? mb_strtolower(trim($parts[1])) : '';
        $arg = isset($parts[2]) ? trim(implode(' ', array_slice($parts, 2))) : null;

        if ($sub === '' || in_array($sub, ['help', 'h', '?'], true)) {
            return [
                'type' => 'help',
                'text' => $this->buildHelpText(),
            ];
        }

        $reportType = $this->normalizeReportType($sub);
        if ($reportType === null) {
            return [
                'type' => 'error',
                'text' => "Không hỗ trợ báo cáo '/bc {$sub}'.\n\n" . $this->buildHelpText(),
            ];
        }

        $params = [];
        if ($arg !== null && $arg !== '') {
            if ($reportType === 'duan') {
                $params['project_code'] = $arg;
            } else {
                $params['period'] = $arg;
            }
        }

        try {
            $result = $this->renderPresetDashboard($reportType, $user, $params);
        } catch (\Throwable $e) {
            return [
                'type' => 'error',
                'text' => 'Không thể tạo báo cáo: ' . $e->getMessage(),
            ];
        }

        if (! empty($result['error'])) {
            return [
                'type' => 'error',
                'text' => (string) $result['error'],
            ];
        }

        return [
            'type' => 'dashboard',
            'caption' => $result['caption'],
            'commentary' => $result['commentary'] ?? '',
            'attachment' => $result['attachment'],
            'spec' => $result['spec'],
        ];
    }

    /**
     * Build the Power BI `$spec` array matching `ZaloBiRendererService::renderDashboard($spec)`.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function buildPresetDashboard(string $reportType, User $user, array $params = []): array
    {
        $normalized = $this->normalizeReportType($reportType);
        if ($normalized === null) {
            throw new \InvalidArgumentException("Loại báo cáo không hợp lệ: {$reportType}");
        }

        // Strict CRM 1:1 RBAC gate (single-project `taichinh`/`duan` validate on resolved project inside report builder).
        $hasTargetProject = trim((string) ($params['project_code'] ?? $params['project_id'] ?? '')) !== '';
        $deferToProjectGate = $hasTargetProject && in_array($normalized, ['taichinh', 'duan'], true);

        if (! $deferToProjectGate && $normalized !== 'kpi' && ! BiFormattingHelper::canAccessBiReport($user, $normalized)) {
            return [
                '_error' => 'Tài khoản CRM của bạn chưa có quyền xem báo cáo này.',
            ];
        }

        if (
            $normalized === 'kpi'
            && ! BiFormattingHelper::isAdminBypass($user)
            && ! BiFormattingHelper::can($user, \App\Constants\Permissions::KPI_VIEW)
            && method_exists($user, 'isCustomer')
            && $user->isCustomer()
        ) {
            return [
                '_error' => 'Tài khoản CRM của bạn chưa có quyền xem báo cáo KPI.',
            ];
        }

        return match ($normalized) {
            'taichinh' => $this->companyFinanceReport->build($user, $params),
            'dongtien' => $this->cashflowDebtReport->buildCashflow($user, $params),
            'congno' => $this->cashflowDebtReport->buildDebt($user, $params),
            'duan' => $this->projectBudgetEvmReport->build($user, $params),
            'kpi' => $this->kpiCostReport->buildKpi($user, $params),
            'chiphi' => $this->kpiCostReport->buildCost($user, $params),
            'vanhanh' => $this->kpiCostReport->buildOperatingCost($user, $params),
        };
    }

    /**
     * Build `$spec` and render it into a PNG dashboard via `ZaloBiRendererService`.
     *
     * @param  array<string, mixed>  $params
     * @return array{
     *     caption: string,
     *     attachment: array{type: string, url: string, path: string, caption: string},
     *     spec: array<string, mixed>,
     *     render: array<string, mixed>,
     *     error?: string
     * }
     */
    public function renderPresetDashboard(string $reportType, User $user, array $params = []): array
    {
        $spec = $this->buildPresetDashboard($reportType, $user, $params);

        if (isset($spec['_error'])) {
            return [
                'caption' => '',
                'attachment' => [
                    'type' => 'photo',
                    'url' => '',
                    'path' => '',
                    'caption' => '',
                ],
                'spec' => $spec,
                'render' => ['success' => false, 'error' => (string) $spec['_error']],
                'error' => (string) $spec['_error'],
            ];
        }

        $render = $this->renderer->renderDashboard($spec);

        if (empty($render['success'])) {
            $errMsg = (string) ($render['error'] ?? 'Lỗi kết xuất hình ảnh dashboard.');

            return [
                'caption' => '',
                'attachment' => [
                    'type' => 'photo',
                    'url' => '',
                    'path' => '',
                    'caption' => '',
                ],
                'spec' => $spec,
                'render' => $render,
                'error' => $errMsg,
            ];
        }

        $specCaption = trim((string) ($spec['caption'] ?? ''));
        $caption = $specCaption !== '' ? $specCaption : trim((string) ($render['caption'] ?? ''));
        if ($caption === '') {
            $title = (string) ($spec['title'] ?? 'Báo cáo BED CRM');
            $periodLabel = trim((string) ($spec['period_label'] ?? ''));
            $caption = $periodLabel !== '' ? "{$title} — {$periodLabel}" : $title;
        }

        $commentary = $this->commentaryService()->buildForSpec($reportType, $spec);

        return [
            'caption' => $caption,
            'commentary' => $commentary,
            'attachment' => [
                'type' => 'photo',
                'url' => (string) ($render['url'] ?? ''),
                'path' => (string) ($render['path'] ?? ''),
                'caption' => $caption,
                'commentary' => $commentary,
            ],
            'spec' => $spec,
            'render' => $render,
        ];
    }

    private function commentaryService(): ZaloBiCommentaryService
    {
        return $this->commentaryService ?? app(ZaloBiCommentaryService::class);
    }

    private function normalizeReportType(string $type): ?string
    {
        $key = mb_strtolower(trim($type));
        if (in_array($key, self::SUPPORTED_TYPES, true)) {
            return $key;
        }

        return self::ALIASES[$key] ?? null;
    }

    private function buildHelpText(): string
    {
        return implode("\n", [
            '📊 Danh sách lệnh Báo cáo Power BI (/bc):',
            '• /bc taichinh [YYYY-MM | quy | nam] — Doanh thu, Chi phí, Lợi nhuận',
            '• /bc vanhanh [YYYY-MM | quy | nam] — Chi phí vận hành công ty (OPEX, CAPEX, văn phòng)',
            '• /bc congno — Công nợ Phải thu KH & Phải trả Thầu phụ/NCC',
            '• /bc dongtien [thang | YYYY-MM] — Thu/Chi, Tồn quỹ & Xu hướng 6 tháng',
            '• /bc duan [mã_dự_án] — Tổng quan dự án hoặc Dự toán/EVM chi tiết',
            '• /bc kpi — Mục tiêu vs Thực đạt KPI',
            '• /bc chiphi [YYYY-MM | quy | nam] — Cơ cấu & Biến động Chi phí theo nhóm',
        ]);
    }
}
