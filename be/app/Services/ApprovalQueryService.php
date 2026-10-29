<?php

namespace App\Services;

use App\Models\Acceptance;
use App\Models\Cost;
use App\Models\ChangeRequest;
use App\Models\AdditionalCost;
use App\Models\SubcontractorPayment;
use App\Models\Contract;
use App\Models\ProjectPayment;
use App\Models\SubcontractorAcceptance;
use App\Models\SupplierAcceptance;
use App\Models\ConstructionLog;
use App\Models\ScheduleAdjustment;
use App\Models\Defect;
use App\Models\ProjectBudget;
use App\Models\EquipmentRental;
use App\Models\AssetUsage;
use App\Models\MaterialBill;
use App\Models\Attendance;
use App\Models\ProjectMaintenance;
use App\Models\ProjectWarranty;
use App\Models\Payroll;
use App\Models\User;
use App\Models\Approval;
use App\Constants\Permissions;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * ApprovalQueryService — Single source of truth for Approval Center data.
 *
 * Both CrmApprovalController (Web/Inertia) and ApprovalCenterController (Mobile API)
 * use this service to ensure queries are always consistent and synchronized.
 *
 * IMPORTANT: All Cost queries automatically exclude linked costs
 * (material_bill_id / subcontractor_payment_id) to prevent duplication,
 * since MaterialBills and SubcontractorPayments have their own dedicated sections.
 */
class ApprovalQueryService
{
    /**
     * Get the full formatted dashboard data for mobile applications.
     * This combines raw data fetching with transformation/formatting.
     */
    /**
     * Get the full formatted dashboard data for mobile applications.
     *
     * Optimized: supports pagination via $page/$perPage to avoid sending
     * hundreds of items in a single response.
     */
    public function getMobileDashboardData($user, string $type = 'all', int $page = 1, int $perPage = 50): array
    {
        // 1. Determine user's approval capabilities for 'can_approve' flags
        $canApproveManagement = $user->hasPermission(Permissions::COST_APPROVE_MANAGEMENT) || $user->hasPermission(Permissions::COMPANY_COST_APPROVE_MANAGEMENT) || $user->isSuperAdmin();
        $canApproveAccountant = $user->hasPermission(Permissions::COST_APPROVE_ACCOUNTANT) || $user->hasPermission(Permissions::COMPANY_COST_APPROVE_ACCOUNTANT) || $user->isSuperAdmin();

        // 2. Fetch raw data from the same source used by Web
        $data = $this->getApprovalData($user, 'all');
        
        $result = [
            'summary' => [],
            'items' => [],
            'recent_items' => [],
            'stats' => [],
            'grand_total' => 0,
            'pagination' => [],
        ];

        // 3. Build ALL Items Array once (needed for counts/summary)
        $allItems = $this->buildMobileItems($user, $data, 'all', $canApproveManagement, $canApproveAccountant);

        // 4. Build Summary from the already processed list
        $result['summary'] = $this->buildMobileSummaryFromProcessedItems($user, $allItems);

        // 5. Filter for the requested type
        if ($type === 'all' || in_array($type, ['management', 'accountant', 'project_manager', 'supervisor', 'customer', 'hr'])) {
            $filteredItems = ($type === 'all')
                ? $allItems
                : array_values(array_filter($allItems, fn($i) => ($i['role_group'] ?? '') === $type));
        } else {
            $filteredItems = array_values(array_filter($allItems, fn($i) => ($i['type'] ?? '') === $type));
        }

        // 5b. Sort by date DESC
        usort($filteredItems, fn($a, $b) => strtotime($b['created_at']) - strtotime($a['created_at']));

        // 5c. Paginate
        $totalItems = count($filteredItems);
        $totalPages = max(1, (int) ceil($totalItems / $perPage));
        $page = max(1, min($page, $totalPages));
        $offset = ($page - 1) * $perPage;
        $paginatedItems = array_slice($filteredItems, $offset, $perPage);

        // 5d. Inject Role Info for UI elements
        foreach ($paginatedItems as &$item) {
            $item = array_merge($item, $this->getRequiredRoleInfo($item['approval_level'] ?? 'management'));
        }
        unset($item);

        $result['items'] = $paginatedItems;
        $result['pagination'] = [
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $totalItems,
            'last_page' => $totalPages,
            'has_more' => $page < $totalPages,
        ];

        // 6. Build Recent Activity (only on first page to save tokens)
        $result['recent_items'] = ($page === 1)
            ? $this->buildRecentMobileItems($user, $data)
            : [];

        // 7. Stats Overview
        $result['stats'] = array_merge(
            $this->getStats($user, isset($data['projectIds']) ? false : true, $data['projectIds'] ?? [], $data),
            [
                'pending_total' => $totalItems,
                'pending_amount' => (float) array_sum(array_column($filteredItems, 'amount')),
            ]
        );

        // 8. Role Info for recent items (only on first page)
        foreach ($result['recent_items'] as &$item) {
            $item = array_merge($item, $this->getRequiredRoleInfo($item['approval_level'] ?? 'history'));
        }
        unset($item);

        $result['grand_total'] = $totalItems;
        $result['user_roles'] = $user->roles->pluck('name')->toArray();

        // 9. Budget Items — only for accountant context, only on page 1
        $result['budget_items_by_project'] = ($page === 1)
            ? $this->getBudgetItemsForContext($user, $filteredItems, $canApproveAccountant)
            : [];

        return $result;
    }

    /**
     * Map Cost model to Mobile API item format
     */
    private function mapCostToItem($cost, $type, $canApproveManagement, $canApproveAccountant)
    {
        return [
            'id' => $cost->id,
            'type' => $type,
            'title' => $cost->name,
            'subtitle' => $cost->costGroup->name ?? ($cost->project?->name ?? 'Không phân nhóm'),
            'amount' => (float) $cost->amount,
            'status' => $cost->status,
            'status_label' => $this->getStatusLabel($cost->status),
            'created_by' => $cost->creator->name ?? 'N/A',
            'created_at' => $cost->created_at->toISOString(),
            'project_id' => $cost->project_id,
            'route' => $cost->project_id ? "/projects/{$cost->project_id}/costs" : "/finance/costs",
            'can_approve' => str_contains($cost->status, 'management') ? $canApproveManagement : $canApproveAccountant,
            'approval_level' => str_contains($cost->status, 'management') ? 'management' : 'accountant',
            'attachments' => $this->formatAttachments($cost),
            'attachments_count' => $cost->attachments->count(),
            'description' => $cost->description,
        ];
    }

    /**
     * Format attachments for mobile consumption
     */
    private function formatAttachments($model): array
    {
        if (!$model || !method_exists($model, 'attachments') || !$model->attachments) {
            return [];
        }

        return $model->attachments->map(fn($a) => [
            'id' => $a->id,
            'name' => $a->original_name ?? $a->file_name,
            'url' => str_starts_with($a->file_url, 'http') ? $a->file_url : asset($a->file_url),
            'size' => $a->file_size_formatted ?? '',
            'type' => $a->mime_type ?? 'application/octet-stream',
            'tag' => $a->description, // 'before' or 'after'
        ])->toArray();
    }

    private function formatAttachmentsByTag($model, string $tag): array
    {
        if (!$model || !method_exists($model, 'attachments') || !$model->attachments) {
            return [];
        }

        return $model->attachments
            ->filter(fn($a) => $a->description === $tag || ($tag === 'before' && empty($a->description)))
            ->map(fn($a) => [
                'id' => $a->id,
                'name' => $a->original_name ?? $a->file_name,
                'url' => str_starts_with($a->file_url, 'http') ? $a->file_url : asset($a->file_url),
                'size' => $a->file_size_formatted ?? '',
                'type' => $a->mime_type ?? 'application/octet-stream',
                'tag' => $a->description,
            ])->values()->toArray();
    }

    /**
     * Metadata for role-based buckets in the UI
     */
    public function getRequiredRoleInfo(string $level): array
    {
        return match ($level) {
            'management' => ['role_label' => 'Ban điều hành', 'role_icon' => 'business-outline', 'role_color' => '#F59E0B'],
            'accountant' => ['role_label' => 'Kế toán', 'role_icon' => 'calculator-outline', 'role_color' => '#10B981'],
            'project_manager' => ['role_label' => 'Quản lý dự án', 'role_icon' => 'construct-outline', 'role_color' => '#3B82F6'],
            'supervisor' => ['role_label' => 'Giám sát', 'role_icon' => 'search-outline', 'role_color' => '#8B5CF6'],
            'customer' => ['role_label' => 'Khách hàng', 'role_icon' => 'person-outline', 'role_color' => '#EF4444'],
            default => ['role_label' => 'Lịch sử', 'role_icon' => 'time-outline', 'role_color' => '#6B7280'],
        };
    }

    // =========================================================================
    // MAIN ENTRY POINT
    // =========================================================================

