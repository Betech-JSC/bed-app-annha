<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Constants\Permissions;
use App\Http\Controllers\Controller;
use App\Services\CrmReportAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller cho nhóm menu "Báo cáo" đầu sidebar (5 báo cáo tổng quan — strictly READ-ONLY):
 *  - GET /reports/projects       -> Crm/Reports/Projects
 *  - GET /reports/cashflow       -> Crm/Reports/Cashflow
 *  - GET /reports/materials      -> Crm/Reports/Materials
 *  - GET /reports/subcontractors -> Crm/Reports/Subcontractors
 *  - GET /reports/suppliers      -> Crm/Reports/Suppliers
 */
class CrmReportsController extends Controller
{
    use CrmAuthorization;

    public function __construct(
        private readonly CrmReportAnalyticsService $reportService
    ) {}

    /**
     * Báo cáo tổng quan dự án
     */
    public function projects(Request $request): Response
    {
        $user = Auth::guard('admin')->user();
        $this->requireAnyPermission($user, [
            Permissions::REPORT_VIEW,
            Permissions::PROJECT_VIEW,
            Permissions::DASHBOARD_VIEW,
        ]);

        return Inertia::render(
            'Crm/Reports/Projects',
            $this->reportService->getProjectsOverviewReport($request->only(['status', 'search', 'months']))
        );
    }

    /**
     * Báo cáo tổng quan dòng tiền
     */
    public function cashflow(Request $request): Response
    {
        $user = Auth::guard('admin')->user();
        $this->requireAnyPermission($user, [
            Permissions::REPORT_VIEW,
            Permissions::REPORT_FINANCIAL,
            Permissions::OPERATIONS_DASHBOARD_VIEW,
        ]);

        return Inertia::render(
            'Crm/Reports/Cashflow',
            $this->reportService->getCashflowOverviewReport($request->only(['range', 'include_payroll']), true)
        );
    }

    /**
     * Realtime JSON polling endpoint for /reports/cashflow (same SSOT payload & RBAC).
     */
    public function cashflowRealtimeData(Request $request): JsonResponse
    {
        $user = Auth::guard('admin')->user();
        $this->requireAnyPermission($user, [
            Permissions::REPORT_VIEW,
            Permissions::REPORT_FINANCIAL,
            Permissions::OPERATIONS_DASHBOARD_VIEW,
        ]);

        $payload = $this->reportService->getCashflowOverviewReport($request->only(['range', 'include_payroll']), false);
        $payload['updated_at'] = now()->toIso8601String();

        return response()->json($payload);
    }

    /**
     * Báo cáo tổng quan vật tư
     */
    public function materials(Request $request): Response
    {
        $user = Auth::guard('admin')->user();
        $this->requireAnyPermission($user, [
            Permissions::REPORT_VIEW,
            Permissions::MATERIAL_VIEW,
        ]);

        return Inertia::render(
            'Crm/Reports/Materials',
            $this->reportService->getMaterialsOverviewReport($request->only(['project_id', 'search', 'months']))
        );
    }

    /**
     * Báo cáo tổng quan nhà thầu phụ
     */
    public function subcontractors(Request $request): Response
    {
        $user = Auth::guard('admin')->user();
        $this->requireAnyPermission($user, [
            Permissions::REPORT_VIEW,
            Permissions::SUBCONTRACTOR_VIEW,
        ]);

        return Inertia::render(
            'Crm/Reports/Subcontractors',
            $this->reportService->getSubcontractorsOverviewReport(
                $request->only(['project_id', 'progress_status', 'payment_status', 'search'])
            )
        );
    }

    /**
     * Báo cáo tổng quan nhà cung cấp
     */
    public function suppliers(Request $request): Response
    {
        $user = Auth::guard('admin')->user();
        $this->requireAnyPermission($user, [
            Permissions::REPORT_VIEW,
            Permissions::SUPPLIER_VIEW,
        ]);

        return Inertia::render(
            'Crm/Reports/Suppliers',
            $this->reportService->getSuppliersOverviewReport(
                $request->only(['category', 'search', 'debt_only', 'status', 'months'])
            )
        );
    }

    /**
     * Allow access when user is super admin or holds ANY permission in the list.
     *
     * @param  mixed  $user
     * @param  array<int, string>  $permissions
     */
    private function requireAnyPermission($user, array $permissions): void
    {
        foreach ($permissions as $permission) {
            if ($this->crmCan($user, $permission)) {
                return;
            }
        }

        abort(403, 'Bạn không có quyền truy cập báo cáo này.');
    }
}
