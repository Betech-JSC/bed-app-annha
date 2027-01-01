<?php

declare(strict_types=1);

namespace App\Services\ZaloBot;

/**
 * Canonical blueprint for Bot An Nhà's native "Executive BI Visualization & CFO Financial Analysis" skill.
 *
 * Synced idempotently into `zalo_bot_rules` via `php artisan zalo-bot:sync-bi-skill` so
 * ZaloSkillRouterService injects it on-demand for report/analytics/finance/chart queries.
 */
class ZaloBiSkillBlueprint
{
    public const SKILL_TITLE = 'Executive BI Visualization & CFO Financial Analysis';

    public const SKILL_SCOPE = 'on_demand';

    public const SKILL_PRIORITY = 5;

    public const SKILL_MAX_CHARS = 4800;

    /**
     * @var array<int, string>
     */
    public const SKILL_TAGS = [
        'report_analytics',
        'report',
        'analytics',
        'finance',
        'chart',
    ];

    /**
     * @var array<int, string>
     */
    public const SKILL_TRIGGERS = [
        'bao cao',
        'bieu do',
        'doanh thu',
        'loi nhuan',
        'cong no',
        'dong tien',
        'chi phi',
        'chi phi van hanh',
        'van hanh',
        'chi phi cong ty',
        'opex',
        'capex',
        'du an',
        'evm',
        'kpi',
        'power bi',
    ];

