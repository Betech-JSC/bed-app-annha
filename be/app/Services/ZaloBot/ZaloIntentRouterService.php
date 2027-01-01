<?php

declare(strict_types=1);

namespace App\Services\ZaloBot;

use App\Services\ZaloBot\DTO\AgentProfile;
use Illuminate\Support\Str;

class ZaloIntentRouterService
{
    public const PROFILE_APPROVAL_ACTION = 'approval_action';

    public const PROFILE_REPORT_ANALYTICS = 'report_analytics';

    public const PROFILE_QUICK_LOOKUP = 'quick_lookup';

    public const PROFILE_GENERAL = 'general';

    private const REPORT_FAST_ACK_MESSAGE = '📊 Đang tổng hợp dữ liệu và tạo báo cáo Power BI, vui lòng đợi trong giây lát...';

    /**
     * Read context + write/approval tools (all verified against ErpMcpServer & ZaloMcpToolBridgeService).
     *
     * @var array<int, string>
     */
    private const APPROVAL_ACTION_TOOLS = [
        // Read context tools
        'mcp_whoami',
        'projects_list',
        'projects_get',
        'approval_queue_list',
        'finance_summary_get',
        'finance_ledger_inspect',
        'material_catalog_search',
        'warehouse_inventory_inspect',
        'supplier_contract_inspect',
        'subcontractor_inspect',
        'equipment_inspect',
        'project_execution_inspect',
        // Write & approval tools (guarded by dry_run + ZaloPendingAction)
        'project_create_draft',
        'project_update',
        'wbs_task_upsert',
        'wbs_task_delete',
        'construction_log_create',
        'defect_upsert',
        'project_risk_upsert',
        'monthly_plan_upsert',
        'cost_draft_upsert',
        'cost_draft_delete',
        'budget_draft_upsert',
        'additional_cost_draft_upsert',
        'project_payment_draft_upsert',
        'material_bill_draft_upsert',
        'material_transaction_draft',
        'supplier_upsert',
        'subcontractor_payment_draft',
        'equipment_allocation_draft',
        'approval_submit',
        'approval_transition',
        'acceptance_action',
        'change_request_upsert',
        'change_request_transition',
        'attachment_link_existing',
        // Virtual preference tool
        ZaloMcpToolBridgeService::VIRTUAL_TOOL_SAVE_PREFERENCE,
    ];

    /**
     * Read reporting + chart + preference tools (all verified against ErpMcpServer & ZaloMcpToolBridgeService).
     *
     * @var array<int, string>
     */
    private const REPORT_ANALYTICS_TOOLS = [
        'mcp_whoami',
        'company_overview_report',
        'finance_all_projects_summary',
        'finance_summary_get',
        'finance_ledger_inspect',
        'operations_cashflow_inspect',
        'projects_list',
        'projects_get',
        'project_execution_inspect',
        'approval_queue_list',
        'material_catalog_search',
        'warehouse_inventory_inspect',
        'supplier_contract_inspect',
        'subcontractor_inspect',
        'equipment_inspect',
        'hr_attendance_inspect',
        'hr_kpi_inspect',
        'hr_directory_payroll_inspect',
        'activity_log_query',
        ZaloMcpToolBridgeService::VIRTUAL_TOOL_RENDER_BI_DASHBOARD,
        ZaloMcpToolBridgeService::VIRTUAL_TOOL_RENDER_CHART,
        ZaloMcpToolBridgeService::VIRTUAL_TOOL_SAVE_PREFERENCE,
    ];

    /**
     * At most 10 verified read-only/utility tools for fast lookup turns.
     *
     * @var array<int, string>
     */
    private const QUICK_LOOKUP_TOOLS = [
        'projects_list',
        'projects_get',
        'finance_summary_get',
        'approval_queue_list',
        'material_catalog_search',
        'warehouse_inventory_inspect',
        'supplier_contract_inspect',
        'equipment_inspect',
        'hr_attendance_inspect',
        ZaloMcpToolBridgeService::VIRTUAL_TOOL_SAVE_PREFERENCE,
    ];

