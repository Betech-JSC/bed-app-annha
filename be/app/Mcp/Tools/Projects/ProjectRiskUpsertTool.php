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
use App\Models\Project;
use App\Models\ProjectRisk;
use App\Services\ProjectRiskService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class ProjectRiskUpsertTool extends Tool
{
    protected string $name = 'project_risk_upsert';

    protected string $title = 'Tạo, cập nhật hoặc đóng rủi ro dự án';

    protected string $description = 'Tạo mới (mặc định status=identified), cập nhật hoặc đánh dấu đã xử lý (resolve=true) rủi ro dự án qua ProjectRiskService, hỗ trợ dry_run và ghi nhận mcp_audit.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('ID dự án (bắt buộc).')->required(),
            'risk_id' => $schema->integer()->description('ID rủi ro cần cập nhật/đóng (tùy chọn; bỏ trống để tạo mới).'),
            'title' => $schema->string()->description('Tiêu đề rủi ro (bắt buộc khi tạo mới).'),
            'description' => $schema->string()->description('Mô tả chi tiết rủi ro.'),
            'category' => $schema->string()->enum(['schedule', 'cost', 'quality', 'scope', 'resource', 'technical', 'external', 'other'])->description('Phân loại rủi ro.'),
            'probability' => $schema->string()->enum(['very_low', 'low', 'medium', 'high', 'very_high'])->description('Xác suất xảy ra rủi ro.'),
            'impact' => $schema->string()->enum(['very_low', 'low', 'medium', 'high', 'very_high'])->description('Mức độ tác động của rủi ro.'),
            'mitigation_plan' => $schema->string()->description('Kế hoạch giảm thiểu rủi ro.'),
            'resolve' => $schema->boolean()->description('Nếu true, đánh dấu rủi ro đã xử lý (status=closed, resolved_date=now).'),
            'dry_run' => $schema->boolean()->description('Nếu true, mô phỏng ghi và rollback toàn bộ DB.'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        ProjectRiskService $riskService,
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
            'risk_id',
            'title',
            'description',
            'category',
            'probability',
            'impact',
            'mitigation_plan',
            'resolve',
            'dry_run',
        ];

        $rules = [
            'project_id' => ['required', 'integer', 'min:1'],
            'risk_id' => ['nullable', 'integer', 'min:1'],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'category' => ['nullable', 'string', 'in:schedule,cost,quality,scope,resource,technical,external,other'],
            'probability' => ['nullable', 'string', 'in:very_low,low,medium,high,very_high'],
            'impact' => ['nullable', 'string', 'in:very_low,low,medium,high,very_high'],
            'mitigation_plan' => ['nullable', 'string'],
            'resolve' => ['nullable', 'boolean'],
            'dry_run' => ['nullable', 'boolean'],
        ];

        try {
            $validated = McpFieldWhitelist::validateAndFilter($request->all(), $rules, $allowedFields, true);
        } catch (ValidationException $e) {
            return Response::error('Dữ liệu đầu vào không hợp lệ: '.$e->getMessage());
        }

        $projectId = (int) $validated['project_id'];
        $project = Project::find($projectId);

        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        $existingRisk = null;
        if (! empty($validated['risk_id'])) {
            $riskId = (int) $validated['risk_id'];
            $existingRisk = ProjectRisk::query()
                ->where('project_id', $project->id)
                ->find($riskId);

            if (! $existingRisk instanceof ProjectRisk) {
                return Response::error("Không tìm thấy rủi ro #{$riskId} thuộc dự án #{$project->id}.");
            }
        }

        if (! $existingRisk instanceof ProjectRisk && empty($validated['title'])) {
            return Response::error('Tham số title là bắt buộc khi tạo rủi ro mới.');
        }

        $permission = $existingRisk instanceof ProjectRisk
            ? Permissions::PROJECT_RISK_UPDATE
            : Permissions::PROJECT_RISK_CREATE;

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $shouldResolve = (bool) ($validated['resolve'] ?? false);

        // Build safe DB payload (excluding non-column fields like risk_id, resolve, dry_run)
        $servicePayload = ['project_id' => $project->id];
        foreach (['title', 'description', 'category', 'probability', 'impact', 'mitigation_plan'] as $field) {
            if (array_key_exists($field, $validated)) {
                $servicePayload[$field] = $validated[$field];
            }
        }

        // Enforce default status = 'identified' on creation
        if (! $existingRisk instanceof ProjectRisk) {
            $servicePayload['status'] = 'identified';
        }

        $oldValues = $existingRisk instanceof ProjectRisk ? [
            'title' => $existingRisk->title,
            'category' => $existingRisk->category,
            'probability' => $existingRisk->probability,
            'impact' => $existingRisk->impact,
            'status' => $existingRisk->status,
            'mitigation_plan' => $existingRisk->mitigation_plan,
        ] : null;

        $execute = function () use ($riskService, $servicePayload, $existingRisk, $ctx, $shouldResolve): array {
            $risk = $riskService->upsert($servicePayload, $existingRisk, $ctx->user);

            if ($shouldResolve) {
                $riskService->resolve($risk);
                /** @var ProjectRisk $risk */
                $risk = $risk->fresh(['owner', 'identifier', 'updater']);
            }

            return [
                'model' => $risk,
                'data' => $this->formatRisk($risk),
            ];
        };

        $actionLabel = $shouldResolve
            ? 'resolve'
            : ($existingRisk instanceof ProjectRisk ? 'update' : 'create');

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($execute): array {
                    $outcome = $execute();

                    return $outcome['data'];
                });

                return Response::json([
                    'dry_run' => true,
                    'action' => $actionLabel,
                    'preview' => $sandboxResult['result'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'suppressed_events' => $sandboxResult['suppressed_events'],
                ]);
            }

            $outcome = $execute();
            /** @var ProjectRisk $risk */
            $risk = $outcome['model'];
            $formatted = $outcome['data'];

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $risk,
                arguments: $validated,
                oldValues: $oldValues,
                newValues: $formatted,
                description: "MCP {$actionLabel} rủi ro #{$risk->id} (dự án #{$project->id})",
                projectId: $project->id,
            );

            return Response::json([
                'dry_run' => false,
                'action' => $actionLabel,
                'risk' => $formatted,
            ]);
        } catch (\Throwable $e) {
            return Response::error($e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatRisk(ProjectRisk $risk): array
    {
        return [
            'id' => $risk->id,
            'uuid' => $risk->uuid,
            'project_id' => $risk->project_id,
            'title' => $risk->title,
            'description' => $risk->description,
            'category' => $risk->category,
            'probability' => $risk->probability,
            'impact' => $risk->impact,
            'risk_score' => $risk->risk_score,
            'risk_level' => $risk->risk_level,
            'status' => $risk->status,
            'mitigation_plan' => $risk->mitigation_plan,
            'identified_date' => $risk->identified_date?->toDateString(),
            'resolved_date' => $risk->resolved_date?->toDateString(),
            'identified_by' => $risk->identified_by,
            'updated_by' => $risk->updated_by,
        ];
    }
}