    /**
     * Get all approval data for a user.
     *
     * @param  object  $user          Authenticated user (Admin or API user)
     * @param  string  $type          Filter type ('all' or specific type like 'project_cost')
     * @return array   Keyed array of Eloquent collections + stats
     */
    public function getApprovalData($user, string $type = 'all'): array
    {
        $isSuperAdmin = $user->isSuperAdmin();
        $isCustomer = $user->isCustomer();

        $isGlobalApprover = $user->hasPermission(Permissions::COST_APPROVE_MANAGEMENT) 
            || $user->hasPermission(Permissions::COST_APPROVE_ACCOUNTANT)
            || $user->hasPermission(Permissions::PAYMENT_CONFIRM)
            || $user->hasPermission(Permissions::FINANCE_MANAGE);

        $canSeeAllProjects = $isSuperAdmin || $isGlobalApprover;
        
        // Define projects the user is explicitly linked to
        $projectIds = [];
        if (!$canSeeAllProjects) {
            $assignedViaPersonnel = $user->projects()->pluck('projects.id')->toArray();
            
            // Also include projects where user is explicitly set as Customer, PM or Supervisor on the project model
            $assignedViaModel = \App\Models\Project::where('customer_id', $user->id)
                ->orWhere('project_manager_id', $user->id)
                ->orWhere('supervisor_id', $user->id)
                ->pluck('id')
                ->toArray();
                
            $projectIds = array_unique(array_merge($assignedViaPersonnel, $assignedViaModel));
        }

        // Fetch centralized approvals for integrated models
        $query = Approval::where('status', 'pending')
            ->when(!$canSeeAllProjects, function ($q) use ($projectIds) {
                return $q->where(function ($sq) use ($projectIds) {
                    $sq->whereIn('project_id', $projectIds)
                       ->orWhereNull('project_id');
                });
            })
            ->with([
                'approvable' => function ($morphTo) {
                    $morphTo->morphWith([
                        \App\Models\Cost::class => [
                            'attachments', 
                            'materialBill.attachments', 
                            'subcontractorPayment.attachments', 
                            'additionalCost.attachments', 
                            'equipmentRental.attachments'
                        ],
                        // Eager-load đầy đủ nhà cung cấp, danh sách mặt hàng và dự án cho phiếu vật tư
                        \App\Models\MaterialBill::class => ['attachments', 'supplier', 'items.material', 'project', 'creator'],
                        \App\Models\SubcontractorPayment::class => ['attachments'],
                    ]);
                },
                'project:id,name,code',
                'user:id,name'
            ]);

        $allApprovals = $query->get()->unique(fn($a) => $a->approvable_type . $a->approvable_id);

        $data = [];
        $data['projectIds'] = $projectIds; // For stats
        $data['approvals'] = $allApprovals; // New central source

        // ═══════════════════════════════════════════════════════════════
        // OPTIMIZED: Group approvals ONCE by type, then distribute
        // (replaces 20+ individual filter() passes → single groupBy)
        // ═══════════════════════════════════════════════════════════════
        $grouped = $allApprovals->groupBy('approvable_type');

        // Helper: pluck approvable models from grouped collection
        $pluckModels = fn($class) => ($grouped[$class] ?? collect())->pluck('approvable')->filter();

        // Costs — split by approval level (ALWAYS exclude linked costs which have dedicated approval handlers)
        $allCosts = $pluckModels(Cost::class)->filter(function ($c) {
            return is_null($c->material_bill_id ?? null)
                && is_null($c->subcontractor_payment_id ?? null)
                && is_null($c->payroll_id ?? null)
                && is_null($c->additional_cost_id ?? null)
                && is_null($c->equipment_rental_id ?? null)
                && is_null($c->equipment_purchase_id ?? null)
                && is_null($c->attendance_id ?? null);
        });
        $data['costs_management'] = $allCosts->filter(fn($c) => str_contains($c->status ?? '', 'management'));
        $data['costs_accountant'] = $allCosts->filter(fn($c) => str_contains($c->status ?? '', 'accountant'));


        // Acceptances — split by workflow_status
        $allAcceptances = $pluckModels(Acceptance::class);
        $data['acceptance_supervisor'] = $allAcceptances->filter(fn($a) => ($a->workflow_status ?? '') === 'submitted');
        $data['acceptance_customer'] = $allAcceptances->filter(fn($a) => ($a->workflow_status ?? '') === 'supervisor_approved');
        $data['acceptance_pm'] = collect(); // Deprecated — level 2 removed
        $data['acceptance_items'] = collect(); // Deprecated — merged into acceptances

        // Simple types (no sub-splitting needed)
        $data['additional_costs'] = $pluckModels(AdditionalCost::class);
        $data['change_requests'] = $pluckModels(ChangeRequest::class);
        $data['sub_acceptances'] = $pluckModels(SubcontractorAcceptance::class);
        $data['supplier_acceptances'] = $pluckModels(SupplierAcceptance::class);
        $data['contracts'] = $pluckModels(Contract::class);
        $data['construction_logs'] = collect([]); // BUSINESS RULE: Nhật ký không cần duyệt
        $data['schedule_adjustments'] = $pluckModels(ScheduleAdjustment::class);
        $data['defects'] = $pluckModels(Defect::class);
        $data['budgets'] = $pluckModels(ProjectBudget::class);
        $data['attendances_pending'] = $pluckModels(Attendance::class);
        // Bảo trì & Bảo hành — tách phiếu xin hiệu chỉnh về nhóm BĐH
        $allMaintenances = $pluckModels(ProjectMaintenance::class);
        $data['maintenances_management'] = $allMaintenances->filter(fn($m) => ($m->status ?? '') === 'pending_management_revert');
        $data['maintenances'] = $allMaintenances->filter(fn($m) => ($m->status ?? '') !== 'pending_management_revert');

        $allWarranties = $pluckModels(ProjectWarranty::class);
        $data['warranties_management'] = $allWarranties->filter(fn($w) => ($w->status ?? '') === 'pending_management_revert');
        $data['warranties'] = $allWarranties->filter(fn($w) => ($w->status ?? '') !== 'pending_management_revert');

        $data['warehouse_exports'] = $pluckModels(\App\Models\MaterialTransaction::class)->filter(fn($t) => $t->type === 'export' && $t->status === 'pending');

        // Material Bills — split by approval level
        $allMaterialBills = $pluckModels(MaterialBill::class);
        $data['material_bills_management'] = $allMaterialBills->filter(fn($b) => str_contains($b->status ?? '', 'management'));
        $data['material_bills_accountant'] = $allMaterialBills->filter(fn($b) => str_contains($b->status ?? '', 'accountant'));

        // Payrolls — split by approval level
        $allPayrolls = $pluckModels(Payroll::class);
        $data['payrolls_management'] = $allPayrolls->filter(fn($p) => str_contains($p->status ?? '', 'management'));
        $data['payrolls_accountant'] = $allPayrolls->filter(fn($p) => str_contains($p->status ?? '', 'accountant'));

        // Payments — tách phiếu xin hiệu chỉnh về nhóm BĐH
        $allPayments = $pluckModels(ProjectPayment::class);
        $data['payments_management'] = $allPayments->filter(fn($p) => ($p->status ?? '') === 'pending_management_revert');
        $data['payments_pending'] = $allPayments->filter(fn($p) => !in_array($p->status ?? '', ['customer_paid', 'pending_management_revert']));
        $data['payments_paid'] = $allPayments->filter(fn($p) => ($p->status ?? '') === 'customer_paid');

        // Subcontractor Payments — split by approval level
        $allSubPayments = $pluckModels(SubcontractorPayment::class);
        $data['sub_payments_management'] = $allSubPayments->filter(fn($p) => str_contains($p->status ?? '', 'management'));
        $data['sub_payments_accountant'] = $allSubPayments->filter(fn($p) => str_contains($p->status ?? '', 'accountant'));

        // Equipment Rentals — split by status
        $allEquipRentals = $pluckModels(EquipmentRental::class);
        $data['equipment_rentals_management'] = $allEquipRentals->filter(fn($r) => str_contains($r->status ?? '', 'management'));
        $data['equipment_rentals_accountant'] = $allEquipRentals->filter(fn($r) => str_contains($r->status ?? '', 'accountant'));
        $data['equipment_rentals_return'] = $allEquipRentals->filter(fn($r) => str_contains($r->status ?? '', 'return'));

        // Asset Usages — split by status
        $allAssetUsages = $pluckModels(AssetUsage::class);
        $data['asset_usages_management'] = $allAssetUsages->filter(fn($u) => str_contains($u->status ?? '', 'management'));
        $data['asset_usages_accountant'] = $allAssetUsages->filter(fn($u) => str_contains($u->status ?? '', 'accountant'));
        $data['asset_usages_return'] = $allAssetUsages->filter(fn($u) => str_contains($u->status ?? '', 'return'));

        // Equipment Purchases — split by status
        $allEquipPurchases = $pluckModels(\App\Models\EquipmentPurchase::class);
        $data['equipment_purchases_management'] = $allEquipPurchases->filter(fn($p) => str_contains($p->status ?? '', 'management'));
        $data['equipment_purchases_accountant'] = $allEquipPurchases->filter(fn($p) => str_contains($p->status ?? '', 'accountant'));

        // Equipment Inventory — split by status
        $allEquipInventory = $pluckModels(\App\Models\Equipment::class);
        $data['equipment_inventory_management'] = $allEquipInventory->filter(fn($e) => str_contains($e->status ?? '', 'management'));
        $data['equipment_inventory_accountant'] = $allEquipInventory->filter(fn($e) => str_contains($e->status ?? '', 'accountant'));

        // ═══════════════════════════════════════════════════════════════
        // RECENT ACTIVITY (Hoạt động gần đây)
        // ═══════════════════════════════════════════════════════════════
        $data['recent'] = $this->getRecentActivity($canSeeAllProjects, $projectIds);

        // ═══════════════════════════════════════════════════════════════
        // STATS / KPI
        // ═══════════════════════════════════════════════════════════════
        $data['stats'] = $this->getStats($user, $canSeeAllProjects, $projectIds, $data);

        return $data;
    }

    // =========================================================================
    // COST QUERY — Always excludes linked costs
    // =========================================================================

    /**
     * Query costs with built-in duplicate prevention.
     * ALWAYS excludes costs linked to MaterialBills or SubcontractorPayments.
     */
    /**
     * Query costs with built-in duplicate prevention.
     * ALWAYS excludes costs linked to MaterialBills or SubcontractorPayments.
     */
    private function getCosts(array $statuses, bool $canSeeAllProjects, array $projectIds, array $relations): Collection
    {
        return Cost::whereIn('status', $statuses)
            ->whereNull('material_bill_id')
            ->whereNull('subcontractor_payment_id')
            ->whereNull('payroll_id')
            ->whereNull('additional_cost_id')
            ->whereNull('equipment_rental_id')
            ->whereNull('equipment_purchase_id')
            ->whereNull('attendance_id')

            ->when(!$canSeeAllProjects, function ($q) use ($projectIds) {
                // For non-Global/SuperAdmins: 
                // 1. Show Project Costs they belong to.
                // 2. Show Company Costs (project_id IS NULL)
                return $q->where(function ($sq) use ($projectIds) {
                    $sq->whereIn('project_id', $projectIds)
                       ->orWhereNull('project_id');
                });
            })
            ->with($relations)
            ->orderBy('created_at', 'desc')
            ->get();
    }

    // =========================================================================
    // RECENT ACTIVITY
    // =========================================================================

    private function getRecentActivity(bool $canSeeAllProjects, array $projectIds): array
    {
        $recentApprovals = Approval::whereIn('status', ['approved', 'rejected'])
            ->when(!$canSeeAllProjects, function ($q) use ($projectIds) {
                return $q->where(function ($sq) use ($projectIds) {
                    $sq->whereIn('project_id', $projectIds)
                       ->orWhereNull('project_id');
                });
            })
            ->with([
                'approvable' => function ($morphTo) {
                    $morphTo->morphWith([
                        \App\Models\Cost::class => [
                            'attachments', 
                            'materialBill.attachments', 
                            'subcontractorPayment.attachments', 
                            'additionalCost.attachments', 
                            'equipmentRental.attachments'
                        ],
                        \App\Models\MaterialBill::class => ['attachments'],
                        \App\Models\SubcontractorPayment::class => ['attachments'],
                        \App\Models\EquipmentRental::class => ['attachments'],
                        \App\Models\EquipmentPurchase::class => ['items', 'attachments'],
                        \App\Models\Acceptance::class => ['attachments'],
                        \App\Models\Contract::class => ['attachments'],
                    ]);
                },
                'project:id,name,code',
                'user:id,name'
            ])
            ->orderBy('updated_at', 'desc')
            ->limit(300)
            ->get();

        return [
            'approvals' => $recentApprovals,
            'costs' => $recentApprovals->filter(fn($a) => $a->approvable_type === Cost::class)->pluck('approvable')->filter(),
            'change_requests' => $recentApprovals->filter(fn($a) => $a->approvable_type === ChangeRequest::class)->pluck('approvable')->filter(),
            'additional_costs' => $recentApprovals->filter(fn($a) => $a->approvable_type === AdditionalCost::class)->pluck('approvable')->filter(),
            'sub_payments' => $recentApprovals->filter(fn($a) => $a->approvable_type === SubcontractorPayment::class)->pluck('approvable')->filter(),
            'acceptances' => $recentApprovals->filter(fn($a) => $a->approvable_type === Acceptance::class)->pluck('approvable')->filter(),
            'budgets' => $recentApprovals->filter(fn($a) => $a->approvable_type === ProjectBudget::class)->pluck('approvable')->filter(),
            'equipment_rentals' => $recentApprovals->filter(fn($a) => $a->approvable_type === EquipmentRental::class)->pluck('approvable')->filter(),
            'asset_usages' => $recentApprovals->filter(fn($a) => $a->approvable_type === AssetUsage::class)->pluck('approvable')->filter(),
            'contracts' => $recentApprovals->filter(fn($a) => $a->approvable_type === Contract::class)->pluck('approvable')->filter(),
            'project_payments' => $recentApprovals->filter(fn($a) => $a->approvable_type === ProjectPayment::class)->pluck('approvable')->filter(),
            'material_bills' => $recentApprovals->filter(fn($a) => $a->approvable_type === MaterialBill::class)->pluck('approvable')->filter(),
            'sub_acceptances' => $recentApprovals->filter(fn($a) => $a->approvable_type === SubcontractorAcceptance::class)->pluck('approvable')->filter(),
            'supplier_acceptances' => $recentApprovals->filter(fn($a) => $a->approvable_type === SupplierAcceptance::class)->pluck('approvable')->filter(),
            'construction_logs' => collect([]), // BUSINESS RULE: Nhật ký không cần duyệt
            'schedule_adjustments' => $recentApprovals->filter(fn($a) => $a->approvable_type === ScheduleAdjustment::class)->pluck('approvable')->filter(),
            'defects' => $recentApprovals->filter(fn($a) => $a->approvable_type === Defect::class)->pluck('approvable')->filter(),
            'equipment_purchases' => $recentApprovals->filter(fn($a) => $a->approvable_type === \App\Models\EquipmentPurchase::class)->pluck('approvable')->filter(),
            'attendances' => $recentApprovals->filter(fn($a) => $a->approvable_type === Attendance::class)->pluck('approvable')->filter(),
            'maintenances' => $recentApprovals->filter(fn($a) => $a->approvable_type === ProjectMaintenance::class)->pluck('approvable')->filter(),
            'warranties' => $recentApprovals->filter(fn($a) => $a->approvable_type === ProjectWarranty::class)->pluck('approvable')->filter(),
            'payrolls' => $recentApprovals->filter(fn($a) => $a->approvable_type === Payroll::class)->pluck('approvable')->filter(),
            'acceptance_items' => collect(), // Deprecated
        ];
    }

