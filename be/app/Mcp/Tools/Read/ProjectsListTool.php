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
use App\Models\ProjectEvmMetric;
use App\Services\AuthorizationService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ProjectsListTool extends Tool
{
    protected string $name = 'projects_list';

    protected string $title = 'Danh sách dự án (Read-Only)';

    protected string $description = 'Liệt kê danh sách dự án theo quyền RBAC (project.view) kèm lọc trạng thái, tìm kiếm và phân trang.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'status' => $schema->string()->description('Lọc theo trạng thái dự án (VD: planning, in_progress, completed, cancelled).'),
            'search' => $schema->string()->description('Từ khóa tìm kiếm theo tên hoặc mã dự án.'),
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

        $page = max(1, (int) $request->get('page', 1));
        $perPage = max(1, min(100, (int) $request->get('per_page', 20)));
        $status = $request->get('status');
        $search = $request->get('search');

        $query = Project::query()
            ->with([
                'progress',
                'customer',
                'projectManager',
                'supervisor',
            ])
            ->orderByDesc('id');

        if (is_string($status) && trim($status) !== '') {
            $query->where('status', trim($status));
        }

        if (is_string($search) && trim($search) !== '') {
            $keyword = trim($search);
            $query->where(function ($q) use ($keyword) {
                $q->where('name', 'like', "%{$keyword}%")
                    ->orWhere('code', 'like', "%{$keyword}%");
            });
        }

        $hasGlobalView = $ctx->user->isSuperAdmin()
            || $ctx->user->hasPermission(Permissions::PROJECT_MANAGE)
            || $ctx->user->hasPermission(Permissions::SETTINGS_MANAGE)
            || $ctx->user->hasPermission(Permissions::PROJECT_VIEW);

        if (! $hasGlobalView) {
            $userId = $ctx->user->id;
            $query->where(function ($q) use ($userId) {
                $q->where('customer_id', $userId)
                    ->orWhere('project_manager_id', $userId)
                    ->orWhere('supervisor_id', $userId)
                    ->orWhereHas('personnel', function ($pq) use ($userId) {
                        $pq->where('user_id', $userId);
                    });
            });
        }

        $candidates = $query->get()->filter(
            fn (Project $project): bool => $authz->can($ctx->user, Permissions::PROJECT_VIEW, $project)
        )->values();

        $total = $candidates->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $slice = $candidates->forPage($page, $perPage)->values();

        $evmAllowedProjectIds = $slice
            ->filter(fn (Project $project): bool => $authz->can($ctx->user, Permissions::EVM_VIEW, $project)
                || $authz->can($ctx->user, Permissions::FINANCE_VIEW, $project))
            ->pluck('id')
            ->all();

        $latestEvmByProject = [];

        if ($evmAllowedProjectIds !== []) {
            $evmRows = ProjectEvmMetric::query()
                ->whereIn('project_id', $evmAllowedProjectIds)
                ->orderByDesc('calculation_date')
                ->orderByDesc('id')
                ->get();

            foreach ($evmRows as $evm) {
                if (! isset($latestEvmByProject[$evm->project_id])) {
                    $latestEvmByProject[$evm->project_id] = [
                        'calculation_date' => $evm->calculation_date?->toDateString(),
                        'planned_value' => (float) $evm->planned_value,
                        'earned_value' => (float) $evm->earned_value,
                        'actual_cost' => (float) $evm->actual_cost,
                        'cpi' => $evm->cost_performance_index !== null ? (float) $evm->cost_performance_index : null,
                        'spi' => $evm->schedule_performance_index !== null ? (float) $evm->schedule_performance_index : null,
                        'progress_percentage' => $evm->progress_percentage !== null ? (float) $evm->progress_percentage : null,
                    ];
                }
            }
        }

        $items = $slice->map(function (Project $project) use ($latestEvmByProject): array {
            return [
                'id' => $project->id,
                'uuid' => $project->uuid,
                'code' => $project->code,
                'name' => $project->name,
                'status' => $project->status,
                'start_date' => $project->start_date?->toDateString(),
                'end_date' => $project->end_date?->toDateString(),
                'progress' => $project->progress ? [
                    'overall_percentage' => (float) $project->progress->overall_percentage,
                    'calculated_from' => $project->progress->calculated_from,
                    'last_calculated_at' => $project->progress->last_calculated_at?->toIso8601String(),
                ] : null,
                'latest_evm' => $latestEvmByProject[$project->id] ?? null,
                'customer' => $project->customer ? McpRedactor::redactUser($project->customer) : null,
                'project_manager' => $project->projectManager ? McpRedactor::redactUser($project->projectManager) : null,
                'supervisor' => $project->supervisor ? McpRedactor::redactUser($project->supervisor) : null,
            ];
        })->all();

        return Response::json([
            'data' => $items,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
            ],
        ]);
    }
}
