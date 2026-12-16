<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use App\Constants\Permissions;
use App\Models\Acceptance;
use App\Models\AdditionalCost;
use App\Models\AssetUsage;
use App\Models\Attendance;
use App\Models\ChangeRequest;
use App\Models\ConstructionLog;
use App\Models\Contract;
use App\Models\Cost;
use App\Models\Defect;
use App\Models\EquipmentPurchase;
use App\Models\EquipmentRental;
use App\Models\MaterialBill;
use App\Models\MaterialTransaction;
use App\Models\Payroll;
use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectMaintenance;
use App\Models\ProjectPayment;
use App\Models\ProjectWarranty;
use App\Models\ScheduleAdjustment;
use App\Models\SubcontractorAcceptance;
use App\Models\SubcontractorPayment;
use App\Models\SupplierAcceptance;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

/**
 * Exhaustive RBAC permission & model mapping for all 36 `$type` values
 * handled by {@see \App\Services\ApprovalActionService}.
 *
 * Supported action counts:
 * - approve: 36 types
 * - reject:  35 types (all except `project_payment_submit`)
 * - revert:  27 types
 *
 * Unknown types or unsupported actions are strictly rejected with an
 * InvalidArgumentException (code 422) — NEVER falls back to allow.
 */
class ApprovalPermissionMap
{
    /**
     * @var array<int, string>
     */
    public const VALID_ACTIONS = [
        'approve',
        'reject',
        'revert',
    ];

