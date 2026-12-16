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
use App\Models\BudgetItem;
use App\Models\Project;
use App\Models\ProjectBudget;
use App\Services\ProjectBudgetService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

class BudgetDraftUpsertTool extends Tool
{
    protected string $name = 'budget_draft_upsert';

    protected string $title = 'Tạo hoặc cập nhật ngân sách dự án (Draft)';

    protected string $description = 'Tạo mới hoặc cập nhật ngân sách dự án ở trạng thái nháp thông qua ProjectBudgetService::upsert(). Chặn sửa ngân sách đang chờ duyệt, đã duyệt, đang áp dụng hoặc đã lưu trữ. Hỗ trợ dry_run rollback hoàn toàn và ghi audit log mcp_audit.';

    /**
     * @var array<int, string>
     */
    private const ALLOWED_FIELDS = [
        'project_id',
        'budget_id',
        'name',
        'version',
        'budget_date',
        'notes',
        'contract_value',
        'profit_percentage',
        'profit_amount',
        'items',
        'dry_run',
    ];

    /**
     * @var array<int, string>
     */
    private const BLOCKED_EDIT_STATUSES = [
        'pending_approval',
        'approved',
        'active',
        'archived',
    ];

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('ID dự án (bắt buộc).')->min(1)->required(),
            'budget_id' => $schema->integer()->description('ID ngân sách cần cập nhật (bỏ trống để tạo mới ở trạng thái draft).')->min(1),
            'name' => $schema->string()->description('Tên ngân sách (bắt buộc khi tạo mới).'),
            'version' => $schema->string()->description('Phiên bản ngân sách (VD: 1.0, 2.0).'),
            'budget_date' => $schema->string()->description('Ngày lập ngân sách (YYYY-MM-DD, bắt buộc khi tạo mới).'),
            'notes' => $schema->string()->description('Ghi chú ngân sách.'),
            'contract_value' => $schema->number()->description('Giá trị hợp đồng tham chiếu (>= 0).'),
            'profit_percentage' => $schema->number()->description('Tỷ lệ lợi nhuận dự kiến (%).'),
            'profit_amount' => $schema->number()->description('Số tiền lợi nhuận dự kiến.'),
            'items' => $schema->array()->items(
                $schema->object([
                    'name' => $schema->string()->description('Tên hạng mục ngân sách (bắt buộc).')->required(),
                    'estimated_amount' => $schema->number()->description('Số tiền dự toán (>= 0, bắt buộc).')->required(),
                    'cost_group_id' => $schema->integer()->description('ID nhóm chi phí (cost_groups.id).')->min(1),
                    'percentage' => $schema->number()->description('Tỷ trọng (%).'),
                    'description' => $schema->string()->description('Mô tả hạng mục.'),
                    'quantity' => $schema->integer()->description('Số lượng (>= 1).')->min(1),
                    'unit_price' => $schema->number()->description('Đơn giá (>= 0).'),
                    'order' => $schema->integer()->description('Thứ tự hiển thị (>= 0).')->min(0),
                ])
            )->description('Danh sách hạng mục ngân sách (BudgetItem). Khi cập nhật, truyền items sẽ thay thế toàn bộ danh sách hạng mục hiện tại.'),
            'dry_run' => $schema->boolean()->description('Chế độ chạy thử không ghi DB (mặc định false).'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        ProjectBudgetService $budgetService
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:write');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $rules = [
            'project_id' => ['required', 'integer', 'min:1'],
            'budget_id' => ['nullable', 'integer', 'min:1'],
            'name' => ['nullable', 'string', 'max:255'],
            'version' => ['nullable', 'string', 'max:50'],
            'budget_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'contract_value' => ['nullable', 'numeric', 'min:0'],
            'profit_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'profit_amount' => ['nullable', 'numeric'],
            'items' => ['nullable', 'array'],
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

        $validatedItems = null;
        if (array_key_exists('items', $validated) && is_array($validated['items'])) {
            try {
                $itemsValidated = Validator::make(['items' => $validated['items']], [
                    'items' => ['array'],
                    'items.*.name' => ['required', 'string', 'max:255'],
                    'items.*.estimated_amount' => ['required', 'numeric', 'min:0'],
                    'items.*.cost_group_id' => ['nullable', 'integer', 'min:1', 'exists:cost_groups,id'],
                    'items.*.percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
                    'items.*.description' => ['nullable', 'string', 'max:1000'],
                    'items.*.quantity' => ['nullable', 'integer', 'min:1'],
                    'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
                    'items.*.order' => ['nullable', 'integer', 'min:0'],
                ])->validate();

                $validatedItems = $itemsValidated['items'];
            } catch (ValidationException $e) {
                return Response::error($this->formatValidationError($e));
            }
        }

        $projectId = (int) $validated['project_id'];
        $project = Project::find($projectId);

        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        $existingBudget = null;
        if (! empty($validated['budget_id'])) {
            $budgetId = (int) $validated['budget_id'];
            $existingBudget = ProjectBudget::query()
                ->where('project_id', $project->id)
                ->find($budgetId);

            if (! $existingBudget instanceof ProjectBudget) {
                return Response::error("Không tìm thấy ngân sách #{$budgetId} thuộc dự án #{$project->id}.");
            }
        }

        $permission = $existingBudget instanceof ProjectBudget
            ? Permissions::BUDGET_UPDATE
            : Permissions::BUDGET_CREATE;

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        if ($existingBudget instanceof ProjectBudget) {
            if (in_array($existingBudget->status, self::BLOCKED_EDIT_STATUSES, true)) {
                return Response::error(
                    "Không thể cập nhật ngân sách #{$existingBudget->id} ở trạng thái '{$existingBudget->status}' (chỉ được chỉnh sửa khi ở trạng thái nháp hoặc bị từ chối)."
                );
            }
        } else {
            if (empty($validated['name'])) {
                return Response::error('Tham số name là bắt buộc khi tạo ngân sách mới.');
            }
            if (empty($validated['budget_date'])) {
                return Response::error('Tham số budget_date là bắt buộc khi tạo ngân sách mới.');
            }
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $isUpdate = $existingBudget instanceof ProjectBudget;
        $action = $isUpdate ? 'update' : 'create';

        $oldValues = $isUpdate ? $this->serializeBudget($existingBudget->loadMissing('items')) : null;

        $payload = [
            'project_id' => $project->id,
            'name' => $validated['name'] ?? ($existingBudget?->name ?? ''),
            'version' => $validated['version'] ?? ($existingBudget?->version ?? '1.0'),
            'budget_date' => $validated['budget_date'] ?? ($existingBudget?->budget_date?->toDateString() ?? now()->toDateString()),
            'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $existingBudget?->notes,
            'contract_value' => array_key_exists('contract_value', $validated) ? $validated['contract_value'] : $existingBudget?->contract_value,
            'profit_percentage' => array_key_exists('profit_percentage', $validated) ? $validated['profit_percentage'] : $existingBudget?->profit_percentage,
            'profit_amount' => array_key_exists('profit_amount', $validated) ? $validated['profit_amount'] : $existingBudget?->profit_amount,
            // Force draft on create; preserve draft/rejected status on update (never allow client override).
            'status' => $isUpdate ? (string) $existingBudget->status : 'draft',
        ];

        if ($validatedItems !== null) {
            $payload['items'] = $validatedItems;
        }

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($budgetService, $payload, $existingBudget, $ctx): array {
                    $budget = $budgetService->upsert($payload, $existingBudget, $ctx->user);

                    return $this->serializeBudget($budget);
                });

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'action' => $action,
                    'budget' => $sandboxResult['result'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $budget = $budgetService->upsert($payload, $existingBudget, $ctx->user);
            $serialized = $this->serializeBudget($budget);

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $budget,
                arguments: $request->all(),
                oldValues: $oldValues,
                newValues: $serialized,
                description: sprintf(
                    'MCP %s ngân sách nháp #%d (%s) cho dự án #%d',
                    $isUpdate ? 'cập nhật' : 'tạo',
                    $budget->id,
                    (string) $budget->name,
                    $project->id
                ),
                projectId: (int) $project->id
            );

            return Response::json([
                'dry_run' => false,
                'status' => $isUpdate ? 'updated' : 'created',
                'action' => $action,
                'budget' => $serialized,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể lưu ngân sách dự án: '.$e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeBudget(ProjectBudget $budget): array
    {
        return [
            'id' => (int) $budget->id,
            'uuid' => (string) $budget->uuid,
            'project_id' => (int) $budget->project_id,
            'code' => $budget->code !== null ? (string) $budget->code : null,
            'name' => (string) $budget->name,
            'version' => $budget->version !== null ? (string) $budget->version : null,
            'status' => (string) $budget->status,
            'budget_date' => $budget->budget_date?->toDateString(),
            'total_budget' => (float) ($budget->total_budget ?? 0),
            'estimated_cost' => (float) ($budget->estimated_cost ?? 0),
            'actual_cost' => (float) ($budget->actual_cost ?? 0),
            'remaining_budget' => (float) ($budget->remaining_budget ?? 0),
            'contract_value' => $budget->contract_value !== null ? (float) $budget->contract_value : null,
            'profit_percentage' => $budget->profit_percentage !== null ? (float) $budget->profit_percentage : null,
            'profit_amount' => $budget->profit_amount !== null ? (float) $budget->profit_amount : null,
            'notes' => $budget->notes,
            'created_by' => $budget->created_by !== null ? (int) $budget->created_by : null,
            'items' => $budget->items->map(static function (BudgetItem $item): array {
                return [
                    'id' => (int) $item->id,
                    'cost_group_id' => $item->cost_group_id !== null ? (int) $item->cost_group_id : null,
                    'name' => (string) $item->name,
                    'description' => $item->description,
                    'estimated_amount' => (float) ($item->estimated_amount ?? 0),
                    'actual_amount' => (float) ($item->actual_amount ?? 0),
                    'remaining_amount' => (float) ($item->remaining_amount ?? 0),
                    'quantity' => $item->quantity !== null ? (int) $item->quantity : 1,
                    'unit_price' => $item->unit_price !== null ? (float) $item->unit_price : null,
                    'percentage' => $item->percentage !== null ? (float) $item->percentage : null,
                    'order' => $item->order !== null ? (int) $item->order : 0,
                ];
            })->values()->all(),
            'created_at' => $budget->created_at?->toIso8601String(),
        ];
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