    // =========================================================================
    // STATS / KPI
    // =========================================================================

    private function getStats($user, bool $canSeeAllProjects, array $projectIds, array $data): array
    {
        $isCustomer = $user->hasPermission(Permissions::ACCEPTANCE_APPROVE_LEVEL_3);
        $allApprovals = $data['approvals'] ?? collect();

        // Count pending by group for the dashboard
        $realPendingManagement = $allApprovals->filter(function($a) {
            $status = $a->approvable->status ?? '';
            $type = $a->approvable_type;
            return (
                $status === 'pending_management_revert' ||
                ($type === Cost::class && in_array($status, ['pending', 'pending_management_approval'])) ||
                ($type === MaterialBill::class && in_array($status, ['pending', 'pending_management'])) ||
                ($type === Payroll::class && $status === 'pending_management') ||
                ($type === AdditionalCost::class) ||
                ($type === SubcontractorPayment::class && $status === 'pending_management_approval') ||
                ($type === EquipmentRental::class && $status === 'pending_management') ||
                ($type === AssetUsage::class && $status === 'pending_management') ||
                ($type === \App\Models\EquipmentPurchase::class && $status === 'pending_management') ||
                ($type === \App\Models\Equipment::class && $status === 'pending_management')
            );
        })->count();

        $realPendingAccountant = $allApprovals->filter(function($a) {
            $status = $a->approvable->status ?? '';
            $type = $a->approvable_type;
            return (
                ($type === Cost::class && $status === 'pending_accountant_approval') ||
                ($type === MaterialBill::class && $status === 'pending_accountant') ||
                ($type === Payroll::class && $status === 'pending_accountant') ||
                ($type === ProjectPayment::class && $status === 'customer_paid') ||
                ($type === SubcontractorPayment::class && $status === 'pending_accountant_confirmation') ||
                ($type === EquipmentRental::class && in_array($status, ['pending_accountant', 'pending_return'])) ||
                ($type === AssetUsage::class && in_array($status, ['pending_accountant', 'pending_return'])) ||
                ($type === \App\Models\EquipmentPurchase::class && $status === 'pending_accountant') ||
                ($type === \App\Models\Equipment::class && $status === 'pending_accountant')
            );
        })->count();

        $realPendingAcceptance = $allApprovals->filter(fn($a) =>
            ($a->approvable->status ?? '') !== 'pending_management_revert' &&
            in_array($a->approvable_type, [Acceptance::class, ProjectMaintenance::class, ProjectWarranty::class])
        )->count();
        
        // Stats for TODAY from centralized table
        $approvedToday = Approval::where('status', 'approved')->whereDate('updated_at', today())
            ->when(!$canSeeAllProjects, fn($q) => $q->whereIn('project_id', $projectIds))
            ->count();

        $rejectedToday = Approval::where('status', 'rejected')->whereDate('updated_at', today())
            ->when(!$canSeeAllProjects, fn($q) => $q->whereIn('project_id', $projectIds))
            ->count();

        // Amount calculation
        $totalPendingAmount = $allApprovals->sum(function($a) {
            return (float) ($a->metadata['amount'] ?? $a->metadata['total_amount'] ?? $a->metadata['total_cost'] ?? $a->metadata['net_salary'] ?? 0);
        });

        $isSuperAdmin = $user->isSuperAdmin();

        return [
            'pending_management' => ($isCustomer && !$isSuperAdmin) ? 0 : $realPendingManagement,
            'pending_accountant' => ($isCustomer && !$isSuperAdmin) ? 0 : $realPendingAccountant,
            'pending_acceptance' => $realPendingAcceptance,
            'pending_others' => $allApprovals->count(), 
            'approved_today' => $approvedToday,
            'rejected_today' => $rejectedToday,
            'total_pending_amount' => (float) $totalPendingAmount,
        ];
    }

    // =========================================================================
    // STATUS LABELS (shared between CRM and Mobile)
    // =========================================================================

    public function getStatusLabel(string $status): string
    {
        return match ($status) {
            'draft' => 'Nháp',
            'pending', 'pending_approval', 'pending_customer' => 'Chờ duyệt',
            'pending_management_approval', 'pending_management' => 'Chờ BĐH duyệt',
            'pending_management_revert' => 'Chờ BĐH duyệt hiệu chỉnh',
            'pending_accountant_approval', 'pending_accountant' => 'Chờ KT xác nhận',
            'pending_accountant_confirmation' => 'Chờ KT xác nhận',
            'pending_customer_approval', 'customer_pending_approval' => 'Chờ duyệt',
            'project_manager_approved' => 'Đã duyệt (PM)',
            'supervisor_approved' => 'Chờ QLDA duyệt',
            'submitted' => 'Đã gửi',
            'under_review' => 'Đang xem xét',
            'approved', 'customer_approved', 'active', 'completed', 'done' => 'Đã duyệt',
            'customer_paid' => 'KH báo TT',
            'paid', 'confirmed' => 'Đã thanh toán',
            'rejected' => 'Bị từ chối',
            'fixed' => 'Đã sửa — Chờ xác nhận',
            'verified' => 'Đã xác nhận',
            'pending_return' => 'Chờ xác nhận trả',
            'overdue' => 'Quá hạn (Chờ thanh toán)',
            default => $status,
        };
    }

    // =========================================================================
    // HELPERS
    // =========================================================================

    private function shouldInclude(string $type, array $types): bool
    {
        return in_array($type, $types);
    }

