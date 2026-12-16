<?php

declare(strict_types=1);

namespace App\Mcp\Prompts;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

class MonthlySiteProgressPrompt extends Prompt
{
    protected string $name = 'monthly_site_progress_digest';

    protected string $title = 'Báo cáo tổng hợp tiến độ công trường hàng tháng';

    protected string $description = 'Tổng hợp MonthlyPlan, MonthlyTask, ConstructionLog, Defect và ProjectRisk của dự án trong tháng chỉ định thành báo cáo song ngữ Việt/Anh có cấu trúc.';

    /**
     * @return array<int, Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument(
                name: 'project_id',
                description: 'ID dự án cần tổng hợp báo cáo tiến độ tháng.',
                required: true,
            ),
            new Argument(
                name: 'month',
                description: 'Tháng cần lập báo cáo theo định dạng YYYY-MM (ví dụ: 2026-04).',
                required: true,
            ),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $projectId = trim((string) $request->get('project_id', ''));
        $month = trim((string) $request->get('month', ''));

        $systemGuidance = <<<'TEXT'
Bạn là quản lý dự án xây dựng của BED CRM.
Quy tắc bắt buộc:
- Chỉ tổng hợp dựa trên dữ liệu thực tế từ MCP Resources; ghi rõ nếu không có bản ghi phát sinh trong tháng.
- Đây là quy trình CHỈ ĐỌC; không thay đổi tiến độ, nhật ký hay trạng thái lỗi.
- Xuất báo cáo có cấu trúc rõ ràng (Tiếng Việt kèm tiêu đề phụ Tiếng Anh cho báo cáo gửi Ban điều hành / Chủ đầu tư).
TEXT;

        $userPrompt = <<<TEXT
Hãy lập Báo cáo Tổng hợp Tiến độ Công trường tháng {$month} cho dự án #{$projectId} theo các bước sau:

1. Đọc `bedcrm://projects/{$projectId}/wbs` để lấy:
   - Tiến độ tổng thể, trạng thái các giai đoạn (`phases`) và hạng mục công việc (`tasks`).
   - Các điều chỉnh tiến độ (`schedule_adjustments`) phát sinh hoặc đang chờ duyệt.
   - Kế hoạch tháng (`monthly_plans` và `tasks`) tương ứng với tháng {$month}.
2. Đọc `bedcrm://projects/{$projectId}/logs` để lọc các bản ghi trong tháng {$month}:
   - Nhật ký thi công (`construction_logs`): nhân lực trung bình, điều kiện thời tiết, mốc hoàn thành, sự cố/nguyên nhân chậm trễ (`delay_reason`).
   - Danh sách lỗi (`defects`): tổng số lỗi phát sinh, đã khắc phục, đang mở và mức độ nghiêm trọng.
   - Rủi ro dự án (`risks`): các rủi ro đang mở có `risk_score` cao và phương án giảm thiểu (`mitigation_plan`).
3. Trình bày báo cáo theo cấu trúc 5 phần:
   - **1. Tổng quan tiến độ (Executive Progress Summary)**
   - **2. Kết quả thực hiện Kế hoạch tháng {$month} (Monthly Plan vs Actual)**
   - **3. Diễn biến công trường & Nhân lực (Site Logs & Workforce)**
   - **4. Chất lượng, Lỗi & Rủi ro nổi bật (Quality, Defects & Top Risks)**
   - **5. Kế hoạch trọng tâm & Đề xuất cho tháng kế tiếp (Next Month Priorities)**
TEXT;

        return Response::make([
            Response::text($systemGuidance)->asAssistant(),
            Response::text($userPrompt),
        ]);
    }
}
