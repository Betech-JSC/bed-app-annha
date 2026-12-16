<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Models\Acceptance;
use App\Models\AdditionalCost;
use App\Models\Approval;
use App\Models\ChangeRequest;
use App\Models\Contract;
use App\Models\Cost;
use App\Models\Defect;
use App\Models\EquipmentRental;
use App\Models\MaterialBill;
use App\Models\Payroll;
use App\Models\ProjectBudget;
use App\Models\ProjectPayment;
use App\Models\ScheduleAdjustment;
use App\Models\SubcontractorPayment;
use App\Models\User;
use App\Services\AuthorizationService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Resource;

class PendingApprovalsResource extends Resource
{
    private const MAX_ITEMS_PER_BUCKET = 100;

    protected string $name = 'pending_approvals';

    protected string $title = 'Danh sách hồ sơ chờ phê duyệt';

    protected string $description = 'Trả về các bản ghi Approval, Acceptance và ChangeRequest đang chờ duyệt mà actor có quyền xem hoặc phê duyệt theo AuthorizationService.';

    protected string $uri = 'bedcrm://approvals/pending';

    protected string $mimeType = 'application/json';

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        AuthorizationService $authz
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $user = $ctx->user;

        $approvals = Approval::query()
            ->where('status', 'pending')
            ->with([
                'project:id,code,name',
                'user:id,name',
                'lastActor:id,name',
                'logs' => fn ($q) => $q->orderByDesc('created_at')->limit(5),
            ])
            ->orderByDesc('created_at')
            ->limit(self::MAX_ITEMS_PER_BUCKET)
            ->get()
            ->filter(fn (Approval $approval): bool => $this->canViewApproval($user, $approval, $authz))
            ->map(fn (Approval $approval): array => [
                'id' => $approval->id,
                'approvable_type' => $approval->approvable_type,
                'approvable_id' => $approval->approvable_id,
                'project_id' => $approval->project_id,
                'project' => $approval->project ? [
                    'id' => $approval->project->id,
                    'code' => $approval->project->code,
                    'name' => $approval->project->name,
                ] : null,
                'status' => $approval->status,
                'current_level' => $approval->current_level,
                'summary' => $approval->summary,
                'metadata' => $approval->metadata,
                'last_action' => $approval->last_action,
                'requested_by' => $approval->user?->name,
                'last_actor' => $approval->lastActor?->name,
                'recent_logs' => $approval->logs->map(fn ($log): array => [
                    'id' => $log->id,
                    'action' => $log->action ?? null,
                    'notes' => $log->notes ?? null,
                    'created_at' => $log->created_at?->toISOString(),
                ])->values()->all(),
                'created_at' => $approval->created_at?->toISOString(),
            ])
            ->values()
            ->all();

        $acceptances = Acceptance::query()
            ->whereIn('workflow_status', ['submitted', 'supervisor_approved'])
            ->with(['project:id,code,name', 'task:id,name', 'submitter:id,name'])
            ->orderByDesc('created_at')
            ->limit(self::MAX_ITEMS_PER_BUCKET)
            ->get()
            ->filter(fn (Acceptance $acceptance): bool => $this->canViewAcceptance($user, $acceptance, $authz))
            ->map(fn (Acceptance $acceptance): array => [
                'id' => $acceptance->id,
                'project_id' => $acceptance->project_id,
                'project' => $acceptance->project ? [
                    'id' => $acceptance->project->id,
                    'code' => $acceptance->project->code,
                    'name' => $acceptance->project->name,
                ] : null,
                'task_id' => $acceptance->task_id,
                'task_name' => $acceptance->task?->name,
                'name' => $acceptance->name,
                'workflow_status' => $acceptance->workflow_status,
                'submitted_by' => $acceptance->submitter?->name,
                'submitted_at' => $acceptance->submitted_at?->toISOString(),
                'notes' => $acceptance->notes,
                'created_at' => $acceptance->created_at?->toISOString(),
            ])
            ->values()
            ->all();

        $changeRequests = ChangeRequest::query()
            ->whereIn('status', ['submitted', 'under_review'])
            ->with(['project:id,code,name', 'requester:id,name'])
            ->orderByDesc('created_at')
            ->limit(self::MAX_ITEMS_PER_BUCKET)
            ->get()
            ->filter(fn (ChangeRequest $cr): bool => $this->canViewChangeRequest($user, $cr, $authz))
            ->map(fn (ChangeRequest $cr): array => [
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
                'requested_by' => $cr->requester?->name,
                'submitted_at' => $cr->submitted_at?->toISOString(),
                'created_at' => $cr->created_at?->toISOString(),
            ])
            ->values()
            ->all();

