<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Approvals;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuditLogger;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpDryRunSandbox;
use App\Mcp\Support\McpFieldWhitelist;
use App\Models\Acceptance;
use App\Models\AdditionalCost;
use App\Models\AssetUsage;
use App\Models\Attendance;
use App\Models\ChangeRequest;
use App\Models\Cost;
use App\Models\EquipmentPurchase;
use App\Models\EquipmentRental;
use App\Models\MaterialBill;
use App\Models\Payroll;
use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectPayment;
use App\Models\SubcontractorPayment;
use App\Models\User;
use App\Observers\AdditionalCostObserver;
use App\Observers\CostObserver;
use App\Services\AcceptanceService;
use App\Services\AttendanceService;
use App\Services\ChangeRequestService;
use App\Services\EquipmentService;
use App\Services\FinancialService;
use App\Services\MaterialBillService;
use App\Services\PayrollService;
use App\Services\ProjectBudgetService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use RuntimeException;
use Throwable;

class ApprovalSubmitTool extends Tool
{
    protected string $name = 'approval_submit';

    protected string $title = 'Trình duyệt hồ sơ từ nháp sang chờ phê duyệt (Approval Submit)';

    protected string $description = 'Chuyển bản ghi từ trạng thái draft sang trạng thái chờ phê duyệt thông qua đúng Service nghiệp vụ của từng loại hồ sơ (kiểm tra điều kiện tiên quyết như chứng từ đính kèm Cost::hasAnyAttachments(), hạng mục ngân sách, quyền RBAC qua McpAuthorizer và ability mcp:write). Hỗ trợ dry_run rollback toàn bộ DB và chặn 100% thông báo.';

    /**
     * @var array<int, string>
     */
    public const SUPPORTED_ENTITY_TYPES = [
        'cost',
        'project_cost',
        'company_cost',
        'budget',
        'material_bill',
        'subcontractor_payment',
        'sub_payment',
        'project_payment',
        'additional_cost',
        'acceptance',
        'change_request',
        'equipment_rental',
        'equipment_purchase',
        'asset_usage',
        'payroll',
        'attendance',
    ];

    /**
     * @var array<int, string>
     */
    private const ALLOWED_FIELDS = [
        'entity_type',
        'entity_id',
        'dry_run',
    ];

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'entity_type' => $schema->string()
                ->enum(self::SUPPORTED_ENTITY_TYPES)
                ->description('Loại hồ sơ cần trình duyệt (bắt buộc). Hỗ trợ: '.implode(', ', self::SUPPORTED_ENTITY_TYPES).'.')
                ->required(),
            'entity_id' => $schema->integer()
                ->description('ID bản ghi cần trình duyệt (bắt buộc).')
                ->min(1)
                ->required(),
            'dry_run' => $schema->boolean()
                ->description('Chế độ chạy thử không ghi DB và chặn toàn bộ thông báo/job (mặc định false).'),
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
            'entity_type' => ['required', 'string', Rule::in(self::SUPPORTED_ENTITY_TYPES)],
            'entity_id' => ['required', 'integer', 'min:1'],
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

        $entityType = (string) $validated['entity_type'];
        $entityId = (int) $validated['entity_id'];
        $dryRun = (bool) ($validated['dry_run'] ?? false);

        $model = $this->findEntity($entityType, $entityId);
        if (! $model instanceof Model) {
            return Response::error("Không tìm thấy hồ sơ '{$entityType}' #{$entityId}.");
        }

        if ($entityType === 'project_cost' && $model instanceof Cost && $model->project_id === null) {
            return Response::error("Chi phí #{$entityId} là chi phí công ty, không phải chi phí dự án (project_cost).");
        }

        if ($entityType === 'company_cost' && $model instanceof Cost && $model->project_id !== null) {
            return Response::error("Chi phí #{$entityId} là chi phí dự án, không phải chi phí công ty (company_cost).");
        }

        $project = $this->resolveProject($model);
        $projectId = $project instanceof Project ? (int) $project->id : null;
        $permission = $this->resolvePermission($entityType, $model);

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $prerequisiteError = $this->checkPrerequisites($entityType, $model);
        if ($prerequisiteError !== null) {
            return Response::error($prerequisiteError);
        }

