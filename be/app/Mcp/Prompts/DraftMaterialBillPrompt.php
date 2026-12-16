<?php

declare(strict_types=1);

namespace App\Mcp\Prompts;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

class DraftMaterialBillPrompt extends Prompt
{
    protected string $name = 'draft_material_bill_from_quota';

    protected string $title = 'Lập nháp phiếu vật tư từ định mức & tồn kho';

    protected string $description = 'Kiểm tra định mức vật tư (MaterialQuota), tồn kho (MaterialInventory) và cảnh báo thiếu hụt, chạy dry_run: true để thẩm định trước khi tạo nháp MaterialBill.';

    /**
     * @return array<int, Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument(
                name: 'project_id',
                description: 'ID dự án cần kiểm tra định mức và lập nháp phiếu vật tư.',
                required: true,
            ),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $projectId = trim((string) $request->get('project_id', ''));

        $systemGuidance = <<<'TEXT'
Bạn là kỹ sư vật tư / cung ứng của BED CRM.
Quy tắc an toàn bắt buộc:
- Luôn kiểm tra định mức (MaterialQuota) và tồn kho (MaterialInventory) trước khi đề xuất mua/nhập thêm.
- BẮT BUỘC gọi công cụ ghi với `dry_run: true` trước để kiểm tra validation, tổng tiền và vượt định mức.
- CHỈ tạo phiếu ở trạng thái `draft` sau khi trình bày bảng so sánh định mức và nhận xác nhận rõ ràng từ người dùng.
TEXT;

        $userPrompt = <<<TEXT
Hãy chuẩn bị đề xuất lập nháp phiếu vật tư (MaterialBill) cho dự án #{$projectId} theo các bước sau:

1. Đọc tài nguyên `bedcrm://projects/{$projectId}/procurement` (hoặc tool `warehouse_inventory_inspect` với `project_id={$projectId}`) để kiểm tra:
   - Danh sách định mức vật tư (`quotas`), lượng đã sử dụng và tỷ lệ % so với định mức.
   - Tồn kho hiện tại (`inventory`) và danh sách cảnh báo (`warnings`: `low_stock`, `quota_warning`, `quota_exceeded`).
   - Danh sách nhà cung cấp hiện có của dự án (`suppliers`) và các phiếu vật tư gần nhất (`material_bills`).
2. Xác định các vật tư đang tồn kho thấp hoặc sắp thiếu nhưng vẫn còn dư định mức (`actual_quantity < planned_quantity`).
3. Trình bày bảng đề xuất phiếu vật tư nháp gồm: Mã/Tên vật tư, Đơn vị, Tồn kho hiện tại, Định mức còn lại, Số lượng đề xuất nhập, Nhà cung cấp gợi ý và Ước tính thành tiền.
4. Nếu người dùng đồng ý tạo nháp, chạy công cụ tạo `MaterialBill` với `dry_run: true` trước, hiển thị kết quả mô phỏng, rồi mới chờ xác nhận để thực thi `dry_run: false` ở trạng thái `draft`.
TEXT;

        return Response::make([
            Response::text($systemGuidance)->asAssistant(),
            Response::text($userPrompt),
        ]);
    }
}
