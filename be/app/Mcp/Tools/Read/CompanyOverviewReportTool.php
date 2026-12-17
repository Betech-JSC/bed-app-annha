<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Read;

use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Services\AggregateProjectReportService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class CompanyOverviewReportTool extends Tool
{
    protected string $name = 'company_overview_report';

    protected string $title = 'Báo cáo tổng quan toàn công ty (Read-Only)';

    protected string $description = 'Tổng hợp báo cáo toàn công ty trong 1 lượt gọi (O(1) SQL, lọc RBAC chặt): danh mục dự án theo trạng thái, tiến độ trung bình, lỗi/rủi ro/phê duyệt tồn đọng, tổng hợp tài chính các dự án được phép xem và danh sách dự án gọn nhẹ.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'status' => $schema->string()->description('Lọc theo trạng thái dự án (VD: planning, in_progress, completed, cancelled). Tùy chọn.'),
            'from_date' => $schema->string()->description('Ngày bắt đầu lọc doanh thu/chi phí/thanh toán (YYYY-MM-DD, tùy chọn).'),
            'to_date' => $schema->string()->description('Ngày kết thúc lọc doanh thu/chi phí/thanh toán (YYYY-MM-DD, tùy chọn).'),
            'limit' => $schema->integer()->description('Số dự án tối đa trả về trong danh sách (1..50, mặc định 20).')->min(1)->max(50),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        AggregateProjectReportService $reportService
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $status = is_string($request->get('status')) && trim((string) $request->get('status')) !== ''
            ? trim((string) $request->get('status'))
            : null;
        $fromDate = is_string($request->get('from_date')) && trim((string) $request->get('from_date')) !== ''
            ? trim((string) $request->get('from_date'))
            : null;
        $toDate = is_string($request->get('to_date')) && trim((string) $request->get('to_date')) !== ''
            ? trim((string) $request->get('to_date'))
            : null;
        $limit = max(1, min(50, (int) $request->get('limit', 20)));

        $parsedFrom = null;
        if ($fromDate !== null) {
            $parsedFrom = AggregateProjectReportService::parseStrictDate($fromDate);
            if ($parsedFrom === null) {
                return Response::error('Định dạng ngày from_date / to_date không hợp lệ (cần YYYY-MM-DD).');
            }
        }

        $parsedTo = null;
        if ($toDate !== null) {
            $parsedTo = AggregateProjectReportService::parseStrictDate($toDate);
            if ($parsedTo === null) {
                return Response::error('Định dạng ngày from_date / to_date không hợp lệ (cần YYYY-MM-DD).');
            }
        }

        if ($parsedFrom !== null && $parsedTo !== null && $parsedFrom->gt($parsedTo)) {
            return Response::error('from_date không được lớn hơn to_date.');
        }

        $result = $reportService->buildCompanyOverview($ctx->user, [
            'status' => $status,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'limit' => $limit,
        ]);

        return Response::json($result);
    }
}