    /**
     * @var array<int, string>
     */
    private const APPROVAL_STRONG_PHRASES = [
        'phe duyet',
        'duyet phieu',
        'duyet don',
        'duyet chi',
        'duyet de xuat',
        'duyet nghiem thu',
        'duyet thanh toan',
        'duyet ngan sach',
        'duyet hop dong',
        'ky duyet',
        'gui duyet',
        'trinh duyet',
        'tu choi',
        'tao chi phi',
        'tao phieu',
        'tao du an',
        'tao cong viec',
        'tao nhat ky',
        'tao rui ro',
        'tao ke hoach',
        'tao de xuat',
        'lap chi phi',
        'lap phieu',
        'lap de xuat',
        'them chi phi',
        'them cong viec',
        'them nhat ky',
        'cap nhat tien do',
        'cap nhat du an',
        'cap nhat cong viec',
        'xoa chi phi',
        'xoa cong viec',
        'xac nhan nghiem thu',
        'approve',
        'reject',
        'confirm',
        'create cost',
        'create draft',
        'update progress',
        'submit approval',
        'delete cost',
    ];

    /**
     * @var array<int, string>
     */
    private const REPORT_ANALYTICS_PHRASES = [
        'bao cao',
        'bieu do',
        'do thi',
        'tong quan',
        'doanh thu',
        'loi nhuan',
        'so sanh',
        'phan tich',
        'thong ke',
        'cong no',
        'ngan sach',
        'evm',
        'kpi',
        'chi phi',
        'power bi',
        've bieu do',
        've do thi',
        've dashboard',
        've bao cao',
        've chart',
        'ngan sach toan cong ty',
        'toan cong ty',
        'tong hop',
        'hieu qua tai chinh',
        'dong tien',
        'thu chi',
        'ty suat',
        'xu huong',
        'nha thau phu',
        'thau phu',
        'tien mat',
        'quy tien',
        'so quy',
        'co dong',
        'chi phi cong ty',
        'chi phi van hanh',
        'chi phi van phong',
        'van hanh',
        'opex',
        'capex',
        'so chi phi',
        'chi phi phat sinh',
        'hoa don',
        'bang luong',
        'luong',
        'nhan su',
        'nhan vien',
        'khach hang',
        'phong ban',
        'nhat ky thi cong',
        'wbs',
        'rui ro',
        'loi thi cong',
        'defect',
        'chart',
        'graph',
        'overview',
        'summary',
        'report',
        'analytics',
        'revenue',
        'profit',
        'compare',
        'comparison',
        'dashboard',
        'cashflow',
        'budget',
        'debt',
        'cost',
    ];

    /**
     * Strong visual report / chart signals that justify sending the Power BI Fast Ack message.
     *
     * @var array<int, string>
     */
    private const VISUAL_REPORT_FAST_ACK_PHRASES = [
        'bao cao',
        'bc',
        'bieu do',
        'do thi',
        'dashboard',
        'power bi',
        've bieu do',
        've do thi',
        've dashboard',
        've bao cao',
        've chart',
        'chart',
        'graph',
        'report',
    ];

    /**
     * @var array<int, string>
     */
    private const QUICK_LOOKUP_PHRASES = [
        'danh sach',
        'liet ke',
        'xem nhanh',
        'tim kiem',
        'kiem tra',
        'trang thai',
        'co bao nhieu',
        'bao nhieu',
        'ai quan ly',
        'tien do',
        'ton kho',
        'cham cong',
        'thiet bi',
        'nha cung cap',
        'hop dong',
        'cho duyet',
        'can duyet',
        'chi tiet du an',
        'thong tin du an',
        'du an nao',
        'xem du an',
        'xem vat tu',
        'vat tu',
        'gia',
        'don gia',
        'bang gia',
        'danh muc chi phi',
        'gach',
        'list',
        'lookup',
        'status',
        'inventory',
        'how many',
        'check',
    ];

    public function route(string $userMessage): AgentProfile
    {
        if (! (bool) config('zalo_bot.intent_routing_enabled', true)) {
            return $this->generalProfile();
        }

        $rawLower = mb_strtolower($userMessage, 'UTF-8');
        $normalized = $this->normalize($userMessage);
        if ($normalized === '') {
            return $this->generalProfile();
        }

        if ($this->matchesApprovalAction($normalized, $rawLower)) {
            return $this->approvalActionProfile();
        }

        if ($this->matchesReportAnalytics($normalized, $rawLower)) {
            return $this->reportAnalyticsProfile($this->matchesVisualReportRequest($normalized, $rawLower));
        }

        if ($this->matchesQuickLookup($normalized)) {
            return $this->quickLookupProfile();
        }

        return $this->generalProfile();
    }