    /**
     * Build mobile-specific items array
     */
    public function buildMobileItems($user, $data, $type = 'all', $canApproveManagement = false, $canApproveAccountant = false)
    {
        $items = [];
        
        // Visibility flags
        $showAccountant = $user->hasPermission(Permissions::COST_APPROVE_ACCOUNTANT) || $user->hasPermission(Permissions::COMPANY_COST_APPROVE_ACCOUNTANT) || $user->isSuperAdmin();
        $showManagement = $user->hasPermission(Permissions::COST_APPROVE_MANAGEMENT) || $user->hasPermission(Permissions::COMPANY_COST_APPROVE_MANAGEMENT) || $showAccountant || $user->isSuperAdmin();
        $showPM = $user->hasPermission(Permissions::ACCEPTANCE_APPROVE_LEVEL_2) || $user->hasPermission(Permissions::CHANGE_REQUEST_APPROVE) || $user->hasPermission(Permissions::BUDGET_APPROVE) || $user->isSuperAdmin();
        $showSupervisor = $user->hasPermission(Permissions::ACCEPTANCE_APPROVE_LEVEL_1) || $user->hasPermission(Permissions::LOG_APPROVE) || $user->isSuperAdmin();
        $showCustomer = $user->hasPermission(Permissions::ACCEPTANCE_APPROVE_LEVEL_3) || $user->hasPermission(Permissions::CONTRACT_APPROVE_LEVEL_2) || $user->hasPermission(Permissions::PAYMENT_APPROVE) || $user->isSuperAdmin();

        // 1. MANAGEMENT BUCKET
        if ($showManagement) {
            foreach ($data['costs_management']->whereNotNull('project_id') as $c) {
                if ($type === 'all' || $type === 'management' || $type === 'project_cost') {
                    $items[] = array_merge($this->mapCostToItem($c, 'project_cost', $canApproveManagement, false), ['role_group' => 'management']);
                }
            }
            foreach ($data['costs_management']->whereNull('project_id') as $c) {
                if ($type === 'all' || $type === 'management' || $type === 'company_cost') {
                    $items[] = array_merge($this->mapCostToItem($c, 'company_cost', $canApproveManagement, false), ['role_group' => 'management']);
                }
            }
            if ($type === 'all' || $type === 'management' || $type === 'material_bill') {
                foreach ($data['material_bills_management'] ?? [] as $b) {
                    $items[] = [
                        'id' => $b->id, 'type' => 'material_bill', 'title' => 'Vật tư: ' . ($b->bill_number ?? "#{$b->id}"),
                        'subtitle' => $b->project->name ?? 'Dự án', 'amount' => (float) ($b->total_amount ?? 0),
                        'status' => $b->status, 'status_label' => $this->getStatusLabel($b->status),
                        'created_by' => $b->creator->name ?? 'N/A', 'created_at' => $b->created_at->toISOString(),
                        'project_id' => $b->project_id, 'can_approve' => $canApproveManagement,
                        'approval_level' => 'management', 'role_group' => 'management',
                        'attachments' => $this->formatAttachments($b),
                        'attachments_count' => $b->attachments->count(),
                    ];
                }
            }
            if ($type === 'all' || $type === 'management' || $type === 'payroll') {
                foreach ($data['payrolls_management'] ?? [] as $p) {
                    $items[] = [
                        'id' => $p->id, 'type' => 'payroll', 'title' => 'Phiếu lương: ' . ($p->payroll_number ?? "#{$p->id}"),
                        'subtitle' => ($p->user->name ?? 'Nhân viên') . ($p->project ? ' - ' . $p->project->name : ''),
                        'amount' => (float) ($p->net_salary ?? 0),
                        'status' => $p->status, 'status_label' => $this->getStatusLabel($p->status),
                        'created_by' => 'Nhân sự', 'created_at' => $p->created_at->toISOString(),
                        'project_id' => $p->project_id, 'can_approve' => $user->hasPermission(Permissions::HR_SALARY_MANAGE) || $user->hasPermission(Permissions::COST_APPROVE_MANAGEMENT) || $user->isSuperAdmin(),
                        'approval_level' => 'management', 'role_group' => 'management',
                        'attachments' => $this->formatAttachments($p),
                        'attachments_count' => $p->attachments->count(),
                    ];
                }
            }
            // CR, AC, Budgets, Sub Acceptances
            if ($type === 'all' || $type === 'management' || $type === 'change_request') {
                foreach ($data['change_requests'] ?? [] as $cr) {
                    $items[] = [
                        'id' => $cr->id, 'type' => 'change_request', 'title' => 'CR: ' . $cr->title,
                        'subtitle' => $cr->project->name ?? 'Dự án', 'amount' => 0,
                        'status' => $cr->status, 'status_label' => $this->getStatusLabel($cr->status),
                        'created_by' => $cr->requester->name ?? 'N/A', 'created_at' => $cr->created_at->toISOString(),
                        'project_id' => $cr->project_id, 'can_approve' => $user->hasPermission(Permissions::CHANGE_REQUEST_APPROVE) || $user->isSuperAdmin(), 
                        'approval_level' => 'management', 'role_group' => 'management',
                        'attachments' => $this->formatAttachments($cr),
                        'attachments_count' => $cr->attachments->count(),
                    ];
                }
            }
            if ($type === 'all' || $type === 'management' || $type === 'additional_cost') {
                foreach ($data['additional_costs'] ?? [] as $ac) {
                    $items[] = [
                        'id' => $ac->id, 'type' => 'additional_cost', 'title' => 'Phát sinh: ' . $ac->name,
                        'subtitle' => $ac->project->name ?? 'Dự án', 'amount' => (float) $ac->amount,
                        'status' => $ac->status, 'status_label' => $this->getStatusLabel($ac->status),
                        'created_by' => $ac->proposer->name ?? 'N/A', 'created_at' => $ac->created_at->toISOString(),
                        'project_id' => $ac->project_id, 'can_approve' => $user->hasPermission(Permissions::ADDITIONAL_COST_APPROVE) || $user->isSuperAdmin(), 
                        'approval_level' => 'management', 'role_group' => 'management',
                        'attachments' => $this->formatAttachments($ac),
                        'attachments_count' => $ac->attachments->count(),
                    ];
                }
            }
            if ($type === 'all' || $type === 'management' || $type === 'budget') {
                foreach ($data['budgets'] ?? [] as $b) {
                    $items[] = [
                        'id' => $b->id, 'type' => 'budget', 'title' => 'Ngân sách: ' . ($b->project->name ?? "Dự án"),
                        'subtitle' => 'Phiên bản ' . $b->version, 'amount' => (float) $b->total_budget,
                        'status' => $b->status, 'status_label' => $this->getStatusLabel($b->status),
                        'created_by' => $b->creator->name ?? 'N/A', 'created_at' => $b->created_at->toISOString(),
                        'project_id' => $b->project_id, 'can_approve' => $user->hasPermission(Permissions::BUDGET_APPROVE) || $user->isSuperAdmin(), 
                        'approval_level' => 'management', 'role_group' => 'management',
                        'attachments' => $this->formatAttachments($b),
                        'attachments_count' => $b->attachments->count(),
                    ];
                }
            }

            if ($type === 'all' || $type === 'management' || $type === 'warehouse_export') {
                foreach ($data['warehouse_exports'] ?? [] as $t) {
                    $items[] = [
                        'id' => $t->id,
                        'type' => 'warehouse_export',
                        'title' => $t->getApprovalSummary(),
                        'subtitle' => $t->targetProject->name ?? 'Dự án nhận',
                        'amount' => (float) $t->total_amount,
                        'status' => $t->status,
                        'status_label' => 'Chờ duyệt xuất kho',
                        'created_by' => $t->creator->name ?? 'N/A',
                        'created_at' => $t->created_at->toISOString(),
                        'project_id' => null,
                        'can_approve' => $canApproveManagement,
                        'approval_level' => 'management',
                        'role_group' => 'management',
                        'attachments' => [],
                        'attachments_count' => 0,
                    ];
                }
            }

            // Equipment Related (Management)
            if ($type === 'all' || $type === 'management' || $type === 'equipment_rental') {
                foreach ($data['equipment_rentals_management'] ?? [] as $r) {
                    $items[] = [
                        'id' => $r->id, 'type' => 'equipment_rental', 'title' => 'Thuê TB: ' . ($r->equipment_name ?: ($r->equipment->name ?? 'N/A')),
                        'subtitle' => $r->project->name ?? 'Dự án', 'amount' => (float) $r->total_cost,
                        'status' => $r->status, 'status_label' => $this->getStatusLabel($r->status),
                        'created_by' => $r->creator->name ?? 'N/A', 'created_at' => $r->created_at->toISOString(),
                        'project_id' => $r->project_id, 'can_approve' => $canApproveManagement,
                        'approval_level' => 'management', 'role_group' => 'management',
                        'attachments' => $this->formatAttachments($r),
                        'attachments_count' => $r->attachments->count(),
                    ];
                }
            }
            if ($type === 'all' || $type === 'management' || $type === 'asset_usage') {
                foreach ($data['asset_usages_management'] ?? [] as $u) {
                    $items[] = [
                        'id' => $u->id, 'type' => 'asset_usage', 'title' => 'Sử dụng TB: ' . ($u->asset->name ?? 'N/A'),
                        'subtitle' => ($u->project->code ?? '') . ' - ' . ($u->project->name ?? 'Dự án'), 'amount' => 0,
                        'status' => $u->status, 'status_label' => $this->getStatusLabel($u->status),
                        'created_by' => $u->creator->name ?? 'N/A', 'created_at' => $u->created_at->toISOString(),
                        'project_id' => $u->project_id, 'can_approve' => $canApproveManagement,
                        'approval_level' => 'management', 'role_group' => 'management',
                        'attachments' => $this->formatAttachments($u),
                        'attachments_count' => $u->attachments->count(),
                    ];
                }
            }
            if ($type === 'all' || $type === 'management' || $type === 'equipment_purchase') {
                foreach ($data['equipment_purchases_management'] ?? [] as $p) {
                    if (!$p->relationLoaded('items')) {
                        $p->load('items');
                    }
                    $itemNames = $p->items->map(fn($item) => "{$item->name} ({$item->quantity} " . ($item->unit ?: 'cái') . ")")->implode(', ');
                    if (empty($itemNames)) {
                        $itemNames = 'Mua thiết bị mới';
                    }
                    if (mb_strlen($itemNames) > 120) {
                        $itemNames = mb_substr($itemNames, 0, 117) . '...';
                    }
                    $items[] = [
                        'id' => $p->id, 'type' => 'equipment_purchase', 'title' => 'Mua TB mới: ' . $itemNames,
                        'subtitle' => $p->project_id ? (($p->project->code ?? '') . ' - ' . ($p->project->name ?? 'Dự án')) : 'Kho thiết bị công ty',
                        'amount' => (float) $p->total_amount,
                        'status' => $p->status, 'status_label' => $this->getStatusLabel($p->status),
                        'created_by' => $p->creator->name ?? 'N/A', 'created_at' => $p->created_at->toISOString(),
                        'project_id' => $p->project_id, 'can_approve' => $canApproveManagement,
                        'approval_level' => 'management', 'role_group' => 'management',
                        'attachments' => $this->formatAttachments($p),
                        'attachments_count' => $p->attachments->count(),
                    ];
                }
            }
            if ($type === 'all' || $type === 'management' || $type === 'equipment_inventory') {
                foreach ($data['equipment_inventory_management'] ?? [] as $e) {
                    $items[] = [
                        'id' => $e->id, 'type' => 'equipment_inventory', 'title' => 'Kho TB: ' . $e->name,
                        'subtitle' => ($e->code ? "#{$e->code}" : '') . ' SL: ' . ($e->quantity ?: 1), 'amount' => (float)(($e->purchase_price ?: 0) * ($e->quantity ?: 1)),
                        'status' => $e->status, 'status_label' => $this->getStatusLabel($e->status),
                        'created_by' => $e->creator->name ?? 'N/A', 'created_at' => $e->created_at->toISOString(),
                        'project_id' => $e->project_id, 'can_approve' => $canApproveManagement,
                        'approval_level' => 'management', 'role_group' => 'management',
                        'attachments' => $this->formatAttachments($e),
                        'attachments_count' => $e->attachments->count(),
                    ];
                }
            }

            // Maintenance, Warranty & Payment Reverts (Management Bucket)
            if ($type === 'all' || $type === 'management' || $type === 'maintenance') {
                foreach ($data['maintenances_management'] ?? [] as $m) {
                    $items[] = [
                        'id' => $m->id, 'type' => 'maintenance', 'title' => 'Bảo trì: ' . ($m->project->name ?? 'Dự án'),
                        'subtitle' => $m->maintenance_date ? $m->maintenance_date->format('d/m/Y') : 'N/A', 'amount' => 0,
                        'status' => $m->status, 'status_label' => $this->getStatusLabel($m->status),
                        'created_by' => $m->creator->name ?? 'N/A', 'created_at' => $m->created_at->toISOString(),
                        'project_id' => $m->project_id, 'can_approve' => $canApproveManagement,
                        'approval_level' => 'management', 'role_group' => 'management',
                        'attachments' => $this->formatAttachments($m), 'attachments_count' => $m->attachments->count(),
                    ];
                }
            }
            if ($type === 'all' || $type === 'management' || $type === 'warranty') {
                foreach ($data['warranties_management'] ?? [] as $w) {
                    $items[] = [
                        'id' => $w->id, 'type' => 'warranty', 'title' => 'Bàn giao & Bảo hành: ' . ($w->project->name ?? 'Dự án'),
                        'subtitle' => $w->handover_date ? $w->handover_date->format('d/m/Y') : 'N/A', 'amount' => 0,
                        'status' => $w->status, 'status_label' => $this->getStatusLabel($w->status),
                        'created_by' => $w->creator->name ?? 'N/A', 'created_at' => $w->created_at->toISOString(),
                        'project_id' => $w->project_id, 'can_approve' => $canApproveManagement,
                        'approval_level' => 'management', 'role_group' => 'management',
                        'attachments' => $this->formatAttachments($w), 'attachments_count' => $w->attachments->count(),
                    ];
                }
            }
            if ($type === 'all' || $type === 'management' || $type === 'project_payment') {
                foreach ($data['payments_management'] ?? [] as $p) {
                    $items[] = [
                        'id' => $p->id, 'type' => 'project_payment', 'title' => 'Đợt TT #' . ($p->payment_number ?? $p->id),
                        'subtitle' => $p->project->name ?? 'Dự án', 'amount' => (float) ($p->amount ?? 0),
                        'status' => $p->status, 'status_label' => $this->getStatusLabel($p->status),
                        'created_by' => 'Tài chính', 'created_at' => $p->created_at->toISOString(),
                        'project_id' => $p->project_id, 'can_approve' => $canApproveManagement,
                        'approval_level' => 'management', 'role_group' => 'management',
                        'attachments' => $this->formatAttachments($p), 'attachments_count' => $p->attachments->count(),
                    ];
                }
            }
        }

        // 2. ACCOUNTANT BUCKET
        if ($showAccountant) {
            foreach ($data['costs_accountant'] ?? [] as $c) {
                if ($type === 'all' || $type === 'accountant' || $type === 'project_cost' || $type === 'company_cost') {
                    $items[] = array_merge($this->mapCostToItem($c, $c->project_id ? 'project_cost' : 'company_cost', false, $canApproveAccountant), ['role_group' => 'accountant']);
                }
            }
            if ($type === 'all' || $type === 'accountant' || $type === 'material_bill') {
                foreach ($data['material_bills_accountant'] ?? [] as $b) {
                    $items[] = [
                        'id' => $b->id, 'type' => 'material_bill', 'title' => 'Vật tư: ' . ($b->bill_number ?? "#{$b->id}"),
                        'subtitle' => $b->project->name ?? 'Dự án', 'amount' => (float) ($b->total_amount ?? 0),
                        'status' => $b->status, 'status_label' => $this->getStatusLabel($b->status),
                        'created_by' => $b->creator->name ?? 'N/A', 'created_at' => $b->created_at->toISOString(),
                        'project_id' => $b->project_id, 'can_approve' => $canApproveAccountant,
                        'approval_level' => 'accountant', 'role_group' => 'accountant',
                        'attachments' => $this->formatAttachments($b),
                        'attachments_count' => $b->attachments->count(),
                    ];
                }
            }

            if ($type === 'all' || $type === 'accountant' || $type === 'warehouse_export') {
                foreach ($data['warehouse_exports'] ?? [] as $t) {
                    $items[] = [
                        'id' => $t->id,
                        'type' => 'warehouse_export',
                        'title' => $t->getApprovalSummary(),
                        'subtitle' => $t->targetProject->name ?? 'Dự án nhận',
                        'amount' => (float) $t->total_amount,
                        'status' => $t->status,
                        'status_label' => 'Chờ duyệt xuất kho',
                        'created_by' => $t->creator->name ?? 'N/A',
                        'created_at' => $t->created_at->toISOString(),
                        'project_id' => null,
                        'can_approve' => $canApproveAccountant,
                        'approval_level' => 'accountant',
                        'role_group' => 'accountant',
                        'attachments' => [],
                        'attachments_count' => 0,
                    ];
                }
            }
            if ($type === 'all' || $type === 'accountant' || $type === 'payroll') {
                foreach ($data['payrolls_accountant'] ?? [] as $p) {
                    $items[] = [
                        'id' => $p->id, 'type' => 'payroll', 'title' => 'Phiếu lương: ' . ($p->payroll_number ?? "#{$p->id}"),
                        'subtitle' => ($p->user->name ?? 'Nhân viên') . ($p->project ? ' - ' . $p->project->name : ''),
                        'amount' => (float) ($p->net_salary ?? 0),
                        'status' => $p->status, 'status_label' => $this->getStatusLabel($p->status),
                        'created_by' => 'Nhân sự', 'created_at' => $p->created_at->toISOString(),
                        'project_id' => $p->project_id, 'can_approve' => $canApproveAccountant,
                        'approval_level' => 'accountant', 'role_group' => 'accountant',
                        'attachments' => $this->formatAttachments($p),
                        'attachments_count' => $p->attachments->count(),
                    ];
                }
            }

            // Equipment Related (Accountant)
            if ($type === 'all' || $type === 'accountant' || $type === 'equipment_rental') {
                foreach (($data['equipment_rentals_accountant'] ?? collect())->concat($data['equipment_rentals_return'] ?? collect())->unique('id') as $r) {
                    $items[] = [
                        'id' => $r->id, 'type' => 'equipment_rental', 'title' => 'Thuê TB: ' . ($r->equipment_name ?: ($r->equipment->name ?? 'N/A')),
                        'subtitle' => $r->project->name ?? 'Dự án', 'amount' => (float) $r->total_cost,
                        'status' => $r->status, 'status_label' => $this->getStatusLabel($r->status),
                        'created_by' => $r->creator->name ?? 'N/A', 'created_at' => $r->created_at->toISOString(),
                        'project_id' => $r->project_id, 'can_approve' => $canApproveAccountant,
                        'approval_level' => 'accountant', 'role_group' => 'accountant',
                        'attachments' => $this->formatAttachments($r),
                        'attachments_count' => $r->attachments->count(),
                    ];
                }
            }
            if ($type === 'all' || $type === 'accountant' || $type === 'asset_usage') {
                foreach (($data['asset_usages_accountant'] ?? collect())->concat($data['asset_usages_return'] ?? collect())->unique('id') as $u) {
                    $items[] = [
                        'id' => $u->id, 'type' => 'asset_usage', 'title' => 'Sử dụng TB: ' . ($u->asset->name ?? 'N/A'),
                        'subtitle' => ($u->project->code ?? '') . ' - ' . ($u->project->name ?? 'Dự án'), 'amount' => 0,
                        'status' => $u->status, 'status_label' => $this->getStatusLabel($u->status),
                        'created_by' => $u->creator->name ?? 'N/A', 'created_at' => $u->created_at->toISOString(),
                        'project_id' => $u->project_id, 'can_approve' => $canApproveAccountant,
                        'approval_level' => 'accountant', 'role_group' => 'accountant',
                        'attachments' => $this->formatAttachments($u),
                        'attachments_count' => $u->attachments->count(),
                    ];
                }
            }
            if ($type === 'all' || $type === 'accountant' || $type === 'equipment_purchase') {
                foreach ($data['equipment_purchases_accountant'] ?? [] as $p) {
                    if (!$p->relationLoaded('items')) {
                        $p->load('items');
                    }
                    $itemNames = $p->items->map(fn($item) => "{$item->name} ({$item->quantity} " . ($item->unit ?: 'cái') . ")")->implode(', ');
                    if (empty($itemNames)) {
                        $itemNames = 'Mua thiết bị mới';
                    }
                    if (mb_strlen($itemNames) > 120) {
                        $itemNames = mb_substr($itemNames, 0, 117) . '...';
                    }
                    $items[] = [
                        'id' => $p->id, 'type' => 'equipment_purchase', 'title' => 'Mua TB mới: ' . $itemNames,
                        'subtitle' => $p->project_id ? (($p->project->code ?? '') . ' - ' . ($p->project->name ?? 'Dự án')) : 'Kho thiết bị công ty',
                        'amount' => (float) $p->total_amount,
                        'status' => $p->status, 'status_label' => $this->getStatusLabel($p->status),
                        'created_by' => $p->creator->name ?? 'N/A', 'created_at' => $p->created_at->toISOString(),
                        'project_id' => $p->project_id, 'can_approve' => $canApproveAccountant,
                        'approval_level' => 'accountant', 'role_group' => 'accountant',
                        'attachments' => $this->formatAttachments($p),
                        'attachments_count' => $p->attachments->count(),
                    ];
                }
            }
            if ($type === 'all' || $type === 'accountant' || $type === 'equipment_inventory') {
                foreach ($data['equipment_inventory_accountant'] ?? [] as $e) {
                    $items[] = [
                        'id' => $e->id, 'type' => 'equipment_inventory', 'title' => 'Kho TB: ' . $e->name,
                        'subtitle' => ($e->code ? "#{$e->code}" : '') . ' SL: ' . ($e->quantity ?: 1), 'amount' => (float)(($e->purchase_price ?: 0) * ($e->quantity ?: 1)),
                        'status' => $e->status, 'status_label' => $this->getStatusLabel($e->status),
                        'created_by' => $e->creator->name ?? 'N/A', 'created_at' => $e->created_at->toISOString(),
                        'project_id' => $e->project_id, 'can_approve' => $canApproveAccountant,
                        'approval_level' => 'accountant', 'role_group' => 'accountant',
                        'attachments' => $this->formatAttachments($e),
                        'attachments_count' => $e->attachments->count(),
                    ];
                }
            }
            if ($type === 'all' || $type === 'accountant' || $type === 'sub_payment') {
                foreach (($data['sub_payments_management'] ?? collect())->concat($data['sub_payments_accountant'] ?? collect())->unique('id') as $p) {
                    $level = str_contains($p->status, 'management') ? 'management' : 'accountant';
                    if ($type === 'all' || $type === $level || $type === 'sub_payment') {
                        $items[] = [
                            'id' => $p->id, 'type' => 'sub_payment', 'title' => 'TT NTP: ' . ($p->subcontractor->name ?? 'NTP'),
                            'subtitle' => $p->project->name ?? 'Dự án', 'amount' => (float) $p->amount,
                            'status' => $p->status, 'status_label' => $this->getStatusLabel($p->status),
                            'created_by' => $p->creator->name ?? 'N/A', 'created_at' => $p->created_at->toISOString(),
                            'project_id' => $p->project_id, 'can_approve' => ($level === 'management' ? $canApproveManagement : $canApproveAccountant), 
                            'approval_level' => $level, 'role_group' => $level === 'management' ? 'management' : 'accountant',
                            'attachments' => $this->formatAttachments($p),
                            'attachments_count' => $p->attachments->count(),
                        ];
                    }
                }
            }
            if ($type === 'all' || $type === 'accountant' || $type === 'payment') {
                foreach ($data['payments_paid'] ?? [] as $p) {
                    $items[] = [
                        'id' => $p->id, 'type' => 'payment', 'title' => 'TT Dự án: # ' . ($p->payment_number ?? $p->id),
                        'subtitle' => $p->project->name ?? 'Dự án', 'amount' => (float) $p->amount,
                        'status' => $p->status, 'status_label' => 'Cần xác nhận',
                        'created_by' => 'KH đã up chứng từ', 'created_at' => $p->updated_at->toISOString(),
                        'project_id' => $p->project_id, 'can_approve' => $canApproveAccountant,
                        'approval_level' => 'accountant', 'role_group' => 'accountant',
                        'attachments' => $this->formatAttachments($p),
                        'attachments_count' => $p->attachments->count(),
                    ];
                }
            }
        }

        // 3. PROJECT MANAGER BUCKET
        if ($showPM) {
            if ($type === 'all' || $type === 'project_manager' || $type === 'acceptance') {
                foreach ($data['acceptance_pm'] ?? [] as $st) {
                    $items[] = [
                        'id' => $st->id, 'type' => 'acceptance', 'title' => 'NT: ' . ($st->task->name ?? 'Công việc'),
                        'subtitle' => $st->project->name ?? 'Dự án', 'amount' => 0,
                        'status' => $st->status, 'status_label' => 'QLDA duyệt',
                        'created_by' => $st->task->assignee->name ?? ($st->project->projectManager->name ?? 'PM'), 
                        'created_at' => $st->created_at->toISOString(),
                        'project_id' => $st->project_id, 'can_approve' => $user->hasPermission(Permissions::ACCEPTANCE_APPROVE_LEVEL_2) || $user->isSuperAdmin(), 
                        'approval_level' => 'project_manager', 'role_group' => 'project_manager',
                        'attachments' => $this->formatAttachments($st),
                        'attachments_count' => $st->attachments->count(),
                    ];
                }
            }
            // Defects for PM
            foreach ($data['defects'] ?? [] as $defect) {
                if ($defect->acceptanceStage && $defect->acceptanceStage->status === 'supervisor_approved') {
                    $items[] = [
                        'id' => $defect->id, 'type' => 'defect_verify', 'title' => 'Lỗi: ' . Str::limit($defect->description, 40),
                        'subtitle' => $defect->project->name ?? 'Dự án', 'amount' => 0,
                        'status' => $defect->status, 'status_label' => $this->getDefectStatusLabel($defect->status),
                        'created_by' => $defect->fixer->name ?? 'N/A', 'created_at' => optional($defect->fixed_at ?? $defect->created_at)->toISOString(),
                        'project_id' => $defect->project_id, 'can_approve' => $user->hasPermission(Permissions::ACCEPTANCE_APPROVE_LEVEL_2) || $user->isSuperAdmin(),
                        'approval_level' => 'project_manager', 'role_group' => 'project_manager',
                        'attachments' => $this->formatAttachments($defect),
                        'attachments_count' => $defect->attachments->count(),
                        'before_attachments' => $this->formatAttachmentsByTag($defect, 'before'),
                        'after_attachments' => $this->formatAttachmentsByTag($defect, 'after'),
                    ];
                }
            }

            // Additional Costs for PM
            if ($type === 'all' || $type === 'project_manager' || $type === 'additional_cost') {
                foreach ($data['additional_costs'] ?? [] as $ac) {
                    $items[] = [
                        'id' => $ac->id, 'type' => 'additional_cost', 'title' => 'Phát sinh: ' . $ac->name,
                        'subtitle' => $ac->project->name ?? 'Dự án', 'amount' => (float) $ac->amount,
                        'status' => $ac->status, 'status_label' => $this->getStatusLabel($ac->status),
                        'created_by' => $ac->proposer->name ?? 'N/A', 'created_at' => $ac->created_at->toISOString(),
                        'project_id' => $ac->project_id, 'can_approve' => $user->hasPermission(Permissions::ADDITIONAL_COST_APPROVE) || $user->isSuperAdmin(), 
                        'approval_level' => 'project_manager', 'role_group' => 'project_manager',
                        'attachments' => $this->formatAttachments($ac),
                        'attachments_count' => $ac->attachments->count(),
                    ];
                }
            }
        }

        // 4. SUPERVISOR BUCKET
        if ($showSupervisor) {
            if ($type === 'all' || $type === 'supervisor' || $type === 'acceptance') {
                foreach ($data['acceptance_supervisor'] ?? [] as $st) {
                    $items[] = [
                        'id' => $st->id, 'type' => 'acceptance', 'title' => 'NT: ' . ($st->task->name ?? 'Công việc'),
                        'subtitle' => $st->project->name ?? 'Dự án', 'amount' => 0,
                        'status' => $st->status, 'status_label' => 'GS duyệt',
                        'created_by' => $st->task->assignee->name ?? 'NV', 
                        'created_at' => $st->created_at->toISOString(),
                        'project_id' => $st->project_id, 'can_approve' => $user->hasPermission(Permissions::ACCEPTANCE_APPROVE_LEVEL_1) || $user->isSuperAdmin(), 
                        'approval_level' => 'supervisor', 'role_group' => 'supervisor',
                        'attachments' => $this->formatAttachments($st),
                        'attachments_count' => $st->attachments->count(),
                    ];
                }
            }
            // Defects for Supervisor
            foreach ($data['defects'] ?? [] as $defect) {
                // If no acceptanceStage, or acceptanceStage is pending/rejected, it's for supervisor
                if (!$defect->acceptanceStage || in_array($defect->acceptanceStage->status, ['pending', 'rejected'])) {
                    $items[] = [
                        'id' => $defect->id, 'type' => 'defect_verify', 'title' => 'Lỗi: ' . Str::limit($defect->description, 40),
                        'subtitle' => $defect->project->name ?? 'Dự án', 'amount' => 0,
                        'status' => $defect->status, 'status_label' => $this->getDefectStatusLabel($defect->status),
                        'created_by' => $defect->fixer->name ?? 'N/A', 'created_at' => optional($defect->fixed_at ?? $defect->created_at)->toISOString(),
                        'project_id' => $defect->project_id, 'can_approve' => $user->hasPermission(Permissions::ACCEPTANCE_APPROVE_LEVEL_1) || $user->isSuperAdmin(),
                        'approval_level' => 'supervisor', 'role_group' => 'supervisor',
                        'attachments' => $this->formatAttachments($defect),
                        'attachments_count' => $defect->attachments->count(),
                        'before_attachments' => $this->formatAttachmentsByTag($defect, 'before'),
                        'after_attachments' => $this->formatAttachmentsByTag($defect, 'after'),
                    ];
                }
            }
        }

        // 5. CUSTOMER BUCKET
        if ($showCustomer) {
            if ($type === 'all' || $type === 'customer' || $type === 'acceptance') {
                foreach ($data['acceptance_customer'] ?? [] as $st) {
                    $items[] = [
                        'id' => $st->id, 'type' => 'acceptance', 'title' => 'NT: ' . ($st->task->name ?? 'Công việc'),
                        'subtitle' => $st->project->name ?? 'Dự án', 'amount' => 0,
                        'status' => $st->status, 'status_label' => 'KH duyệt',
                        'created_by' => $st->project->projectManager->name ?? 'PM', 
                        'created_at' => $st->created_at->toISOString(),
                        'project_id' => $st->project_id, 'can_approve' => $user->hasPermission(Permissions::ACCEPTANCE_APPROVE_LEVEL_3) || $user->isSuperAdmin(), 
                        'approval_level' => 'customer', 'role_group' => 'customer',
                        'attachments' => $this->formatAttachments($st),
                        'attachments_count' => $st->attachments->count(),
                    ];
                }
            }
            // Defects for Customer
            foreach ($data['defects'] ?? [] as $defect) {
                if ($defect->acceptanceStage && $defect->acceptanceStage->status === 'project_manager_approved') {
                    $items[] = [
                        'id' => $defect->id, 'type' => 'defect_verify', 'title' => 'Lỗi: ' . Str::limit($defect->description, 40),
                        'subtitle' => $defect->project->name ?? 'Dự án', 'amount' => 0,
                        'status' => $defect->status, 'status_label' => $this->getDefectStatusLabel($defect->status),
                        'created_by' => $defect->fixer->name ?? 'N/A', 'created_at' => optional($defect->fixed_at ?? $defect->created_at)->toISOString(),
                        'project_id' => $defect->project_id, 'can_approve' => $user->hasPermission(Permissions::ACCEPTANCE_APPROVE_LEVEL_3) || $user->isSuperAdmin(),
                        'approval_level' => 'customer', 'role_group' => 'customer',
                        'attachments' => $this->formatAttachments($defect),
                        'attachments_count' => $defect->attachments->count(),
                        'before_attachments' => $this->formatAttachmentsByTag($defect, 'before'),
                        'after_attachments' => $this->formatAttachmentsByTag($defect, 'after'),
                    ];
                }
            }
            // Contracts for Customer
            if ($type === 'all' || $type === 'customer' || $type === 'contract') {
                foreach ($data['contracts'] ?? [] as $contract) {
                    $items[] = [
                        'id' => $contract->id, 'type' => 'contract', 'title' => 'Hợp đồng: ' . ($contract->contract_number ?? 'Mới'),
                        'subtitle' => $contract->project->name ?? 'Dự án', 'amount' => (float) $contract->contract_value,
                        'status' => $contract->status, 'status_label' => 'Chờ ký',
                        'created_by' => 'Hệ thống', 'created_at' => $contract->updated_at->toISOString(),
                        'project_id' => $contract->project_id, 'can_approve' => $user->hasPermission(Permissions::CONTRACT_APPROVE_LEVEL_2) || $user->isSuperAdmin(), 
                        'approval_level' => 'customer', 'role_group' => 'customer',
                        'attachments' => $this->formatAttachments($contract),
                        'attachments_count' => $contract->attachments->count(),
                    ];
                }
            }

            // Additional Costs for Customer
            if ($type === 'all' || $type === 'customer' || $type === 'additional_cost') {
                foreach ($data['additional_costs'] ?? [] as $ac) {
                    $items[] = [
                        'id' => $ac->id, 'type' => 'additional_cost', 'title' => 'Phát sinh: ' . $ac->name,
                        'subtitle' => $ac->project->name ?? 'Dự án', 'amount' => (float) $ac->amount,
                        'status' => $ac->status, 'status_label' => $this->getStatusLabel($ac->status),
                        'created_by' => $ac->proposer->name ?? 'N/A', 'created_at' => $ac->created_at->toISOString(),
                        'project_id' => $ac->project_id, 'can_approve' => $user->hasPermission(Permissions::ADDITIONAL_COST_APPROVE) || $user->isSuperAdmin(), 
                        'approval_level' => 'customer', 'role_group' => 'customer',
                        'attachments' => $this->formatAttachments($ac),
                        'attachments_count' => $ac->attachments->count(),
                    ];
                }
            }

            if ($type === 'all' || $type === 'customer' || $type === 'payment') {
                foreach (($data['payments_pending'] ?? collect())->unique('id') as $p) {
                    $itemType = 'payment';
                    $statusLabel = $this->getStatusLabel($p->status);
                    
                    if ($p->status === 'customer_pending_approval') {
                        $statusLabel = 'Duyệt chứng từ';
                    } elseif ($p->status === 'pending') {
                        $statusLabel = 'Cần thanh toán';
                        $itemType = 'payment_reminder';
                    } elseif ($p->status === 'overdue') {
                        $statusLabel = 'TRỄ HẠN';
                        $itemType = 'payment_reminder';
                    }

                    $items[] = [
                        'id' => $p->id, 'type' => $itemType, 'title' => 'TT Dự án: # ' . ($p->payment_number ?? 'N/A'),
                        'subtitle' => $p->project->name ?? 'Dự án', 'amount' => (float) $p->amount,
                        'status' => $p->status, 'status_label' => $statusLabel,
                        'created_by' => 'Hệ thống', 'created_at' => $p->updated_at->toISOString(),
                        'project_id' => $p->project_id, 'can_approve' => $user->hasPermission(Permissions::PAYMENT_APPROVE) || $user->isSuperAdmin(),
                        'approval_level' => 'customer', 'role_group' => 'customer',
                        'attachments' => $this->formatAttachments($p),
                        'attachments_count' => $p->attachments->count(),
                        'due_date' => $p->due_date ? $p->due_date->toISOString() : null,
                    ];
                }
            }
        }

        // 6. HR BUCKET — Attendance pending approval
        $showHr = $user->hasPermission(Permissions::ATTENDANCE_APPROVE) || $user->isSuperAdmin();
        if ($showHr && ($type === 'all' || $type === 'hr' || $type === 'attendance')) {
            foreach ($data['attendances_pending'] ?? [] as $att) {
                $hours = $att->hours_worked ? number_format($att->hours_worked, 1) . 'h' : null;
                $ot = $att->overtime_hours > 0 ? ' (OT ' . $att->overtime_hours . 'h)' : '';
                $statusLabels = ['present' => 'Có mặt', 'absent' => 'Vắng', 'late' => 'Trễ', 'half_day' => 'Nửa ngày', 'leave' => 'Nghỉ phép', 'holiday' => 'Nghỉ lễ'];
                $items[] = [
                    'id'               => $att->id,
                    'type'             => 'attendance',
                    'title'            => ($att->user->name ?? "NV #{$att->user_id}") . ' — ' . optional($att->work_date)->format('d/m/Y'),
                    'subtitle'         => ($att->project?->code ?? 'N/A') . ' - ' . ($att->project?->name ?? 'Không có dự án'),
                    'amount'           => 0,
                    'status'           => $att->workflow_status,
                    'status_label'     => 'Chờ duyệt',
                    'description'      => ($statusLabels[$att->status] ?? $att->status) . ($hours ? " · {$hours}" : '') . $ot,
                    'created_by'       => $att->user->name ?? 'N/A',
                    'created_at'       => optional($att->work_date)->toISOString() ?? now()->toISOString(),
                    'project_id'       => $att->project_id,
                    'project_name'     => $att->project?->name ?? null,
                    'can_approve'      => true,
                    'approval_level'   => 'hr',
                    'role_group'       => 'hr',
                    'attachments'      => [],
                    'attachments_count'=> 0,
                ];
            }
        }

        return $items;
    }

