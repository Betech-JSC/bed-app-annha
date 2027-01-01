<?php

namespace App\Http\Controllers\Api;

use App\Constants\Permissions;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\CashflowAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CashflowApiController extends Controller
{
    use ApiAuthorization;

    public function __construct(
        private CashflowAnalyticsService $cashflowService
    ) {}

    /**
     * GET /api/finance/dashboard
     * Query params: project_id?, months?=12, limit?=15
     */
    public function dashboard(Request $request): JsonResponse
    {
        $rawProjectId = $request->query('project_id');
        $projectId = ($rawProjectId !== null && $rawProjectId !== '' && $rawProjectId !== 'all')
            ? (int) $rawProjectId
            : null;

        if ($projectId !== null) {
            Project::findOrFail($projectId);
        }

        $this->apiRequire($request->user(), Permissions::FINANCE_VIEW, $projectId);

        $months = max(1, min(36, (int) $request->query('months', 12)));
        $limit = max(1, min(100, (int) $request->query('limit', 15)));

        return response()->json([
            'success' => true,
            'data' => [
                'summary' => $this->cashflowService->getFinancialSummary($projectId),
                'project_cashflow_dual' => $this->cashflowService->getProjectCashflowDualChart($projectId, $months),
                'per_project_overview' => $this->cashflowService->getPerProjectOverviewChart($limit),
            ],
        ]);
    }

    /**
     * GET /api/projects/{projectId}/cash-flow-dual
     * Query params: months?=12
     */
    public function projectCashFlowDual(Request $request, int $projectId): JsonResponse
    {
        Project::findOrFail($projectId);
        $this->apiRequire($request->user(), Permissions::FINANCE_VIEW, $projectId);

        $months = max(1, min(36, (int) $request->query('months', 12)));

        return response()->json([
            'success' => true,
            'data' => [
                'summary' => $this->cashflowService->getFinancialSummary($projectId),
                'chart' => $this->cashflowService->getProjectCashflowDualChart($projectId, $months),
            ],
        ]);
    }
}