    private function normalize(string $message): string
    {
        $lower = mb_strtolower($message, 'UTF-8');
        $ascii = Str::ascii($lower);
        $collapsed = preg_replace('/\s+/', ' ', $ascii) ?? $ascii;

        return trim($collapsed);
    }

    private function matchesApprovalAction(string $normalized, string $rawLower = ''): bool
    {
        if ($this->containsAnyPhrase($normalized, self::APPROVAL_STRONG_PHRASES)) {
            return true;
        }

        // If the user explicitly requests a visual report/chart without an explicit write/approval verb,
        // route to report_analytics instead of approval_action.
        if ($this->matchesVisualReportRequest($normalized, $rawLower)) {
            return false;
        }

        // Bare "duyet" (e.g. "duyet #123 giup toi") triggers approval_action
        // UNLESS the user is only asking to view/filter pending, unapproved, or already-approved items.
        if (
            preg_match('/\bduyet\b/', $normalized) === 1
            && ! str_contains($normalized, 'cho duyet')
            && ! str_contains($normalized, 'can duyet')
            && ! str_contains($normalized, 'chua duyet')
            && ! str_contains($normalized, 'da duyet')
        ) {
            return true;
        }

        return false;
    }

    private function matchesReportAnalytics(string $normalized, string $rawLower = ''): bool
    {
        if ($this->containsAnyPhrase($normalized, self::REPORT_ANALYTICS_PHRASES)) {
            return true;
        }

        // Match Vietnamese "vẽ" specifically (avoiding false positives on "về" after ASCII folding).
        if ($rawLower !== '' && preg_match('/(?<![\p{L}\p{N}_])vẽ(?![\p{L}\p{N}_])/u', $rawLower) === 1) {
            return true;
        }

        return false;
    }

    private function matchesVisualReportRequest(string $normalized, string $rawLower = ''): bool
    {
        if (str_starts_with($normalized, '/bc') || preg_match('/(?:^|\s)\/bc(?:\s|$)/', $normalized) === 1) {
            return true;
        }

        if ($this->containsAnyPhrase($normalized, self::VISUAL_REPORT_FAST_ACK_PHRASES)) {
            return true;
        }

        // Match Vietnamese "vẽ" specifically (avoiding false positives on "về" after ASCII folding).
        if ($rawLower !== '' && preg_match('/(?<![\p{L}\p{N}_])vẽ(?![\p{L}\p{N}_])/u', $rawLower) === 1) {
            return true;
        }

        return false;
    }

    private function matchesQuickLookup(string $normalized): bool
    {
        if ($this->containsAnyPhrase($normalized, self::QUICK_LOOKUP_PHRASES)) {
            return true;
        }

        return preg_match('/\btim\b|\bfind\b/', $normalized) === 1;
    }

    /**
     * @param  array<int, string>  $phrases
     */
    private function containsAnyPhrase(string $haystack, array $phrases): bool
    {
        foreach ($phrases as $phrase) {
            if (str_contains($phrase, ' ')) {
                if (str_contains($haystack, $phrase)) {
                    return true;
                }
            } elseif (preg_match('/\b'.preg_quote($phrase, '/').'\b/', $haystack) === 1) {
                return true;
            }
        }

        return false;
    }

    private function approvalActionProfile(): AgentProfile
    {
        $defaultModel = $this->defaultModel();
        $model = $this->configuredModel('zalo_bot.models.reasoning', $defaultModel);

        return new AgentProfile(
            name: self::PROFILE_APPROVAL_ACTION,
            model: $model,
            maxRounds: 6,
            maxTokens: 4096,
            sendFastAck: false,
            fastAckMessage: null,
            allowedTools: self::APPROVAL_ACTION_TOOLS,
            skillTags: ['approval', 'write', 'finance'],
            extraSystemHint: 'Chế độ phê duyệt & ghi dữ liệu: kiểm tra trạng thái hiện tại trước khi thao tác; mọi thao tác ghi/duyệt bắt buộc đi qua dry_run preview và mã xác nhận XN/HUY; nêu rõ mã phiếu, số tiền và đối tượng chịu tác động.',
        );
    }