    /**
     * Build recent activity for mobile
     */
    private function buildRecentMobileItems($user, $data)
    {
        $recentActions = collect([]);
        $recent = $data['recent'];
        $recentApprovals = $recent['approvals'] ?? collect([]);

        $showManagement = $user->hasPermission(Permissions::COST_APPROVE_MANAGEMENT) || $user->hasPermission(Permissions::COMPANY_COST_APPROVE_MANAGEMENT) || $user->isSuperAdmin();
        $showAccountant = $user->hasPermission(Permissions::COST_APPROVE_ACCOUNTANT) || $user->hasPermission(Permissions::COMPANY_COST_APPROVE_ACCOUNTANT) || $user->isSuperAdmin();
        $showPM = $user->hasPermission(Permissions::ACCEPTANCE_APPROVE_LEVEL_2) || $user->hasPermission(Permissions::CHANGE_REQUEST_APPROVE) || $user->hasPermission(Permissions::BUDGET_APPROVE) || $user->isSuperAdmin();
        $showSupervisor = $user->hasPermission(Permissions::ACCEPTANCE_APPROVE_LEVEL_1) || $user->isSuperAdmin();
        $showCustomer = $user->hasPermission(Permissions::ACCEPTANCE_APPROVE_LEVEL_3) || $user->hasPermission(Permissions::CONTRACT_APPROVE_LEVEL_2) || $user->hasPermission(Permissions::PAYMENT_APPROVE) || $user->isSuperAdmin();
        $showHR = $user->hasPermission(Permissions::ATTENDANCE_APPROVE) || $user->isSuperAdmin();

        $processedKeys = [];

        // 1. Process from centralized Approval records (guarantees accurate approval time)
        foreach ($recentApprovals as $approval) {
            $model = $approval->approvable;
            if (!$model) {
                continue;
            }

            $processedAt = $approval->updated_at?->toISOString() ?? now()->toISOString();
            $status = $approval->status === 'rejected' ? 'rejected' : ($model->workflow_status ?? $model->status ?? 'approved');
            $statusLabel = $this->getStatusLabel($status);
            $requesterName = $approval->user->name ?? ($model->creator->name ?? 'N/A');
            $projectName = $approval->project->name ?? ($model->project->name ?? 'Dự án');
            $projectId = $approval->project_id ?? ($model->project_id ?? null);

            $item = null;

            if ($model instanceof Cost) {
                if ($showManagement || $showAccountant) {
                    $isMgmt = str_contains($model->status, 'management');
                    $costType = $model->project_id ? 'project_cost' : 'company_cost';
                    $item = $this->mapCostToItem($model, $costType, false, false);
                    $item['approval_id'] = $approval->id;
                    $item['status'] = $status;
                    $item['status_label'] = $statusLabel;
                    $item['created_by'] = $requesterName;
                    $item['created_at'] = $processedAt;
                    $item['updated_at'] = $processedAt;
                    $item['processed_at'] = $processedAt;
                    $item['original_created_at'] = $model->created_at?->toISOString();
                    $item['role_group'] = $isMgmt ? 'management' : 'accountant';
                }
            } elseif ($model instanceof MaterialBill) {
                if ($showManagement || $showAccountant) {
                    $item = [
                        'id' => $model->id,
                        'approval_id' => $approval->id,
                        'type' => 'material_bill',
                        'title' => 'Vật tư: ' . ($model->bill_number ?? "#{$model->id}"),
                        'subtitle' => $projectName,
                        'amount' => (float) ($model->total_amount ?? 0),
                        'status' => $status,
                        'status_label' => $statusLabel,
                        'created_by' => $requesterName,
                        'created_at' => $processedAt,
                        'updated_at' => $processedAt,
                        'processed_at' => $processedAt,
                        'original_created_at' => $model->created_at?->toISOString(),
                        'project_id' => $projectId,
                        'project_name' => $projectName,
                        'route' => "/projects/{$projectId}/materials",
                        'can_approve' => false,
                        'approval_level' => 'history',
                        'role_group' => str_contains($model->status, 'management') ? 'management' : 'accountant',
                        'attachments' => $this->formatAttachments($model),
                        'attachments_count' => method_exists($model, 'attachments') && $model->attachments ? $model->attachments->count() : 0,
                        'description' => $model->notes ?? null,
                    ];
                }
            } elseif ($model instanceof Payroll) {
                if ($showManagement || $showAccountant) {
                    $item = [
                        'id' => $model->id,
                        'approval_id' => $approval->id,
                        'type' => 'payroll',
                        'title' => 'Phiếu lương: ' . ($model->payroll_number ?? "#{$model->id}"),
                        'subtitle' => $model->user->name ?? 'Nhân viên',
                        'amount' => (float) ($model->net_salary ?? 0),
                        'status' => $status,
                        'status_label' => $statusLabel,
                        'created_by' => $requesterName,
                        'created_at' => $processedAt,
                        'updated_at' => $processedAt,
                        'processed_at' => $processedAt,
                        'original_created_at' => $model->created_at?->toISOString(),
                        'project_id' => null,
                        'route' => "/hr/payroll",
                        'can_approve' => false,
                        'approval_level' => 'history',
                        'role_group' => 'accountant',
                        'attachments' => $this->formatAttachments($model),
                        'attachments_count' => method_exists($model, 'attachments') && $model->attachments ? $model->attachments->count() : 0,
                        'description' => $model->notes ?? null,
                    ];
                }
            } elseif ($model instanceof SubcontractorPayment) {
                if ($showManagement || $showAccountant) {
                    $item = [
                        'id' => $model->id,
                        'approval_id' => $approval->id,
                        'type' => 'sub_payment',
                        'title' => 'TT NTP: ' . ($model->subcontractor->name ?? "#{$model->id}"),
                        'subtitle' => $projectName,
                        'amount' => (float) ($model->amount ?? 0),
                        'status' => $status,
                        'status_label' => $statusLabel,
                        'created_by' => $requesterName,
                        'created_at' => $processedAt,
                        'updated_at' => $processedAt,
                        'processed_at' => $processedAt,
                        'original_created_at' => $model->created_at?->toISOString(),
                        'project_id' => $projectId,
                        'project_name' => $projectName,
                        'route' => "/projects/{$projectId}/subcontractors",
                        'can_approve' => false,
                        'approval_level' => 'history',
                        'role_group' => 'accountant',
                        'attachments' => $this->formatAttachments($model),
                        'attachments_count' => method_exists($model, 'attachments') && $model->attachments ? $model->attachments->count() : 0,
                        'description' => $model->notes ?? null,
                    ];
                }
            } elseif ($model instanceof EquipmentRental) {
                if ($showManagement || $showAccountant) {
                    $item = [
                        'id' => $model->id,
                        'approval_id' => $approval->id,
                        'type' => 'equipment_rental',
                        'title' => 'Thuê TB: ' . ($model->equipment_name ?: ($model->equipment->name ?? 'N/A')),
                        'subtitle' => $projectName,
                        'amount' => (float) ($model->total_cost ?? 0),
                        'status' => $status,
                        'status_label' => $statusLabel,
                        'created_by' => $requesterName,
                        'created_at' => $processedAt,
                        'updated_at' => $processedAt,
                        'processed_at' => $processedAt,
                        'original_created_at' => $model->created_at?->toISOString(),
                        'project_id' => $projectId,
                        'project_name' => $projectName,
                        'route' => "/equipment/rentals",
                        'can_approve' => false,
                        'approval_level' => 'history',
                        'role_group' => 'accountant',
                        'attachments' => $this->formatAttachments($model),
                        'attachments_count' => method_exists($model, 'attachments') && $model->attachments ? $model->attachments->count() : 0,
                        'description' => $model->notes ?? null,
                    ];
                }
            } elseif ($model instanceof \App\Models\EquipmentPurchase) {
                if ($showManagement || $showAccountant) {
                    if (!$model->relationLoaded('items')) {
                        $model->load('items');
                    }
                    $itemNames = $model->items->map(fn($it) => "{$it->name} ({$it->quantity} " . ($it->unit ?: 'cái') . ")")->implode(', ');
                    if (empty($itemNames)) {
                        $itemNames = 'Mua thiết bị mới';
                    }
                    if (mb_strlen($itemNames) > 100) {
                        $itemNames = mb_substr($itemNames, 0, 97) . '...';
                    }
                    $item = [
                        'id' => $model->id,
                        'approval_id' => $approval->id,
                        'type' => 'equipment_purchase',
                        'title' => 'Mua TB: ' . $itemNames,
                        'subtitle' => $model->project_id ? (($model->project->code ?? '') . ' - ' . ($model->project->name ?? 'Dự án')) : 'Kho thiết bị công ty',
                        'amount' => (float) ($model->total_amount ?? 0),
                        'status' => $status,
                        'status_label' => $statusLabel,
                        'created_by' => $requesterName,
                        'created_at' => $processedAt,
                        'updated_at' => $processedAt,
                        'processed_at' => $processedAt,
                        'original_created_at' => $model->created_at?->toISOString(),
                        'project_id' => $projectId,
                        'project_name' => $projectName,
                        'route' => "/equipment/purchases",
                        'can_approve' => false,
                        'approval_level' => 'history',
                        'role_group' => 'accountant',
                        'attachments' => $this->formatAttachments($model),
                        'attachments_count' => method_exists($model, 'attachments') && $model->attachments ? $model->attachments->count() : 0,
                        'description' => $model->notes ?? null,
                    ];
                }
            } elseif ($model instanceof AdditionalCost) {
                if ($showManagement) {
                    $item = [
                        'id' => $model->id,
                        'approval_id' => $approval->id,
                        'type' => 'additional_cost',
                        'title' => 'Phát sinh: ' . $model->name,
                        'subtitle' => $projectName,
                        'amount' => (float) $model->amount,
                        'status' => $status,
                        'status_label' => $statusLabel,
                        'created_by' => $requesterName,
                        'created_at' => $processedAt,
                        'updated_at' => $processedAt,
                        'processed_at' => $processedAt,
                        'original_created_at' => $model->created_at?->toISOString(),
                        'project_id' => $projectId,
                        'project_name' => $projectName,
                        'route' => "/projects/{$projectId}/costs",
                        'can_approve' => false,
                        'approval_level' => 'history',
                        'role_group' => 'management',
                        'attachments' => $this->formatAttachments($model),
                        'attachments_count' => method_exists($model, 'attachments') && $model->attachments ? $model->attachments->count() : 0,
                        'description' => $model->notes ?? null,
                    ];
                }
            } elseif ($model instanceof ChangeRequest) {
                if ($showPM) {
                    $item = [
                        'id' => $model->id,
                        'approval_id' => $approval->id,
                        'type' => 'change_request',
                        'title' => 'CR: ' . $model->title,
                        'subtitle' => $projectName,
                        'amount' => 0,
                        'status' => $status,
                        'status_label' => $statusLabel,
                        'created_by' => $requesterName,
                        'created_at' => $processedAt,
                        'updated_at' => $processedAt,
                        'processed_at' => $processedAt,
                        'original_created_at' => $model->created_at?->toISOString(),
                        'project_id' => $projectId,
                        'project_name' => $projectName,
                        'route' => "/projects/{$projectId}/change-requests",
                        'can_approve' => false,
                        'approval_level' => 'history',
                        'role_group' => 'project_manager',
                        'attachments' => $this->formatAttachments($model),
                        'attachments_count' => method_exists($model, 'attachments') && $model->attachments ? $model->attachments->count() : 0,
                        'description' => $model->description ?? null,
                    ];
                }
            } elseif ($model instanceof ProjectBudget) {
                if ($showPM || $showManagement || $showAccountant) {
                    $item = [
                        'id' => $model->id,
                        'approval_id' => $approval->id,
                        'type' => 'budget',
                        'title' => 'Ngân sách: ' . $projectName,
                        'subtitle' => 'Phiên bản ' . ($model->version ?? 1),
                        'amount' => (float) ($model->total_budget ?? 0),
                        'status' => $status,
                        'status_label' => $statusLabel,
                        'created_by' => $requesterName,
                        'created_at' => $processedAt,
                        'updated_at' => $processedAt,
                        'processed_at' => $processedAt,
                        'original_created_at' => $model->created_at?->toISOString(),
                        'project_id' => $projectId,
                        'project_name' => $projectName,
                        'route' => "/projects/{$projectId}/budget",
                        'can_approve' => false,
                        'approval_level' => 'history',
                        'role_group' => 'project_manager',
                        'attachments' => $this->formatAttachments($model),
                        'attachments_count' => method_exists($model, 'attachments') && $model->attachments ? $model->attachments->count() : 0,
                        'description' => $model->notes ?? null,
                    ];
                }
            } elseif ($model instanceof ProjectMaintenance) {
                if ($showPM) {
                    $item = [
                        'id' => $model->id,
                        'approval_id' => $approval->id,
                        'type' => 'maintenance',
                        'title' => 'Bảo trì: ' . $projectName,
                        'subtitle' => $model->maintenance_date?->format('d/m/Y') ?? 'N/A',
                        'amount' => 0,
                        'status' => $status,
                        'status_label' => $statusLabel,
                        'created_by' => $requesterName,
                        'created_at' => $processedAt,
                        'updated_at' => $processedAt,
                        'processed_at' => $processedAt,
                        'original_created_at' => $model->created_at?->toISOString(),
                        'project_id' => $projectId,
                        'project_name' => $projectName,
                        'route' => "/projects/{$projectId}/maintenance",
                        'can_approve' => false,
                        'approval_level' => 'history',
                        'role_group' => 'project_manager',
                        'attachments' => $this->formatAttachments($model),
                        'attachments_count' => method_exists($model, 'attachments') && $model->attachments ? $model->attachments->count() : 0,
                    ];
                }
            } elseif ($model instanceof ProjectWarranty) {
                if ($showPM) {
                    $item = [
                        'id' => $model->id,
                        'approval_id' => $approval->id,
                        'type' => 'warranty',
                        'title' => 'Bảo hành: ' . $projectName,
                        'subtitle' => $model->handover_date?->format('d/m/Y') ?? 'N/A',
                        'amount' => 0,
                        'status' => $status,
                        'status_label' => $statusLabel,
                        'created_by' => $requesterName,
                        'created_at' => $processedAt,
                        'updated_at' => $processedAt,
                        'processed_at' => $processedAt,
                        'original_created_at' => $model->created_at?->toISOString(),
                        'project_id' => $projectId,
                        'project_name' => $projectName,
                        'route' => "/projects/{$projectId}/warranty",
                        'can_approve' => false,
                        'approval_level' => 'history',
                        'role_group' => 'project_manager',
                        'attachments' => $this->formatAttachments($model),
                        'attachments_count' => method_exists($model, 'attachments') && $model->attachments ? $model->attachments->count() : 0,
                    ];
                }
            } elseif ($model instanceof Acceptance) {
                if ($showSupervisor || $showCustomer || $showPM) {
                    $item = [
                        'id' => $model->id,
                        'approval_id' => $approval->id,
                        'type' => 'acceptance',
                        'title' => 'Nghiệm thu: ' . ($model->name ?? "#{$model->id}"),
                        'subtitle' => $projectName,
                        'amount' => 0,
                        'status' => $status,
                        'status_label' => $statusLabel,
                        'created_by' => $requesterName,
                        'created_at' => $processedAt,
                        'updated_at' => $processedAt,
                        'processed_at' => $processedAt,
                        'original_created_at' => $model->created_at?->toISOString(),
                        'project_id' => $projectId,
                        'project_name' => $projectName,
                        'route' => "/projects/{$projectId}/acceptances",
                        'can_approve' => false,
                        'approval_level' => 'history',
                        'role_group' => 'supervisor',
                        'attachments' => $this->formatAttachments($model),
                        'attachments_count' => method_exists($model, 'attachments') && $model->attachments ? $model->attachments->count() : 0,
                    ];
                }
            } elseif ($model instanceof SubcontractorAcceptance) {
                if ($showSupervisor || $showCustomer || $showPM) {
                    $item = [
                        'id' => $model->id,
                        'approval_id' => $approval->id,
                        'type' => 'sub_acceptance',
                        'title' => 'NT NTP: ' . ($model->subcontractor->name ?? "#{$model->id}"),
                        'subtitle' => $projectName,
                        'amount' => 0,
                        'status' => $status,
                        'status_label' => $statusLabel,
                        'created_by' => $requesterName,
                        'created_at' => $processedAt,
                        'updated_at' => $processedAt,
                        'processed_at' => $processedAt,
                        'original_created_at' => $model->created_at?->toISOString(),
                        'project_id' => $projectId,
                        'project_name' => $projectName,
                        'route' => "/projects/{$projectId}/sub-acceptances",
                        'can_approve' => false,
                        'approval_level' => 'history',
                        'role_group' => 'supervisor',
                        'attachments' => $this->formatAttachments($model),
                        'attachments_count' => method_exists($model, 'attachments') && $model->attachments ? $model->attachments->count() : 0,
                    ];
                }
            } elseif ($model instanceof SupplierAcceptance) {
                if ($showSupervisor || $showCustomer || $showPM) {
                    $item = [
                        'id' => $model->id,
                        'approval_id' => $approval->id,
                        'type' => 'supplier_acceptance',
                        'title' => 'NT NCC: ' . ($model->supplier->name ?? "#{$model->id}"),
                        'subtitle' => $projectName,
                        'amount' => 0,
                        'status' => $status,
                        'status_label' => $statusLabel,
                        'created_by' => $requesterName,
                        'created_at' => $processedAt,
                        'updated_at' => $processedAt,
                        'processed_at' => $processedAt,
                        'original_created_at' => $model->created_at?->toISOString(),
                        'project_id' => $projectId,
                        'project_name' => $projectName,
                        'route' => "/projects/{$projectId}/supplier-acceptances",
                        'can_approve' => false,
                        'approval_level' => 'history',
                        'role_group' => 'supervisor',
                        'attachments' => $this->formatAttachments($model),
                        'attachments_count' => method_exists($model, 'attachments') && $model->attachments ? $model->attachments->count() : 0,
                    ];
                }
            } elseif ($model instanceof Contract) {
                if ($showCustomer || $showPM || $showManagement) {
                    $item = [
                        'id' => $model->id,
                        'approval_id' => $approval->id,
                        'type' => 'contract',
                        'title' => 'Hợp đồng: ' . ($model->contract_number ?? "#{$model->id}"),
                        'subtitle' => $projectName,
                        'amount' => (float) ($model->value ?? 0),
                        'status' => $status,
                        'status_label' => $statusLabel,
                        'created_by' => $requesterName,
                        'created_at' => $processedAt,
                        'updated_at' => $processedAt,
                        'processed_at' => $processedAt,
                        'original_created_at' => $model->created_at?->toISOString(),
                        'project_id' => $projectId,
                        'project_name' => $projectName,
                        'route' => "/projects/{$projectId}/contracts",
                        'can_approve' => false,
                        'approval_level' => 'history',
                        'role_group' => 'customer',
                        'attachments' => $this->formatAttachments($model),
                        'attachments_count' => method_exists($model, 'attachments') && $model->attachments ? $model->attachments->count() : 0,
                    ];
                }
            } elseif ($model instanceof ProjectPayment) {
                if ($showCustomer || $showAccountant) {
                    $item = [
                        'id' => $model->id,
                        'approval_id' => $approval->id,
                        'type' => 'payment',
                        'title' => 'Cấp tiền: ' . ($model->project->name ?? "#{$model->id}"),
                        'subtitle' => $projectName,
                        'amount' => (float) ($model->amount ?? 0),
                        'status' => $status,
                        'status_label' => $statusLabel,
                        'created_by' => $requesterName,
                        'created_at' => $processedAt,
                        'updated_at' => $processedAt,
                        'processed_at' => $processedAt,
                        'original_created_at' => $model->created_at?->toISOString(),
                        'project_id' => $projectId,
                        'project_name' => $projectName,
                        'route' => "/projects/{$projectId}/payments",
                        'can_approve' => false,
                        'approval_level' => 'history',
                        'role_group' => 'customer',
                        'attachments' => $this->formatAttachments($model),
                        'attachments_count' => method_exists($model, 'attachments') && $model->attachments ? $model->attachments->count() : 0,
                    ];
                }
            } elseif ($model instanceof Attendance) {
                if ($showHR) {
                    $item = [
                        'id' => $model->id,
                        'approval_id' => $approval->id,
                        'type' => 'attendance',
                        'title' => 'Chấm công: ' . ($model->user->name ?? 'Nhân viên'),
                        'subtitle' => $model->date ?? 'Hôm nay',
                        'amount' => 0,
                        'status' => $status,
                        'status_label' => $statusLabel,
                        'created_by' => $requesterName,
                        'created_at' => $processedAt,
                        'updated_at' => $processedAt,
                        'processed_at' => $processedAt,
                        'original_created_at' => $model->created_at?->toISOString(),
                        'project_id' => null,
                        'route' => "/hr/attendance",
                        'can_approve' => false,
                        'approval_level' => 'history',
                        'role_group' => 'hr',
                        'attachments' => [],
                        'attachments_count' => 0,
                    ];
                }
            }

            if ($item) {
                $processedKeys[$item['type'] . '_' . $item['id']] = true;
                $recentActions->push($item);
            }
        }

        // 2. Fallback for any legacy approved items not present in central approvals table
        if ($showManagement || $showAccountant) {
            foreach ($recent['costs'] ?? [] as $c) {
                $k = ($c->project_id ? 'project_cost' : 'company_cost') . '_' . $c->id;
                if (!isset($processedKeys[$k])) {
                    $isMgmt = str_contains($c->status, 'management');
                    $costItem = $this->mapCostToItem($c, $c->project_id ? 'project_cost' : 'company_cost', false, false);
                    $processedTime = $c->updated_at?->toISOString() ?? $c->created_at->toISOString();
                    $costItem['created_at'] = $processedTime;
                    $costItem['updated_at'] = $processedTime;
                    $costItem['processed_at'] = $processedTime;
                    $costItem['original_created_at'] = $c->created_at?->toISOString();
                    $costItem['role_group'] = $isMgmt ? 'management' : 'accountant';
                    $recentActions->push($costItem);
                    $processedKeys[$k] = true;
                }
            }
            foreach ($recent['material_bills'] ?? [] as $mb) {
                $k = 'material_bill_' . $mb->id;
                if (!isset($processedKeys[$k])) {
                    $processedTime = $mb->updated_at?->toISOString() ?? $mb->created_at->toISOString();
                    $recentActions->push([
                        'id' => $mb->id, 'type' => 'material_bill', 'title' => 'Vật tư: ' . ($mb->bill_number ?? "#{$mb->id}"),
                        'subtitle' => $mb->project->name ?? 'Dự án', 'amount' => (float) ($mb->total_amount ?? 0),
                        'status' => $mb->status, 'status_label' => $this->getStatusLabel($mb->status),
                        'created_at' => $processedTime, 'updated_at' => $processedTime, 'processed_at' => $processedTime,
                        'original_created_at' => $mb->created_at?->toISOString(),
                        'approval_level' => 'history', 'role_group' => str_contains($mb->status, 'management') ? 'management' : 'accountant',
                        'attachments' => $this->formatAttachments($mb), 'attachments_count' => method_exists($mb, 'attachments') && $mb->attachments ? $mb->attachments->count() : 0,
                    ]);
                    $processedKeys[$k] = true;
                }
            }
        }

        // Strictly sort by processed_at / updated_at DESCENDING (newest processed first)
        return $recentActions->sortByDesc(fn($i) => $i['processed_at'] ?? $i['updated_at'] ?? $i['created_at'])->values()->all();
    }

