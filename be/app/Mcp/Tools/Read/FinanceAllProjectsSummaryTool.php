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
class FinanceAllProjectsSummaryTool extends Tool
{
    protected string $name = 'finance_all_projects_summary';

    protected string $title = 'Tổng hợp tài chính tất cả dự án (Read-Only)';

    protected string $description = 'Tổng hợp doanh thu, chi phí (phân tách thầu phụ/lương/khác), lợi nhuận, công nợ phải thu của toàn bộ dự án trong phạm vi RBAC kèm chi phí chung công ty và sắp xếp sẵn để phân tích hoặc vẽ biểu đồ.';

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
            'sort_by' => $schema->string()
                ->enum(AggregateProjectReportService::SORT_OPTIONS)
                ->description('Tiêu chí sắp xếp danh sách dự án (mặc định revenue_desc).'),
            'include_company_costs' => $schema->boolean()->description('Có bao gồm chi phí chung công ty không (mặc định true; chỉ trả về khi user có quyền tài chính cấp công ty).'),
            'limit' => $schema->integer()->description('Số dự án tối đa trả về (1..50, mặc định 20).')->min(1)->max(50),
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

        $rawSortBy = $request->get('sort_by');
        $sortBy = 'revenue_desc';
        if (is_string($rawSortBy) && trim($rawSortBy) !== '') {
            $candidateSort = trim($rawSortBy);
            if (! in_array($candidateSort, AggregateProjectReportService::SORT_OPTIONS, true)) {
                return Response::error(
                    'Tham số sort_by không hợp lệ. Các giá trị hợp lệ: '
                    . implode(', ', AggregateProjectReportService::SORT_OPTIONS)
                );
            }
            $sortBy = $candidateSort;
        }

        $rawIncludeCompany = $request->get('include_company_costs', true);
        $includeCompanyCosts = is_bool($rawIncludeCompany)
            ? $rawIncludeCompany
            : (filter_var($rawIncludeCompany, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true);

        $limit = max(1, min(50, (int) $request->get('limit', 20)));

        $result = $reportService->buildFinanceAllProjectsSummary($ctx->user, [
            'status' => $status,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'sort_by' => $sortBy,
            'include_company_costs' => $includeCompanyCosts,
            'limit' => $limit,
        ]);

        return Response::json($result);
    }
}