        return Response::json([
            'summary' => [
                'approvals_count' => count($approvals),
                'acceptances_count' => count($acceptances),
                'change_requests_count' => count($changeRequests),
                'total_pending' => count($approvals) + count($acceptances) + count($changeRequests),
            ],
            'approvals' => $approvals,
            'acceptances' => $acceptances,
            'change_requests' => $changeRequests,
        ]);
    }

    private function canViewApproval(User $user, Approval $approval, AuthorizationService $authz): bool
    {
        $projectId = $approval->project_id;
        $permissions = $this->permissionsForApprovableType((string) $approval->approvable_type);

        foreach ($permissions as $permission) {
            if ($authz->can($user, $permission, $projectId)) {
                return true;
            }
        }

        return false;
    }

    private function canViewAcceptance(User $user, Acceptance $acceptance, AuthorizationService $authz): bool
    {
        $permissions = [
            Permissions::ACCEPTANCE_VIEW,
            Permissions::ACCEPTANCE_APPROVE_LEVEL_1,
            Permissions::ACCEPTANCE_APPROVE_LEVEL_2,
            Permissions::ACCEPTANCE_APPROVE_LEVEL_3,
        ];

        foreach ($permissions as $permission) {
            if ($authz->can($user, $permission, $acceptance->project_id)) {
                return true;
            }
        }

        return false;
    }

    private function canViewChangeRequest(User $user, ChangeRequest $cr, AuthorizationService $authz): bool
    {
        return $authz->can($user, Permissions::CHANGE_REQUEST_VIEW, $cr->project_id)
            || $authz->can($user, Permissions::CHANGE_REQUEST_APPROVE, $cr->project_id);
    }

    /**
     * @return array<int, string>
     */
    private function permissionsForApprovableType(string $type): array
    {
        return match ($type) {
            Cost::class => [
                Permissions::COST_VIEW,
                Permissions::COST_APPROVE_MANAGEMENT,
                Permissions::COST_APPROVE_ACCOUNTANT,
                Permissions::COMPANY_COST_VIEW,
                Permissions::COMPANY_COST_APPROVE_MANAGEMENT,
                Permissions::COMPANY_COST_APPROVE_ACCOUNTANT,
            ],
            AdditionalCost::class => [
                Permissions::ADDITIONAL_COST_VIEW,
                Permissions::ADDITIONAL_COST_APPROVE,
                Permissions::ADDITIONAL_COST_CONFIRM,
            ],
            MaterialBill::class => [
                Permissions::MATERIAL_VIEW,
                Permissions::MATERIAL_APPROVE,
                Permissions::MATERIAL_APPROVE_MANAGEMENT,
                Permissions::MATERIAL_APPROVE_ACCOUNTANT,
            ],
            SubcontractorPayment::class => [
                Permissions::SUBCONTRACTOR_PAYMENT_VIEW,
                Permissions::SUBCONTRACTOR_PAYMENT_APPROVE,
                Permissions::SUBCONTRACTOR_PAYMENT_MARK_PAID,
            ],
            ProjectPayment::class => [
                Permissions::PAYMENT_VIEW,
                Permissions::PAYMENT_APPROVE,
                Permissions::PAYMENT_CONFIRM,
            ],
            Contract::class => [
                Permissions::CONTRACT_VIEW,
                Permissions::CONTRACT_APPROVE_LEVEL_1,
                Permissions::CONTRACT_APPROVE_LEVEL_2,
            ],
            ProjectBudget::class => [
                Permissions::BUDGET_VIEW,
                Permissions::BUDGET_APPROVE,
            ],
            EquipmentRental::class => [
                Permissions::EQUIPMENT_VIEW,
                Permissions::EQUIPMENT_APPROVE,
            ],
            Acceptance::class => [
                Permissions::ACCEPTANCE_VIEW,
                Permissions::ACCEPTANCE_APPROVE_LEVEL_1,
                Permissions::ACCEPTANCE_APPROVE_LEVEL_2,
                Permissions::ACCEPTANCE_APPROVE_LEVEL_3,
            ],
            ChangeRequest::class => [
                Permissions::CHANGE_REQUEST_VIEW,
                Permissions::CHANGE_REQUEST_APPROVE,
            ],
            Defect::class => [
                Permissions::DEFECT_VIEW,
                Permissions::DEFECT_VERIFY,
            ],
            ScheduleAdjustment::class => [
                Permissions::PROJECT_TASK_VIEW,
                Permissions::PROJECT_UPDATE,
            ],
            Payroll::class => [
                Permissions::HR_SALARY_VIEW,
                Permissions::HR_SALARY_MANAGE,
            ],
            default => [
                Permissions::PROJECT_VIEW,
            ],
        };
    }
}
