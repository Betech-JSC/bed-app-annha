<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Read;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Models\Project;
use App\Services\AuthorizationService;
use App\Services\FinanceService;
use App\Services\FinancialCalculationService;
use Carbon\Carbon;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class FinanceSummaryGetTool extends Tool
{
    protected string $name = 'finance_summary_get';

    protected string $title = 'Tổng hợp tài chính dự án (Read-Only)';

    protected string $description = 'Tính toán tổng quan tài chính dự án: doanh thu, chi phí, lợi nhuận (P/L), ngân sách vs thực chi (BvA), dòng tiền, công nợ nhà thầu phụ & nhà cung cấp, và chỉ số EVM mới nhất.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('ID của dự án cần xem tài chính.')->required(),
            'from_date' => $schema->string()->description('Ngày bắt đầu lọc dòng tiền / doanh thu (YYYY-MM-DD, tùy chọn).'),
            'to_date' => $schema->string()->description('Ngày kết thúc lọc dòng tiền / doanh thu (YYYY-MM-DD, tùy chọn).'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        AuthorizationService $authz,
        FinanceService $financeService,
        FinancialCalculationService $financialCalculationService
    ): Response {
        $projectId = (int) $request->get('project_id', 0);

        if ($projectId <= 0) {
            return Response::error('Tham số project_id là bắt buộc và phải lớn hơn 0.');
        }

        $project = Project::find($projectId);

        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $canViewFinance = $authz->can($ctx->user, Permissions::FINANCE_VIEW, $project)
            || $authz->can($ctx->user, Permissions::COST_VIEW, $project);

        if (! $canViewFinance) {
            return Response::error("Người dùng không có quyền 'finance.view' hoặc 'cost.view' cho dự án #{$project->id}.");
        }

        $fromDate = is_string($request->get('from_date')) && trim((string) $request->get('from_date')) !== ''
            ? trim((string) $request->get('from_date'))
            : null;
        $toDate = is_string($request->get('to_date')) && trim((string) $request->get('to_date')) !== ''
            ? trim((string) $request->get('to_date'))
            : null;

        try {
            $startCarbon = $fromDate !== null ? Carbon::parse($fromDate)->startOfDay() : null;
            $endCarbon = $toDate !== null ? Carbon::parse($toDate)->endOfDay() : null;
        } catch (\Throwable) {
            return Response::error('Định dạng ngày from_date / to_date không hợp lệ (cần YYYY-MM-DD).');
        }

        $latestEvm = $project->evmMetrics()
            ->orderByDesc('calculation_date')
            ->orderByDesc('id')
            ->first();

        $revenue = $financialCalculationService->calculateRevenue($project, $startCarbon, $endCarbon);
        $costs = $financialCalculationService->calculateTotalCosts($project, $startCarbon, $endCarbon);
        $profit = $financialCalculationService->calculateProfit($project, $startCarbon, $endCarbon);
        $subcontractorDebt = $financeService->getSubcontractorDebt($project->id);
        $supplierDebt = $financeService->getSupplierDebt($project->id);

        $totalRevenue = (float) ($revenue['total_revenue'] ?? 0);
        $approvedCosts = (float) ($costs['total_costs'] ?? 0);
        $supplierDebtRemaining = (float) ($supplierDebt['summary']['total_remaining'] ?? 0);
        $subcontractorDebtRemaining = (float) ($subcontractorDebt['summary']['total_remaining'] ?? 0);
        $totalPayables = round($supplierDebtRemaining + $subcontractorDebtRemaining, 2);
        $projectedProfit = round($totalRevenue - $approvedCosts - $supplierDebtRemaining - $subcontractorDebtRemaining, 2);

        return Response::json([
            'project' => [
                'id' => $project->id,
                'code' => $project->code,
                'name' => $project->name,
                'status' => $project->status,
            ],
            'financial_calculation' => [
                'revenue' => $revenue,
                'costs' => $costs,
                'profit' => $profit,
            ],
            'projected_profit' => [
                'total_revenue' => round($totalRevenue, 2),
                'approved_costs' => round($approvedCosts, 2),
                'supplier_debt_remaining' => round($supplierDebtRemaining, 2),
                'subcontractor_debt_remaining' => round($subcontractorDebtRemaining, 2),
                'total_payables' => $totalPayables,
                'projected_profit' => $projectedProfit,
                'formula' => 'revenue - approved_costs - supplier_debt_remaining - subcontractor_debt_remaining',
            ],
            'profit_loss' => $financeService->getProfitLoss($project->id),
            'budget_vs_actual' => $financeService->getBudgetVsActual($project->id),
            'cash_flow' => $financeService->getCashFlow($project->id, $fromDate, $toDate),
            'subcontractor_debt' => $subcontractorDebt,
            'supplier_debt' => $supplierDebt,
            'latest_evm' => $latestEvm ? [
                'calculation_date' => $latestEvm->calculation_date?->toDateString(),
                'planned_value' => (float) $latestEvm->planned_value,
                'earned_value' => (float) $latestEvm->earned_value,
                'actual_cost' => (float) $latestEvm->actual_cost,
                'cpi' => $latestEvm->cost_performance_index !== null ? (float) $latestEvm->cost_performance_index : null,
                'spi' => $latestEvm->schedule_performance_index !== null ? (float) $latestEvm->schedule_performance_index : null,
                'budget_at_completion' => $latestEvm->budget_at_completion !== null ? (float) $latestEvm->budget_at_completion : null,
                'estimate_at_completion' => $latestEvm->estimate_at_completion !== null ? (float) $latestEvm->estimate_at_completion : null,
            ] : null,
        ]);
    }
}