    /**
     * Return the full map of all 36 ApprovalActionService types.
     *
     * @return array<string, array{
     *     modelClass: class-string<Model>,
     *     permissionByAction: array<string, string|(callable(Model): string)|null>,
     *     projectResolver: callable(Model): (Project|int|null)
     * }>
     */
    public static function map(): array
    {
        $projectFromProjectId = static function (Model $model): Project|int|null {
            $projectId = $model->getAttribute('project_id');
            if ($projectId === null) {
                return null;
            }

            $project = Project::find((int) $projectId);

            return $project instanceof Project ? $project : (int) $projectId;
        };

        $projectFromTargetOrSource = static function (Model $model): Project|int|null {
            $projectId = $model->getAttribute('project_id') ?? $model->getAttribute('target_project_id');
            if ($projectId === null) {
                return null;
            }

            $project = Project::find((int) $projectId);

            return $project instanceof Project ? $project : (int) $projectId;
        };

        $companyScope = static fn (Model $model): Project|int|null => null;

        return [
            // 1. management (Cost: project or company)
            'management' => [
                'modelClass' => Cost::class,
                'permissionByAction' => [
                    'approve' => static fn (Model $m): string => $m->getAttribute('project_id') === null
                        ? Permissions::COMPANY_COST_APPROVE_MANAGEMENT
                        : Permissions::COST_APPROVE_MANAGEMENT,
                    'reject' => static fn (Model $m): string => $m->getAttribute('project_id') === null
                        ? Permissions::COMPANY_COST_REJECT
                        : Permissions::COST_REJECT,
                    'revert' => static fn (Model $m): string => $m->getAttribute('project_id') === null
                        ? Permissions::COMPANY_COST_REVERT
                        : Permissions::COST_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 2. project_cost (Cost)
            'project_cost' => [
                'modelClass' => Cost::class,
                'permissionByAction' => [
                    'approve' => Permissions::COST_APPROVE_MANAGEMENT,
                    'reject' => Permissions::COST_REJECT,
                    'revert' => Permissions::COST_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 3. company_cost (Cost)
            'company_cost' => [
                'modelClass' => Cost::class,
                'permissionByAction' => [
                    'approve' => Permissions::COMPANY_COST_APPROVE_MANAGEMENT,
                    'reject' => Permissions::COMPANY_COST_REJECT,
                    'revert' => Permissions::COMPANY_COST_REVERT,
                ],
                'projectResolver' => $companyScope,
            ],

            // 4. accountant (Cost: project or company)
            'accountant' => [
                'modelClass' => Cost::class,
                'permissionByAction' => [
                    'approve' => static fn (Model $m): string => $m->getAttribute('project_id') === null
                        ? Permissions::COMPANY_COST_APPROVE_ACCOUNTANT
                        : Permissions::COST_APPROVE_ACCOUNTANT,
                    'reject' => static fn (Model $m): string => $m->getAttribute('project_id') === null
                        ? Permissions::COMPANY_COST_REJECT
                        : Permissions::COST_REJECT,
                    'revert' => static fn (Model $m): string => $m->getAttribute('project_id') === null
                        ? Permissions::COMPANY_COST_REVERT
                        : Permissions::COST_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 5. acceptance (Acceptance level 1)
            'acceptance' => [
                'modelClass' => Acceptance::class,
                'permissionByAction' => [
                    'approve' => Permissions::ACCEPTANCE_APPROVE_LEVEL_1,
                    'reject' => Permissions::ACCEPTANCE_APPROVE_LEVEL_1,
                    'revert' => Permissions::ACCEPTANCE_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 6. acceptance_supervisor (Acceptance level 1)
            'acceptance_supervisor' => [
                'modelClass' => Acceptance::class,
                'permissionByAction' => [
                    'approve' => Permissions::ACCEPTANCE_APPROVE_LEVEL_1,
                    'reject' => Permissions::ACCEPTANCE_APPROVE_LEVEL_1,
                    'revert' => Permissions::ACCEPTANCE_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 7. acceptance_customer (Acceptance level 3)
            'acceptance_customer' => [
                'modelClass' => Acceptance::class,
                'permissionByAction' => [
                    'approve' => Permissions::ACCEPTANCE_APPROVE_LEVEL_3,
                    'reject' => Permissions::ACCEPTANCE_APPROVE_LEVEL_3,
                    'revert' => Permissions::ACCEPTANCE_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 8. change_request (no revert in ApprovalActionService)
            'change_request' => [
                'modelClass' => ChangeRequest::class,
                'permissionByAction' => [
                    'approve' => Permissions::CHANGE_REQUEST_APPROVE,
                    'reject' => Permissions::CHANGE_REQUEST_REJECT,
                    'revert' => null,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 9. additional_cost
            'additional_cost' => [
                'modelClass' => AdditionalCost::class,
                'permissionByAction' => [
                    'approve' => Permissions::ADDITIONAL_COST_APPROVE,
                    'reject' => Permissions::ADDITIONAL_COST_REJECT,
                    'revert' => Permissions::ADDITIONAL_COST_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 10. sub_payment
            'sub_payment' => [
                'modelClass' => SubcontractorPayment::class,
                'permissionByAction' => [
                    'approve' => Permissions::SUBCONTRACTOR_PAYMENT_APPROVE,
                    'reject' => Permissions::SUBCONTRACTOR_PAYMENT_APPROVE,
                    'revert' => Permissions::SUBCONTRACTOR_PAYMENT_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 11. sub_payment_confirm
            'sub_payment_confirm' => [
                'modelClass' => SubcontractorPayment::class,
                'permissionByAction' => [
                    'approve' => Permissions::SUBCONTRACTOR_PAYMENT_MARK_PAID,
                    'reject' => Permissions::SUBCONTRACTOR_PAYMENT_MARK_PAID,
                    'revert' => Permissions::SUBCONTRACTOR_PAYMENT_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 12. contract
            'contract' => [
                'modelClass' => Contract::class,
                'permissionByAction' => [
                    'approve' => Permissions::CONTRACT_APPROVE_LEVEL_2,
                    'reject' => Permissions::CONTRACT_APPROVE_LEVEL_2,
                    'revert' => Permissions::CONTRACT_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 13. project_payment_submit (approve only; no reject, no revert)
            'project_payment_submit' => [
                'modelClass' => ProjectPayment::class,
                'permissionByAction' => [
                    'approve' => Permissions::PAYMENT_UPDATE,
                    'reject' => null,
                    'revert' => null,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 14. project_payment
            'project_payment' => [
                'modelClass' => ProjectPayment::class,
                'permissionByAction' => [
                    'approve' => static fn (Model $m): string => $m->getAttribute('status') === 'pending_management_revert'
                        ? Permissions::COST_APPROVE_MANAGEMENT
                        : Permissions::PAYMENT_APPROVE,
                    'reject' => static fn (Model $m): string => $m->getAttribute('status') === 'pending_management_revert'
                        ? Permissions::COST_APPROVE_MANAGEMENT
                        : Permissions::PAYMENT_APPROVE,
                    'revert' => Permissions::PAYMENT_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 15. project_payment_confirm
            'project_payment_confirm' => [
                'modelClass' => ProjectPayment::class,
                'permissionByAction' => [
                    'approve' => static fn (Model $m): string => $m->getAttribute('status') === 'pending_management_revert'
                        ? Permissions::COST_APPROVE_MANAGEMENT
                        : Permissions::PAYMENT_CONFIRM,
                    'reject' => Permissions::PAYMENT_CONFIRM,
                    'revert' => Permissions::PAYMENT_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 16. material_bill
            'material_bill' => [
                'modelClass' => MaterialBill::class,
                'permissionByAction' => [
                    'approve' => static fn (Model $m): string => $m->getAttribute('status') === 'pending_accountant'
                        ? Permissions::MATERIAL_APPROVE_ACCOUNTANT
                        : Permissions::MATERIAL_APPROVE_MANAGEMENT,
                    'reject' => static fn (Model $m): string => $m->getAttribute('status') === 'pending_accountant'
                        ? Permissions::MATERIAL_APPROVE_ACCOUNTANT
                        : Permissions::MATERIAL_APPROVE_MANAGEMENT,
                    'revert' => Permissions::MATERIAL_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 17. payroll
            'payroll' => [
                'modelClass' => Payroll::class,
                'permissionByAction' => [
                    'approve' => static fn (Model $m): string => $m->getAttribute('status') === 'pending_accountant'
                        ? Permissions::COST_APPROVE_ACCOUNTANT
                        : Permissions::COST_APPROVE_MANAGEMENT,
                    'reject' => static fn (Model $m): string => $m->getAttribute('status') === 'pending_accountant'
                        ? Permissions::COST_APPROVE_ACCOUNTANT
                        : Permissions::COST_APPROVE_MANAGEMENT,
                    'revert' => Permissions::COST_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 18. sub_acceptance (no revert)
            'sub_acceptance' => [
                'modelClass' => SubcontractorAcceptance::class,
                'permissionByAction' => [
                    'approve' => Permissions::SUBCONTRACTOR_APPROVE,
                    'reject' => Permissions::SUBCONTRACTOR_APPROVE,
                    'revert' => null,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 19. supplier_acceptance (no revert)
            'supplier_acceptance' => [
                'modelClass' => SupplierAcceptance::class,
                'permissionByAction' => [
                    'approve' => Permissions::ACCEPTANCE_APPROVE_LEVEL_1,
                    'reject' => Permissions::ACCEPTANCE_APPROVE_LEVEL_1,
                    'revert' => null,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 20. construction_log (no revert)
            'construction_log' => [
                'modelClass' => ConstructionLog::class,
                'permissionByAction' => [
                    'approve' => Permissions::LOG_APPROVE,
                    'reject' => Permissions::LOG_APPROVE,
                    'revert' => null,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 21. schedule_adjustment (no revert)
            'schedule_adjustment' => [
                'modelClass' => ScheduleAdjustment::class,
                'permissionByAction' => [
                    'approve' => Permissions::GANTT_UPDATE,
                    'reject' => Permissions::GANTT_UPDATE,
                    'revert' => null,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 22. defect_verify (no revert)
            'defect_verify' => [
                'modelClass' => Defect::class,
                'permissionByAction' => [
                    'approve' => Permissions::DEFECT_VERIFY,
                    'reject' => Permissions::DEFECT_VERIFY,
                    'revert' => null,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 23. budget
            'budget' => [
                'modelClass' => ProjectBudget::class,
                'permissionByAction' => [
                    'approve' => Permissions::BUDGET_APPROVE,
                    'reject' => Permissions::BUDGET_APPROVE,
                    'revert' => Permissions::BUDGET_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 24. warehouse_export (no revert)
            'warehouse_export' => [
                'modelClass' => MaterialTransaction::class,
                'permissionByAction' => [
                    'approve' => Permissions::MATERIAL_APPROVE,
                    'reject' => Permissions::MATERIAL_APPROVE,
                    'revert' => null,
                ],
                'projectResolver' => $projectFromTargetOrSource,
            ],

            // 25. equipment_rental_management
            'equipment_rental_management' => [
                'modelClass' => EquipmentRental::class,
                'permissionByAction' => [
                    'approve' => Permissions::COST_APPROVE_MANAGEMENT,
                    'reject' => Permissions::COST_APPROVE_MANAGEMENT,
                    'revert' => Permissions::EQUIPMENT_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 26. equipment_rental_accountant
            'equipment_rental_accountant' => [
                'modelClass' => EquipmentRental::class,
                'permissionByAction' => [
                    'approve' => Permissions::COST_APPROVE_ACCOUNTANT,
                    'reject' => Permissions::COST_APPROVE_ACCOUNTANT,
                    'revert' => Permissions::EQUIPMENT_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 27. equipment_rental_return
            'equipment_rental_return' => [
                'modelClass' => EquipmentRental::class,
                'permissionByAction' => [
                    'approve' => Permissions::EQUIPMENT_APPROVE,
                    'reject' => Permissions::EQUIPMENT_APPROVE,
                    'revert' => Permissions::EQUIPMENT_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 28. asset_usage_management
            'asset_usage_management' => [
                'modelClass' => AssetUsage::class,
                'permissionByAction' => [
                    'approve' => Permissions::COST_APPROVE_MANAGEMENT,
                    'reject' => Permissions::COST_APPROVE_MANAGEMENT,
                    'revert' => Permissions::EQUIPMENT_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 29. asset_usage_accountant
            'asset_usage_accountant' => [
                'modelClass' => AssetUsage::class,
                'permissionByAction' => [
                    'approve' => Permissions::COST_APPROVE_ACCOUNTANT,
                    'reject' => Permissions::COST_APPROVE_ACCOUNTANT,
                    'revert' => Permissions::EQUIPMENT_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 30. asset_usage_return
            'asset_usage_return' => [
                'modelClass' => AssetUsage::class,
                'permissionByAction' => [
                    'approve' => Permissions::EQUIPMENT_APPROVE,
                    'reject' => Permissions::EQUIPMENT_APPROVE,
                    'revert' => Permissions::EQUIPMENT_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 31. equipment_purchase
            'equipment_purchase' => [
                'modelClass' => EquipmentPurchase::class,
                'permissionByAction' => [
                    'approve' => static fn (Model $m): string => $m->getAttribute('status') === 'pending_accountant'
                        ? Permissions::COST_APPROVE_ACCOUNTANT
                        : Permissions::COST_APPROVE_MANAGEMENT,
                    'reject' => static fn (Model $m): string => $m->getAttribute('status') === 'pending_accountant'
                        ? Permissions::COST_APPROVE_ACCOUNTANT
                        : Permissions::COST_APPROVE_MANAGEMENT,
                    'revert' => Permissions::EQUIPMENT_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 32. equipment_purchase_management
            'equipment_purchase_management' => [
                'modelClass' => EquipmentPurchase::class,
                'permissionByAction' => [
                    'approve' => Permissions::COST_APPROVE_MANAGEMENT,
                    'reject' => Permissions::COST_APPROVE_MANAGEMENT,
                    'revert' => Permissions::EQUIPMENT_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 33. equipment_purchase_accountant
            'equipment_purchase_accountant' => [
                'modelClass' => EquipmentPurchase::class,
                'permissionByAction' => [
                    'approve' => Permissions::COST_APPROVE_ACCOUNTANT,
                    'reject' => Permissions::COST_APPROVE_ACCOUNTANT,
                    'revert' => Permissions::EQUIPMENT_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 34. attendance (no revert in ApprovalActionService)
            'attendance' => [
                'modelClass' => Attendance::class,
                'permissionByAction' => [
                    'approve' => Permissions::ATTENDANCE_APPROVE,
                    'reject' => Permissions::ATTENDANCE_APPROVE,
                    'revert' => null,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 35. maintenance
            'maintenance' => [
                'modelClass' => ProjectMaintenance::class,
                'permissionByAction' => [
                    'approve' => static fn (Model $m): string => $m->getAttribute('status') === 'pending_management_revert'
                        ? Permissions::COST_APPROVE_MANAGEMENT
                        : Permissions::WARRANTY_APPROVE,
                    'reject' => static fn (Model $m): string => $m->getAttribute('status') === 'pending_management_revert'
                        ? Permissions::COST_APPROVE_MANAGEMENT
                        : Permissions::WARRANTY_APPROVE,
                    'revert' => Permissions::WARRANTY_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],

            // 36. warranty
            'warranty' => [
                'modelClass' => ProjectWarranty::class,
                'permissionByAction' => [
                    'approve' => static fn (Model $m): string => $m->getAttribute('status') === 'pending_management_revert'
                        ? Permissions::COST_APPROVE_MANAGEMENT
                        : Permissions::WARRANTY_APPROVE,
                    'reject' => static fn (Model $m): string => $m->getAttribute('status') === 'pending_management_revert'
                        ? Permissions::COST_APPROVE_MANAGEMENT
                        : Permissions::WARRANTY_APPROVE,
                    'revert' => Permissions::WARRANTY_REVERT,
                ],
                'projectResolver' => $projectFromProjectId,
            ],
        ];
    }

    /**
     * Return all 36 mapped approval type keys.
     *
     * @return array<int, string>
     */
    public static function allTypes(): array
    {
        return array_keys(self::map());
    }

    /**
     * Return all type keys that support the given action ('approve', 'reject', or 'revert').
     *
     * @return array<int, string>
     */
    public static function supportedTypesForAction(string $action): array
    {
        self::assertValidAction($action);

        $supported = [];
        foreach (self::map() as $type => $definition) {
            if (($definition['permissionByAction'][$action] ?? null) !== null) {
                $supported[] = $type;
            }
        }

        return $supported;
    }

    /**
     * Check whether a given `$type` and `$action` pair is explicitly supported.
     */
    public static function supports(string $type, string $action): bool
    {
        if (! in_array($action, self::VALID_ACTIONS, true)) {
            return false;
        }

        $map = self::map();
        if (! array_key_exists($type, $map)) {
            return false;
        }

        return ($map[$type]['permissionByAction'][$action] ?? null) !== null;
    }

    /**
     * Retrieve the raw definition for a given `$type`.
     *
     * @return array{
     *     modelClass: class-string<Model>,
     *     permissionByAction: array<string, string|(callable(Model): string)|null>,
     *     projectResolver: callable(Model): (Project|int|null)
     * }
     *
     * @throws InvalidArgumentException with code 422 if `$type` is unknown.
     */
    public static function getDefinition(string $type): array
    {
        $map = self::map();

        if (! array_key_exists($type, $map)) {
            throw new InvalidArgumentException(
                "Loại phê duyệt không được hỗ trợ hoặc không hợp lệ: '{$type}'.",
                422
            );
        }

        return $map[$type];
    }

    /**
     * Resolve the required permission constant for a loaded model instance.
     *
     * @throws InvalidArgumentException with code 422 if `$type` or `$action` is unsupported.
     */
    public static function resolvePermission(string $type, string $action, Model $model): string
    {
        self::assertValidAction($action);
        $definition = self::getDefinition($type);

        $entry = $definition['permissionByAction'][$action] ?? null;
        if ($entry === null) {
            throw new InvalidArgumentException(
                "Hành động '{$action}' không được hỗ trợ cho loại phê duyệt '{$type}'.",
                422
            );
        }

        $permission = is_callable($entry) ? (string) $entry($model) : $entry;
        if ($permission === '') {
            throw new InvalidArgumentException(
                "Không thể xác định quyền RBAC cho '{$type}' ({$action}).",
                422
            );
        }

        return $permission;
    }

    /**
     * Resolve model instance, required permission, and project scope for (`$type`, `$action`, `$id`).
     *
     * @return array{
     *     type: string,
     *     action: string,
     *     model_class: class-string<Model>,
     *     model: Model,
     *     permission: string,
     *     project: Project|int|null,
     *     project_id: int|null
     * }
     *
     * @throws InvalidArgumentException with code 422 for unknown type or unsupported action.
     * @throws ModelNotFoundException when the target record does not exist.
     */
    public static function resolve(string $type, string $action, int $id): array
    {
        self::assertValidAction($action);
        $definition = self::getDefinition($type);

        if (($definition['permissionByAction'][$action] ?? null) === null) {
            throw new InvalidArgumentException(
                "Hành động '{$action}' không được hỗ trợ cho loại phê duyệt '{$type}'.",
                422
            );
        }

        /** @var class-string<Model> $modelClass */
        $modelClass = $definition['modelClass'];

        /** @var Model|null $model */
        $model = $modelClass::query()->find($id);
        if (! $model instanceof Model) {
            $exception = new ModelNotFoundException("Không tìm thấy bản ghi '{$type}' #{$id}.");
            $exception->setModel($modelClass, [$id]);

            throw $exception;
        }

        $permission = self::resolvePermission($type, $action, $model);
        $project = ($definition['projectResolver'])($model);
        $projectId = $project instanceof Project
            ? (int) $project->id
            : (is_int($project) ? $project : null);

        return [
            'type' => $type,
            'action' => $action,
            'model_class' => $modelClass,
            'model' => $model,
            'permission' => $permission,
            'project' => $project,
            'project_id' => $projectId,
        ];
    }

    /**
     * @throws InvalidArgumentException with code 422 when `$action` is not approve/reject/revert.
     */
    private static function assertValidAction(string $action): void
    {
        if (! in_array($action, self::VALID_ACTIONS, true)) {
            throw new InvalidArgumentException(
                "Hành động phê duyệt không hợp lệ: '{$action}'. Chỉ chấp nhận: approve, reject, revert.",
                422
            );
        }
    }
}
