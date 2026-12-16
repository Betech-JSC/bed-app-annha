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
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Resource;

class ProjectsResource extends Resource
{
    protected string $name = 'projects_list';

    protected string $title = 'Danh sách dự án (BED CRM)';

    protected string $description = 'Trả về danh sách dự án mà actor có quyền project.view kèm tiến độ (ProjectProgress) và chỉ số EVM gần nhất (ProjectEvmMetric).';

    protected string $uri = 'bedcrm://projects';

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

        $projects = Project::query()
            ->with([
                'progress',
                'customer:id,name,email',
                'projectManager:id,name,email',
                'supervisor:id,name,email',
            ])
            ->orderByDesc('updated_at')
            ->get()
            ->filter(fn (Project $project): bool => $authz->can($ctx->user, Permissions::PROJECT_VIEW, $project))
            ->values();

        $projectIds = $projects->pluck('id')->all();

        $latestEvmByProject = $projectIds === []
            ? collect()
            : ProjectEvmMetric::query()
                ->whereIn('project_id', $projectIds)
                ->orderByDesc('calculation_date')
                ->orderByDesc('id')
                ->get()
                ->groupBy('project_id')
                ->map(fn ($group) => $group->first());

        $items = $projects->map(function (Project $project) use ($latestEvmByProject): array {
            /** @var ProjectEvmMetric|null $evm */
            $evm = $latestEvmByProject->get($project->id);

            return [
                'id' => $project->id,
                'uuid' => $project->uuid,
                'code' => $project->code,
                'name' => $project->name,
                'status' => $project->status,
                'start_date' => $project->start_date?->toDateString(),
                'end_date' => $project->end_date?->toDateString(),
                'customer' => $project->customer ? [
                    'id' => $project->customer->id,
                    'name' => $project->customer->name,
                    'email' => $project->customer->email,
                ] : null,
                'project_manager' => $project->projectManager ? [
                    'id' => $project->projectManager->id,
                    'name' => $project->projectManager->name,
                    'email' => $project->projectManager->email,
                ] : null,
                'supervisor' => $project->supervisor ? [
                    'id' => $project->supervisor->id,
                    'name' => $project->supervisor->name,
                    'email' => $project->supervisor->email,
                ] : null,
                'progress' => $project->progress ? [
                    'overall_percentage' => (float) $project->progress->overall_percentage,
                    'calculated_from' => $project->progress->calculated_from,
                    'last_calculated_at' => $project->progress->last_calculated_at?->toISOString(),
                ] : null,
                'latest_evm' => $evm ? [
                    'calculation_date' => $evm->calculation_date?->toDateString(),
                    'planned_value' => (float) $evm->planned_value,
                    'earned_value' => (float) $evm->earned_value,
                    'actual_cost' => (float) $evm->actual_cost,
                    'cpi' => $evm->cost_performance_index !== null ? (float) $evm->cost_performance_index : null,
                    'spi' => $evm->schedule_performance_index !== null ? (float) $evm->schedule_performance_index : null,
                    'cost_variance' => (float) $evm->cost_variance,
                    'schedule_variance' => (float) $evm->schedule_variance,
                    'estimate_at_completion' => $evm->estimate_at_completion !== null ? (float) $evm->estimate_at_completion : null,
                    'budget_at_completion' => $evm->budget_at_completion !== null ? (float) $evm->budget_at_completion : null,
                    'progress_percentage' => (float) $evm->progress_percentage,
                ] : null,
            ];
        })->all();

        return Response::json([
            'total' => count($items),
            'projects' => $items,
        ]);
    }
}