    /**
     * Build summary counts for mobile tabs
     */
    /**
     * Build summary counts from already processed mobile items
     */
    private function buildMobileSummaryFromProcessedItems($user, array $allItems)
    {
        $counts = ['management' => 0, 'accountant' => 0, 'project_manager' => 0, 'supervisor' => 0, 'customer' => 0, 'hr' => 0];
        
        foreach ($allItems as $it) {
            if (isset($it['role_group']) && isset($counts[$it['role_group']])) {
                $counts[$it['role_group']]++;
            }
        }

        $summary = [];
        $groups = [
            ['type' => 'management', 'label' => 'Ban điều hành', 'icon' => 'business-outline', 'color' => '#F59E0B'],
            ['type' => 'accountant', 'label' => 'Kế toán', 'icon' => 'calculator-outline', 'color' => '#10B981'],
            ['type' => 'project_manager', 'label' => 'Quản lý dự án', 'icon' => 'construct-outline', 'color' => '#3B82F6'],
            ['type' => 'supervisor', 'label' => 'Giám sát', 'icon' => 'search-outline', 'color' => '#8B5CF6'],
            ['type' => 'customer', 'label' => 'Khách hàng', 'icon' => 'person-outline', 'color' => '#EF4444'],
            ['type' => 'hr', 'label' => 'Nhân sự', 'icon' => 'people-outline', 'color' => '#06B6D4'],
        ];

        $visibility = [
            'management' => $user->hasPermission(Permissions::COST_APPROVE_MANAGEMENT) || $user->hasPermission(Permissions::COMPANY_COST_APPROVE_MANAGEMENT) || $user->hasPermission(Permissions::COST_APPROVE_ACCOUNTANT) || $user->hasPermission(Permissions::COMPANY_COST_APPROVE_ACCOUNTANT) || $user->isSuperAdmin(),
            'accountant' => $user->hasPermission(Permissions::COST_APPROVE_ACCOUNTANT) || $user->hasPermission(Permissions::COMPANY_COST_APPROVE_ACCOUNTANT) || $user->isSuperAdmin(),
            'project_manager' => $user->hasPermission(Permissions::ACCEPTANCE_APPROVE_LEVEL_2) || $user->hasPermission(Permissions::CHANGE_REQUEST_APPROVE) || $user->hasPermission(Permissions::BUDGET_APPROVE) || $user->isSuperAdmin(),
            'supervisor' => $user->hasPermission(Permissions::ACCEPTANCE_APPROVE_LEVEL_1) || $user->hasPermission(Permissions::LOG_APPROVE) || $user->isSuperAdmin(),
            'customer' => $user->hasPermission(Permissions::ACCEPTANCE_APPROVE_LEVEL_3) || $user->hasPermission(Permissions::CONTRACT_APPROVE_LEVEL_2) || $user->hasPermission(Permissions::PAYMENT_APPROVE) || $user->isSuperAdmin(),
            'hr' => $user->hasPermission(Permissions::ATTENDANCE_APPROVE) || $user->isSuperAdmin(),
        ];

        foreach ($groups as $g) {
            if ($visibility[$g['type']]) {
                $summary[] = array_merge($g, ['total' => $counts[$g['type']]]);
            }
        }

        return $summary;
    }

