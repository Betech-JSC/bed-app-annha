<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Finance;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuditLogger;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpDryRunSandbox;
use App\Mcp\Support\McpFieldWhitelist;
use App\Models\Cost;
use App\Models\Project;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Throwable;

#[IsDestructive]
class CostDraftDeleteTool extends Tool
{
    protected string $name = 'cost_draft_delete';

    protected string $title = 'Xóa mềm phiếu chi nháp (Cost Draft)';

    protected string $description = 'Xóa mềm (soft-delete, KHÔNG forceDelete) phiếu chi dự án hoặc chi phí công ty đang ở trạng thái draft. Khi dry_run=true, gọi McpDryRunSandbox::previewCostDeleteCascade() để liệt kê toàn bộ bản ghi EquipmentPurchase/Equipment/EquipmentRental/EquipmentAllocation mà CostObserver::deleted sẽ xóa dây chuyền, đồng thời rollback hoàn toàn DB và chặn 100% notification/job.';

    /**
     * @var array<int, string>
     */
    private const ALLOWED_FIELDS = [
        'cost_id',
        'dry_run',
    ];

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'cost_id' => $schema->integer()->description('ID phiếu chi đang ở trạng thái draft cần xóa mềm (bắt buộc).')->min(1)->required(),
            'dry_run' => $schema->boolean()->description('Chế độ chạy thử không ghi DB, trả về preview cascade delete từ CostObserver (mặc định false).'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:write');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $rules = [
            'cost_id' => ['required', 'integer', 'min:1'],
            'dry_run' => ['sometimes', 'boolean'],
        ];

        try {
            $validated = McpFieldWhitelist::validateAndFilter(
                $request->all(),
                $rules,
                self::ALLOWED_FIELDS,
                rejectDisallowed: true
            );
        } catch (ValidationException $e) {
            return Response::error($this->formatValidationError($e));
        }

        $costId = (int) $validated['cost_id'];
        $cost = Cost::find($costId);

        if (! $cost instanceof Cost) {
            return Response::error("Không tìm thấy phiếu chi #{$costId}.");
        }

        $project = $cost->project_id !== null ? Project::find($cost->project_id) : null;
        $permission = $cost->project_id !== null
            ? Permissions::COST_DELETE
            : Permissions::COMPANY_COST_DELETE;

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        if ($cost->status !== 'draft') {
            return Response::error(
                "Chỉ có thể xóa phiếu chi ở trạng thái nháp (draft). Trạng thái hiện tại của phiếu chi #{$cost->id} là '{$cost->status}'."
            );
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $cascadePreview = $sandbox->previewCostDeleteCascade($cost);

        $sideEffectsPreview = [
            'will_cascade_delete' => $cascadePreview['will_cascade_delete'],
            'total_affected' => $cascadePreview['total_affected'],
            'cascade_deletes' => $cascadePreview['affected_records'],
        ];

        $warnings = [];
        if ($cascadePreview['will_cascade_delete']) {
            $warnings[] = sprintf(
                'Xóa phiếu chi #%d sẽ kích hoạt CostObserver::deleted và xóa dây chuyền %d bản ghi thiết bị liên kết.',
                $cost->id,
                $cascadePreview['total_affected']
            );
        }

        $before = [
            'id' => (int) $cost->id,
            'uuid' => (string) $cost->uuid,
            'project_id' => $cost->project_id !== null ? (int) $cost->project_id : null,
            'name' => (string) $cost->name,
            'amount' => (float) ($cost->amount ?? 0),
            'cost_date' => $cost->cost_date?->toDateString(),
            'status' => (string) $cost->status,
            'equipment_purchase_id' => $cost->equipment_purchase_id !== null ? (int) $cost->equipment_purchase_id : null,
            'equipment_id' => $cost->equipment_id !== null ? (int) $cost->equipment_id : null,
            'equipment_rental_id' => $cost->equipment_rental_id !== null ? (int) $cost->equipment_rental_id : null,
            'equipment_allocation_id' => $cost->equipment_allocation_id !== null ? (int) $cost->equipment_allocation_id : null,
        ];

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($cost): bool {
                    return (bool) $cost->delete();
                });

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'soft_delete' => true,
                    'would_delete' => (bool) $sandboxResult['result'],
                    'cost' => $before,
                    'side_effects_preview' => $sideEffectsPreview,
                    'warnings' => $warnings,
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            // Standard soft-delete ONLY — NEVER call forceDelete().
            $deleted = (bool) $cost->delete();
            $trashedCost = Cost::withTrashed()->find($cost->id);

            $after = [
                'soft_deleted' => true,
                'deleted' => $deleted,
                'deleted_at' => $trashedCost?->deleted_at?->toIso8601String() ?? now()->toIso8601String(),
                'cascade_deletes_count' => $cascadePreview['total_affected'],
            ];

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $trashedCost ?? $cost,
                arguments: $request->all(),
                oldValues: $before,
                newValues: $after,
                description: sprintf(
                    'MCP xóa mềm phiếu chi nháp #%d (%s)%s',
                    $cost->id,
                    (string) $cost->name,
                    $cost->project_id !== null ? " thuộc dự án #{$cost->project_id}" : ' (chi phí công ty)'
                ),
                projectId: $cost->project_id !== null ? (int) $cost->project_id : null
            );

            return Response::json([
                'dry_run' => false,
                'status' => 'deleted',
                'soft_delete' => true,
                'deleted' => $deleted,
                'cost' => $before,
                'deleted_at' => $after['deleted_at'],
                'side_effects_preview' => $sideEffectsPreview,
                'warnings' => $warnings,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể xóa phiếu chi nháp: '.$e->getMessage());
        }
    }

    private function formatValidationError(ValidationException $e): string
    {
        $messages = [];
        foreach ($e->errors() as $field => $fieldErrors) {
            foreach ($fieldErrors as $message) {
                $messages[] = "{$field}: {$message}";
            }
        }

        return 'Dữ liệu đầu vào không hợp lệ: '.implode('; ', $messages);
    }
}