        $beforeStatus = $this->extractStatus($model);
        $modelClass = $model::class;

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($entityType, $modelClass, $entityId, $ctx): array {
                    $this->forgetNotificationDependentInstances();

                    /** @var Model|null $freshModel */
                    $freshModel = $modelClass::query()->find($entityId);
                    if (! $freshModel instanceof Model) {
                        throw new RuntimeException("Không tìm thấy hồ sơ '{$entityType}' #{$entityId}.");
                    }

                    $this->performSubmit($entityType, $freshModel, $ctx->user);

                    /** @var Model|null $afterModel */
                    $afterModel = $modelClass::query()->find($entityId);

                    return [
                        'after_status' => $afterModel instanceof Model ? $this->extractStatus($afterModel) : null,
                    ];
                });

                $this->forgetNotificationDependentInstances();

                /** @var array{after_status: string|null} $preview */
                $preview = is_array($sandboxResult['result']) ? $sandboxResult['result'] : ['after_status' => null];

                return Response::json([
                    'dry_run' => true,
                    'status' => 'preview',
                    'entity_type' => $entityType,
                    'entity_id' => $entityId,
                    'model_class' => $modelClass,
                    'project_id' => $projectId,
                    'permission_checked' => $permission,
                    'before_status' => $beforeStatus,
                    'after_status' => $preview['after_status'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'jobs_suppressed' => $sandboxResult['jobs_suppressed'],
                    'broadcasts_suppressed' => $sandboxResult['broadcasts_suppressed'],
                ]);
            }

            $this->performSubmit($entityType, $model, $ctx->user);

            /** @var Model|null $afterModel */
            $afterModel = $modelClass::query()->find($entityId);
            $afterStatus = $afterModel instanceof Model ? $this->extractStatus($afterModel) : $this->extractStatus($model);

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $afterModel ?? $model,
                arguments: $request->all(),
                oldValues: [
                    'entity_type' => $entityType,
                    'entity_id' => $entityId,
                    'status' => $beforeStatus,
                ],
                newValues: [
                    'entity_type' => $entityType,
                    'entity_id' => $entityId,
                    'status' => $afterStatus,
                ],
                description: sprintf(
                    'MCP trình duyệt hồ sơ %s #%d (%s -> %s)',
                    $entityType,
                    $entityId,
                    $beforeStatus ?? 'unknown',
                    $afterStatus ?? 'unknown'
                ),
                projectId: $projectId
            );

            return Response::json([
                'dry_run' => false,
                'status' => 'submitted',
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'model_class' => $modelClass,
                'project_id' => $projectId,
                'permission_checked' => $permission,
                'before_status' => $beforeStatus,
                'after_status' => $afterStatus,
            ]);
        } catch (Throwable $e) {
            return Response::error('Không thể trình duyệt hồ sơ: '.$e->getMessage());
        }
    }

    private function findEntity(string $entityType, int $entityId): ?Model
    {
        return match ($entityType) {
            'cost', 'project_cost', 'company_cost' => Cost::find($entityId),
            'budget' => ProjectBudget::find($entityId),
            'material_bill' => MaterialBill::find($entityId),
            'subcontractor_payment', 'sub_payment' => SubcontractorPayment::find($entityId),
            'project_payment' => ProjectPayment::find($entityId),
            'additional_cost' => AdditionalCost::find($entityId),
            'acceptance' => Acceptance::find($entityId),
            'change_request' => ChangeRequest::find($entityId),
            'equipment_rental' => EquipmentRental::find($entityId),
            'equipment_purchase' => EquipmentPurchase::find($entityId),
            'asset_usage' => AssetUsage::find($entityId),
            'payroll' => Payroll::find($entityId),
            'attendance' => Attendance::find($entityId),
            default => null,
        };
    }

    private function resolveProject(Model $model): ?Project
    {
        $projectId = $model->getAttribute('project_id');
        if ($projectId === null) {
            return null;
        }

        $project = Project::find((int) $projectId);

        return $project instanceof Project ? $project : null;
    }

    private function resolvePermission(string $entityType, Model $model): string
    {
        return match ($entityType) {
            'cost' => $model->getAttribute('project_id') === null
                ? Permissions::COMPANY_COST_SUBMIT
                : Permissions::COST_SUBMIT,
            'project_cost' => Permissions::COST_SUBMIT,
            'company_cost' => Permissions::COMPANY_COST_SUBMIT,
            'budget' => Permissions::BUDGET_UPDATE,
            'material_bill' => Permissions::MATERIAL_UPDATE,
            'subcontractor_payment', 'sub_payment' => Permissions::SUBCONTRACTOR_PAYMENT_UPDATE,
            'project_payment' => Permissions::PAYMENT_UPDATE,
            'additional_cost' => Permissions::ADDITIONAL_COST_UPDATE,
            'acceptance' => Permissions::ACCEPTANCE_UPDATE,
            'change_request' => Permissions::CHANGE_REQUEST_UPDATE,
            'equipment_rental', 'equipment_purchase', 'asset_usage' => Permissions::EQUIPMENT_UPDATE,
            'payroll' => Permissions::HR_SALARY_MANAGE,
            'attendance' => Permissions::ATTENDANCE_CHECK_IN,
            default => throw new RuntimeException("Không thể xác định quyền trình duyệt cho '{$entityType}'."),
        };
    }

    private function checkPrerequisites(string $entityType, Model $model): ?string
    {
        if ($model instanceof Cost) {
            if ($model->status !== 'draft') {
                return "Chỉ có thể gửi duyệt chi phí ở trạng thái nháp (draft). Trạng thái hiện tại: '{$model->status}'.";
            }

            if (! $model->hasAnyAttachments()) {
                return 'Bắt buộc phải đính kèm ít nhất một chứng từ trước khi gửi duyệt phiếu chi.';
            }
        }

        if ($model instanceof ProjectBudget) {
            if (! in_array($model->status, ['draft', 'rejected'], true)) {
                return "Chỉ có thể gửi duyệt ngân sách ở trạng thái draft hoặc rejected. Trạng thái hiện tại: '{$model->status}'.";
            }

            if ($model->items()->count() === 0) {
                return 'Ngân sách phải có ít nhất 1 hạng mục trước khi gửi duyệt.';
            }
        }

        if ($model instanceof AdditionalCost && $model->status !== 'draft') {
            return "Chỉ có thể gửi duyệt chi phí phát sinh ở trạng thái nháp (draft). Trạng thái hiện tại: '{$model->status}'.";
        }

        if ($model instanceof Acceptance && $model->workflow_status !== 'draft') {
            return "Chỉ có thể gửi duyệt phiếu nghiệm thu ở trạng thái nháp (draft). Trạng thái hiện tại: '{$model->workflow_status}'.";
        }

        if ($model instanceof ChangeRequest && $model->status !== 'draft') {
            return "Chỉ có thể gửi duyệt yêu cầu thay đổi ở trạng thái nháp (draft). Trạng thái hiện tại: '{$model->status}'.";
        }

        if ($model instanceof SubcontractorPayment && $model->status !== 'draft') {
            return "Chỉ có thể gửi duyệt thanh toán nhà thầu phụ ở trạng thái nháp (draft). Trạng thái hiện tại: '{$model->status}'.";
        }

        if ($model instanceof ProjectPayment && ! in_array($model->status, ['draft', 'pending', 'overdue'], true)) {
            return "Chỉ có thể gửi yêu cầu thanh toán ở trạng thái draft/pending/overdue. Trạng thái hiện tại: '{$model->status}'.";
        }

        return null;
    }

    private function performSubmit(string $entityType, Model $model, User $actor): void
    {
        switch ($entityType) {
            case 'cost':
            case 'project_cost':
            case 'company_cost':
                if (! $model instanceof Cost) {
                    throw new RuntimeException('Dữ liệu phiếu chi không hợp lệ.');
                }
                /** @var FinancialService $financialService */
                $financialService = app()->make(FinancialService::class);
                $financialService->submitCost($model, $actor);

                return;

            case 'budget':
                if (! $model instanceof ProjectBudget) {
                    throw new RuntimeException('Dữ liệu ngân sách không hợp lệ.');
                }
                /** @var ProjectBudgetService $budgetService */
                $budgetService = app()->make(ProjectBudgetService::class);
                $budgetService->submit($model);

                return;

            case 'material_bill':
                if (! $model instanceof MaterialBill) {
                    throw new RuntimeException('Dữ liệu phiếu vật tư không hợp lệ.');
                }
                /** @var MaterialBillService $materialBillService */
                $materialBillService = app()->make(MaterialBillService::class);
                $materialBillService->submit($model, $actor);

                return;

            case 'subcontractor_payment':
            case 'sub_payment':
                if (! $model instanceof SubcontractorPayment) {
                    throw new RuntimeException('Dữ liệu thanh toán nhà thầu phụ không hợp lệ.');
                }
                /** @var FinancialService $financialService */
                $financialService = app()->make(FinancialService::class);
                $financialService->submitSubPayment($model, $actor);

                return;

            case 'project_payment':
                if (! $model instanceof ProjectPayment) {
                    throw new RuntimeException('Dữ liệu đợt thanh toán không hợp lệ.');
                }
                /** @var FinancialService $financialService */
                $financialService = app()->make(FinancialService::class);
                if (! $financialService->submitProjectPayment($model, $actor)) {
                    throw new RuntimeException('Không thể gửi yêu cầu thanh toán ở trạng thái hiện tại.');
                }

                return;

            case 'additional_cost':
                if (! $model instanceof AdditionalCost) {
                    throw new RuntimeException('Dữ liệu chi phí phát sinh không hợp lệ.');
                }
                $model->status = 'pending_approval';
                $model->save();

                return;

            case 'acceptance':
                if (! $model instanceof Acceptance) {
                    throw new RuntimeException('Dữ liệu nghiệm thu không hợp lệ.');
                }
                /** @var AcceptanceService $acceptanceService */
                $acceptanceService = app()->make(AcceptanceService::class);
                $acceptanceService->submit($model, $actor);

                return;

            case 'change_request':
                if (! $model instanceof ChangeRequest) {
                    throw new RuntimeException('Dữ liệu yêu cầu thay đổi không hợp lệ.');
                }
                /** @var ChangeRequestService $changeRequestService */
                $changeRequestService = app()->make(ChangeRequestService::class);
                $changeRequestService->submit($model, $actor);

                return;

            case 'equipment_rental':
                if (! $model instanceof EquipmentRental) {
                    throw new RuntimeException('Dữ liệu phiếu thuê thiết bị không hợp lệ.');
                }
                /** @var EquipmentService $equipmentService */
                $equipmentService = app()->make(EquipmentService::class);
                $equipmentService->submitRental($model);

                return;

            case 'equipment_purchase':
                if (! $model instanceof EquipmentPurchase) {
                    throw new RuntimeException('Dữ liệu phiếu mua thiết bị không hợp lệ.');
                }
                /** @var EquipmentService $equipmentService */
                $equipmentService = app()->make(EquipmentService::class);
                $equipmentService->submitPurchase($model);

                return;

            case 'asset_usage':
                if (! $model instanceof AssetUsage) {
                    throw new RuntimeException('Dữ liệu phiếu sử dụng thiết bị không hợp lệ.');
                }
                /** @var EquipmentService $equipmentService */
                $equipmentService = app()->make(EquipmentService::class);
                $equipmentService->submitUsage($model);

                return;

            case 'payroll':
                if (! $model instanceof Payroll) {
                    throw new RuntimeException('Dữ liệu bảng lương không hợp lệ.');
                }
                /** @var PayrollService $payrollService */
                $payrollService = app()->make(PayrollService::class);
                $payrollService->submit($model, $actor);

                return;

            case 'attendance':
                if (! $model instanceof Attendance) {
                    throw new RuntimeException('Dữ liệu chấm công không hợp lệ.');
                }
                /** @var AttendanceService $attendanceService */
                $attendanceService = app()->make(AttendanceService::class);
                $attendanceService->submit($model, $actor);

                return;
        }

        throw new RuntimeException("Loại hồ sơ '{$entityType}' chưa được hỗ trợ trình duyệt.");
    }

    private function extractStatus(Model $model): ?string
    {
        if ($model instanceof Acceptance || $model instanceof Attendance) {
            $status = $model->getAttribute('workflow_status');

            return $status !== null ? (string) $status : null;
        }

        $status = $model->getAttribute('status');

        return $status !== null ? (string) $status : null;
    }

    private function forgetNotificationDependentInstances(): void
    {
        app()->forgetInstance(CostObserver::class);
        app()->forgetInstance(AdditionalCostObserver::class);
        app()->forgetInstance(FinancialService::class);
        app()->forgetInstance(MaterialBillService::class);
        app()->forgetInstance(PayrollService::class);
        app()->forgetInstance(AcceptanceService::class);
        app()->forgetInstance(EquipmentService::class);
        app()->forgetInstance(AttendanceService::class);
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