    /**
     * Get related budget items for cost linking (Accountant context)
     */
    private function getBudgetItemsForContext($user, array $items, bool $canApproveAccountant): array
    {
        $budgetItemsByProject = [];
        if (!$canApproveAccountant) return [];

        $pids = collect($items)
            ->filter(fn($i) => in_array($i['approval_level'] ?? '', ['accountant']) && !empty($i['project_id']))
            ->pluck('project_id')
            ->unique()->values();

        if ($pids->isNotEmpty()) {
            $budgets = ProjectBudget::whereIn('project_id', $pids)
                ->where('status', 'approved')
                ->with(['items.costGroup'])->get();

            foreach ($budgets as $budget) {
                $pid = $budget->project_id;
                $budgetItemsByProject[$pid] = $budget->items->map(fn($it) => [
                    'id' => $it->id, 'name' => $it->name, 'budget_name' => $budget->name,
                    'cost_group' => $it->costGroup?->name, 'estimated_amount' => (float) $it->estimated_amount,
                    'actual_amount' => (float) $it->actual_amount, 'remaining_amount' => (float) ($it->estimated_amount - $it->actual_amount),
                ])->toArray();
            }
        }
        return $budgetItemsByProject;
    }
    private function getDefectStatusLabel(string $status): string
    {
        return match ($status) {
            'open' => 'Mới',
            'rejected' => 'Chưa đạt',
            'in_progress' => 'Đang sửa lỗi',
            'fixed' => 'Đã sửa — Chờ xác nhận',
            'verified' => 'Đã xác nhận',
            default => $status,
        };
    }
}
