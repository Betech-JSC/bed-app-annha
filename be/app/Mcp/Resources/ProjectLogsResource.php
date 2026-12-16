<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Models\Attachment;
use App\Models\ConstructionLog;
use App\Models\Defect;
use App\Models\Project;
use App\Models\ProjectComment;
use App\Models\ProjectRisk;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Support\UriTemplate;

class ProjectLogsResource extends Resource implements HasUriTemplate
{
    private const MAX_ITEMS_PER_ENTITY = 50;

    protected string $name = 'project_logs';

    protected string $title = 'Nhật ký thi công, Lỗi, Rủi ro & Bình luận';

    protected string $description = 'Trả về tối đa 50 bản ghi gần nhất cho mỗi nhóm: ConstructionLog, Defect, ProjectRisk và ProjectComment của dự án kèm metadata file đính kèm (không trả binary/base64).';

    protected string $mimeType = 'application/json';

    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('bedcrm://projects/{id}/logs');
    }

    public function handle(Request $request, McpAuthorizer $authorizer): Response
    {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $projectId = (int) $request->get('id');
        if ($projectId <= 0) {
            return Response::error('Tham số project id không hợp lệ.');
        }

        $project = Project::find($projectId);
        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        try {
            $authorizer->authorize($ctx, 'mcp:read', Permissions::PROJECT_VIEW, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $logsTotal = ConstructionLog::where('project_id', $project->id)->count();
        $constructionLogs = ConstructionLog::query()
            ->where('project_id', $project->id)
            ->with(['creator:id,name', 'task:id,name', 'attachments'])
            ->orderByDesc('log_date')
            ->orderByDesc('id')
            ->limit(self::MAX_ITEMS_PER_ENTITY)
            ->get()
            ->map(fn (ConstructionLog $log): array => [
                'id' => $log->id,
                'log_date' => $log->log_date?->toDateString(),
                'task_id' => $log->task_id,
                'task_name' => $log->task?->name,
                'weather' => $log->weather,
                'personnel_count' => $log->personnel_count,
                'completion_percentage' => (float) ($log->completion_percentage ?? 0),
                'shift' => $log->shift,
                'notes' => $log->notes,
                'issues' => $log->issues,
                'safety_notes' => $log->safety_notes,
                'delay_reason' => $log->delay_reason,
                'approval_status' => $log->approval_status,
                'created_by' => $log->creator?->name,
                'attachments' => $log->attachments->map(fn (Attachment $a): array => $this->formatAttachmentMeta($a))->values()->all(),
                'created_at' => $log->created_at?->toISOString(),
            ])
            ->all();

        $defectsTotal = Defect::where('project_id', $project->id)->count();
        $defects = Defect::query()
            ->where('project_id', $project->id)
            ->with(['task:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MAX_ITEMS_PER_ENTITY)
            ->get()
            ->map(fn (Defect $defect): array => [
                'id' => $defect->id,
                'task_id' => $defect->task_id,
                'task_name' => $defect->task?->name,
                'acceptance_stage_id' => $defect->acceptance_stage_id,
                'defect_type' => $defect->defect_type,
                'description' => $defect->description,
                'severity' => $defect->severity,
                'status' => $defect->status,
                'expected_completion_date' => $defect->expected_completion_date?->toDateString(),
                'reported_at' => $defect->reported_at?->toISOString(),
                'fixed_at' => $defect->fixed_at?->toISOString(),
                'verified_at' => $defect->verified_at?->toISOString(),
                'rejection_reason' => $defect->rejection_reason,
                'created_at' => $defect->created_at?->toISOString(),
            ])
            ->all();

        $risksTotal = ProjectRisk::where('project_id', $project->id)->count();
        $risks = ProjectRisk::query()
            ->where('project_id', $project->id)
            ->with(['owner:id,name', 'identifier:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MAX_ITEMS_PER_ENTITY)
            ->get()
            ->map(fn (ProjectRisk $risk): array => [
                'id' => $risk->id,
                'title' => $risk->title,
                'description' => $risk->description,
                'category' => $risk->category,
                'risk_type' => $risk->risk_type,
                'probability' => $risk->probability,
                'impact' => $risk->impact,
                'risk_score' => $risk->risk_score,
                'risk_level' => $risk->risk_level,
                'status' => $risk->status,
                'mitigation_plan' => $risk->mitigation_plan,
                'contingency_plan' => $risk->contingency_plan,
                'owner' => $risk->owner?->name,
                'identified_by' => $risk->identifier?->name,
                'identified_date' => $risk->identified_date?->toDateString(),
                'target_resolution_date' => $risk->target_resolution_date?->toDateString(),
                'resolved_date' => $risk->resolved_date?->toDateString(),
            ])
            ->all();

        $commentsTotal = ProjectComment::where('project_id', $project->id)->count();
        $comments = ProjectComment::query()
            ->where('project_id', $project->id)
            ->with(['user:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MAX_ITEMS_PER_ENTITY)
            ->get()
            ->map(fn (ProjectComment $comment): array => [
                'id' => $comment->id,
                'parent_id' => $comment->parent_id,
                'user' => $comment->user?->name,
                'content' => $comment->content,
                'created_at' => $comment->created_at?->toISOString(),
            ])
            ->all();

        return Response::json([
            'project' => [
                'id' => $project->id,
                'code' => $project->code,
                'name' => $project->name,
            ],
            'metadata' => [
                'limit_per_entity' => self::MAX_ITEMS_PER_ENTITY,
                'totals' => [
                    'construction_logs' => $logsTotal,
                    'defects' => $defectsTotal,
                    'risks' => $risksTotal,
                    'comments' => $commentsTotal,
                ],
                'returned' => [
                    'construction_logs' => count($constructionLogs),
                    'defects' => count($defects),
                    'risks' => count($risks),
                    'comments' => count($comments),
                ],
            ],
            'construction_logs' => $constructionLogs,
            'defects' => $defects,
            'risks' => $risks,
            'comments' => $comments,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatAttachmentMeta(Attachment $attachment): array
    {
        $rawUrl = (string) ($attachment->file_url ?? '');
        $url = $rawUrl !== ''
            ? (str_starts_with($rawUrl, 'http') ? $rawUrl : asset($rawUrl))
            : ($attachment->file_path ? asset('storage/'.ltrim((string) $attachment->file_path, '/')) : null);

        return [
            'id' => $attachment->id,
            'original_name' => $attachment->original_name ?? $attachment->file_name,
            'mime_type' => $attachment->mime_type,
            'file_size' => (int) ($attachment->file_size ?? 0),
            'url' => $url,
            'resource_uri' => "bedcrm://attachments/{$attachment->id}",
        ];
    }
}
