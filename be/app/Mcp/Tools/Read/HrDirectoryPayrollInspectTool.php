<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Read;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpRedactor;
use App\Models\Department;
use App\Models\Payroll;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class HrDirectoryPayrollInspectTool extends Tool
{
    private const VALID_SECTIONS = ['employees', 'customers', 'departments', 'payrolls'];

    protected string $name = 'hr_directory_payroll_inspect';

    protected string $title = 'Tra cứu danh bạ nhân sự, khách hàng, phòng ban & bảng lương (Read-Only)';

    protected string $description = 'Tra cứu danh sách nhân sự (employees), khách hàng (customers), phòng ban (departments) và bảng lương (payrolls) có lọc, tổng hợp và phân trang. Áp dụng RBAC chặt chẽ (hr.employee.view cho danh bạ/phòng ban, hr.salary.view cho bảng lương) và redact toàn bộ thông tin nhạy cảm của User.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'section' => $schema->string()
                ->enum(self::VALID_SECTIONS)
                ->description('Phần dữ liệu cần tra cứu: employees (mặc định), customers, departments, payrolls.'),
            'search' => $schema->string()->description('Từ khóa tìm kiếm theo tên, email, số điện thoại, mã phòng ban hoặc mã phiếu lương.'),
            'department_id' => $schema->integer()->description('Lọc theo ID phòng ban (tùy chọn).'),
            'month' => $schema->integer()->description('Tháng bảng lương (1-12, áp dụng cho section=payrolls).')->min(1)->max(12),
            'year' => $schema->integer()->description('Năm bảng lương (VD: 2026, áp dụng cho section=payrolls).')->min(2000)->max(2100),
            'status' => $schema->string()->description('Lọc theo trạng thái (trạng thái phòng ban, trạng thái KYC/user hoặc trạng thái phiếu lương).'),
            'page' => $schema->integer()->description('Số trang (mặc định 1).')->min(1),
            'per_page' => $schema->integer()->description('Số bản ghi mỗi trang (mặc định 20, tối đa 100).')->min(1)->max(100),
        ];
    }

    public function handle(Request $request, McpAuthorizer $authorizer): Response
    {
        $section = strtolower(trim((string) $request->get('section', 'employees')));
        if ($section === '') {
            $section = 'employees';
        }
        if (! in_array($section, self::VALID_SECTIONS, true)) {
            return Response::error('Tham số section không hợp lệ. Chỉ chấp nhận: '.implode(', ', self::VALID_SECTIONS).'.');
        }

        $requiredPermission = $section === 'payrolls'
            ? Permissions::HR_SALARY_VIEW
            : Permissions::HR_EMPLOYEE_VIEW;

        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read', $requiredPermission);
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $page = max(1, (int) $request->get('page', 1));
        $perPage = max(1, min(100, (int) $request->get('per_page', 20)));
        $search = is_string($request->get('search')) && trim((string) $request->get('search')) !== ''
            ? trim((string) $request->get('search'))
            : null;
        $departmentId = $request->get('department_id') !== null && (int) $request->get('department_id') > 0
            ? (int) $request->get('department_id')
            : null;
        $status = is_string($request->get('status')) && trim((string) $request->get('status')) !== ''
            ? trim((string) $request->get('status'))
            : null;
        $month = $request->get('month') !== null ? (int) $request->get('month') : null;
        $year = $request->get('year') !== null ? (int) $request->get('year') : null;

        if ($month !== null && ($month < 1 || $month > 12)) {
            return Response::error('Tham số month phải nằm trong khoảng 1 đến 12.');
        }

        if ($year !== null && ($year < 2000 || $year > 2100)) {
            return Response::error('Tham số year không hợp lệ.');
        }

        return match ($section) {
            'customers' => $this->handleUsers('customer', 'customers', $search, $departmentId, $status, $page, $perPage),
            'departments' => $this->handleDepartments($search, $departmentId, $status, $page, $perPage),
            'payrolls' => $this->handlePayrolls($search, $departmentId, $month, $year, $status, $page, $perPage),
            default => $this->handleUsers('employee', 'employees', $search, $departmentId, $status, $page, $perPage),
        };
    }

    private function handleUsers(
        string $userType,
        string $section,
        ?string $search,
        ?int $departmentId,
        ?string $status,
        int $page,
        int $perPage
    ): Response {
        $query = User::query()
            ->where('user_type', $userType)
            ->with(['department:id,name,code', 'roles:id,name'])
            ->orderBy('name')
            ->orderBy('id');

        if ($search !== null) {
            $query->where(function ($q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        if ($departmentId !== null) {
            $query->where('department_id', $departmentId);
        }

        if ($status !== null) {
            $query->where('kyc_status', $status);
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        $users = $paginator->getCollection()->map(function (User $user): array {
            $redacted = McpRedactor::redactUser($user);
            $redacted['department'] = $user->department ? [
                'id' => $user->department->id,
                'code' => $user->department->code,
                'name' => $user->department->name,
            ] : null;
            $redacted['roles'] = $user->roles->map(fn ($role): array => [
                'id' => $role->id,
                'name' => $role->name,
            ])->values()->all();

            return $redacted;
        })->values()->all();

        return Response::json([
            'section' => $section,
            'summary' => [
                'total_matched' => $paginator->total(),
                'employees_total' => User::where('user_type', 'employee')->count(),
                'customers_total' => User::where('user_type', 'customer')->count(),
            ],
            'data' => $users,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    private function handleDepartments(
        ?string $search,
        ?int $departmentId,
        ?string $status,
        int $page,
        int $perPage
    ): Response {
        $query = Department::query()
            ->with(['manager', 'parent:id,name,code'])
            ->withCount('employees')
            ->orderBy('name')
            ->orderBy('id');

        if ($search !== null) {
            $query->where(function ($q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if ($departmentId !== null) {
            $query->where('id', $departmentId);
        }

        if ($status !== null) {
            $query->where('status', $status);
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        $departments = $paginator->getCollection()->map(function (Department $dept): array {
            return [
                'id' => $dept->id,
                'code' => $dept->code,
                'name' => $dept->name,
                'description' => $dept->description,
                'status' => $dept->status,
                'parent_id' => $dept->parent_id,
                'parent' => $dept->parent ? [
                    'id' => $dept->parent->id,
                    'code' => $dept->parent->code,
                    'name' => $dept->parent->name,
                ] : null,
                'manager_id' => $dept->manager_id,
                'manager' => $dept->manager ? McpRedactor::redactUser($dept->manager) : null,
                'member_count' => (int) ($dept->employees_count ?? 0),
                'stored_employee_count' => (int) ($dept->employee_count ?? 0),
                'created_at' => $dept->created_at?->toIso8601String(),
                'updated_at' => $dept->updated_at?->toIso8601String(),
            ];
        })->values()->all();

        return Response::json([
            'section' => 'departments',
            'summary' => [
                'total_matched' => $paginator->total(),
            ],
            'data' => $departments,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    private function handlePayrolls(
        ?string $search,
        ?int $departmentId,
        ?int $month,
        ?int $year,
        ?string $status,
        int $page,
        int $perPage
    ): Response {
        $query = Payroll::query()
            ->with(['user.department:id,name,code', 'project:id,code,name', 'managementApprover', 'accountantApprover'])
            ->orderByDesc('period_start')
            ->orderByDesc('id');

        if ($search !== null) {
            $query->where(function ($q) use ($search): void {
                $q->where('payroll_number', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search): void {
                        $uq->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%");
                    });
            });
        }

        if ($departmentId !== null) {
            $query->whereHas('user', function ($uq) use ($departmentId): void {
                $uq->where('department_id', $departmentId);
            });
        }

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($year !== null && $month !== null) {
            $start = Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
            $end = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();
            $query->whereDate('period_start', '>=', $start)
                ->whereDate('period_start', '<=', $end);
        } elseif ($year !== null) {
            $query->whereYear('period_start', $year);
        } elseif ($month !== null) {
            $query->whereMonth('period_start', $month);
        }

        $summaryQuery = clone $query;
        $pendingCount = (clone $query)
            ->whereIn('status', ['pending_management', 'pending_accountant', 'pending_management_revert'])
            ->count();

        $summary = [
            'total_records' => (clone $summaryQuery)->count(),
            'pending_count' => $pendingCount,
            'total_base_salary' => (float) (clone $summaryQuery)->sum('base_salary'),
            'total_bonus_amount' => (float) (clone $summaryQuery)->sum('bonus_amount'),
            'total_allowance_amount' => (float) (clone $summaryQuery)->sum('allowance_amount'),
            'total_deductions' => (float) (clone $summaryQuery)->sum('deductions'),
            'total_tax' => (float) (clone $summaryQuery)->sum('tax'),
            'total_gross_salary' => (float) (clone $summaryQuery)->sum('gross_salary'),
            'total_net_salary' => (float) (clone $summaryQuery)->sum('net_salary'),
        ];

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        $payrolls = $paginator->getCollection()->map(function (Payroll $payroll): array {
            return [
                'id' => $payroll->id,
                'payroll_number' => $payroll->payroll_number,
                'user_id' => $payroll->user_id,
                'project_id' => $payroll->project_id,
                'period_type' => $payroll->period_type,
                'period_start' => $payroll->period_start?->toDateString(),
                'period_end' => $payroll->period_end?->toDateString(),
                'base_salary' => (float) ($payroll->base_salary ?? 0),
                'total_hours' => (float) ($payroll->total_hours ?? 0),
                'overtime_hours' => (float) ($payroll->overtime_hours ?? 0),
                'overtime_rate' => (float) ($payroll->overtime_rate ?? 0),
                'bonus_amount' => (float) ($payroll->bonus_amount ?? 0),
                'allowance_amount' => (float) ($payroll->allowance_amount ?? 0),
                'deductions' => (float) ($payroll->deductions ?? 0),
                'gross_salary' => (float) ($payroll->gross_salary ?? 0),
                'tax' => (float) ($payroll->tax ?? 0),
                'social_insurance_amount' => (float) ($payroll->social_insurance_amount ?? 0),
                'health_insurance_amount' => (float) ($payroll->health_insurance_amount ?? 0),
                'unemployment_insurance_amount' => (float) ($payroll->unemployment_insurance_amount ?? 0),
                'net_salary' => (float) ($payroll->net_salary ?? 0),
                'status' => $payroll->status,
                'rejected_reason' => $payroll->rejected_reason,
                'calculated_at' => $payroll->calculated_at?->toIso8601String(),
                'management_approved_at' => $payroll->management_approved_at?->toIso8601String(),
                'accountant_approved_at' => $payroll->accountant_approved_at?->toIso8601String(),
                'paid_at' => $payroll->paid_at?->toIso8601String(),
                'notes' => $payroll->notes,
                'project' => $payroll->project ? [
                    'id' => $payroll->project->id,
                    'code' => $payroll->project->code,
                    'name' => $payroll->project->name,
                ] : null,
                'user' => $payroll->user ? McpRedactor::redactUser($payroll->user) : null,
                'management_approver' => $payroll->managementApprover ? McpRedactor::redactUser($payroll->managementApprover) : null,
                'accountant_approver' => $payroll->accountantApprover ? McpRedactor::redactUser($payroll->accountantApprover) : null,
            ];
        })->values()->all();

        return Response::json([
            'section' => 'payrolls',
            'summary' => $summary,
            'data' => $payrolls,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }
}
