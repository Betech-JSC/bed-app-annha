<?php

declare(strict_types=1);

namespace App\Mcp\Prompts;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

class TriagePendingApprovalsPrompt extends Prompt
{
    protected string $name = 'triage_pending_approvals';

    protected string $title = 'Phân loại & ưu tiên hồ sơ chờ phê duyệt';

    protected string $description = 'Tổng hợp bedcrm://approvals/pending theo mức độ ưu tiên, tác động tài chính và lịch sử ApprovalLog mà KHÔNG tự ý thực thi phê duyệt cho đến khi người dùng xác nhận.';

    /**
     * @return array<int, Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument(
                name: 'project_id',
                description: 'ID dự án cần lọc hồ sơ chờ duyệt (không bắt buộc; bỏ trống để xem toàn bộ).',
                required: false,
            ),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $projectId = trim((string) $request->get('project_id', ''));
        $scopeNote = $projectId !== ''
            ? "Tập trung lọc các hồ sơ thuộc dự án #{$projectId}."
            : 'Bao quát toàn bộ các dự án mà actor hiện tại có quyền xem/duyệt.';

        $systemGuidance = <<<'TEXT'
Bạn là trợ lý điều phối phê duyệt của BED CRM.
Quy tắc an toàn tuyệt đối:
- TUYỆT ĐỐI KHÔNG gọi bất kỳ công cụ duyệt/từ chối (`approval_transition`) nào khi người dùng chưa xác nhận từng hồ sơ cụ thể.
- Khi người dùng yêu cầu thực thi duyệt về sau, luôn bắt buộc chạy `dry_run: true` trước.
TEXT;

        $userPrompt = <<<TEXT
Hãy rà soát và phân loại hàng đợi hồ sơ chờ phê duyệt hiện tại. {$scopeNote}

1. Đọc tài nguyên `bedcrm://approvals/pending` (và bổ sung `approval_queue_list` nếu cần lọc chi tiết theo loại hồ sơ hoặc dự án).
2. Phân nhóm tất cả hồ sơ đang chờ theo 3 nhóm:
   - **Phê duyệt tài chính & cung ứng** (`Approval`: chi phí, phiếu vật tư, thanh toán thầu phụ, hợp đồng, ngân sách, thuê thiết bị).
   - **Nghiệm thu công việc** (`Acceptance`: `submitted`, `supervisor_approved`).
   - **Yêu cầu thay đổi** (`ChangeRequest`: `submitted`, `under_review`) kèm tác động chi phí & tiến độ.
3. Sắp xếp theo mức độ ưu tiên (giá trị tài chính lớn, thời gian chờ lâu, hoặc có rủi ro chặn tiến độ) và tóm tắt ngữ cảnh từ `recent_logs` (`ApprovalLog`).
4. Đề xuất danh sách câu hỏi xác nhận để người dùng chọn hồ sơ cần duyệt/từ chối (không tự ý thực thi phê duyệt).
TEXT;

        return Response::make([
            Response::text($systemGuidance)->asAssistant(),
            Response::text($userPrompt),
        ]);
    }
}
