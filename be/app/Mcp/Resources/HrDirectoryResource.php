<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpRedactor;
use App\Models\Department;
use App\Models\Payroll;
use App\Models\User;
use App\Services\AuthorizationService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Resource;

class HrDirectoryResource extends Resource
{
    protected string $name = 'hr_directory';

    protected string $title = 'Danh bạ nhân sự & Phòng ban (Redacted)';

    protected string $description = 'Trả về danh sách nhân sự (đã loại bỏ PII/secrets qua McpRedactor::redactUser) và phòng ban. Chỉ bao gồm tổng hợp bảng lương (Payroll) khi actor có quyền hr.salary.view.';

    protected string $uri = 'bedcrm://hr/directory';

    protected string $mimeType = 'application/json';

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        AuthorizationService $authz
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read', Permissions::HR_EMPLOYEE_VIEW);
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $users = User::query()
            ->with(['department:id,name,code'])
            ->orderBy('name')
            ->get()
            ->map(function (User $user): array {
                $redacted = McpRedactor::redactUser($user);
                $redacted['roles'] = $user->roles()
                    ->select(['roles.id', 'roles.name'])
                    ->get()
                    ->map(fn ($role): array => [
                        'id' => $role->id,
                        'name' => $role->name,
                    ])
                    ->all();

                return $redacted;
            })
            ->values()
            ->all();

        $departments = Department::query()
            ->select(['id', 'name', 'code', 'parent_id', 'manager_id', 'employee_count', 'status'])
            ->orderBy('name')
            ->get()
            ->toArray();

        $canViewSalary = $authz->can($ctx->user, Permissions::HR_SALARY_VIEW);
        $payrollSummary = null;

        if ($canViewSalary) {
            $recentPayrolls = Payroll::query()
                ->with(['user:id,name', 'project:id,code,name'])
                ->orderByDesc('period_end')
                ->orderByDesc('id')
                ->limit(50)
                ->get();

            $payrollSummary = [
                'total_records' => Payroll::query()->count(),
                'total_gross_salary' => (float) Payroll::query()->sum('gross_salary'),
                'total_net_salary' => (float) Payroll::query()->sum('net_salary'),
                'recent_payrolls' => $recentPayrolls->map(fn (Payroll $payroll): array => [
                    'id' => $payroll->id,
                    'payroll_number' => $payroll->payroll_number,
                    'user_id' => $payroll->user_id,
                    'user_name' => $payroll->user?->name,
                    'project_id' => $payroll->project_id,
                    'project_name' => $payroll->project?->name,
                    'period_type' => $payroll->period_type,
                    'period_start' => $payroll->period_start?->toDateString(),
                    'period_end' => $payroll->period_end?->toDateString(),
                    'gross_salary' => (float) ($payroll->gross_salary ?? 0),
                    'net_salary' => (float) ($payroll->net_salary ?? 0),
                    'status' => $payroll->status,
                ])->all(),
            ];
        }

        return Response::json([
            'summary' => [
                'employees_count' => count($users),
                'departments_count' => count($departments),
                'payroll_access_granted' => $canViewSalary,
            ],
            'employees' => $users,
            'departments' => $departments,
            'payroll_summary' => $payrollSummary,
        ]);
    }
}
