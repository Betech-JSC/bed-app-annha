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
use App\Services\FinancialService;
use App\Services\OperatingCostCategoryService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

class CostDraftUpsertTool extends Tool
{
    protected string $name = 'cost_draft_upsert';

    protected string $title = 'Tạo hoặc cập nhật phiếu chi nháp (Cost Draft)';

    protected string $description = 'Tạo mới (không truyền cost_id) hoặc cập nhật (truyền cost_id) phiếu chi dự án hoặc chi phí công ty (project_id = null) ở trạng thái bắt buộc draft thông qua FinancialService::upsertCost(). Chặn tiêm status (như approved) và chặn sửa phiếu chi không còn ở trạng thái draft. Không gọi InputInvoiceService::createInvoice().';

    /**
     * @var array<int, string>
     */
    private const ALLOWED_FIELDS = [
        'cost_id',
        'project_id',
        'name',
        'amount',
        'cost_date',
        'description',
        'cost_group_id',
        'category',
        'expense_category',
        'budget_item_id',
        'supplier_id',
        'subcontractor_id',
        'material_id',
        'task_id',
        'acceptance_stage_id',
        'quantity',
        'unit',
        'attachment_ids',
        'dry_run',
    ];

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        $categoryService = app(OperatingCostCategoryService::class);
        $activeKeys = $categoryService->activeKeys();
        $categoryDescription = collect($categoryService->active())
            ->map(static fn (array $item): string => "{$item['key']} ({$item['label']})")
            ->implode(', ');

