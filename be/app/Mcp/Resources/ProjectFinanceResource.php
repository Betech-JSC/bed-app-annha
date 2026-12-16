<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Models\Project;
use App\Models\ProjectEvmMetric;
use App\Services\AuthorizationService;
use App\Services\FinanceService;
use App\Services\FinancialCalculationService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Support\UriTemplate;

class ProjectFinanceResource extends Resource implements HasUriTemplate
{
    protected string $name = 'project_finance';

    protected string $title = 'Tài chính dự án (Read-Only Snapshot)';

    protected string $description = 'Trả về bức tranh tài chính toàn diện (chỉ đọc) của dự án: dòng tiền, lãi/lỗ, ngân sách vs thực chi, công nợ thầu phụ, công nợ nhà cung cấp và tổng hợp doanh thu/chi phí.';

    protected string $mimeType = 'application/json';

    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('bedcrm://projects/{id}/finance');
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        AuthorizationService $authz,
        FinanceService $financeService,
        FinancialCalculationService $calculationService
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $projectId = (int) $request->get('id');
        if ($projectId <= 0) {
            return Response::error('Tham số project id không hợp lệ.');
        }

        $project = Project::with('contract')->find($projectId);
        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        $hasFinanceAccess = $authz->can($ctx->user, Permissions::FINANCE_VIEW, $project)
            || $authz->can($ctx->user, Permissions::COST_VIEW, $project);

        if (! $hasFinanceAccess) {
            return Response::error("Người dùng không có quyền 'finance.view' hoặc 'cost.view' cho dự án #{$project->id}.");
        }

        $latestEvm = ProjectEvmMetric::query()
            ->where('project_id', $project->id)
            ->orderByDesc('calculation_date')
            ->orderByDesc('id')
            ->first();

        return Response::json([
            'project' => [
                'id' => $project->id,
                'code' => $project->code,
                'name' => $project->name,
                'status' => $project->status,
                'contract' => $project->contract ? [
                    'id' => $project->contract->id,
                    'contract_value' => (float) ($project->contract->contract_value ?? 0),
                    'status' => $project->contract->status,
                ] : null,
            ],
            'calculation_summary' => [
                'revenue' => $calculationService->calculateRevenue($project),
                'costs' => $calculationService->calculateTotalCosts($project),
                'profit' => $calculationService->calculateProfit($project),
                'validation' => $calculationService->validateCalculation($project),
            ],
            'profit_loss' => $financeService->getProfitLoss($project->id),
            'budget_vs_actual' => $financeService->getBudgetVsActual($project->id),
            'cash_flow' => $financeService->getCashFlow($project->id),
            'subcontractor_debt' => $financeService->getSubcontractorDebt($project->id),
            'supplier_debt' => $financeService->getSupplierDebt($project->id),
            'latest_evm' => $latestEvm ? [
                'calculation_date' => $latestEvm->calculation_date?->toDateString(),
                'planned_value' => (float) $latestEvm->planned_value,
                'earned_value' => (float) $latestEvm->earned_value,
                'actual_cost' => (float) $latestEvm->actual_cost,
                'cpi' => $latestEvm->cost_performance_index !== null ? (float) $latestEvm->cost_performance_index : null,
                'spi' => $latestEvm->schedule_performance_index !== null ? (float) $latestEvm->schedule_performance_index : null,
                'cost_variance' => (float) $latestEvm->cost_variance,
                'schedule_variance' => (float) $latestEvm->schedule_variance,
                'estimate_at_completion' => $latestEvm->estimate_at_completion !== null ? (float) $latestEvm->estimate_at_completion : null,
                'budget_at_completion' => $latestEvm->budget_at_completion !== null ? (float) $latestEvm->budget_at_completion : null,
                'progress_percentage' => (float) $latestEvm->progress_percentage,
            ] : null,
        ]);
    }
}
