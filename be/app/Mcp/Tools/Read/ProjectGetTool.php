<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Read;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpRedactor;
use App\Models\Project;
use App\Models\ProjectPersonnel;
use App\Services\AuthorizationService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ProjectGetTool extends Tool
{
    protected string $name = 'projects_get';

    protected string $title = 'Chi tiết dự án (Read-Only)';

    protected string $description = 'Lấy chi tiết 1 dự án bao gồm tiến độ (ProjectProgress), chỉ số EVM mới nhất, hợp đồng, nhân sự (đã redact) và thống kê tổng quan.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('ID của dự án cần xem chi tiết.')->required(),
        ];
    }

    public function handle(Request $request, McpAuthorizer $authorizer, AuthorizationService $authz): Response
    {
        $projectId = (int) $request->get('project_id', 0);

        if ($projectId <= 0) {
            return Response::error('Tham số project_id là bắt buộc và phải lớn hơn 0.');
        }

        $project = Project::query()
            ->with([
                'progress',
                'contract',
                'customer',
                'projectManager',
                'supervisor',
                'personnel.user',
            ])
            ->withCount([
                'phases',
                'tasks',
                'defects',
                'risks',
                'changeRequests',
                'subcontractors',
                'constructionLogs',
            ])
            ->find($projectId);

        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read', Permissions::PROJECT_VIEW, $project);
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $canViewEvm = $authz->can($ctx->user, Permissions::EVM_VIEW, $project)
            || $authz->can($ctx->user, Permissions::FINANCE_VIEW, $project);
        $canViewContract = $authz->can($ctx->user, Permissions::CONTRACT_VIEW, $project)
            || $authz->can($ctx->user, Permissions::FINANCE_VIEW, $project);

        $latestEvm = $canViewEvm
            ? $project->evmMetrics()
                ->orderByDesc('calculation_date')
                ->orderByDesc('id')
                ->first()
            : null;

        $personnel = $project->personnel->map(function (ProjectPersonnel $member): array {
            return [
                'id' => $member->id,
                'user_id' => $member->user_id,
                'role_id' => $member->role_id,
                'assigned_at' => $member->created_at?->toIso8601String(),
                'user' => $member->user ? McpRedactor::redactUser($member->user) : null,
            ];
        })->values()->all();

        return Response::json([
            'project' => [
                'id' => $project->id,
                'uuid' => $project->uuid,
                'code' => $project->code,
                'name' => $project->name,
                'description' => $project->description,
                'status' => $project->status,
                'start_date' => $project->start_date?->toDateString(),
                'end_date' => $project->end_date?->toDateString(),
                'created_at' => $project->created_at?->toIso8601String(),
                'updated_at' => $project->updated_at?->toIso8601String(),
            ],
            'progress' => $project->progress ? [
                'overall_percentage' => (float) $project->progress->overall_percentage,
                'calculated_from' => $project->progress->calculated_from,
                'last_calculated_at' => $project->progress->last_calculated_at?->toIso8601String(),
            ] : null,
            'latest_evm' => $latestEvm ? [
                'id' => $latestEvm->id,
                'calculation_date' => $latestEvm->calculation_date?->toDateString(),
                'planned_value' => (float) $latestEvm->planned_value,
                'earned_value' => (float) $latestEvm->earned_value,
                'actual_cost' => (float) $latestEvm->actual_cost,
                'cost_performance_index' => $latestEvm->cost_performance_index !== null ? (float) $latestEvm->cost_performance_index : null,
                'schedule_performance_index' => $latestEvm->schedule_performance_index !== null ? (float) $latestEvm->schedule_performance_index : null,
                'cost_variance' => $latestEvm->cost_variance !== null ? (float) $latestEvm->cost_variance : null,
                'schedule_variance' => $latestEvm->schedule_variance !== null ? (float) $latestEvm->schedule_variance : null,
                'estimate_at_completion' => $latestEvm->estimate_at_completion !== null ? (float) $latestEvm->estimate_at_completion : null,
                'estimate_to_complete' => $latestEvm->estimate_to_complete !== null ? (float) $latestEvm->estimate_to_complete : null,
                'variance_at_completion' => $latestEvm->variance_at_completion !== null ? (float) $latestEvm->variance_at_completion : null,
                'budget_at_completion' => $latestEvm->budget_at_completion !== null ? (float) $latestEvm->budget_at_completion : null,
                'progress_percentage' => $latestEvm->progress_percentage !== null ? (float) $latestEvm->progress_percentage : null,
                'notes' => $latestEvm->notes,
            ] : null,
            'contract' => ($canViewContract && $project->contract) ? [
                'id' => $project->contract->id,
                'contract_value' => (float) $project->contract->contract_value,
                'status' => $project->contract->status,
                'signed_date' => $project->contract->signed_date?->toDateString(),
            ] : null,
            'customer' => $project->customer ? McpRedactor::redactUser($project->customer) : null,
            'project_manager' => $project->projectManager ? McpRedactor::redactUser($project->projectManager) : null,
            'supervisor' => $project->supervisor ? McpRedactor::redactUser($project->supervisor) : null,
            'personnel' => $personnel,
            'summary_counts' => [
                'phases' => (int) ($project->phases_count ?? 0),
                'tasks' => (int) ($project->tasks_count ?? 0),
                'defects' => (int) ($project->defects_count ?? 0),
                'risks' => (int) ($project->risks_count ?? 0),
                'change_requests' => (int) ($project->change_requests_count ?? 0),
                'subcontractors' => (int) ($project->subcontractors_count ?? 0),
                'construction_logs' => (int) ($project->construction_logs_count ?? 0),
            ],
        ]);
    }
}
