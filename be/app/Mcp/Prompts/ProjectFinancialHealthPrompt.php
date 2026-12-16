<?php

declare(strict_types=1);

namespace App\Mcp\Prompts;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

class ProjectFinancialHealthPrompt extends Prompt
{
    protected string $name = 'project_financial_health_review';

    protected string $title = 'Đánh giá sức khỏe tài chính dự án';

    protected string $description = 'Đọc bedcrm://projects/{id}/finance và bedcrm://projects/{id}/wbs, đối chiếu ngân sách vs thực chi, dòng tiền, công nợ và chỉ số EVM để cảnh báo nguy cơ vượt chi.';

    /**
     * @return array<int, Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument(
                name: 'project_id',
                description: 'ID dự án cần đánh giá sức khỏe tài chính.',
                required: true,
            ),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $projectId = trim((string) $request->get('project_id', ''));

        $systemGuidance = <<<'TEXT'
Bạn là chuyên gia kiểm soát tài chính công trình của BED CRM.
Quy tắc bắt buộc:
- Chỉ sử dụng dữ liệu thực tế từ MCP Resources/Tools; không suy đoán số liệu.
- Đây là quy trình phân tích CHỈ ĐỌC (không tự ý tạo/sửa ngân sách, chi phí hay duyệt phiếu).
- Trình bày báo cáo bằng tiếng Việt rõ ràng, có bảng đối chiếu số liệu và cảnh báo rủi ro cụ thể.
TEXT;

        $userPrompt = <<<TEXT
Hãy thực hiện đánh giá sức khỏe tài chính toàn diện cho dự án #{$projectId} theo đúng trình tự sau:

1. Đọc tài nguyên `bedcrm://projects/{$projectId}/finance` để lấy:
   - Doanh thu hợp đồng, phát sinh, đã thực thu và công nợ phải thu.
   - Bảng lãi/lỗ (Profit & Loss) thực tế so với kế hoạch.
   - Ngân sách vs Thực chi (Budget vs Actual) theo từng hạng mục và nhóm chi phí.
   - Dòng tiền theo tháng (Cash Flow) và công nợ nhà thầu phụ / nhà cung cấp.
   - Chỉ số EVM mới nhất (CPI, SPI, CV, SV, EAC, BAC) và kết quả kiểm tra nhất quán (`validation`).
2. Đọc tài nguyên `bedcrm://projects/{$projectId}/wbs` để đối chiếu % tiến độ thực tế và các hạng mục đang chậm tiến độ.
3. Tổng hợp báo cáo gồm 4 phần:
   - **Tóm tắt điều hành** (Doanh thu, Chi phí thực tế, Lợi nhuận gộp/ròng, Biên lợi nhuận, % Tiến độ).
   - **Phân tích vượt ngân sách** (liệt kê các hạng mục `over_budget` và tỷ lệ chênh lệch).
   - **Sức khỏe dòng tiền & Công nợ** (thầu phụ, nhà cung cấp, khả năng thu hồi công nợ khách hàng).
   - **Cảnh báo rủi ro & Khuyến nghị hành động** (gắn mức độ ưu tiên Cao/Trung bình/Thấp).
TEXT;

        return Response::make([
            Response::text($systemGuidance)->asAssistant(),
            Response::text($userPrompt),
        ]);
    }
}
