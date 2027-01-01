<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Read;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpRedactor;
use App\Models\Attendance;
use App\Models\Project;
use App\Models\ShiftAssignment;
use App\Services\AuthorizationService;
use App\Services\ZaloBot\Reports\BiFormattingHelper;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class HrAttendanceInspectTool extends Tool
{
    protected string $name = 'hr_attendance_inspect';

    protected string $title = 'Kiểm tra chấm công & phân ca (Read-Only)';

    protected string $description = 'Tra cứu dữ liệu chấm công (Attendance) và phân ca làm việc (ShiftAssignment / WorkShift) theo quyền RBAC, đã redact toàn bộ thông tin nhạy cảm của User, có phân trang.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('Lọc theo ID dự án (tùy chọn).'),
            'user_id' => $schema->integer()->description('Lọc theo ID nhân sự (tùy chọn).'),
            'date_from' => $schema->string()->description('Từ ngày (YYYY-MM-DD, tùy chọn).'),
            'date_to' => $schema->string()->description('Đến ngày (YYYY-MM-DD, tùy chọn).'),
            'status' => $schema->string()->description('Trạng thái chấm công (present, absent, late, half_day, leave, holiday).'),
            'workflow_status' => $schema->string()->description('Trạng thái duyệt (draft, submitted, approved, rejected).'),
            'include_shifts' => $schema->boolean()->description('Có kèm danh sách phân ca làm việc hay không (mặc định true).'),
            'page' => $schema->integer()->description('Số trang (mặc định 1).')->min(1),
            'per_page' => $schema->integer()->description('Số bản ghi mỗi trang (mặc định 20, tối đa 100).')->min(1)->max(100),
        ];
    }

    public function handle(Request $request, McpAuthorizer $authorizer, AuthorizationService $authz): Response
    {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $projectId = $request->get('project_id') !== null ? (int) $request->get('project_id') : null;
        $project = null;

        if ($projectId !== null && $projectId > 0) {
            $project = Project::find($projectId);
            if (! $project instanceof Project) {
                return Response::error("Không tìm thấy dự án #{$projectId}.");
            }
        }

        $canView = $authz->can($ctx->user, Permissions::ATTENDANCE_VIEW, $project)
            || $authz->can($ctx->user, Permissions::HR_EMPLOYEE_VIEW, $project);

        if (! $canView) {
            return Response::error("Người dùng không có quyền 'attendance.view' hoặc 'hr.employee.view'.");
        }

        $page = max(1, (int) $request->get('page', 1));
        $perPage = max(1, min(100, (int) $request->get('per_page', 20)));
        $userId = $request->get('user_id') !== null ? (int) $request->get('user_id') : null;
        $dateFrom = is_string($request->get('date_from')) && trim((string) $request->get('date_from')) !== ''
            ? trim((string) $request->get('date_from'))
            : null;
        $dateTo = is_string($request->get('date_to')) && trim((string) $request->get('date_to')) !== ''
            ? trim((string) $request->get('date_to'))
            : null;
        $status = $request->get('status');
        $workflowStatus = $request->get('workflow_status');
        $includeShifts = (bool) $request->get('include_shifts', true);

        $hasGlobalHr = BiFormattingHelper::isAdminBypass($ctx->user)
            || $authz->can($ctx->user, Permissions::HR_EMPLOYEE_VIEW, null);

        $scopedProjectIds = null;
        if (! $project instanceof Project && ! $hasGlobalHr) {
            $uid = $ctx->user->id;
            $assignedIds = Project::query()
                ->where(function ($q) use ($uid): void {
                    $q->where('customer_id', $uid)
                        ->orWhere('project_manager_id', $uid)
                        ->orWhere('supervisor_id', $uid)
                        ->orWhereHas('personnel', fn ($pq) => $pq->where('user_id', $uid));
                })
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $scopedProjectIds = BiFormattingHelper::filterProjectIdsByPermissions(
                $ctx->user,
                $assignedIds,
                [Permissions::ATTENDANCE_VIEW, Permissions::HR_EMPLOYEE_VIEW]
            );
        }

        $query = Attendance::query()
            ->with(['user', 'project:id,name,code', 'approver'])
            ->orderByDesc('work_date')
            ->orderByDesc('id');

        if ($project instanceof Project) {
            $query->where('project_id', $project->id);
        } elseif ($scopedProjectIds !== null) {
            if ($scopedProjectIds !== []) {
                $query->where(function ($q) use ($scopedProjectIds, $ctx): void {
                    $q->whereIn('project_id', $scopedProjectIds)
                        ->orWhere('user_id', $ctx->user->id);
                });
            } else {
                $query->where('user_id', $ctx->user->id);
            }
        }

        if ($userId !== null && $userId > 0) {
            $query->where('user_id', $userId);
        }

        if ($dateFrom !== null) {
            $query->whereDate('work_date', '>=', $dateFrom);
        }

        if ($dateTo !== null) {
            $query->whereDate('work_date', '<=', $dateTo);
        }

        if (is_string($status) && trim($status) !== '') {
            $query->where('status', trim($status));
        }

        if (is_string($workflowStatus) && trim($workflowStatus) !== '') {
            $query->where('workflow_status', trim($workflowStatus));
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        $attendances = $paginator->getCollection()->map(function (Attendance $att): array {
            return [
                'id' => $att->id,
                'user_id' => $att->user_id,
                'project_id' => $att->project_id,
                'work_date' => $att->work_date?->toDateString(),
                'check_in' => $att->check_in,
                'check_out' => $att->check_out,
                'hours_worked' => (float) $att->hours_worked,
                'overtime_hours' => (float) $att->overtime_hours,
                'status' => $att->status,
                'workflow_status' => $att->workflow_status,
                'check_in_method' => $att->check_in_method,
                'note' => $att->note,
                'approved_at' => $att->approved_at?->toIso8601String(),
                'project' => $att->project ? [
                    'id' => $att->project->id,
                    'code' => $att->project->code,
                    'name' => $att->project->name,
                ] : null,
                'user' => $att->user ? McpRedactor::redactUser($att->user) : null,
                'approver' => $att->approver ? McpRedactor::redactUser($att->approver) : null,
            ];
        })->values()->all();

        $payload = [
            'data' => $attendances,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ];

        if ($includeShifts) {
            $shiftQuery = ShiftAssignment::query()
                ->with(['workShift', 'user', 'project:id,name,code', 'assigner'])
                ->orderByDesc('assigned_date')
                ->orderByDesc('id');

            if ($project instanceof Project) {
                $shiftQuery->where('project_id', $project->id);
            } elseif ($scopedProjectIds !== null) {
                if ($scopedProjectIds !== []) {
                    $shiftQuery->where(function ($q) use ($scopedProjectIds, $ctx): void {
                        $q->whereIn('project_id', $scopedProjectIds)
                            ->orWhere('user_id', $ctx->user->id);
                    });
                } else {
                    $shiftQuery->where('user_id', $ctx->user->id);
                }
            }

            if ($userId !== null && $userId > 0) {
                $shiftQuery->where('user_id', $userId);
            }

            if ($dateFrom !== null) {
                $shiftQuery->whereDate('assigned_date', '>=', $dateFrom);
            }

            if ($dateTo !== null) {
                $shiftQuery->whereDate('assigned_date', '<=', $dateTo);
            }

            $shiftPaginator = $shiftQuery->paginate($perPage, ['*'], 'shift_page', $page);

            $payload['shift_assignments'] = [
                'data' => $shiftPaginator->getCollection()->map(function (ShiftAssignment $sa): array {
                    return [
                        'id' => $sa->id,
                        'project_id' => $sa->project_id,
                        'user_id' => $sa->user_id,
                        'assigned_date' => $sa->assigned_date?->toDateString(),
                        'status' => $sa->status,
                        'note' => $sa->note,
                        'work_shift' => $sa->workShift ? [
                            'id' => $sa->workShift->id,
                            'name' => $sa->workShift->name,
                            'start_time' => $sa->workShift->start_time,
                            'end_time' => $sa->workShift->end_time,
                            'break_hours' => (float) $sa->workShift->break_hours,
                            'is_overtime_shift' => (bool) $sa->workShift->is_overtime_shift,
                        ] : null,
                        'project' => $sa->project ? [
                            'id' => $sa->project->id,
                            'code' => $sa->project->code,
                            'name' => $sa->project->name,
                        ] : null,
                        'user' => $sa->user ? McpRedactor::redactUser($sa->user) : null,
                        'assigner' => $sa->assigner ? McpRedactor::redactUser($sa->assigner) : null,
                    ];
                })->values()->all(),
                'meta' => [
                    'current_page' => $shiftPaginator->currentPage(),
                    'per_page' => $shiftPaginator->perPage(),
                    'total' => $shiftPaginator->total(),
                    'last_page' => $shiftPaginator->lastPage(),
                ],
            ];
        }

        return Response::json($payload);
    }
}
