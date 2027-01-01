<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Read;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpRedactor;
use App\Models\ActivityLog;
use App\Models\Project;
use App\Services\AuthorizationService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ActivityLogQueryTool extends Tool
{
    protected string $name = 'activity_log_query';

    protected string $title = 'Tra cứu nhật ký hoạt động & MCP Audit (Read-Only)';

    protected string $description = 'Truy vấn bảng activity_logs (hỗ trợ lọc log_type=mcp_audit, project_id, user_id, action, subject_type, khoảng thời gian, tìm kiếm và phân trang).';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'log_type' => $schema->string()->description('Loại nhật ký (VD: mcp_audit, audit).'),
            'project_id' => $schema->integer()->description('Lọc theo ID dự án (tùy chọn).'),
            'user_id' => $schema->integer()->description('Lọc theo ID người thực hiện (tùy chọn).'),
            'action' => $schema->string()->description('Lọc theo hành động (VD: created, updated, approved, rejected).'),
            'subject_type' => $schema->string()->description('Lọc theo tên class model đối tượng (tùy chọn).'),
            'search' => $schema->string()->description('Từ khóa tìm kiếm trong mã bản ghi, tên người dùng hoặc mô tả.'),
            'date_from' => $schema->string()->description('Từ ngày (YYYY-MM-DD, tùy chọn).'),
            'date_to' => $schema->string()->description('Đến ngày (YYYY-MM-DD, tùy chọn).'),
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

        // CRM 1:1 parity: global activity log strictly requires SETTINGS_MANAGE or SETTINGS_VIEW.
        if ($project instanceof Project) {
            $canView = $authz->can($ctx->user, Permissions::SETTINGS_MANAGE, $project)
                || $authz->can($ctx->user, Permissions::SETTINGS_VIEW, $project)
                || $authz->can($ctx->user, Permissions::REPORT_VIEW, $project)
                || $authz->can($ctx->user, Permissions::LOG_VIEW, $project)
                || $authz->can($ctx->user, Permissions::PROJECT_VIEW, $project);
        } else {
            $canView = $authz->can($ctx->user, Permissions::SETTINGS_MANAGE)
                || $authz->can($ctx->user, Permissions::SETTINGS_VIEW);
        }

        if (! $canView) {
            $msg = $project instanceof Project
                ? "Người dùng không có quyền xem nhật ký hoạt động của dự án #{$project->id}."
                : "Người dùng không có quyền xem nhật ký hệ thống toàn cục ('settings.manage' hoặc 'settings.view').";

            return Response::error($msg);
        }

        $page = max(1, (int) $request->get('page', 1));
        $perPage = max(1, min(100, (int) $request->get('per_page', 20)));
        $logType = $request->get('log_type');
        $userId = $request->get('user_id') !== null ? (int) $request->get('user_id') : null;
        $action = $request->get('action');
        $subjectType = $request->get('subject_type');
        $search = $request->get('search');
        $dateFrom = $request->get('date_from');
        $dateTo = $request->get('date_to');

        $query = ActivityLog::query()
            ->with(['user', 'project:id,name,code'])
            ->latest('created_at')
            ->orderByDesc('id');

        if (is_string($logType) && trim($logType) !== '') {
            $query->where('log_type', trim($logType));
        }

        if ($project instanceof Project) {
            $query->where('project_id', $project->id);
        }

        if ($userId !== null && $userId > 0) {
            $query->where('user_id', $userId);
        }

        if (is_string($action) && trim($action) !== '') {
            $query->where('action', trim($action));
        }

        if (is_string($subjectType) && trim($subjectType) !== '') {
            $query->where('subject_type', trim($subjectType));
        }

        if (is_string($search) && trim($search) !== '') {
            $keyword = trim($search);
            $query->where(function ($q) use ($keyword) {
                $q->where('subject_code', 'like', "%{$keyword}%")
                    ->orWhere('user_name', 'like', "%{$keyword}%")
                    ->orWhere('description', 'like', "%{$keyword}%");
            });
        }

        if (is_string($dateFrom) && trim($dateFrom) !== '') {
            $query->whereDate('created_at', '>=', trim($dateFrom));
        }

        if (is_string($dateTo) && trim($dateTo) !== '') {
            $query->whereDate('created_at', '<=', trim($dateTo));
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        $items = $paginator->getCollection()->map(function (ActivityLog $log): array {
            return [
                'id' => $log->id,
                'log_type' => $log->log_type,
                'action' => $log->action,
                'subject_type' => $log->subject_type,
                'subject_id' => $log->subject_id,
                'subject_code' => $log->subject_code,
                'project_id' => $log->project_id,
                'project' => $log->project ? [
                    'id' => $log->project->id,
                    'code' => $log->project->code,
                    'name' => $log->project->name,
                ] : null,
                'user_id' => $log->user_id,
                'user_name' => $log->user_name,
                'user_email' => $log->user_email,
                'user_role' => $log->user_role,
                'user' => $log->user ? McpRedactor::redactUser($log->user) : null,
                'description' => $log->description,
                'old_values' => $log->old_values,
                'new_values' => $log->new_values,
                'created_at' => $log->created_at?->toIso8601String(),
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
