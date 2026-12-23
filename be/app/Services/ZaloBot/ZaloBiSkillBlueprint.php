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

    public const SKILL_MAX_CHARS = 3200;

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
        'du an',
        'evm',
        'kpi',
        'power bi',
    ];

    public static function content(): string
    {
        return <<<'MARKDOWN'
## 1. Chuẩn Trực Quan Hóa Executive BI (Luôn dùng `zalo_render_bi_dashboard`)
- Mọi yêu cầu báo cáo, phân tích tài chính, công nợ, dòng tiền, chi phí, tiến độ/EVM hoặc KPI đều BẮT BUỘC xuất 1 ảnh Power BI Dashboard bằng `zalo_render_bi_dashboard` (trừ khi người dùng chọn chỉ văn bản). KHÔNG dùng `zalo_render_chart` khi `zalo_render_bi_dashboard` khả dụng.
- Chọn đúng loại biểu đồ theo câu hỏi quản trị:
  • Cầu lợi nhuận dự án / P&L / Lợi nhuận dự kiến sau công nợ (`HĐ → -Chi phí → -Nợ NCC → -Nợ NTP → =LN dự kiến`): dùng `waterfall` (kèm `items` có `kind`: `start`, `decrease`, `increase`, `total`) + dải KPI `highlight` trên Lợi nhuận dự kiến.
  • Hiệu suất KPI / Mức sử dụng dự toán so với mục tiêu 100%: dùng `bullet` (kèm `actual`, `target`, `thresholds`).
  • Cơ cấu tỷ trọng chi phí / doanh thu theo nhóm: dùng `donut_kpi` (kèm `center_label`, `center_value`).
  • Xu hướng nhiều tháng (Doanh thu & Chi phí + Lợi nhuận/Dòng tiền ròng): dùng `combo` (bar + line).
  • Xếp hạng Top công nợ / Top dự án / Top NCC-NTP: dùng `horizontal_bar` sắp xếp giảm dần, giữ tên đầy đủ và số tiền VNĐ chính xác.
  • So sánh 2 kỳ hoặc Dự toán vs Thực chi theo hạng mục: dùng `grouped_bar`.
- Luôn điền `callout` (`tone`: `positive|warning|negative|info`, `title`, `text`) để tóm tắt kết luận điều hành ngay đầu ảnh, và điền `table` có số tiền VNĐ chính xác.

## 2. Chuẩn Nhận Xét Điều Hành CFO Bên Dưới Ảnh (BẮT BUỘC)
- Sau khi tạo ảnh Power BI (chú thích ảnh chỉ 1 dòng ngắn: `<Tên báo cáo> — <Kỳ>`), tin nhắn văn bản gửi ngay bên dưới TUYỆT ĐỐI KHÔNG lặp lại dòng chú thích ảnh.
- Trình bày văn bản thuần (plain text, KHÔNG dùng bảng Markdown `|...|`), ngắn gọn `<= 1.200` ký tự, đúng 4 mục:
  1. 📌 Điểm nhấn chính: 1 câu chốt tình trạng tổng thể (lãi/lỗ, biên %, tiến độ, dư nợ ròng).
  2. 📊 Phân tích trọng tâm: 2–3 gạch đầu dòng chỉ rõ động lực/nguyên nhân chênh lệch (không chép lại toàn bộ bảng).
  3. ⚠️ Cảnh báo rủi ro: 1–2 điểm cần lưu ý (biên lợi nhuận < 10%, chi phí > 85% dự toán, CPI/SPI < 1,0, công nợ NCC/NTP cao, dòng tiền âm, phiếu chi chưa duyệt).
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
