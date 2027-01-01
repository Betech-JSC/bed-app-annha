<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Read;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpRedactor;
use App\Models\Kpi;
use App\Models\Project;
use App\Services\AuthorizationService;
use App\Services\ZaloBot\Reports\BiFormattingHelper;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class HrKpiInspectTool extends Tool
{
    protected string $name = 'hr_kpi_inspect';

    protected string $title = 'Kiểm tra KPI nhân sự & dự án (Read-Only)';

    protected string $description = 'Tra cứu danh sách chỉ tiêu KPI (Kpi) theo dự án, nhân sự, trạng thái với quyền RBAC, đã redact toàn bộ thông tin nhạy cảm của User, có phân trang.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('Lọc theo ID dự án (tùy chọn).'),
            'user_id' => $schema->integer()->description('Lọc theo ID nhân sự được giao KPI (tùy chọn).'),
            'status' => $schema->string()->description('Lọc theo trạng thái KPI (tùy chọn).'),
            'search' => $schema->string()->description('Tìm kiếm theo tiêu đề hoặc mô tả KPI.'),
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

        $canView = $authz->can($ctx->user, Permissions::KPI_VIEW, $project)
            || $authz->can($ctx->user, Permissions::HR_EMPLOYEE_VIEW, $project);

        if (! $canView) {
            return Response::error("Người dùng không có quyền 'kpi.view' hoặc 'hr.employee.view'.");
        }

        $page = max(1, (int) $request->get('page', 1));
        $perPage = max(1, min(100, (int) $request->get('per_page', 20)));
        $userId = $request->get('user_id') !== null ? (int) $request->get('user_id') : null;
        $status = $request->get('status');
        $search = $request->get('search');

        $hasGlobalHr = BiFormattingHelper::isAdminBypass($ctx->user)
            || $authz->can($ctx->user, Permissions::HR_EMPLOYEE_VIEW, null);
        $hasKpiView = $authz->can($ctx->user, Permissions::KPI_VIEW, $project);

        $scopedProjectIds = null;
        if (! $project instanceof Project && ! $hasGlobalHr) {
            if ($hasKpiView) {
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
                    [Permissions::KPI_VIEW, Permissions::HR_EMPLOYEE_VIEW]
                );
            } else {
                $scopedProjectIds = [];
            }
        }

        /** @phpstan-ignore-next-line Kpi relation methods lack BelongsTo return typehints */
        $query = Kpi::query()
            ->with(['user', 'creator', 'project:id,name,code', 'parent:id,title'])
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

        if (is_string($status) && trim($status) !== '') {
            $query->where('status', trim($status));
        }

        if (is_string($search) && trim($search) !== '') {
            $keyword = trim($search);
            $query->where(function ($q) use ($keyword) {
                $q->where('title', 'like', "%{$keyword}%")
                    ->orWhere('description', 'like', "%{$keyword}%");
            });
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        $items = $paginator->getCollection()->map(function (Kpi $kpi): array {
            $target = (float) $kpi->target_value;
            $current = (float) $kpi->current_value;
            $progressPct = $target > 0 ? round(($current / $target) * 100, 2) : 0.0;

            return [
                'id' => $kpi->id,
                'parent_id' => $kpi->parent_id,
                'parent' => $kpi->parent ? [
                    'id' => $kpi->parent->id,
                    'title' => $kpi->parent->title,
                ] : null,
                'project_id' => $kpi->project_id,
                'project' => $kpi->project ? [
                    'id' => $kpi->project->id,
                    'code' => $kpi->project->code,
                    'name' => $kpi->project->name,
                ] : null,
                'user_id' => $kpi->user_id,
                'title' => $kpi->title,
                'description' => $kpi->description,
                'target_value' => $target,
                'current_value' => $current,
                'unit' => $kpi->unit,
                'progress_percentage' => $progressPct,
                'status' => $kpi->status,
                'start_date' => $kpi->start_date?->toDateString(),
                'end_date' => $kpi->end_date?->toDateString(),
                'user' => $kpi->user ? McpRedactor::redactUser($kpi->user) : null,
                'creator' => $kpi->creator ? McpRedactor::redactUser($kpi->creator) : null,
            ];
        })->values()->all();

        return Response::json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }
}