        return [
            'cost_id' => $schema->integer()->description('ID phiếu chi cần cập nhật (bỏ trống để tạo mới ở trạng thái draft).')->min(1),
            'project_id' => $schema->integer()->description('ID dự án (bỏ trống hoặc null để tạo/cập nhật chi phí công ty).')->min(1),
            'name' => $schema->string()->description('Tên khoản chi (bắt buộc khi tạo mới).'),
            'amount' => $schema->number()->description('Số tiền chi (>= 0, bắt buộc khi tạo mới).'),
            'cost_date' => $schema->string()->description('Ngày phát sinh chi phí (YYYY-MM-DD, bắt buộc khi tạo mới).'),
            'description' => $schema->string()->description('Mô tả chi tiết khoản chi.'),
            'cost_group_id' => $schema->integer()->description('ID nhóm chi phí (cost_groups.id).')->min(1),
            'category' => $schema->string()->description('Phân loại chi phí (tự động nhận diện nếu bỏ trống).'),
            'expense_category' => $schema->string()->enum($activeKeys)->description('Nhóm chi phí vận hành: ' . $categoryDescription . '.'),
            'budget_item_id' => $schema->integer()->description('ID hạng mục ngân sách liên kết (budget_items.id).')->min(1),
            'supplier_id' => $schema->integer()->description('ID nhà cung cấp (suppliers.id).')->min(1),
            'subcontractor_id' => $schema->integer()->description('ID nhà thầu phụ (subcontractors.id).')->min(1),
            'material_id' => $schema->integer()->description('ID vật tư (materials.id).')->min(1),
            'task_id' => $schema->integer()->description('ID công việc WBS liên quan (project_tasks.id).')->min(1),
            'acceptance_stage_id' => $schema->integer()->description('ID đợt nghiệm thu liên quan (acceptance_stages.id).')->min(1),
            'quantity' => $schema->number()->description('Số lượng (>= 0.01).'),
            'unit' => $schema->string()->description('Đơn vị tính.'),
            'attachment_ids' => $schema->array()->items($schema->integer())->description('Danh sách ID tệp đính kèm có sẵn (attachments.id).'),
            'dry_run' => $schema->boolean()->description('Chế độ chạy thử không ghi DB (mặc định false).'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        McpDryRunSandbox $sandbox,
        FinancialService $financialService
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:write');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $activeExpenseCategories = app(OperatingCostCategoryService::class)->activeKeys();

        $rules = [
            'cost_id' => ['nullable', 'integer', 'min:1'],
            'project_id' => ['nullable', 'integer', 'min:1'],
            'name' => ['nullable', 'string', 'max:255'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'cost_date' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:2000'],
            'cost_group_id' => ['nullable', 'integer', 'min:1', 'exists:cost_groups,id'],
            'category' => ['nullable', 'string', 'max:100'],
            'expense_category' => ['nullable', 'string', Rule::in($activeExpenseCategories)],
            'budget_item_id' => ['nullable', 'integer', 'min:1', 'exists:budget_items,id'],
            'supplier_id' => ['nullable', 'integer', 'min:1', 'exists:suppliers,id'],
            'subcontractor_id' => ['nullable', 'integer', 'min:1', 'exists:subcontractors,id'],
            'material_id' => ['nullable', 'integer', 'min:1', 'exists:materials,id'],
            'task_id' => ['nullable', 'integer', 'min:1', 'exists:project_tasks,id'],
            'acceptance_stage_id' => ['nullable', 'integer', 'min:1', 'exists:acceptance_stages,id'],
            'quantity' => ['nullable', 'numeric', 'min:0.01'],
            'unit' => ['nullable', 'string', 'max:50'],
            'attachment_ids' => ['nullable', 'array'],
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

        if (array_key_exists('attachment_ids', $validated) && is_array($validated['attachment_ids'])) {
            try {
                Validator::make(['attachment_ids' => $validated['attachment_ids']], [
                    'attachment_ids' => ['array'],
                    'attachment_ids.*' => ['required', 'integer', 'min:1', 'exists:attachments,id'],
                ])->validate();
            } catch (ValidationException $e) {
                return Response::error($this->formatValidationError($e));
            }
        }

        $existingCost = null;
        if (! empty($validated['cost_id'])) {
            $costId = (int) $validated['cost_id'];
            $existingCost = Cost::find($costId);

            if (! $existingCost instanceof Cost) {
                return Response::error("Không tìm thấy phiếu chi #{$costId}.");
            }

            if (array_key_exists('project_id', $validated)) {
                $inputProjectId = $validated['project_id'] !== null ? (int) $validated['project_id'] : null;
                $existingProjectId = $existingCost->project_id !== null ? (int) $existingCost->project_id : null;
                if ($inputProjectId !== $existingProjectId) {
                    return Response::error("Không được thay đổi phạm vi dự án của phiếu chi #{$costId}.");
                }
            }
        }

        $isUpdate = $existingCost instanceof Cost;
        $effectiveProjectId = $isUpdate
            ? ($existingCost->project_id !== null ? (int) $existingCost->project_id : null)
            : (isset($validated['project_id']) ? (int) $validated['project_id'] : null);

        $project = null;
        if ($effectiveProjectId !== null) {
            $project = Project::find($effectiveProjectId);
            if (! $project instanceof Project) {
                return Response::error("Không tìm thấy dự án #{$effectiveProjectId}.");
            }
        }

        $permission = match (true) {
            $project instanceof Project && $isUpdate => Permissions::COST_UPDATE,
            $project instanceof Project && ! $isUpdate => Permissions::COST_CREATE,
            ! $project instanceof Project && $isUpdate => Permissions::COMPANY_COST_UPDATE,
            default => Permissions::COMPANY_COST_CREATE,
        };

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        if ($isUpdate) {
            if ($existingCost->status !== 'draft') {
                return Response::error(
                    "Chỉ có thể chỉnh sửa phiếu chi ở trạng thái nháp (draft). Trạng thái hiện tại của phiếu chi #{$existingCost->id} là '{$existingCost->status}'."
                );
            }
        } else {
            if (empty($validated['name'])) {
                return Response::error('Tham số name là bắt buộc khi tạo phiếu chi mới.');
            }
            if (! array_key_exists('amount', $validated) || $validated['amount'] === null) {
                return Response::error('Tham số amount là bắt buộc khi tạo phiếu chi mới.');
            }
            if (empty($validated['cost_date'])) {
                return Response::error('Tham số cost_date là bắt buộc khi tạo phiếu chi mới.');
            }
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $action = $isUpdate ? 'update' : 'create';
        $oldValues = $isUpdate ? $this->serializeCost($existingCost) : null;

        $writeData = $validated;
        unset($writeData['cost_id'], $writeData['dry_run']);
        $writeData['project_id'] = $effectiveProjectId;

        // Strictly enforce draft-first — never allow non-draft creation or status escalation.
        $writeData['status'] = 'draft';

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($financialService, $writeData, $existingCost, $ctx): array {
                    $cost = $financialService->upsertCost($writeData, $existingCost, $ctx->user);

                    return $this->serializeCost($cost);
                });

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'action' => $action,
                    'scope' => $effectiveProjectId !== null ? 'project' : 'company',
                    'cost' => $sandboxResult['result'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $cost = $financialService->upsertCost($writeData, $existingCost, $ctx->user);
            $serialized = $this->serializeCost($cost);

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $cost,
                arguments: $request->all(),
                oldValues: $oldValues,
                newValues: $serialized,
                description: sprintf(
                    'MCP %s phiếu chi nháp #%d (%s)%s',
                    $isUpdate ? 'cập nhật' : 'tạo',
                    $cost->id,
                    (string) $cost->name,
                    $effectiveProjectId !== null ? " cho dự án #{$effectiveProjectId}" : ' (chi phí công ty)'
                ),
                projectId: $effectiveProjectId
            );

            return Response::json([
                'dry_run' => false,
                'status' => $isUpdate ? 'updated' : 'created',
                'action' => $action,
                'scope' => $effectiveProjectId !== null ? 'project' : 'company',
                'cost' => $serialized,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể lưu phiếu chi nháp: '.$e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeCost(Cost $cost): array
    {
        return [
            'id' => (int) $cost->id,
            'uuid' => (string) $cost->uuid,
            'project_id' => $cost->project_id !== null ? (int) $cost->project_id : null,
            'name' => (string) $cost->name,
            'amount' => (float) ($cost->amount ?? 0),
            'cost_date' => $cost->cost_date?->toDateString(),
            'status' => (string) $cost->status,
            'category' => $cost->category !== null ? (string) $cost->category : null,
            'cost_group_id' => $cost->cost_group_id !== null ? (int) $cost->cost_group_id : null,
            'expense_category' => $cost->expense_category !== null ? (string) $cost->expense_category : null,
            'budget_item_id' => $cost->budget_item_id !== null ? (int) $cost->budget_item_id : null,
            'supplier_id' => $cost->supplier_id !== null ? (int) $cost->supplier_id : null,
            'subcontractor_id' => $cost->subcontractor_id !== null ? (int) $cost->subcontractor_id : null,
            'material_id' => $cost->material_id !== null ? (int) $cost->material_id : null,
            'task_id' => $cost->task_id !== null ? (int) $cost->task_id : null,
            'acceptance_stage_id' => $cost->acceptance_stage_id !== null ? (int) $cost->acceptance_stage_id : null,
            'quantity' => $cost->quantity !== null ? (float) $cost->quantity : null,
            'unit' => $cost->unit !== null ? (string) $cost->unit : null,
            'description' => $cost->description,
            'created_by' => $cost->created_by !== null ? (int) $cost->created_by : null,
            'created_at' => $cost->created_at?->toIso8601String(),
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