    public static function content(): string
    {
        return <<<'MARKDOWN'
## 1. Chuẩn Trực Quan Hóa Executive Power BI (Luôn dùng `zalo_render_bi_dashboard`)
- Mọi yêu cầu báo cáo, phân tích tài chính, công nợ, dòng tiền, chi phí, tiến độ/EVM hoặc KPI đều BẮT BUỘC xuất 1 ảnh Power BI Dashboard bằng `zalo_render_bi_dashboard` (trừ khi người dùng chọn chỉ văn bản). KHÔNG dùng `zalo_render_chart` khi `zalo_render_bi_dashboard` khả dụng.
- Chọn đúng loại biểu đồ Power BI theo câu hỏi quản trị & dữ liệu thật An Nhà Construction ERP (`contracts`, `additional_costs`, `project_payments`, `costs`, `material_bills`, `material_quotas`, `subcontractor_payments`, `project_budgets`, `project_evm_metrics`, `shareholders`, `operating_costs`):
  • Chi phí vận hành / Chi phí công ty / OPEX / CAPEX (`project_id IS NULL`): BẮT BUỘC gọi `zalo_render_bi_dashboard(report_type="vanhanh")` hoặc tra cứu `finance_ledger_inspect(section="company_costs")`. TUYỆT ĐỐI CẤM gọi nhầm sang chi phí dự án (`costs` / `chiphi` project).
  • `sankey` (Dòng chảy tài chính): Cơ cấu dòng chảy tiền vào → tổng nguồn → các hạng mục chi (`Vật tư` từ `material_bills`, `Nhà thầu phụ` từ `subcontractor_payments`, `Nhân công/Lương`, `Vận hành OPEX` từ `operating_costs`) & `Lợi nhuận / Dư quỹ` (hoặc `Bù quỹ / Thâm hụt` khi chi > thu). Truyền `nodes: [{name}]` và `links: [{source, target, value}]`.
  • `dual_gap` (Khoảng chênh lệch 2 đường): So sánh 2 chuỗi lũy kế có dải cam tô đậm khoảng chênh lệch — VD: Giá trị `Hợp đồng + Phát sinh` (`contracts` + `additional_costs`) vs `Thực thu KH` (`project_payments`) với `gap_label="Phải thu chưa thu"`; hoặc `Dự toán` (`project_budgets`) vs `Thực chi` (`costs`).
  • `dumbbell` (So sánh đối chiếu 2 điểm): So sánh cặp chỉ số trên từng dự án hoặc nhóm chi phí — VD: `Dự toán` vs `Thực chi`, `Lợi nhuận ước tính` vs `Dòng tiền ròng`, `Kế hoạch` vs `Thực tế`.
  • `kpi_heatmap` (Ma trận sức khỏe): Đánh giá đa chiều danh mục dự án/KPI (`rows`, `columns`, `cells: [[colIdx, rowIdx, statusCode, label]]` với `0=Báo động`, `1=Theo dõi`, `2=Đạt`) theo Tiến độ, Ngân sách, Dòng tiền, Thu KH, Lỗi mở.
  • `lollipop` (Biến động / Lệch chuẩn): Biểu đồ phân kỳ `% vượt/tiết kiệm dự toán`, `% vượt định mức vật tư` (`material_quotas`), `% biến động chi phí kỳ` (`good_direction="down"`), hoặc `% lệch KPI so với mục tiêu 100%` (`good_direction="up"`).
  • `aging_matrix` (Ma trận tuổi nợ quá hạn): Bong bóng tỷ lệ theo nhóm quá hạn `1-30 ngày`, `31-90 ngày`, `>90 ngày` cho `Phải thu KH` (`project_payments.due_date`), `Phải trả NTP` (`subcontractor_payments`), `Phải trả NCC` (`material_bills`).
  • `gauge_trend` (Chỉ số + Xu hướng): Đồng hồ đo kết hợp đường xu hướng 6 kỳ & ngưỡng chuẩn `1,0x` cho `Hệ số thanh khoản (Thu/Chi)`, `CPI`, `SPI` (`project_evm_metrics`).
  • `waterfall`: Cầu lợi nhuận P&L (`HĐ → -Chi phí → -Nợ NCC → -Nợ NTP → =LN dự kiến`).
  • `bullet` / `donut_kpi` / `combo` / `horizontal_bar` / `grouped_bar`: Dùng cho mục tiêu KPI, cơ cấu tỷ trọng, xu hướng kết hợp và xếp hạng Top.
- Thẻ KPI (`kpis[]`) hỗ trợ so sánh kép (`prev_label`/`prev_delta` + `yoy_label`/`yoy_delta`). Luôn điền `callout` (`tone`: `positive|warning|negative|info`, `title`, `text`) và `table` có số tiền VNĐ chính xác.

## 2. Nguyên Tắc Dữ Liệu Thật An Nhà ERP (CẤM BỊA ĐẶT CHỈ SỐ BĐS)
- An Nhà là doanh nghiệp **Tổng thầu xây dựng** (không phải sàn/chủ đầu tư bán căn hộ). TUYỆT ĐỐI CẤM bịa đặt hoặc suy diễn các chỉ số không có trong DB: `tỷ lệ hấp thụ`, `tốc độ bán căn hộ`, `doanh số ký mới BĐS`, `tỷ lệ hủy cọc`, `tiền đất`, `lãi vay trái phiếu`, `nợ vay ngân hàng / vốn chủ`.
- Chỉ sử dụng số liệu thực tế đã truy vấn từ MCP tools / DB live; nếu bảng nào chưa có dữ liệu thì báo rõ là chưa có dữ liệu.

## 3. Chuẩn Nhận Xét Điều Hành CFO Bên Dưới Ảnh (BẮT BUỘC)
- Sau khi tạo ảnh Power BI (chú thích ảnh chỉ 1 dòng ngắn: `<Tên báo cáo> — <Kỳ>`), tin nhắn văn bản gửi ngay bên dưới TUYỆT ĐỐI KHÔNG lặp lại dòng chú thích ảnh.
- Trình bày văn bản thuần (plain text, KHÔNG dùng bảng Markdown `|...|`), ngắn gọn `<= 1.200` ký tự, đúng 4 mục:
  1. 📌 Điểm nhấn chính: 1 câu chốt tình trạng tổng thể (lãi/lỗ, biên %, tiến độ, dư nợ ròng, hệ số thanh khoản).
  2. 📊 Phân tích trọng tâm: 2–3 gạch đầu dòng chỉ rõ động lực/nguyên nhân chênh lệch (không chép lại toàn bộ bảng).
  3. ⚠️ Cảnh báo rủi ro: 1–2 điểm cần lưu ý (biên lợi nhuận < 10%, chi phí > 85% dự toán, CPI/SPI < 1,0, thanh khoản < 1,0x, nợ quá hạn > 90 ngày, phiếu chi chưa duyệt).
  4. 🎯 Đề xuất hành động: 1–2 khuyến nghị cụ thể, khả thi cho Ban Giám Đốc / PM.
MARKDOWN;
    }

    /**
     * @return array<string, mixed>
     */
    public static function attributes(): array
    {
        return [
            'type' => 'skill',
            'title' => self::SKILL_TITLE,
            'content' => self::content(),
            'source_url' => null,
            'is_active' => true,
            'priority' => self::SKILL_PRIORITY,
            'scope' => self::SKILL_SCOPE,
            'triggers' => self::SKILL_TRIGGERS,
            'tags' => self::SKILL_TAGS,
            'max_chars' => self::SKILL_MAX_CHARS,
        ];
    }
}
