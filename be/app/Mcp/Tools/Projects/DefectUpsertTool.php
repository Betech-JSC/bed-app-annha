<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Projects;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuditLogger;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpDryRunSandbox;
use App\Mcp\Support\McpFieldWhitelist;
use App\Models\Defect;
use App\Models\Project;
use App\Observers\DefectObserver;
use App\Services\DefectService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class DefectUpsertTool extends Tool
{
    protected string $name = 'defect_upsert';

    protected string $title = 'Tạo, cập nhật hoặc chuyển trạng thái lỗi (Defect)';

    protected string $description = 'Tạo mới/cập nhật lỗi thi công (action=upsert) hoặc chuyển trạng thái (in_progress, fixed, verified) qua DefectService, ghi nhận DefectHistory, hỗ trợ dry_run không bắn push notification từ DefectObserver.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('ID dự án (bắt buộc).')->required(),
            'defect_id' => $schema->integer()->description('ID lỗi cần cập nhật hoặc chuyển trạng thái (bắt buộc khi action != upsert).'),
            'task_id' => $schema->integer()->description('ID công việc WBS liên quan (tùy chọn).'),
            'acceptance_stage_id' => $schema->integer()->description('ID đợt/hạng mục nghiệm thu liên quan (tùy chọn).'),
            'acceptance_template_id' => $schema->integer()->description('ID mẫu nghiệm thu liên quan (tùy chọn).'),
            'defect_type' => $schema->string()->description('Loại lỗi (tùy chọn, mặc định other).'),
            'description' => $schema->string()->description('Mô tả chi tiết lỗi (bắt buộc khi tạo mới).'),
            'severity' => $schema->string()->enum(['low', 'medium', 'high', 'critical'])->description('Mức độ nghiêm trọng: low, medium, high, critical.'),
            'violated_criteria_ids' => $schema->array()->items($schema->integer())->description('Danh sách ID tiêu chí nghiệm thu bị vi phạm.'),
            'action' => $schema->string()->enum(['upsert', 'in_progress', 'fixed', 'verified'])->description('Hành động: upsert (mặc định), in_progress, fixed, verified.'),
            'dry_run' => $schema->boolean()->description('Nếu true, mô phỏng ghi và rollback DB, chặn toàn bộ thông báo đẩy từ DefectObserver.'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        DefectService $defectService,
        McpDryRunSandbox $sandbox
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:write');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $allowedFields = [
            'project_id',
            'defect_id',
            'task_id',
            'acceptance_stage_id',
            'acceptance_template_id',
            'defect_type',
            'description',
            'severity',
            'violated_criteria_ids',
            'action',
            'dry_run',
        ];

        $rules = [
            'project_id' => ['required', 'integer', 'min:1'],
            'defect_id' => ['nullable', 'integer', 'min:1'],
            'task_id' => ['nullable', 'integer', 'min:1'],
            'acceptance_stage_id' => ['nullable', 'integer', 'min:1'],
            'acceptance_template_id' => ['nullable', 'integer', 'min:1'],
            'defect_type' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string'],
            'severity' => ['nullable', 'string', 'in:low,medium,high,critical'],
            'violated_criteria_ids' => ['nullable', 'array'],
            'action' => ['nullable', 'string', 'in:upsert,in_progress,fixed,verified'],
            'dry_run' => ['nullable', 'boolean'],
        ];

        try {
            $validated = McpFieldWhitelist::validateAndFilter($request->all(), $rules, $allowedFields, true);
        } catch (ValidationException $e) {
            return Response::error('Dữ liệu đầu vào không hợp lệ: '.$e->getMessage());
        }

        $violatedCriteriaIds = null;
        if (array_key_exists('violated_criteria_ids', $validated) && is_array($validated['violated_criteria_ids'])) {
            $violatedCriteriaIds = [];
            foreach ($validated['violated_criteria_ids'] as $cid) {
                if (! is_int($cid) && ! (is_string($cid) && ctype_digit($cid))) {
                    return Response::error('Danh sách violated_criteria_ids phải chỉ gồm số nguyên dương.');
                }
                $idInt = (int) $cid;
                if ($idInt <= 0) {
                    return Response::error('Danh sách violated_criteria_ids phải chỉ gồm số nguyên dương.');
                }
                $violatedCriteriaIds[] = $idInt;
            }
            $violatedCriteriaIds = array_values(array_unique($violatedCriteriaIds));
        }

        $projectId = (int) $validated['project_id'];
        $project = Project::find($projectId);

        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        $action = (string) ($validated['action'] ?? 'upsert');
        $existingDefect = null;

        if (! empty($validated['defect_id'])) {
            $defectId = (int) $validated['defect_id'];
            $existingDefect = Defect::query()
                ->where('project_id', $project->id)
                ->find($defectId);

            if (! $existingDefect instanceof Defect) {
                return Response::error("Không tìm thấy lỗi #{$defectId} thuộc dự án #{$project->id}.");
            }
        }

        if ($action !== 'upsert' && ! $existingDefect instanceof Defect) {
            return Response::error("Tham số defect_id là bắt buộc khi action='{$action}'.");
        }

        if ($action === 'upsert' && ! $existingDefect instanceof Defect && empty($validated['description'])) {
            return Response::error('Tham số description là bắt buộc khi tạo lỗi mới.');
        }

        if ($action === 'verified' && $existingDefect instanceof Defect && $existingDefect->status !== 'fixed') {
            return Response::error("Chỉ có thể xác nhận (verified) lỗi đang ở trạng thái 'fixed' (hiện tại: '{$existingDefect->status}').");
        }

        $permission = match (true) {
            $action === 'verified' => Permissions::DEFECT_VERIFY,
            $action === 'upsert' && ! $existingDefect instanceof Defect => Permissions::DEFECT_CREATE,
            default => Permissions::DEFECT_UPDATE,
        };

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);

        $oldValues = $existingDefect instanceof Defect ? [
            'status' => $existingDefect->status,
            'severity' => $existingDefect->severity,
            'description' => $existingDefect->description,
            'task_id' => $existingDefect->task_id,
        ] : null;

        $upsertPayload = ['project_id' => $project->id];
        foreach (['task_id', 'acceptance_stage_id', 'acceptance_template_id', 'defect_type', 'description', 'severity'] as $field) {
            if (array_key_exists($field, $validated)) {
                $upsertPayload[$field] = $validated[$field];
            }
        }
        if ($violatedCriteriaIds !== null) {
            $upsertPayload['violated_criteria_ids'] = $violatedCriteriaIds;
        }

        $execute = function () use ($action, $defectService, $upsertPayload, $existingDefect, $ctx): array {
            if ($action === 'upsert') {
                $defect = $defectService->upsertDefect($upsertPayload, $existingDefect, $ctx->user);
            } else {
                /** @var Defect $target */
                $target = $existingDefect;
                $defectService->transitionStatus($target, $action, $ctx->user);
                /** @var Defect $defect */
                $defect = $target->fresh();
            }

            $defect->load(['histories', 'violatedCriteria']);

            return [
                'model' => $defect,
                'data' => $this->formatDefect($defect),
            ];
        };

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($execute): array {
                    // Ensure DefectObserver resolves fresh with NullNotificationService inside sandbox
                    app()->forgetInstance(DefectObserver::class);
                    $outcome = $execute();

                    return $outcome['data'];
                });

                app()->forgetInstance(DefectObserver::class);

                return Response::json([
                    'dry_run' => true,
                    'action' => $action === 'upsert' ? ($existingDefect instanceof Defect ? 'update' : 'create') : $action,
                    'preview' => $sandboxResult['result'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'suppressed_events' => $sandboxResult['suppressed_events'],
                ]);
            }

            $outcome = $execute();
            /** @var Defect $defect */
            $defect = $outcome['model'];
            $formatted = $outcome['data'];

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $defect,
                arguments: $validated,
                oldValues: $oldValues,
                newValues: $formatted,
                description: "MCP {$action} lỗi #{$defect->id} (dự án #{$project->id})",
                projectId: $project->id,
            );

            return Response::json([
                'dry_run' => false,
                'action' => $action === 'upsert' ? ($existingDefect instanceof Defect ? 'update' : 'create') : $action,
                'defect' => $formatted,
            ]);
        } catch (\Throwable $e) {
            return Response::error($e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatDefect(Defect $defect): array
    {
        return [
            'id' => $defect->id,
            'uuid' => $defect->uuid,
            'project_id' => $defect->project_id,
            'task_id' => $defect->task_id,
            'acceptance_stage_id' => $defect->acceptance_stage_id,
            'acceptance_template_id' => $defect->acceptance_template_id,
            'defect_type' => $defect->defect_type,
            'description' => $defect->description,
            'severity' => $defect->severity,
            'status' => $defect->status,
            'reported_by' => $defect->reported_by,
            'fixed_by' => $defect->fixed_by,
            'verified_by' => $defect->verified_by,
            'violated_criteria_ids' => $defect->violatedCriteria->pluck('id')->map(fn ($id): int => (int) $id)->values()->all(),
            'histories_count' => $defect->histories->count(),
            'latest_history' => $defect->histories->sortByDesc('id')->first() ? [
                'action' => $defect->histories->sortByDesc('id')->first()->action,
                'old_status' => $defect->histories->sortByDesc('id')->first()->old_status,
                'new_status' => $defect->histories->sortByDesc('id')->first()->new_status,
            ] : null,
        ];
    }
}
