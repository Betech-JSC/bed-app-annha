<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Read;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpRedactor;
use App\Models\Acceptance;
use App\Models\AcceptanceItem;
use App\Models\AcceptanceStage;
use App\Models\AdditionalCost;
use App\Models\Approval;
use App\Models\ApprovalLog;
use App\Models\AssetUsage;
use App\Models\Attendance;
use App\Models\ChangeRequest;
use App\Models\Contract;
use App\Models\Cost;
use App\Models\Defect;
use App\Models\Equipment;
use App\Models\EquipmentPurchase;
use App\Models\EquipmentRental;
use App\Models\MaterialBill;
use App\Models\MaterialTransaction;
use App\Models\Payroll;
use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectMaintenance;
use App\Models\ProjectPayment;
use App\Models\ProjectWarranty;
use App\Models\ScheduleAdjustment;
use App\Models\SubcontractorAcceptance;
use App\Models\SubcontractorPayment;
use App\Models\SupplierAcceptance;
use App\Models\User;
use App\Services\AuthorizationService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ApprovalQueueListTool extends Tool
{
    protected string $name = 'approval_queue_list';

    protected string $title = 'Hàng đợi phê duyệt & nghiệm thu (Read-Only)';

    protected string $description = 'Liệt kê các yêu cầu phê duyệt (Approval kèm ApprovalLog), nghiệm thu (Acceptance) và yêu cầu thay đổi (ChangeRequest) mà actor có quyền xem/duyệt, hỗ trợ lọc theo project_id, status và phân trang.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('Lọc theo ID dự án (tùy chọn).'),
            'status' => $schema->string()->description('Lọc theo trạng thái (VD: pending, approved, rejected, all; mặc định pending).'),
            'type' => $schema->string()->description('Loại đối tượng: all, approval, acceptance, change_request (mặc định all).'),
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
        if ($projectId !== null && $projectId > 0 && ! Project::whereKey($projectId)->exists()) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        $status = is_string($request->get('status')) && trim((string) $request->get('status')) !== ''
            ? strtolower(trim((string) $request->get('status')))
            : 'pending';
        $type = is_string($request->get('type')) && trim((string) $request->get('type')) !== ''
            ? strtolower(trim((string) $request->get('type')))
            : 'all';
        $page = max(1, (int) $request->get('page', 1));
        $perPage = max(1, min(100, (int) $request->get('per_page', 20)));

        $entries = [];

        if ($type === 'all' || $type === 'approval') {
            $approvalQuery = Approval::query()
                ->with(['project:id,name,code', 'user', 'lastActor', 'logs.user'])
                ->orderByDesc('updated_at');

            if ($projectId !== null && $projectId > 0) {
                $approvalQuery->where('project_id', $projectId);
            }

            if ($status !== 'all') {
                if ($status === 'pending') {
                    $approvalQuery->where(function ($q) {
                        $q->where('status', 'pending')
                            ->orWhere('status', 'like', 'pending%')
                            ->orWhereIn('status', ['submitted', 'under_review']);
                    });
                } else {
                    $approvalQuery->where('status', $status);
                }
            }

            foreach ($approvalQuery->limit(300)->get() as $approval) {
                if (! $this->canViewApproval($ctx->user, $approval, $authz)) {
                    continue;
                }

                $entries[] = [
                    'queue_type' => 'approval',
                    'id' => $approval->id,
                    'project_id' => $approval->project_id,
                    'project' => $approval->project ? [
                        'id' => $approval->project->id,
                        'code' => $approval->project->code,
                        'name' => $approval->project->name,
                    ] : null,
                    'approvable_type' => $approval->approvable_type,
                    'approvable_id' => $approval->approvable_id,
                    'status' => $approval->status,
                    'current_level' => $approval->current_level,
                    'summary' => $approval->summary,
                    'last_action' => $approval->last_action,
                    'metadata' => $approval->metadata,
                    'requester' => $approval->user ? McpRedactor::redactUser($approval->user) : null,
                    'last_actor' => $approval->lastActor ? McpRedactor::redactUser($approval->lastActor) : null,
                    'logs' => $approval->logs->map(fn (ApprovalLog $log): array => [
                        'id' => $log->id,
                        'action' => $log->action,
                        'from_status' => $log->from_status,
                        'to_status' => $log->to_status,
                        'notes' => $log->notes,
                        'created_at' => $log->created_at?->toIso8601String(),
                        'user' => $log->user ? McpRedactor::redactUser($log->user) : null,
                    ])->values()->all(),
                    'sort_at' => $approval->updated_at?->toIso8601String() ?? $approval->created_at?->toIso8601String() ?? '',
                ];
            }
        }

        if ($type === 'all' || $type === 'acceptance') {
            $acceptanceQuery = Acceptance::query()
                ->with(['project:id,name,code', 'submitter', 'supervisorApprover', 'customerApprover'])
                ->orderByDesc('updated_at');

            if ($projectId !== null && $projectId > 0) {
                $acceptanceQuery->where('project_id', $projectId);
            }

            if ($status !== 'all') {
                if ($status === 'pending') {
                    $acceptanceQuery->whereIn('workflow_status', ['submitted', 'pending', 'pending_supervisor', 'pending_pm', 'pending_customer', 'supervisor_approved']);
                } else {
                    $acceptanceQuery->where('workflow_status', $status);
                }
            }

            foreach ($acceptanceQuery->limit(300)->get() as $acceptance) {
                $pid = $acceptance->project_id;
                $allowed = $authz->can($ctx->user, Permissions::ACCEPTANCE_VIEW, $pid)
                    || $authz->can($ctx->user, Permissions::ACCEPTANCE_APPROVE_LEVEL_1, $pid)
                    || $authz->can($ctx->user, Permissions::ACCEPTANCE_APPROVE_LEVEL_2, $pid)
                    || $authz->can($ctx->user, Permissions::ACCEPTANCE_APPROVE_LEVEL_3, $pid);

                if (! $allowed) {
                    continue;
                }

                $entries[] = [
                    'queue_type' => 'acceptance',
                    'id' => $acceptance->id,
                    'project_id' => $acceptance->project_id,
                    'project' => $acceptance->project ? [
                        'id' => $acceptance->project->id,
                        'code' => $acceptance->project->code,
                        'name' => $acceptance->project->name,
                    ] : null,
                    'task_id' => $acceptance->task_id,
                    'name' => $acceptance->name,
                    'status' => $acceptance->workflow_status,
                    'submitted_at' => $acceptance->submitted_at?->toIso8601String(),
                    'submitter' => $acceptance->submitter ? McpRedactor::redactUser($acceptance->submitter) : null,
                    'supervisor_approver' => $acceptance->supervisorApprover ? McpRedactor::redactUser($acceptance->supervisorApprover) : null,
                    'customer_approver' => $acceptance->customerApprover ? McpRedactor::redactUser($acceptance->customerApprover) : null,
                    'sort_at' => $acceptance->updated_at?->toIso8601String() ?? $acceptance->created_at?->toIso8601String() ?? '',
                ];
            }
        }

        if ($type === 'all' || $type === 'change_request') {
            $crQuery = ChangeRequest::query()
                ->with(['project:id,name,code', 'requester', 'reviewer', 'approver'])
                ->orderByDesc('updated_at');

            if ($projectId !== null && $projectId > 0) {
                $crQuery->where('project_id', $projectId);
            }

            if ($status !== 'all') {
                if ($status === 'pending') {
                    $crQuery->whereIn('status', ['submitted', 'under_review', 'pending']);
                } else {
                    $crQuery->where('status', $status);
                }
            }

            foreach ($crQuery->limit(300)->get() as $cr) {
                $pid = $cr->project_id;
                $allowed = $authz->can($ctx->user, Permissions::CHANGE_REQUEST_VIEW, $pid)
                    || $authz->can($ctx->user, Permissions::CHANGE_REQUEST_APPROVE, $pid);

                if (! $allowed) {
                    continue;
                }

                $entries[] = [
                    'queue_type' => 'change_request',
                    'id' => $cr->id,
                    'project_id' => $cr->project_id,
                    'project' => $cr->project ? [
                        'id' => $cr->project->id,
                        'code' => $cr->project->code,
                        'name' => $cr->project->name,
                    ] : null,
                    'title' => $cr->title,
                    'change_type' => $cr->change_type,
                    'priority' => $cr->priority,
                    'status' => $cr->status,
                    'estimated_cost_impact' => $cr->estimated_cost_impact !== null ? (float) $cr->estimated_cost_impact : null,
                    'estimated_schedule_impact_days' => $cr->estimated_schedule_impact_days,
                    'requester' => $cr->requester ? McpRedactor::redactUser($cr->requester) : null,
                    'reviewer' => $cr->reviewer ? McpRedactor::redactUser($cr->reviewer) : null,
                    'approver' => $cr->approver ? McpRedactor::redactUser($cr->approver) : null,
                    'sort_at' => $cr->updated_at?->toIso8601String() ?? $cr->created_at?->toIso8601String() ?? '',
                ];
            }
        }

        usort($entries, fn (array $a, array $b): int => strcmp((string) $b['sort_at'], (string) $a['sort_at']));

        $total = count($entries);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;
        $paginated = array_slice($entries, $offset, $perPage);

        return Response::json([
            'data' => $paginated,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
                'filters' => [
                    'project_id' => $projectId,
                    'status' => $status,
                    'type' => $type,
                ],
            ],
        ]);
    }

    protected function canViewApproval(User $user, Approval $approval, AuthorizationService $authz): bool
    {
        $projectId = $approval->project_id;
        $type = ltrim((string) $approval->approvable_type, '\\');

        // Strict CRM 1:1 module-based permissions (no PROJECT_VIEW bypass shortcut).
        $requiredPermissions = match ($type) {
            Cost::class => $projectId === null
                ? [
                    Permissions::COMPANY_COST_VIEW,
                    Permissions::COMPANY_COST_APPROVE_MANAGEMENT,
                    Permissions::COMPANY_COST_APPROVE_ACCOUNTANT,
                ]
                : [
                    Permissions::COST_VIEW,
                    Permissions::COST_APPROVE_MANAGEMENT,
                    Permissions::COST_APPROVE_ACCOUNTANT,
                    Permissions::FINANCE_VIEW,
                ],
            MaterialBill::class, MaterialTransaction::class => [
                Permissions::MATERIAL_VIEW,
                Permissions::MATERIAL_APPROVE,
                Permissions::MATERIAL_APPROVE_MANAGEMENT,
                Permissions::MATERIAL_APPROVE_ACCOUNTANT,
            ],
            SubcontractorPayment::class, SubcontractorAcceptance::class => [
                Permissions::SUBCONTRACTOR_PAYMENT_VIEW,
                Permissions::SUBCONTRACTOR_PAYMENT_APPROVE,
                Permissions::SUBCONTRACTOR_PAYMENT_MARK_PAID,
                Permissions::SUBCONTRACTOR_VIEW,
                Permissions::SUBCONTRACTOR_APPROVE,
            ],
            AdditionalCost::class => [
                Permissions::ADDITIONAL_COST_VIEW,
                Permissions::ADDITIONAL_COST_APPROVE,
                Permissions::ADDITIONAL_COST_CONFIRM,
                Permissions::FINANCE_VIEW,
            ],
            ProjectPayment::class => [
                Permissions::PAYMENT_VIEW,
                Permissions::PAYMENT_APPROVE,
                Permissions::PAYMENT_CONFIRM,
                Permissions::FINANCE_VIEW,
            ],
            ProjectBudget::class => [
                Permissions::BUDGET_VIEW,
                Permissions::BUDGET_APPROVE,
                Permissions::FINANCE_VIEW,
            ],
            Contract::class => [
                Permissions::CONTRACT_VIEW,
                Permissions::CONTRACT_APPROVE_LEVEL_1,
                Permissions::CONTRACT_APPROVE_LEVEL_2,
                Permissions::FINANCE_VIEW,
            ],
            Equipment::class, EquipmentPurchase::class, EquipmentRental::class, AssetUsage::class => [
                Permissions::EQUIPMENT_VIEW,
                Permissions::EQUIPMENT_APPROVE,
                Permissions::COMPANY_ASSET_VIEW,
            ],
            SupplierAcceptance::class => [
                Permissions::SUPPLIER_ACCEPTANCE_VIEW,
                Permissions::SUPPLIER_VIEW,
                Permissions::SUPPLIER_CONTRACT_APPROVE,
            ],
            Acceptance::class, AcceptanceStage::class, AcceptanceItem::class => [
                Permissions::ACCEPTANCE_VIEW,
                Permissions::ACCEPTANCE_APPROVE_LEVEL_1,
                Permissions::ACCEPTANCE_APPROVE_LEVEL_2,
                Permissions::ACCEPTANCE_APPROVE_LEVEL_3,
            ],
            ChangeRequest::class => [
                Permissions::CHANGE_REQUEST_VIEW,
                Permissions::CHANGE_REQUEST_APPROVE,
            ],
            Attendance::class => [
                Permissions::ATTENDANCE_VIEW,
                Permissions::ATTENDANCE_APPROVE,
                Permissions::ATTENDANCE_MANAGE,
            ],
            Payroll::class => [
                Permissions::HR_SALARY_VIEW,
                Permissions::HR_SALARY_MANAGE,
            ],
            Defect::class => [
                Permissions::DEFECT_VIEW,
                Permissions::DEFECT_VERIFY,
            ],
            ProjectWarranty::class, ProjectMaintenance::class => [
                Permissions::WARRANTY_VIEW,
                Permissions::WARRANTY_APPROVE,
            ],
            ScheduleAdjustment::class => [
                Permissions::PROGRESS_VIEW,
                Permissions::PROGRESS_UPDATE,
                Permissions::GANTT_VIEW,
                Permissions::GANTT_UPDATE,
            ],
            default => [
                Permissions::SETTINGS_MANAGE,
                Permissions::PROJECT_MANAGE,
            ],
        };

        foreach ($requiredPermissions as $permission) {
            if ($authz->can($user, $permission, $projectId)) {
                return true;
            }
        }

        return false;
    }
}