    private function reportAnalyticsProfile(bool $isVisualReportRequest = true): AgentProfile
    {
        $defaultModel = $this->defaultModel();
        $model = $this->configuredModel('zalo_bot.models.reasoning', $defaultModel);

        $sendFastAck = $isVisualReportRequest && (bool) config('zalo_bot.fast_ack_enabled', true);

        return new AgentProfile(
            name: self::PROFILE_REPORT_ANALYTICS,
            model: $model,
            maxRounds: 8,
            maxTokens: 16384,
            sendFastAck: $sendFastAck,
            fastAckMessage: $sendFastAck ? self::REPORT_FAST_ACK_MESSAGE : null,
            allowedTools: self::REPORT_ANALYTICS_TOOLS,
            skillTags: ['report', 'analytics', 'finance', 'chart'],
            extraSystemHint: 'CHẾ ĐỘ BÁO CÁO POWER BI & PHÂN TÍCH ĐIỀU HÀNH (Executive BI + CFO Commentary — BẮT BUỘC): '
                .'(1) BẮT BUỘC gọi công cụ `zalo_render_bi_dashboard` (ưu tiên chế độ preset `report_type` = taichinh|congno|dongtien|duan|kpi|chiphi|vanhanh khi khớp nhóm báo cáo để lấy số liệu DB trực tiếp chính xác 100%; dùng `custom_spec` với `waterfall` cho cầu lợi nhuận dự án/P&L, `bullet` cho KPI/dự toán, `donut_kpi` cho cơ cấu chi phí, `combo` cho xu hướng, `horizontal_bar` cho xếp hạng Top, kèm `kpis`, `callout`, `table` cho yêu cầu tùy chỉnh). '
                .'(2) QUY TẮC BẮT BUỘC PHÂN BIỆT CHI PHÍ VẬN HÀNH VS CHI PHÍ DỰ ÁN: khi người dùng hỏi "chi phí vận hành" / "báo cáo chi phí vận hành" / "chi phí công ty" / "OPEX" / "CAPEX" / "chi phí văn phòng" → BẮT BUỘC gọi `zalo_render_bi_dashboard(report_type="vanhanh")` hoặc `finance_ledger_inspect(section="company_costs")` (chỉ lấy `project_id IS NULL`), TUYỆT ĐỐI CẤM gọi sang chi phí dự án (`section="costs"` hoặc `chiphi` với `scope="project"`). '
                .'(3) Sau khi tạo ảnh Power BI (chú thích ảnh chỉ 1 dòng ngắn gọn), BẮT BUỘC viết tin nhắn PHÂN TÍCH & NHẬN XÉT NGHIỆP VỤ điều hành bên dưới (văn bản thuần, KHÔNG dùng bảng Markdown, <= 1.200 ký tự) gồm 4 phần súc tích: 📌 Điểm nhấn chính, 📊 Phân tích trọng tâm (2–3 ý chính), ⚠️ Cảnh báo rủi ro, 🎯 Đề xuất hành động. '
                .'(4) TUYỆT ĐỐI KHÔNG lặp lại nguyên văn dòng tiêu đề/chú thích ảnh làm toàn bộ tin nhắn văn bản.',
        );
    }

    private function quickLookupProfile(): AgentProfile
    {
        $model = $this->configuredModel('zalo_bot.models.fast', 'claude-haiku-4-5');

        return new AgentProfile(
            name: self::PROFILE_QUICK_LOOKUP,
            model: $model,
            maxRounds: 3,
            maxTokens: 4096,
            sendFastAck: false,
            fastAckMessage: null,
            allowedTools: self::QUICK_LOOKUP_TOOLS,
            skillTags: ['lookup', 'quick'],
            extraSystemHint: 'Chế độ tra cứu nhanh: gọi tối thiểu 1-2 công cụ đọc cần thiết và trả lời ngắn gọn, trực diện bằng tiếng Việt.',
        );
    }

    private function generalProfile(): AgentProfile
    {
        return new AgentProfile(
            name: self::PROFILE_GENERAL,
            model: $this->defaultModel(),
            maxRounds: max(1, (int) config('zalo_bot.max_tool_rounds', 6)),
            maxTokens: max(4096, (int) config('zalo_bot.anthropic_max_tokens', 4096)),
            sendFastAck: false,
            fastAckMessage: null,
            allowedTools: null,
            skillTags: ['general'],
            extraSystemHint: '',
        );
    }

    private function defaultModel(): string
    {
        return $this->configuredModel('zalo_bot.anthropic_model', 'claude-sonnet-4-5');
    }

    private function configuredModel(string $configKey, string $fallback): string
    {
        $value = config($configKey);
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        return $fallback;
    }
}
