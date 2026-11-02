<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Constants\Permissions;
use App\Models\Cost;
use App\Models\Acceptance;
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
use App\Models\Payroll;
use App\Services\AttendanceService;
use App\Services\AttachmentService;
use App\Models\User;
use App\Services\ApprovalQueryService;
use App\Services\ApprovalActionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;

class CrmApprovalController extends Controller
{
    use CrmAuthorization;

    protected $approvalQueryService;
    protected $approvalActionService;
    protected $attendanceService;
    protected $attachmentService;

    public function __construct(
        ApprovalQueryService $approvalQueryService,
        ApprovalActionService $approvalActionService,
        AttendanceService $attendanceService,
        AttachmentService $attachmentService
    ) {
        $this->approvalQueryService = $approvalQueryService;
        $this->approvalActionService = $approvalActionService;
        $this->attendanceService = $attendanceService;
        $this->attachmentService = $attachmentService;
    }

    private function attachFilesToEntity(Request $request, $entity, string $storagePath, bool $validate = true): int
    {
        $request->merge(['description' => 'after']);
        return $this->attachmentService->handleCrmUpload($request, $entity, $storagePath, $validate);
    }

    /**
     * Display the Approval Center page — grouped by approval level.
     */
    public function index(Request $request)
    {
        $user = Auth::guard('admin')->user();
        $data = $this->approvalQueryService->getApprovalData($user);

        // 1. Determine user permissions once
        $userPermissions = [
            'can_management' => $this->crmCan($user, Permissions::COST_APPROVE_MANAGEMENT),
            'can_accountant' => ($this->crmCan($user, Permissions::COST_APPROVE_ACCOUNTANT) || $this->crmCan($user, Permissions::PAYMENT_CONFIRM)),
            'can_pm' => $this->crmCan($user, Permissions::ACCEPTANCE_APPROVE_LEVEL_2),
            'can_supervisor' => $this->crmCan($user, Permissions::ACCEPTANCE_APPROVE_LEVEL_1),
            'can_customer' => $this->crmCan($user, Permissions::ACCEPTANCE_APPROVE_LEVEL_3) || $this->crmCan($user, Permissions::PAYMENT_APPROVE),
            'can_hr' => $this->crmCan($user, Permissions::ATTENDANCE_APPROVE),
        ];

        // 2. Pre-process defects by role
        $defectsByRole = ['supervisor' => collect([]), 'project_manager' => collect([]), 'customer' => collect([])];
        foreach ($data['defects'] as $defect) {
            if (!$this->crmCan($user, Permissions::DEFECT_VERIFY, $defect->project)) {
                continue;
            }
            $formatted = array_merge($this->formatDefectItem($defect), ['_approveType' => 'defect_verify']);
            $targetRole = 'supervisor';
            if ($defect->acceptanceStage) {
                // 2-cấp flow: GS xác nhận xong → KH duyệt (bỏ QLDA).
                if ($defect->acceptanceStage->status === 'supervisor_approved') $targetRole = 'customer';
            }
            $defectsByRole[$targetRole]->push($formatted);
        }

        // 3. Populate role groups dynamically
        $canViewManagement = $userPermissions['can_management'] || $userPermissions['can_accountant'];
        $mapMgmt = function ($collection, $mgmtPerm, $accPerm, $formatFn, $type) use ($user, $userPermissions) {
            return ($collection ?? collect([]))->map(function ($i) use ($user, $userPermissions, $mgmtPerm, $accPerm, $formatFn, $type) {
                $mPerm = is_callable($mgmtPerm) ? $mgmtPerm($i) : $mgmtPerm;
                $aPerm = is_callable($accPerm) ? $accPerm($i) : $accPerm;
                $canApprove = $mPerm ? $this->crmCan($user, $mPerm, $i->project ?? null) : false;
                $canView = $canApprove || ($userPermissions['can_accountant'] && ($aPerm ? $this->crmCan($user, $aPerm, $i->project ?? null) : true));
                if (!$canView) return null;
                return array_merge($this->$formatFn($i), ['_approveType' => $type, 'can_approve' => $canApprove]);
            })->filter()->values();
        };

        $roleGroups = [
            'management' => $canViewManagement ? collect([])
                ->concat($mapMgmt($data['costs_management'], fn($i) => $i->project_id ? Permissions::COST_APPROVE_MANAGEMENT : Permissions::COMPANY_COST_APPROVE_MANAGEMENT, fn($i) => $i->project_id ? Permissions::COST_APPROVE_ACCOUNTANT : Permissions::COMPANY_COST_APPROVE_ACCOUNTANT, 'formatItem', 'management'))
                ->concat($mapMgmt($data['additional_costs'], Permissions::ADDITIONAL_COST_APPROVE, Permissions::COST_APPROVE_ACCOUNTANT, 'formatAdditionalCostItem', 'additional_cost'))
                ->concat($mapMgmt($data['sub_payments_management'], Permissions::SUBCONTRACTOR_PAYMENT_APPROVE, Permissions::SUBCONTRACTOR_PAYMENT_MARK_PAID, 'formatSubPaymentItem', 'sub_payment'))
                ->concat($mapMgmt($data['material_bills_management'], Permissions::MATERIAL_APPROVE_MANAGEMENT, Permissions::MATERIAL_APPROVE_ACCOUNTANT, 'formatMaterialBillItem', 'material_bill'))
                ->concat($mapMgmt($data['budgets'], Permissions::BUDGET_APPROVE, null, 'formatBudget', 'budget'))
                ->concat($mapMgmt($data['equipment_rentals_management'], Permissions::COST_APPROVE_MANAGEMENT, Permissions::COST_APPROVE_ACCOUNTANT, 'formatEquipmentRentalItem', 'equipment_rental_management'))
                ->concat($mapMgmt($data['asset_usages_management'], Permissions::COST_APPROVE_MANAGEMENT, Permissions::COST_APPROVE_ACCOUNTANT, 'formatAssetUsageItem', 'asset_usage_management'))
                ->concat($mapMgmt($data['equipment_purchases_management'] ?? collect([]), Permissions::COST_APPROVE_MANAGEMENT, Permissions::COST_APPROVE_ACCOUNTANT, 'formatEquipmentPurchaseItem', 'equipment_purchase_management'))
                ->concat($mapMgmt($data['equipment_inventory_management'] ?? collect([]), Permissions::COST_APPROVE_MANAGEMENT, Permissions::COST_APPROVE_ACCOUNTANT, 'formatEquipmentInventoryItem', 'equipment_inventory_management'))
                ->concat($mapMgmt($data['payrolls_management'] ?? collect([]), fn($i) => ($this->crmCan($user, Permissions::COST_APPROVE_MANAGEMENT) || $this->crmCan($user, Permissions::HR_SALARY_MANAGE)) ? Permissions::COST_APPROVE_MANAGEMENT : null, Permissions::COST_APPROVE_ACCOUNTANT, 'formatPayrollItem', 'payroll'))
                ->concat($mapMgmt($data['payments_management'] ?? collect([]), Permissions::COST_APPROVE_MANAGEMENT, Permissions::PAYMENT_CONFIRM, 'formatPaymentItem', 'project_payment'))
                ->concat($mapMgmt($data['maintenances_management'] ?? collect([]), Permissions::COST_APPROVE_MANAGEMENT, Permissions::COST_APPROVE_ACCOUNTANT, 'formatMaintenanceItem', 'maintenance'))
                ->concat($mapMgmt($data['warranties_management'] ?? collect([]), Permissions::COST_APPROVE_MANAGEMENT, Permissions::COST_APPROVE_ACCOUNTANT, 'formatWarrantyItem', 'warranty'))
                ->concat(($data['warehouse_exports'] ?? collect([]))->filter(fn($i) => $userPermissions['can_management'])->map(fn($i) => array_merge($this->formatWarehouseExportItem($i), ['_approveType' => 'warehouse_export', 'can_approve' => true])))
                ->unique(fn($item) => ($item['type'] ?? '') . '_' . $item['id'])->values() : collect([]),
 
            'accountant' => $userPermissions['can_accountant'] ? collect([])
                ->concat($data['costs_accountant']->filter(fn($i) => $this->crmCan($user, $i->project_id ? Permissions::COST_APPROVE_ACCOUNTANT : Permissions::COMPANY_COST_APPROVE_ACCOUNTANT, $i->project))->map(fn($i) => array_merge($this->formatItem($i), ['_approveType' => 'accountant'])))
                ->concat($data['sub_payments_accountant']->filter(fn($i) => $this->crmCan($user, Permissions::SUBCONTRACTOR_PAYMENT_MARK_PAID, $i->project))->map(fn($i) => array_merge($this->formatSubPaymentItem($i), ['_approveType' => 'sub_payment_confirm'])))
                ->concat($data['payments_paid']->filter(fn($i) => $this->crmCan($user, Permissions::PAYMENT_CONFIRM, $i->project))->map(fn($i) => array_merge($this->formatPaymentItem($i), ['_approveType' => 'project_payment_confirm'])))
                ->concat($data['material_bills_accountant']->filter(fn($i) => $this->crmCan($user, Permissions::MATERIAL_APPROVE_ACCOUNTANT, $i->project))->map(fn($i) => array_merge($this->formatMaterialBillItem($i), ['_approveType' => 'material_bill'])))
                ->concat($data['equipment_rentals_accountant']->filter(fn($i) => $this->crmCan($user, Permissions::COST_APPROVE_ACCOUNTANT, $i->project))->map(fn($i) => array_merge($this->formatEquipmentRentalItem($i), ['_approveType' => 'equipment_rental_accountant'])))
                ->concat($data['asset_usages_accountant']->filter(fn($i) => $this->crmCan($user, Permissions::COST_APPROVE_ACCOUNTANT, $i->project))->map(fn($i) => array_merge($this->formatAssetUsageItem($i), ['_approveType' => 'asset_usage_accountant'])))
                ->concat(($data['equipment_purchases_accountant'] ?? collect([]))->filter(fn($i) => $this->crmCan($user, Permissions::COST_APPROVE_ACCOUNTANT, $i->project))->map(fn($i) => array_merge($this->formatEquipmentPurchaseItem($i), ['_approveType' => 'equipment_purchase_accountant'])))
                ->concat(($data['equipment_inventory_accountant'] ?? collect([]))->filter(fn($i) => $this->crmCan($user, Permissions::COST_APPROVE_ACCOUNTANT, $i->project))->map(fn($i) => array_merge($this->formatEquipmentInventoryItem($i), ['_approveType' => 'equipment_inventory_accountant'])))
                ->concat(($data['payrolls_accountant'] ?? collect([]))->filter(fn($i) => $this->crmCan($user, Permissions::COST_APPROVE_ACCOUNTANT))->map(fn($i) => array_merge($this->formatPayrollItem($i), ['_approveType' => 'payroll_confirm'])))
                ->concat(($data['warehouse_exports'] ?? collect([]))->filter(fn($i) => $userPermissions['can_accountant'])->map(fn($i) => array_merge($this->formatWarehouseExportItem($i), ['_approveType' => 'warehouse_export'])))
                ->unique(fn($item) => ($item['type'] ?? '') . '_' . $item['id'])->values() : collect([]),

            'project_manager' => $userPermissions['can_pm'] ? collect([])
                ->concat($data['acceptance_pm']->filter(fn($i) => $this->crmCan($user, Permissions::ACCEPTANCE_APPROVE_LEVEL_2, $i->project))->map(fn($i) => array_merge($this->formatAcceptanceItem($i, 'Chờ QLDA duyệt', 'project_manager'), ['_approveType' => 'acceptance_pm'])))
                ->concat($data['change_requests']->filter(fn($i) => $this->crmCan($user, Permissions::CHANGE_REQUEST_APPROVE, $i->project))->map(fn($i) => array_merge($this->formatChangeRequestItem($i), ['_approveType' => 'change_request'])))
                // construction_logs removed — BUSINESS RULE: Nhật ký không cần duyệt
                ->concat($data['schedule_adjustments']->filter(fn($i) => $this->crmCan($user, Permissions::GANTT_UPDATE, $i->project))->map(fn($i) => array_merge($this->formatScheduleAdjustmentItem($i), ['_approveType' => 'schedule_adjustment'])))
                ->concat($data['additional_costs']->filter(fn($i) => $this->crmCan($user, Permissions::ADDITIONAL_COST_APPROVE, $i->project))->map(fn($i) => array_merge($this->formatAdditionalCostItem($i), ['_approveType' => 'additional_cost'])))
                ->concat($data['equipment_rentals_return']->filter(fn($i) => $this->crmCan($user, Permissions::COST_APPROVE_MANAGEMENT, $i->project))->map(fn($i) => array_merge($this->formatEquipmentRentalItem($i), ['_approveType' => 'equipment_rental_return'])))
                ->concat($data['asset_usages_return']->filter(fn($i) => $this->crmCan($user, Permissions::COST_APPROVE_MANAGEMENT, $i->project))->map(fn($i) => array_merge($this->formatAssetUsageItem($i), ['_approveType' => 'asset_usage_return'])))
                ->concat(($data['equipment_purchases_return'] ?? collect([]))->filter(fn($i) => $this->crmCan($user, Permissions::COST_APPROVE_MANAGEMENT, $i->project))->map(fn($i) => array_merge($this->formatEquipmentPurchaseItem($i), ['_approveType' => 'equipment_purchase_return']))) // In case there is a return flow in the future
                ->concat($defectsByRole['project_manager'])
                ->unique(fn($item) => ($item['type'] ?? '') . '_' . $item['id'])->values() : collect([]),

            'supervisor' => $userPermissions['can_supervisor'] ? collect([])
                ->concat($data['acceptance_supervisor']->filter(fn($i) => $this->crmCan($user, Permissions::ACCEPTANCE_APPROVE_LEVEL_1, $i->project))->map(fn($i) => array_merge($this->formatAcceptanceItem($i, 'Chờ GS duyệt', 'supervisor'), ['_approveType' => 'acceptance_supervisor'])))
                ->concat($data['sub_acceptances']->filter(fn($i) => $this->crmCan($user, Permissions::SUBCONTRACTOR_APPROVE, $i->project))->map(fn($i) => array_merge($this->formatSubAcceptanceItem($i), ['_approveType' => 'sub_acceptance'])))
                ->concat($data['supplier_acceptances']->filter(fn($i) => $this->crmCan($user, Permissions::SUPPLIER_CONTRACT_APPROVE, $i->project))->map(fn($i) => array_merge($this->formatSupplierAcceptanceItem($i), ['_approveType' => 'supplier_acceptance'])))
                ->concat($defectsByRole['supervisor'])
                ->unique(fn($item) => ($item['type'] ?? '') . '_' . $item['id'])->values() : collect([]),

            'customer' => $userPermissions['can_customer'] ? collect([])
                ->concat($data['acceptance_customer']->filter(fn($i) => $this->crmCan($user, Permissions::ACCEPTANCE_APPROVE_LEVEL_3, $i->project))->map(fn($i) => array_merge($this->formatAcceptanceItem($i, 'Chờ KH duyệt', 'customer'), ['_approveType' => 'acceptance'])))
                ->concat($data['contracts']->filter(fn($i) => $this->crmCan($user, Permissions::CONTRACT_VIEW, $i->project))->map(fn($i) => array_merge($this->formatContractItem($i), ['_approveType' => 'contract'])))
                ->concat($data['payments_pending']->filter(fn($i) => $this->crmCan($user, Permissions::PAYMENT_APPROVE, $i->project))->map(fn($i) => array_merge($this->formatPaymentItem($i), ['_approveType' => 'project_payment'])))
                ->concat($data['additional_costs']->filter(fn($i) => $this->crmCan($user, Permissions::ADDITIONAL_COST_APPROVE, $i->project))->map(fn($i) => array_merge($this->formatAdditionalCostItem($i), ['_approveType' => 'additional_cost'])))
                ->concat($data['maintenances']->filter(fn($i) => $this->crmCan($user, Permissions::WARRANTY_APPROVE, $i->project))->map(fn($i) => array_merge($this->formatMaintenanceItem($i), ['_approveType' => 'maintenance'])))
                ->concat($data['warranties']->filter(fn($i) => $this->crmCan($user, Permissions::WARRANTY_APPROVE, $i->project))->map(fn($i) => array_merge($this->formatWarrantyItem($i), ['_approveType' => 'warranty'])))
                ->concat($defectsByRole['customer'])
                ->unique(fn($item) => ($item['type'] ?? '') . '_' . $item['id'])->values() : collect([]),

            'hr' => $userPermissions['can_hr'] ? ($data['attendances_pending'] ?? collect([]))->filter(fn($i) => $this->crmCan($user, Permissions::ATTENDANCE_APPROVE))->map(fn($i) => array_merge($this->formatAttendanceItem($i), ['_approveType' => 'attendance']))->values() : collect([]),
        ];

        // Sort each group by creation date descending
        $sortFn = function ($a, $b) {
            $dateA = !empty($a['created_at']) ? \Carbon\Carbon::createFromFormat('d/m/Y H:i', $a['created_at'])->timestamp : 0;
            $dateB = !empty($b['created_at']) ? \Carbon\Carbon::createFromFormat('d/m/Y H:i', $b['created_at'])->timestamp : 0;
            return $dateB <=> $dateA;
        };

        foreach ($roleGroups as $key => $collection) {
            $roleGroups[$key] = $collection->sort($sortFn)->values();
        }

        return Inertia::render('Crm/Approvals/Index', [
            'roleGroups' => $roleGroups,
            'recentItems' => $this->formatRecentActivity($data['recent']),
            'stats' => $data['stats'],
            'userPermissions' => $userPermissions,
        ]);
    }

    // =========================================================================
    // COST APPROVAL
    // =========================================================================

    public function approveManagement(Request $request, $id)
    {
        $cost = Cost::findOrFail($id);
        $user = Auth::guard('admin')->user();
        
        if ($cost->project_id) {
            $this->crmRequire($user, Permissions::COST_APPROVE_MANAGEMENT, $cost->project);
        } else {
            $this->crmRequire($user, Permissions::COMPANY_COST_APPROVE_MANAGEMENT);
        }

        $result = $this->approvalActionService->approve($user, 'management', $id);

        if ($result['success']) {
            return back()->with('success', $result['message']);
        }
        return back()->with('error', $result['message']);
    }

    public function approveAccountant(Request $request, $id)
    {
        $cost = Cost::findOrFail($id);
        $user = Auth::guard('admin')->user();
        
        if ($cost->project_id) {
            $this->crmRequire($user, Permissions::COST_APPROVE_ACCOUNTANT, $cost->project);
        } else {
            $this->crmRequire($user, Permissions::COMPANY_COST_APPROVE_ACCOUNTANT);
        }

        try {
            // Mandatorily attach uploaded files to the Cost
            $this->attachFilesToEntity($request, $cost, "costs/{$cost->project_id}/{$cost->id}", false);

            // Update budget item if provided
            if ($request->filled('budget_item_id')) {
                $cost->update(['budget_item_id' => $request->budget_item_id]);
            }

            $result = $this->approvalActionService->approve($user, 'accountant', $id);

            if ($result['success']) {
                return back()->with('success', $result['message']);
            }
            return back()->with('error', $result['message']);
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * Universal Reject Method
     */
    public function reject(Request $request, $id)
    {
        $request->validate([
            'reason' => 'required|string|max:500',
            'type' => 'nullable|string'
        ]);

        $type = $request->get('type', 'management');
        $user = Auth::guard('admin')->user();
        
        // Basic requirement check (refine for company costs)
        // Note: For universal reject, we determine model by the type param but we really only have $id.
        // It relies on Cost model typically for generic 'reject'. Let's find out if it's a Cost.
        if (in_array($type, ['management', 'accountant', 'project_cost', 'company_cost'])) {
            $cost = \App\Models\Cost::find($id);
            if ($cost) {
                if ($cost->project_id) {
                    $this->crmRequire($user, Permissions::COST_REJECT, $cost->project);
                } else {
                    $this->crmRequire($user, Permissions::COMPANY_COST_REJECT);
                }
            } else {
                $this->crmRequire($user, Permissions::COST_REJECT);
            }
        } else {
            $this->crmRequire($user, Permissions::COST_REJECT);
        }

        $result = $this->approvalActionService->reject($user, $type, $id, $request->reason);

        if ($result['success']) {
            return back()->with('success', $result['message']);
        }
        return back()->with('error', $result['message']);
    }

    // =========================================================================
    // ACCEPTANCE APPROVAL (GS, QLDA, Customer)
    // =========================================================================

    public function approveSupervisorAcceptance(Request $request, $id)
    {
        $acceptance = Acceptance::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::ACCEPTANCE_APPROVE_LEVEL_1, $acceptance->project);

        return $this->delegateApprove($user, 'acceptance_supervisor', $id);
    }

    public function rejectSupervisorAcceptance(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string|max:500']);
        $acceptance = Acceptance::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::ACCEPTANCE_APPROVE_LEVEL_1, $acceptance->project);

        return $this->delegateReject($user, 'acceptance_supervisor', $id, $request->reason);
    }

    public function approvePMAcceptance(Request $request, $id)
    {
        $acceptance = Acceptance::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::ACCEPTANCE_APPROVE_LEVEL_2, $acceptance->project);

        return $this->delegateApprove($user, 'acceptance_pm', $id);
    }

    public function rejectPMAcceptance(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string|max:500']);
        $acceptance = Acceptance::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::ACCEPTANCE_APPROVE_LEVEL_2, $acceptance->project);

        return $this->delegateReject($user, 'acceptance_pm', $id, $request->reason);
    }

    public function approveCustomerAcceptance(Request $request, $id)
    {
        $acceptance = Acceptance::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::ACCEPTANCE_APPROVE_LEVEL_3, $acceptance->project);

        return $this->delegateApprove($user, 'acceptance_customer', $id);
    }

    public function rejectAcceptance(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string|max:500']);
        $acceptance = Acceptance::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::ACCEPTANCE_APPROVE_LEVEL_3, $acceptance->project);

        return $this->delegateReject($user, 'acceptance_customer', $id, $request->reason);
    }

    public function approveSubAcceptance(Request $request, $id)
    {
        $item = SubcontractorAcceptance::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_APPROVE, $item->project);

        return $this->delegateApprove($user, 'sub_acceptance', $id, ['notes' => $request->input('notes')]);
    }

    public function rejectSubAcceptance(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string|max:500']);
        $item = SubcontractorAcceptance::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_APPROVE, $item->project);

        return $this->delegateReject($user, 'sub_acceptance', $id, $request->reason);
    }

    public function approveSupplierAcceptance(Request $request, $id)
    {
        $item = SupplierAcceptance::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::ACCEPTANCE_APPROVE_LEVEL_1, $item->project);

        return $this->delegateApprove($user, 'supplier_acceptance', $id, ['notes' => $request->input('notes')]);
    }

    public function rejectSupplierAcceptance(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string|max:500']);
        $item = SupplierAcceptance::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::ACCEPTANCE_APPROVE_LEVEL_1, $item->project);

        return $this->delegateReject($user, 'supplier_acceptance', $id, $request->reason);
    }

    // =========================================================================
    // CHANGE REQUEST APPROVAL
    // =========================================================================

    public function approveChangeRequest(Request $request, $id)
    {
        $item = ChangeRequest::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::CHANGE_REQUEST_APPROVE, $item->project);

        $result = $this->approvalActionService->approve($user, 'change_request', $id, ['notes' => $request->input('notes')]);

        if ($result['success']) {
            return back()->with('success', $result['message']);
        }
        return back()->with('error', $result['message']);
    }

    public function rejectChangeRequest(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string|max:500']);
        $item = ChangeRequest::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::CHANGE_REQUEST_APPROVE, $item->project);

        $result = $this->approvalActionService->reject($user, 'change_request', $id, $request->reason);

        if ($result['success']) {
            return back()->with('success', $result['message']);
        }
        return back()->with('error', $result['message']);
    }


    // =========================================================================
    // ADDITIONAL COST APPROVAL
    // =========================================================================

    public function approveAdditionalCost(Request $request, $id)
    {
        $item = AdditionalCost::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::ADDITIONAL_COST_APPROVE, $item->project);

        $result = $this->approvalActionService->approve($user, 'additional_cost', $id);

        if ($result['success']) {
            return back()->with('success', $result['message']);
        }
        return back()->with('error', $result['message']);
    }

    public function rejectAdditionalCost(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string|max:500']);
        $item = AdditionalCost::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::ADDITIONAL_COST_APPROVE, $item->project);

        $result = $this->approvalActionService->reject($user, 'additional_cost', $id, $request->reason);

        if ($result['success']) {
            return back()->with('success', $result['message']);
        }
        return back()->with('error', $result['message']);
    }


    // =========================================================================
    // SUBCONTRACTOR PAYMENT
    // =========================================================================

    public function approveSubPayment(Request $request, $id)
    {
        $payment = SubcontractorPayment::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_PAYMENT_APPROVE, $payment->project);

        return $this->delegateApprove($user, 'sub_payment', $id);
    }

    public function confirmSubPayment(Request $request, $id)
    {
        $payment = SubcontractorPayment::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_PAYMENT_MARK_PAID, $payment->project);

        try {
            // Mandatorily attach uploaded files to the payment
            $request->merge(['description' => 'after']);
            $this->attachFilesToEntity($request, $payment, "sub-payments/{$payment->project_id}/{$payment->id}", false);

            // Link to budget if provided (pre-processing before service call)
            if ($request->has('budget_item_id')) {
                $payment->update(['budget_item_id' => $request->budget_item_id]);
            }

            return $this->delegateApprove($user, 'sub_payment_confirm', $id);
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function rejectSubPayment(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string|max:500']);
        $payment = SubcontractorPayment::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_PAYMENT_APPROVE, $payment->project);

        return $this->delegateReject($user, 'sub_payment', $id, $request->reason);
    }

    // =========================================================================
    // MATERIAL BILL APPROVAL
    // =========================================================================

    public function approveMaterialBill(Request $request, $id)
    {
        $bill = MaterialBill::findOrFail($id);
        $user = Auth::guard('admin')->user();

        // Enforce stage-specific permission checks
        if (in_array($bill->status, ['pending_management', 'pending_management_revert'])) {
            if (!$user->isSuperAdmin() && !$user->hasPermission(Permissions::COST_APPROVE_MANAGEMENT) && !$user->hasPermission(Permissions::MATERIAL_APPROVE_MANAGEMENT)) {
                return back()->with('error', 'Bạn không có quyền duyệt phiếu vật tư ở trạng thái chờ Ban điều hành duyệt.');
            }
        } elseif ($bill->status === 'pending_accountant') {
            if (!$user->isSuperAdmin() && !$user->hasPermission(Permissions::COST_APPROVE_ACCOUNTANT) && !$user->hasPermission(Permissions::MATERIAL_APPROVE_ACCOUNTANT)) {
                return back()->with('error', 'Bạn không có quyền xác nhận phiếu vật tư ở trạng thái chờ Kế toán xác nhận.');
            }
            // Mandatorily attach uploaded files to the Material Bill if status is pending_accountant (Accountant step)
            $request->merge(['description' => 'after']);
            $this->attachFilesToEntity($request, $bill, "material-bills/{$bill->project_id}/{$bill->id}", false);
        } else {
            return back()->with('error', 'Phiếu vật tư không ở trạng thái chờ duyệt. Trạng thái hiện tại: ' . ($bill->status ?? 'Nháp'));
        }

        try {
            return $this->delegateApprove($user, 'material_bill', $id);
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function rejectMaterialBill(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string|max:500']);
        $bill = MaterialBill::findOrFail($id);
        $user = Auth::guard('admin')->user();

        // Enforce stage-specific permission checks for rejection
        if (in_array($bill->status, ['pending_management', 'pending_management_revert'])) {
            if (!$user->isSuperAdmin() && !$user->hasPermission(Permissions::COST_APPROVE_MANAGEMENT) && !$user->hasPermission(Permissions::MATERIAL_APPROVE_MANAGEMENT)) {
                return back()->with('error', 'Bạn không có quyền từ chối phiếu vật tư ở trạng thái chờ Ban điều hành duyệt.');
            }
        } elseif ($bill->status === 'pending_accountant') {
            if (!$user->isSuperAdmin() && !$user->hasPermission(Permissions::COST_APPROVE_ACCOUNTANT) && !$user->hasPermission(Permissions::MATERIAL_APPROVE_ACCOUNTANT)) {
                return back()->with('error', 'Bạn không có quyền từ chối phiếu vật tư ở trạng thái chờ Kế toán xác nhận.');
            }
        } else {
            return back()->with('error', 'Phiếu vật tư không ở trạng thái chờ duyệt để từ chối.');
        }

        return $this->delegateReject($user, 'material_bill', $id, $request->reason);
    }

    // =========================================================================
    // PAYROLL APPROVAL
    // =========================================================================

    public function approvePayroll(Request $request, $id)
    {
        $payroll = Payroll::findOrFail($id);
        $user = Auth::guard('admin')->user();

        // Enforce stage-specific permission checks
        if (in_array($payroll->status, ['pending_management', 'pending_management_revert'])) {
            if (!$user->isSuperAdmin() && !$user->hasPermission(Permissions::COST_APPROVE_MANAGEMENT) && !$user->hasPermission(Permissions::HR_SALARY_MANAGE)) {
                return back()->with('error', 'Bạn không có quyền duyệt phiếu lương ở trạng thái chờ Ban điều hành duyệt.');
            }
        } elseif ($payroll->status === 'pending_accountant') {
            if (!$user->isSuperAdmin() && !$user->hasPermission(Permissions::COST_APPROVE_ACCOUNTANT)) {
                return back()->with('error', 'Bạn không có quyền xác nhận phiếu lương ở trạng thái chờ Kế toán xác nhận.');
            }
            // Mandatorily attach uploaded files to the Payroll if status is pending_accountant (Accountant step)
            try {
                $request->merge(['description' => 'after']);
                $this->attachFilesToEntity($request, $payroll, "payrolls/{$payroll->id}", false);
            } catch (\Exception $e) {
                return back()->with('error', 'Yêu cầu đính kèm file chứng từ: ' . $e->getMessage());
            }
        } else {
            return back()->with('error', 'Phiếu lương không ở trạng thái chờ duyệt. Trạng thái hiện tại: ' . ($payroll->status ?? 'Nháp'));
        }

        try {
            return $this->delegateApprove($user, 'payroll', $id);
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function rejectPayroll(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string|max:500']);
        $payroll = Payroll::findOrFail($id);
        $user = Auth::guard('admin')->user();

        // Enforce stage-specific permission checks for rejection
        if (in_array($payroll->status, ['pending_management', 'pending_management_revert'])) {
            if (!$user->isSuperAdmin() && !$user->hasPermission(Permissions::COST_APPROVE_MANAGEMENT) && !$user->hasPermission(Permissions::HR_SALARY_MANAGE)) {
                return back()->with('error', 'Bạn không có quyền từ chối phiếu lương ở trạng thái chờ Ban điều hành duyệt.');
            }
        } elseif ($payroll->status === 'pending_accountant') {
            if (!$user->isSuperAdmin() && !$user->hasPermission(Permissions::COST_APPROVE_ACCOUNTANT)) {
                return back()->with('error', 'Bạn không có quyền từ chối phiếu lương ở trạng thái chờ Kế toán xác nhận.');
            }
        } else {
            return back()->with('error', 'Phiếu lương không ở trạng thái chờ duyệt để từ chối.');
        }

        return $this->delegateReject($user, 'payroll', $id, $request->reason);
    }

    // =========================================================================
    // OTHER APPROVALS
    // =========================================================================

    public function approveContract(Request $request, $id)
    {
        $contract = Contract::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::CONTRACT_VIEW, $contract->project);

        return $this->delegateApprove($user, 'contract', $id);
    }

    public function rejectContract(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string']);
        $contract = Contract::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::CONTRACT_VIEW, $contract->project);

        return $this->delegateReject($user, 'contract', $id, $request->reason);
    }

    public function approvePayment(Request $request, $id)
    {
        $payment = ProjectPayment::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $perm = $payment->status === 'pending_management_revert' ? Permissions::COST_APPROVE_MANAGEMENT : Permissions::PAYMENT_APPROVE;
        if (!$this->crmCan($user, Permissions::PAYMENT_APPROVE, $payment->project)) {
            $this->crmRequire($user, $perm, $payment->project);
        }

        return $this->delegateApprove($user, 'project_payment', $id);
    }

    public function confirmProjectPayment(Request $request, $id)
    {
        $payment = ProjectPayment::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::PAYMENT_CONFIRM, $payment->project);

        if ($payment->status !== 'customer_paid') {
            return back()->with('error', 'Yêu cầu thanh toán không ở trạng thái khách hàng đã chuyển khoản. Trạng thái hiện tại: ' . ($payment->status ?? 'Nháp'));
        }

        // Financial Gatekeeper: Accountant MUST have attachments
        if ($payment->attachments()->count() === 0) {
            return back()->with('error', 'Đợt thanh toán này bắt buộc phải có file chứng từ đính kèm (UNC/Bill chuyển khoản) trước khi kế toán xác nhận.');
        }

        try {
            // Mandatorily attach uploaded files to the Project Payment (UNC/Sao kê báo có) if present
            $request->merge(['description' => 'after']);
            $this->attachFilesToEntity($request, $payment, "project-payments/{$payment->project_id}/{$payment->id}", false);

            if ($request->filled('notes')) {
                $payment->notes = ($payment->notes ? $payment->notes . "\n" : '') . "Kế toán: " . $request->notes;
                $payment->save();
            }

            return $this->delegateApprove($user, 'project_payment_confirm', $id);
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function rejectPayment(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string']);
        $payment = ProjectPayment::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $perm = $payment->status === 'pending_management_revert' ? Permissions::COST_APPROVE_MANAGEMENT : Permissions::PAYMENT_APPROVE;
        if (!$this->crmCan($user, Permissions::PAYMENT_APPROVE, $payment->project)) {
            $this->crmRequire($user, $perm, $payment->project);
        }

        return $this->delegateReject($user, 'project_payment', $id, $request->reason);
    }

    public function approveBudget(Request $request, $id)
    {
        $budget = ProjectBudget::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::BUDGET_APPROVE, $budget->project);

        return $this->delegateApprove($user, 'budget', $id);
    }

    public function rejectBudget(Request $request, $id)
    {
        $budget = ProjectBudget::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::BUDGET_APPROVE, $budget->project);

        return $this->delegateReject($user, 'budget', $id, $request->input('reason', 'Không đồng ý'));
    }

    public function approveConstructionLog(Request $request, $id)
    {
        $log = ConstructionLog::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::LOG_APPROVE, $log->project);

        return $this->delegateApprove($user, 'construction_log', $id);
    }

    public function rejectConstructionLog(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string']);
        $log = ConstructionLog::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::LOG_APPROVE, $log->project);

        return $this->delegateReject($user, 'construction_log', $id, $request->reason);
    }

    public function verifyDefectFromApproval(Request $request, $id)
    {
        $defect = Defect::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::DEFECT_VERIFY, $defect->project);

        return $this->delegateApprove($user, 'defect_verify', $id);
    }

    public function rejectDefectFromApproval(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string']);
        $defect = Defect::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::DEFECT_VERIFY, $defect->project);

        return $this->delegateReject($user, 'defect_verify', $id, $request->reason);
    }

    public function approveScheduleAdjustment(Request $request, $id)
    {
        $adj = ScheduleAdjustment::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::GANTT_UPDATE, $adj->project);

        return $this->delegateApprove($user, 'schedule_adjustment', $id, ['notes' => $request->input('notes')]);
    }

    public function rejectScheduleAdjustment(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string']);
        $adj = ScheduleAdjustment::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::GANTT_UPDATE, $adj->project);

        return $this->delegateReject($user, 'schedule_adjustment', $id, $request->reason);
    }

    // =========================================================================
    // MAINTENANCE & WARRANTY APPROVAL
    // =========================================================================

    public function approveMaintenance(Request $request, $id)
    {
        $item = \App\Models\ProjectMaintenance::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $perm = $item->status === 'pending_management_revert' ? Permissions::COST_APPROVE_MANAGEMENT : Permissions::WARRANTY_APPROVE;
        if (!$this->crmCan($user, Permissions::WARRANTY_APPROVE, $item->project)) {
            $this->crmRequire($user, $perm, $item->project);
        }

        return $this->delegateApprove($user, 'maintenance', $id);
    }

    public function rejectMaintenance(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string']);
        $item = \App\Models\ProjectMaintenance::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $perm = $item->status === 'pending_management_revert' ? Permissions::COST_APPROVE_MANAGEMENT : Permissions::WARRANTY_APPROVE;
        if (!$this->crmCan($user, Permissions::WARRANTY_APPROVE, $item->project)) {
            $this->crmRequire($user, $perm, $item->project);
        }

        return $this->delegateReject($user, 'maintenance', $id, $request->reason);
    }

    public function approveWarranty(Request $request, $id)
    {
        $item = \App\Models\ProjectWarranty::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $perm = $item->status === 'pending_management_revert' ? Permissions::COST_APPROVE_MANAGEMENT : Permissions::WARRANTY_APPROVE;
        if (!$this->crmCan($user, Permissions::WARRANTY_APPROVE, $item->project)) {
            $this->crmRequire($user, $perm, $item->project);
        }

        return $this->delegateApprove($user, 'warranty', $id);
    }

    public function rejectWarranty(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string']);
        $item = \App\Models\ProjectWarranty::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $perm = $item->status === 'pending_management_revert' ? Permissions::COST_APPROVE_MANAGEMENT : Permissions::WARRANTY_APPROVE;
        if (!$this->crmCan($user, Permissions::WARRANTY_APPROVE, $item->project)) {
            $this->crmRequire($user, $perm, $item->project);
        }

        return $this->delegateReject($user, 'warranty', $id, $request->reason);
    }

    // =========================================================================
    // EQUIPMENT PURCHASE
    // =========================================================================

    public function approveEquipmentPurchaseManagement(Request $request, $id)
    {
        $user = Auth::guard('admin')->user();
        $purchase = \App\Models\EquipmentPurchase::findOrFail($id);

        if (!in_array($purchase->status, ['pending_management', 'pending_management_revert'])) {
            return back()->with('error', 'Phiếu mua thiết bị không ở trạng thái chờ Ban điều hành duyệt. Trạng thái hiện tại: ' . ($purchase->status ?? 'Nháp'));
        }

        return $this->delegateApprove($user, 'equipment_purchase_management', $id);
    }

    public function approveEquipmentPurchaseAccountant(Request $request, $id)
    {
        $user = Auth::guard('admin')->user();
        $purchase = \App\Models\EquipmentPurchase::findOrFail($id);

        if ($purchase->status !== 'pending_accountant') {
            return back()->with('error', 'Phiếu mua thiết bị không ở trạng thái chờ Kế toán xác nhận. Trạng thái hiện tại: ' . ($purchase->status ?? 'Nháp'));
        }

        try {
            // Mandatorily attach uploaded files to the Equipment Purchase if no previous attachments exist
            $request->merge(['description' => 'after']);
            $projectId = $purchase->project_id ?: 'company';
            $validate = ($purchase->attachments()->count() === 0);
            $this->attachFilesToEntity($request, $purchase, "equipment-purchases/{$projectId}/{$purchase->id}", $validate);

            return $this->delegateApprove($user, 'equipment_purchase_accountant', $id);
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function rejectEquipmentPurchase(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string']);
        $user = Auth::guard('admin')->user();
        return $this->delegateReject($user, 'equipment_purchase_management', $id, $request->reason); // "type" dictates which block model maps to in ApprovalActionService, equipment_purchase_management works for rejection
    }

    public function approveWarehouseExport(Request $request, $id)
    {
        $user = Auth::guard('admin')->user();
        return $this->delegateApprove($user, 'warehouse_export', $id);
    }

    public function rejectWarehouseExport(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string|max:500']);
        $user = Auth::guard('admin')->user();
        return $this->delegateReject($user, 'warehouse_export', $id, $request->reason);
    }

    // =========================================================================
    // SHARED DELEGATE HELPERS — Single source of truth via ApprovalActionService
    // =========================================================================

    private function delegateApprove($user, string $type, $id, array $params = [])
    {
        $result = $this->approvalActionService->approve($user, $type, $id, $params);

        if ($result['success']) {
            return back()->with('success', $result['message']);
        }
        return back()->with('error', $result['message']);
    }

    private function delegateReject($user, string $type, $id, string $reason)
    {
        $result = $this->approvalActionService->reject($user, $type, $id, $reason);

        if ($result['success']) {
            return back()->with('success', $result['message']);
        }
        return back()->with('error', $result['message']);
    }

    // =========================================================================
    // FORMAT HELPERS
    // =========================================================================

    private function formatWarehouseExportItem($t): array
    {
        return [
            'id' => $t->id,
            'type' => 'warehouse_export',
            'type_label' => 'Yêu cầu xuất kho',
            'title' => $t->getApprovalSummary(),
            'subtitle' => $t->targetProject->name ?? 'Dự án nhận',
            'amount' => (float) $t->total_amount,
            'status' => $t->status,
            'status_label' => 'Chờ duyệt xuất kho',
            'created_by' => $t->creator->name ?? 'N/A',
            'created_at' => optional($t->created_at)->format('d/m/Y H:i') ?? '',
            'project_id' => null,
            'attachments' => [],
            'attachments_count' => 0,
        ];
    }

    private function formatItem(Cost $cost): array
    {
        return [
            'id' => $cost->id,
            'type' => $cost->project_id ? 'project_cost' : 'company_cost',
            'type_label' => $cost->project_id ? 'Chi phí DA' : 'Chi phí C.Ty',
            'title' => $cost->name,
            'subtitle' => $cost->project_id ? (($cost->project->code ?? '') . ' - ' . ($cost->project->name ?? 'Dự án')) : 'Chi phí công ty',
            'amount' => (float) $cost->amount,
            'status' => $cost->status,
            'status_label' => $this->getStatusLabel($cost->status),
            'created_by' => $cost->creator->name ?? 'N/A',
            'created_at' => optional($cost->created_at)->format('d/m/Y H:i') ?? '',
            'description' => $cost->description,
            'project_id' => $cost->project_id,
            'category' => $cost->category,
            'attendance_id' => $cost->attendance_id,
            'attachments' => $this->formatAttachments($cost->attachments),
            'attachments_count' => $cost->attachments->count(),
        ];
    }

    private function formatAcceptanceItem(Acceptance $acceptance, ?string $statusLabel = null, ?string $approvalLevel = null): array
    {
        // Eager-load defects with attachments for before/after image display
        if (!$acceptance->relationLoaded('defects')) {
            $acceptance->load(['defects.attachments', 'defects.reporter', 'defects.fixer']);
        }

        // Categorize attachments into before/after/other
        $attachments = $acceptance->attachments->map(fn($a) => [
            'id' => $a->id,
            'name' => $a->file_name,
            'url' => $a->file_url,
            'size' => $a->file_size_formatted,
            'type' => $a->type,
            'description' => $a->description, // 'before' | 'after' | null
            'mime_type' => $a->mime_type,
            'is_image' => $a->mime_type && str_starts_with($a->mime_type, 'image/'),
        ]);

        // Format defects with their images
        $defects = $acceptance->defects->map(fn($d) => [
            'id' => $d->id,
            'description' => $d->description,
            'severity' => $d->severity,
            'status' => $d->status,
            'reporter' => $d->reporter?->name,
            'fixer' => $d->fixer?->name,
            'before_images' => $d->attachments
                ->filter(fn($a) => in_array($a->type, ['before']) || in_array($a->description, ['before']) || (empty($a->type) && empty($a->description)))
                ->filter(fn($a) => $a->mime_type && str_starts_with($a->mime_type, 'image/'))
                ->map(fn($a) => [
                    'id' => $a->id,
                    'name' => $a->file_name,
                    'url' => $a->file_url,
                    'mime_type' => $a->mime_type,
                ])->values(),
            'after_images' => $d->attachments
                ->filter(fn($a) => $a->type === 'after' || $a->description === 'after')
                ->filter(fn($a) => $a->mime_type && str_starts_with($a->mime_type, 'image/'))
                ->map(fn($a) => [
                    'id' => $a->id,
                    'name' => $a->file_name,
                    'url' => $a->file_url,
                    'mime_type' => $a->mime_type,
                ])->values(),
        ]);

        return [
            'id' => $acceptance->id,
            'type' => 'acceptance',
            'type_label' => 'Nghiệm thu',
            'title' => $acceptance->name,
            'subtitle' => ($acceptance->project->code ?? '') . ' - ' . ($acceptance->project->name ?? 'Dự án'),
            'amount' => 0,
            'status' => $acceptance->workflow_status,
            'status_label' => $statusLabel ?? $this->getStatusLabel($acceptance->workflow_status),
            'created_by' => $acceptance->submitter?->name ?? ($acceptance->project?->projectManager?->name ?? 'N/A'),
            'created_at' => optional($acceptance->created_at)->format('d/m/Y H:i') ?? '',
            'description' => $acceptance->description,
            'project_id' => $acceptance->project_id,
            'approval_level' => $approvalLevel ?? 'customer',
            'has_open_defects' => $acceptance->has_open_defects,
            'defects' => $defects,
            'before_images' => $attachments->filter(fn($a) => (in_array($a['type'], ['before']) || in_array($a['description'], ['before']) || (empty($a['type']) && empty($a['description']))) && $a['is_image'])->values(),
            'after_images' => $attachments->filter(fn($a) => ($a['type'] === 'after' || $a['description'] === 'after') && $a['is_image'])->values(),
            'attachments' => $attachments,
            'attachments_count' => $acceptance->attachments->count(),
        ];
    }

    private function formatChangeRequestItem(ChangeRequest $cr): array
    {
        return [
            'id' => $cr->id,
            'type' => 'change_request',
            'type_label' => 'Thay đổi',
            'title' => $cr->title,
            'subtitle' => ($cr->project->code ?? '') . ' - ' . ($cr->project->name ?? 'Dự án'),
            'amount' => (float) $cr->estimated_cost_impact,
            'status' => $cr->status,
            'status_label' => 'Chờ duyệt',
            'created_by' => $cr->requester->name ?? 'N/A',
            'created_at' => optional($cr->created_at)->format('d/m/Y H:i') ?? '',
            'description' => $cr->description,
            'project_id' => $cr->project_id,
            'attachments' => $this->formatAttachments($cr->attachments),
            'attachments_count' => $cr->attachments->count(),
        ];
    }

    private function formatAdditionalCostItem(AdditionalCost $ac): array
    {
        return [
            'id' => $ac->id,
            'type' => 'additional_cost',
            'type_label' => 'CP Phát sinh',
            'title' => Str::limit($ac->description, 60),
            'subtitle' => ($ac->project->code ?? '') . ' - ' . ($ac->project->name ?? 'Dự án'),
            'amount' => (float) $ac->amount,
            'status' => $ac->status,
            'status_label' => 'Chờ duyệt',
            'created_by' => $ac->proposer->name ?? 'N/A',
            'created_at' => optional($ac->created_at)->format('d/m/Y H:i') ?? '',
            'project_id' => $ac->project_id,
            'attachments' => $this->formatAttachments($ac->attachments),
            'attachments_count' => $ac->attachments->count(),
        ];
    }

    private function formatSubPaymentItem(SubcontractorPayment $payment): array
    {
        $stageStr = $payment->payment_stage ? " — {$payment->payment_stage}" : '';
        return [
            'id' => $payment->id,
            'type' => 'sub_payment',
            'type_label' => 'Thanh toán NTP',
            'title' => 'Thanh toán: ' . ($payment->subcontractor->name ?? 'N/A') . $stageStr,
            'subtitle' => ($payment->project->code ?? '') . ' - ' . ($payment->project->name ?? 'Dự án'),
            'amount' => (float) $payment->amount,
            'status' => $payment->status,
            'status_label' => match($payment->status) {
                'pending_management_approval' => 'Chờ BĐH duyệt',
                'pending_management_revert' => 'Chờ BĐH duyệt hiệu chỉnh',
                'pending_accountant_confirmation' => 'Chờ KT xác nhận',
                'paid' => 'Đã thanh toán',
                default => $payment->status
            },
            'created_by' => $payment->creator->name ?? 'N/A',
            'created_at' => optional($payment->created_at)->format('d/m/Y H:i') ?? '',
            'description' => $payment->description,
            'project_id' => $payment->project_id,
            'attachments' => $this->formatAttachments($payment->attachments),
            'attachments_count' => $payment->attachments->count(),
        ];
    }

    private function formatContractItem(Contract $contract): array
    {
        return [
            'id' => $contract->id,
            'type' => 'contract',
            'type_label' => 'Hợp đồng',
            'title' => "HĐ Dự án",
            'subtitle' => ($contract->project->code ?? '') . ' - ' . ($contract->project->name ?? 'Dự án'),
            'amount' => (float) $contract->contract_value,
            'status' => $contract->status,
            'status_label' => 'Chờ KH duyệt',
            'created_by' => 'Hệ thống',
            'created_at' => optional($contract->updated_at)->format('d/m/Y H:i') ?? '',
            'project_id' => $contract->project_id,
            'attachments' => $contract->attachments->map(fn($a) => [
                'id' => $a->id,
                'name' => $a->file_name,
                'url' => $a->file_url,
                'size' => $a->file_size_formatted,
                'mime_type' => $a->mime_type,
                'is_image' => $a->mime_type && str_starts_with($a->mime_type, 'image/'),
            ]),
            'attachments_count' => $contract->attachments->count(),
        ];
    }

    private function formatPaymentItem(ProjectPayment $payment): array
    {
        return [
            'id' => $payment->id,
            'type' => 'project_payment',
            'type_label' => 'Thanh toán DA',
            'title' => 'Đợt ' . ($payment->payment_number ?? $payment->id),
            'subtitle' => ($payment->project->code ?? '') . ' - ' . ($payment->project->name ?? 'Dự án'),
            'amount' => (float) $payment->amount,
            'status' => $payment->status,
            'status_label' => match($payment->status) {
                'customer_pending_approval' => 'Chờ KH duyệt',
                'customer_approved' => 'KH đã duyệt — Chờ trả tiền',
                'customer_paid' => 'Chờ KT xác nhận',
                'pending_management_revert' => 'Chờ BĐH duyệt hiệu chỉnh',
                'confirmed', 'paid' => 'Đã xác nhận',
                default => $payment->status
            },
            'created_by' => 'Hệ thống',
            'created_at' => optional($payment->updated_at)->format('d/m/Y H:i') ?? '',
            'project_id' => $payment->project_id,
            'attachments' => $this->formatAttachments($payment->attachments),
            'attachments_count' => $payment->attachments->count(),
        ];
    }

    private function formatMaterialBillItem($bill): array
    {
        $projectSubtitle = $bill->project 
            ? (($bill->project->code ? $bill->project->code . ' - ' : '') . ($bill->project->name ?? 'Dự án'))
            : 'Kho vật tư công ty';

        return [
            'id' => $bill->id,
            'type' => 'material_bill',
            'type_label' => 'Phiếu vật tư',
            'title' => $bill->bill_number ?? "Phiếu #{$bill->id}",
            'subtitle' => $projectSubtitle,
            'amount' => (float) $bill->total_amount,
            'status' => $bill->status,
            'status_label' => match($bill->status) {
                'pending_management' => 'Chờ BĐH duyệt',
                'pending_management_revert' => 'Chờ BĐH duyệt hiệu chỉnh',
                'pending_accountant' => 'Chờ KT xác nhận',
                default => $bill->status
            },
            'created_by' => $bill->creator->name ?? 'N/A',
            'created_at' => optional($bill->created_at)->format('d/m/Y H:i') ?? '',
            'project_id' => $bill->project_id,
            'supplier_name' => $bill->supplier->name ?? 'Mua nhỏ lẻ',
            'notes' => $bill->notes ?? '',
            'items' => ($bill->items ?? collect([]))->map(fn($item) => [
                'id' => $item->id,
                'material_name' => $item->material->name ?? 'Vật tư',
                'material_code' => $item->material->code ?? '',
                'unit' => $item->material->unit ?? '',
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'total_amount' => (float) ($item->quantity * $item->unit_price),
            ])->values()->all(),
            'attachments' => ($bill->attachments ?? collect([]))->map(fn($a) => [
                'id' => $a->id,
                'name' => $a->file_name,
                'url' => $a->file_url,
                'size' => $a->file_size_formatted,
                'mime_type' => $a->mime_type,
                'is_image' => $a->mime_type && str_starts_with($a->mime_type, 'image/'),
            ]),
            'attachments_count' => ($bill->attachments ?? collect([]))->count(),
        ];
    }

    private function formatSubAcceptanceItem(SubcontractorAcceptance $sa): array
    {
        return [
            'id' => $sa->id,
            'type' => 'sub_acceptance',
            'type_label' => 'NT NTP',
            'title' => $sa->name ?? 'Nghiệm thu NTP',
            'subtitle' => ($sa->project->code ?? '') . ' - ' . ($sa->project->name ?? 'Dự án'),
            'amount' => 0,
            'status' => $sa->status,
            'status_label' => 'Chờ duyệt',
            'created_by' => $sa->creator->name ?? 'N/A',
            'created_at' => optional($sa->created_at)->format('d/m/Y H:i') ?? '',
            'project_id' => $sa->project_id,
            'attachments' => $sa->attachments->map(fn($a) => [
                'id' => $a->id,
                'name' => $a->file_name,
                'url' => $a->file_url,
                'size' => $a->file_size_formatted,
                'mime_type' => $a->mime_type,
                'is_image' => $a->mime_type && str_starts_with($a->mime_type, 'image/'),
            ]),
            'attachments_count' => $sa->attachments->count(),
        ];
    }

    private function formatSupplierAcceptanceItem(SupplierAcceptance $sa): array
    {
        return [
            'id' => $sa->id,
            'type' => 'supplier_acceptance',
            'type_label' => 'NT NCC',
            'title' => $sa->name ?? 'Nghiệm thu NCC',
            'subtitle' => ($sa->project->code ?? '') . ' - ' . ($sa->project->name ?? 'Dự án'),
            'amount' => 0,
            'status' => $sa->status,
            'status_label' => 'Chờ duyệt',
            'created_by' => $sa->creator->name ?? 'N/A',
            'created_at' => optional($sa->created_at)->format('d/m/Y H:i') ?? '',
            'project_id' => $sa->project_id,
            'attachments' => $sa->attachments->map(fn($a) => [
                'id' => $a->id,
                'name' => $a->file_name,
                'url' => $a->file_url,
                'size' => $a->file_size_formatted,
                'mime_type' => $a->mime_type,
                'is_image' => $a->mime_type && str_starts_with($a->mime_type, 'image/'),
            ]),
            'attachments_count' => $sa->attachments->count(),
        ];
    }

    private function formatConstructionLogItem(ConstructionLog $log): array
    {
        return [
            'id' => $log->id,
            'type' => 'construction_log',
            'type_label' => 'Nhật ký CT',
            'title' => 'Nhật ký ' . optional($log->log_date)->format('d/m/Y'),
            'subtitle' => ($log->project->code ?? '') . ' - ' . ($log->project->name ?? 'Dự án'),
            'status' => $log->approval_status,
            'status_label' => 'Chờ duyệt',
            'created_by' => $log->creator->name ?? 'N/A',
            'created_at' => optional($log->created_at)->format('d/m/Y H:i') ?? '',
            'project_id' => $log->project_id,
            'attachments' => $log->attachments->map(fn($a) => [
                'id' => $a->id,
                'name' => $a->file_name,
                'url' => $a->file_url,
                'size' => $a->file_size_formatted,
                'mime_type' => $a->mime_type,
                'is_image' => $a->mime_type && str_starts_with($a->mime_type, 'image/'),
            ]),
            'attachments_count' => $log->attachments->count(),
        ];
    }

    private function formatScheduleAdjustmentItem(ScheduleAdjustment $adj): array
    {
        return [
            'id' => $adj->id,
            'type' => 'schedule_adjustment',
            'type_label' => 'Điều chỉnh TĐ',
            'title' => ($adj->task?->name ?? 'Điều chỉnh') . ($adj->delay_days ? " (+{$adj->delay_days} ngày)" : ''),
            'subtitle' => ($adj->project->code ?? '') . ' - ' . ($adj->project->name ?? 'Dự án'),
            'status' => $adj->status,
            'status_label' => 'Chờ duyệt',
            'created_by' => $adj->creator->name ?? 'N/A',
            'created_at' => optional($adj->created_at)->format('d/m/Y H:i') ?? '',
            'project_id' => $adj->project_id,
            'attachments' => $adj->attachments->map(fn($a) => [
                'id' => $a->id,
                'name' => $a->file_name,
                'url' => $a->file_url,
                'size' => $a->file_size_formatted,
                'mime_type' => $a->mime_type,
                'is_image' => $a->mime_type && str_starts_with($a->mime_type, 'image/'),
            ]),
            'attachments_count' => $adj->attachments->count(),
        ];
    }

    private function formatDefectItem(Defect $defect): array
    {
        $beforeImages = $defect->attachments
            ->filter(fn($a) => (in_array($a->type, ['before']) || in_array($a->description, ['before']) || (empty($a->type) && empty($a->description))) && $a->mime_type && str_starts_with($a->mime_type, 'image/'))
            ->values();
        $afterImages = $defect->attachments
            ->filter(fn($a) => ($a->type === 'after' || $a->description === 'after') && $a->mime_type && str_starts_with($a->mime_type, 'image/'))
            ->values();

        return [
            'id' => $defect->id,
            'type' => 'defect',
            'type_label' => 'Lỗi nghiệm thu',
            'title' => Str::limit($defect->description, 80),
            'subtitle' => ($defect->project->code ?? '') . ' - ' . ($defect->project->name ?? 'Dự án'),
            'status' => $defect->status,
            'status_label' => 'Chờ xác nhận fix',
            'created_by' => $defect->fixer->name ?? 'N/A',
            'created_at' => optional($defect->fixed_at ?? $defect->created_at)->format('d/m/Y H:i') ?? '',
            'description' => $defect->description,
            'severity' => $defect->severity,
            'project_id' => $defect->project_id,
            'before_images' => $beforeImages->map(fn($a) => [
                'id' => $a->id,
                'name' => $a->file_name,
                'url' => $a->file_url,
                'mime_type' => $a->mime_type,
            ]),
            'after_images' => $afterImages->map(fn($a) => [
                'id' => $a->id,
                'name' => $a->file_name,
                'url' => $a->file_url,
                'mime_type' => $a->mime_type,
            ]),
            'attachments' => $defect->attachments->map(fn($a) => [
                'id' => $a->id,
                'name' => $a->file_name,
                'url' => $a->file_url,
                'size' => $a->file_size_formatted,
                'type' => $a->type,
                'description' => $a->description,
                'mime_type' => $a->mime_type,
                'is_image' => $a->mime_type && str_starts_with($a->mime_type, 'image/'),
            ]),
            'attachments_count' => $defect->attachments->count(),
        ];
    }

    private function formatBudget($budget): array
    {
        return [
            'id' => $budget->id,
            'type' => 'budget',
            'type_label' => 'Ngân sách DA',
            'title' => $budget->name ?? "Ngân sách mới",
            'subtitle' => ($budget->project->code ?? '') . ' - ' . ($budget->project->name ?? 'Dự án'),
            'amount' => (float) $budget->total_budget,
            'status' => $budget->status,
            'status_label' => 'Chờ duyệt',
            'created_by' => $budget->creator->name ?? 'N/A',
            'created_at' => optional($budget->created_at)->format('d/m/Y H:i') ?? '',
            'project_id' => $budget->project_id,
            'next_action' => $budget->next_action,
            'approval_status_info' => $budget->approval_status_info,
            'attachments' => $budget->attachments->map(fn($a) => [
                'id' => $a->id,
                'name' => $a->file_name,
                'url' => $a->file_url,
                'size' => $a->file_size_formatted,
                'mime_type' => $a->mime_type,
                'is_image' => $a->mime_type && str_starts_with($a->mime_type, 'image/'),
            ]),
            'attachments_count' => $budget->attachments->count(),
        ];
    }

    private function formatEquipmentRentalItem(EquipmentRental $rental): array
    {
        return [
            'id' => $rental->id,
            'type' => 'equipment_rental',
            'type_label' => 'Thuê thiết bị',
            'title' => $rental->equipment_name ?? "Thuê thiết bị",
            'subtitle' => ($rental->project->code ?? '') . ' - ' . ($rental->project->name ?? 'Dự án'),
            'amount' => (float) $rental->total_cost,
            'status' => $rental->status,
            'status_label' => $rental::STATUS_LABELS[$rental->status] ?? $rental->status,
            'created_by' => $rental->creator->name ?? 'N/A',
            'created_at' => optional($rental->created_at)->format('d/m/Y H:i') ?? '',
            'description' => $rental->notes,
            'project_id' => $rental->project_id,
            'attachments' => $rental->attachments->map(fn($a) => [
                'id' => $a->id,
                'name' => $a->file_name,
                'url' => $a->file_url,
                'size' => $a->file_size_formatted,
                'mime_type' => $a->mime_type,
                'is_image' => $a->mime_type && str_starts_with($a->mime_type, 'image/'),
            ]),
            'attachments_count' => $rental->attachments->count(),
        ];
    }

    private function formatEquipmentPurchaseItem(\App\Models\EquipmentPurchase $purchase): array
    {
        if (!$purchase->relationLoaded('items')) {
            $purchase->load('items');
        }
        if (!$purchase->relationLoaded('project')) {
            $purchase->load('project');
        }

        $itemNames = $purchase->items->map(fn($item) => "{$item->name} ({$item->quantity} " . ($item->unit ?: 'cái') . ")")->implode(', ');
        if (empty($itemNames)) {
            $itemNames = 'Mua thiết bị mới';
        }
        if (mb_strlen($itemNames) > 120) {
            $itemNames = mb_substr($itemNames, 0, 117) . '...';
        }

        return [
            'id' => $purchase->id,
            'type' => 'equipment_purchase',
            'type_label' => 'Mua thiết bị',
            'title' => 'Mua TB mới: ' . $itemNames,
            'subtitle' => $purchase->project_id 
                ? (($purchase->project->code ?? '') . ' - ' . ($purchase->project->name ?? 'Dự án'))
                : 'Kho thiết bị công ty',
            'amount' => (float) $purchase->total_amount,
            'status' => $purchase->status,
            'status_label' => $purchase::STATUS_LABELS[$purchase->status] ?? $purchase->status,
            'created_by' => $purchase->creator->name ?? 'N/A',
            'created_at' => optional($purchase->created_at)->format('d/m/Y H:i') ?? '',
            'description' => $purchase->notes,
            'project_id' => $purchase->project_id,
            'attachments' => $purchase->attachments->map(fn($a) => [
                'id' => $a->id,
                'name' => $a->file_name,
                'url' => $a->file_url,
                'size' => $a->file_size_formatted,
                'mime_type' => $a->mime_type,
                'is_image' => $a->mime_type && str_starts_with($a->mime_type, 'image/'),
            ]),
            'attachments_count' => $purchase->attachments->count(),
        ];
    }

    private function formatEquipmentInventoryItem(\App\Models\Equipment $equipment): array
    {
        $totalAmount = ($equipment->purchase_price ?: 0) * ($equipment->quantity ?: 1);
        return [
            'id' => $equipment->id,
            'type' => 'equipment_inventory',
            'type_label' => 'Kho thiết bị',
            'title' => $equipment->name,
            'subtitle' => ($equipment->code ? "#{$equipment->code} — " : '') . 'SL: ' . ($equipment->quantity ?: 1),
            'amount' => (float) $totalAmount,
            'status' => $equipment->status,
            'status_label' => $this->getStatusLabel($equipment->status),
            'created_by' => $equipment->creator->name ?? 'N/A',
            'created_at' => optional($equipment->created_at)->format('d/m/Y H:i') ?? '',
            'description' => $equipment->notes,
            'project_id' => $equipment->project_id,
            'attachments' => $equipment->attachments->map(fn($a) => [
                'id' => $a->id,
                'name' => $a->file_name,
                'url' => $a->file_url,
                'size' => $a->file_size_formatted,
                'mime_type' => $a->mime_type,
                'is_image' => $a->mime_type && str_starts_with($a->mime_type, 'image/'),
            ]),
            'attachments_count' => $equipment->attachments->count(),
        ];
    }

    private function formatAssetUsageItem(AssetUsage $usage): array
    {
        return [
            'id' => $usage->id,
            'type' => 'asset_usage',
            'type_label' => 'Sử dụng T.bị',
            'title' => ($usage->asset->name ?? "Thiết bị") . " (x{$usage->quantity})",
            'subtitle' => ($usage->project->code ?? '') . ' - ' . ($usage->project->name ?? 'Dự án'),
            'amount' => 0,
            'status' => $usage->status,
            'status_label' => $usage::STATUS_LABELS[$usage->status] ?? $usage->status,
            'created_by' => $usage->creator->name ?? 'N/A',
            'created_at' => optional($usage->created_at)->format('d/m/Y H:i') ?? '',
            'description' => $usage->notes,
            'project_id' => $usage->project_id,
            'attachments' => $usage->attachments->map(fn($a) => [
                'id' => $a->id,
                'name' => $a->file_name,
                'url' => $a->file_url,
                'size' => $a->file_size_formatted,
                'mime_type' => $a->mime_type,
                'is_image' => $a->mime_type && str_starts_with($a->mime_type, 'image/'),
            ]),
            'attachments_count' => $usage->attachments->count(),
        ];
    }

    private function formatMaintenanceItem(\App\Models\ProjectMaintenance $m): array
    {
        return [
            'id' => $m->id,
            'type' => 'maintenance',
            'type_label' => 'Bảo trì',
            'title' => 'Phiếu bảo trì định kỳ',
            'subtitle' => ($m->project->code ?? '') . ' - ' . ($m->project->name ?? 'Dự án'),
            'amount' => 0,
            'status' => $m->status,
            'status_label' => $this->getStatusLabel($m->status),
            'created_by' => $m->creator->name ?? 'N/A',
            'created_by_email' => $m->creator->email ?? '',
            'created_at' => optional($m->created_at)->format('d/m/Y H:i') ?? '',
            'description' => $m->notes,
            'project_id' => $m->project_id,
            'maintenance_date' => optional($m->maintenance_date)->format('d/m/Y'),
            'next_maintenance_date' => optional($m->next_maintenance_date)->format('d/m/Y'),
            'attachments' => $this->formatAttachments($m->attachments),
            'attachments_count' => $m->attachments->count(),
        ];
    }

    private function formatWarrantyItem(\App\Models\ProjectWarranty $w): array
    {
        return [
            'id' => $w->id,
            'type' => 'warranty',
            'type_label' => 'Bảo hành',
            'title' => 'Phiếu bảo hành/Bàn giao',
            'subtitle' => ($w->project->code ?? '') . ' - ' . ($w->project->name ?? 'Dự án'),
            'amount' => 0,
            'status' => $w->status,
            'status_label' => $this->getStatusLabel($w->status),
            'created_by' => $w->creator->name ?? 'N/A',
            'created_by_email' => $w->creator->email ?? '',
            'created_at' => optional($w->created_at)->format('d/m/Y H:i') ?? '',
            'description' => $w->warranty_content,
            'project_id' => $w->project_id,
            'handover_date' => optional($w->handover_date)->format('d/m/Y'),
            'attachments' => $this->formatAttachments($w->attachments),
            'attachments_count' => $w->attachments->count(),
        ];
    }

    private function formatAttendanceItem(Attendance $att): array
    {
        $statusLabels = [
            'present' => 'Có mặt', 'absent' => 'Vắng mặt', 'leave' => 'Nghỉ phép',
            'late' => 'Đi muộn', 'early_leave' => 'Về sớm', 'holiday' => 'Nghỉ lễ',
        ];
        $hours = $att->hours_worked ? number_format((float)$att->hours_worked, 1) . 'h' : '';
        $ot = $att->overtime_hours && $att->overtime_hours > 0 ? " + OT {$att->overtime_hours}h" : '';
        return [
            'id'              => $att->id,
            'type'            => 'attendance',
            'type_label'      => 'Chấm công',
            'title'           => ($att->user->name ?? "NV #{$att->user_id}") . ' — ' . optional($att->work_date)->format('d/m/Y'),
            'subtitle'        => ($att->project?->code ?? 'N/A') . ' - ' . ($att->project?->name ?? 'Không có dự án'),
            'amount'          => 0,
            'status'          => $att->workflow_status,
            'status_label'    => 'Chờ duyệt',
            'created_by'      => $att->user->name ?? 'N/A',
            'created_by_email'=> $att->user->email ?? '',
            'created_at'      => optional($att->work_date)->format('d/m/Y') ?? '',
            'description'     => ($statusLabels[$att->status] ?? $att->status) . ($hours ? " · $hours" : '') . $ot,
            'project_id'      => $att->project_id,
            'attachments'     => [],
            'attachments_count' => 0,
        ];
    }

    // =========================================================================
    // ATTENDANCE APPROVAL (from Approval Center)
    // =========================================================================

    public function approveAttendance(Request $request, $id)
    {
        $attendance = Attendance::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::ATTENDANCE_APPROVE);

        $this->attendanceService->approve($attendance, $user);
        return back()->with('success', 'Đã duyệt chấm công thành công.');
    }

    public function rejectAttendance(Request $request, $id)
    {
        $attendance = Attendance::findOrFail($id);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::ATTENDANCE_APPROVE);

        $reason = $request->validate(['reason' => 'required|string|max:500'])['reason'];
        $this->attendanceService->reject($attendance, $user, $reason);
        return back()->with('success', 'Đã từ chối phiếu chấm công.');
    }

    private function formatRecentActivity(array $recent): \Illuminate\Support\Collection
    {
        $approvals = $recent['approvals'] ?? collect([]);
        
        return $approvals->map(function ($approval) {
            $model = $approval->approvable;
            if (!$model) {
                return null;
            }
            
            $formatted = null;
            $class = get_class($model);
            
            switch ($class) {
                case \App\Models\Cost::class:
                    $formatted = $this->formatItem($model);
                    break;
                case \App\Models\ChangeRequest::class:
                    $formatted = $this->formatChangeRequestItem($model);
                    break;
                case \App\Models\AdditionalCost::class:
                    $formatted = $this->formatAdditionalCostItem($model);
                    break;
                case \App\Models\SubcontractorPayment::class:
                    $formatted = $this->formatSubPaymentItem($model);
                    break;
                case \App\Models\Acceptance::class:
                    $formatted = $this->formatAcceptanceItem($model, 'Nghiệm thu', 'customer');
                    break;
                case \App\Models\ProjectBudget::class:
                    $formatted = $this->formatBudget($model);
                    break;
                case \App\Models\EquipmentRental::class:
                    $formatted = $this->formatEquipmentRentalItem($model);
                    break;
                case \App\Models\AssetUsage::class:
                    $formatted = $this->formatAssetUsageItem($model);
                    break;
                case \App\Models\Contract::class:
                    $formatted = $this->formatContractItem($model);
                    break;
                case \App\Models\ProjectPayment::class:
                    $formatted = $this->formatPaymentItem($model);
                    break;
                case \App\Models\MaterialBill::class:
                    $formatted = $this->formatMaterialBillItem($model);
                    break;
                case \App\Models\SubcontractorAcceptance::class:
                    $formatted = $this->formatSubAcceptanceItem($model);
                    break;
                case \App\Models\SupplierAcceptance::class:
                    $formatted = $this->formatSupplierAcceptanceItem($model);
                    break;
                case \App\Models\ScheduleAdjustment::class:
                    $formatted = $this->formatScheduleAdjustmentItem($model);
                    break;
                case \App\Models\Defect::class:
                    $formatted = $this->formatDefectItem($model);
                    break;
                case \App\Models\Attendance::class:
                    $formatted = $this->formatAttendanceItem($model);
                    break;
                case \App\Models\ProjectMaintenance::class:
                    $formatted = $this->formatMaintenanceItem($model);
                    break;
                case \App\Models\ProjectWarranty::class:
                    $formatted = $this->formatWarrantyItem($model);
                    break;
                case \App\Models\EquipmentPurchase::class:
                    $formatted = $this->formatEquipmentPurchaseItem($model);
                    break;
                case \App\Models\Equipment::class:
                    $formatted = $this->formatEquipmentInventoryItem($model);
                    break;
                case \App\Models\Payroll::class:
                    $formatted = $this->formatPayrollItem($model);
                    break;
                case \App\Models\MaterialTransaction::class:
                    $formatted = $this->formatWarehouseExportItem($model);
                    break;
            }
            
            if ($formatted) {
                $formatted['status'] = $approval->status;
                $formatted['status_label'] = $this->getStatusLabel($approval->status);

                // Determine the most accurate approval timestamp
                $approvedTime = $model->accountant_approved_at
                    ?? $model->confirmed_at
                    ?? $model->management_approved_at
                    ?? $model->customer_approved_at
                    ?? $model->supervisor_approved_at
                    ?? $model->approved_at
                    ?? $model->paid_at
                    ?? $model->verified_at
                    ?? $approval->updated_at
                    ?? $model->updated_at;

                $carbon = $approvedTime ? \Carbon\Carbon::parse($approvedTime) : null;
                $formatted['approved_at'] = $carbon ? $carbon->format('d/m/Y H:i') : ($formatted['created_at'] ?? '');
                $formatted['approved_timestamp'] = $carbon ? $carbon->timestamp : 0;
            }
            
            return $formatted;
        })->filter()->sortByDesc('approved_timestamp')->values();
    }

    private function getStatusLabel(string $status): string
    {
        $labels = [
            'draft' => 'Nháp', 'submitted' => 'Đã gửi duyệt',
            'pending' => 'Chờ duyệt', 'supervisor_approved' => 'GS đã duyệt', 'project_manager_approved' => 'QLDA đã duyệt',
            'customer_approved' => 'KH đã duyệt', 'owner_approved' => 'CĐT đã duyệt', 'design_approved' => 'TK đã duyệt',
            'internal_approved' => 'Nội bộ đã duyệt', 'pending_management_approval' => 'Chờ BĐH duyệt',
            'pending_management_revert' => 'Chờ BĐH duyệt hiệu chỉnh',
            'pending_accountant_approval' => 'Chờ KT xác nhận', 'pending_accountant' => 'Chờ KT xác nhận',
            'pending_accountant_confirmation' => 'Chờ KT xác nhận',
            'pending_customer_approval' => 'Chờ duyệt', 'customer_pending_approval' => 'Chờ duyệt',
            'available' => 'Đã hoàn thành', 'completed' => 'Đã hoàn thành',
            'approved' => 'Đã duyệt', 'active' => 'Đang áp dụng',
            'archived' => 'Đã lưu trữ', 'paid' => 'Đã thanh toán', 'rejected' => 'Chưa đạt',
            'open' => 'Mới', 'in_progress' => 'Đang sửa lỗi', 'fixed' => 'Đã sửa — Chờ xác nhận', 'verified' => 'Đã xác nhận',
            'pending_customer' => 'Chờ duyệt',
        ];
        return $labels[$status] ?? $status;
    }

    private function formatPayrollItem(Payroll $payroll): array
    {
        $monthStr = $payroll->period_start ? $payroll->period_start->format('m/Y') : '';
        $empName = $payroll->user ? $payroll->user->name : 'Nhân viên';
        return [
            'id' => $payroll->id,
            'type' => 'payroll',
            'type_label' => 'Phiếu lương',
            'title' => "Phiếu lương - {$empName}",
            'subtitle' => "Tháng {$monthStr}" . ($payroll->project ? ' - ' . $payroll->project->name : ''),
            'amount' => (float) $payroll->net_salary,
            'status' => $payroll->status,
            'status_label' => match($payroll->status) {
                'pending_management' => 'Chờ BĐH duyệt',
                'pending_management_revert' => 'Chờ BĐH duyệt hiệu chỉnh',
                'pending_accountant' => 'Chờ KT xác nhận',
                'approved' => 'Đã duyệt',
                'rejected' => 'Bị từ chối',
                default => $payroll->status
            },
            'created_by' => 'Nhân sự',
            'created_at' => optional($payroll->created_at)->format('d/m/Y H:i') ?? '',
            'project_id' => $payroll->project_id,
            'attachments' => $this->formatAttachments($payroll->attachments),
            'attachments_count' => $payroll->attachments->count(),
            'metadata' => [
                'base_salary' => $payroll->base_salary,
                'bonus_amount' => $payroll->bonus_amount,
                'allowance_amount' => $payroll->allowance_amount,
                'deductions' => $payroll->deductions,
                'net_salary' => $payroll->net_salary,
            ]
        ];
    }

    private function formatAttachments($attachments): \Illuminate\Support\Collection
    {
        return $attachments->map(fn($a) => [
            'id' => $a->id, 'name' => $a->file_name, 'url' => $a->file_url, 'size' => $a->file_size_formatted,
            'mime_type' => $a->mime_type, 'is_image' => $a->mime_type && str_starts_with($a->mime_type, 'image/'),
        ]);
    }

    /**
     * Xuất Excel tổng hợp các bill kế toán hoặc admin tổng đã duyệt
     */
    public function exportApprovedBills(Request $request)
    {
        $user = Auth::guard('admin')->user();
        $canExport = $user->isSuperAdmin() 
            || $this->crmCan($user, Permissions::COST_APPROVE_MANAGEMENT) 
            || $this->crmCan($user, Permissions::COST_APPROVE_ACCOUNTANT) 
            || $this->crmCan($user, Permissions::PAYMENT_CONFIRM)
            || $this->crmCan($user, Permissions::COMPANY_COST_VIEW);

        if (!$canExport) {
            abort(403, 'Bạn không có quyền xuất dữ liệu này.');
        }

        $startDate = $request->get('start_date');
        $endDate = $request->get('end_date');
        $role = $request->get('role', 'all');

        $bills = $this->collectApprovedBills($startDate, $endDate, $role);
        $fileName = 'Danh_sach_bill_da_duyet_' . now()->format('Ymd_His') . '.xlsx';

        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Exports\ApprovedBillsExport($bills),
            $fileName
        );
    }

    private function collectApprovedBills(?string $startDate, ?string $endDate, string $role): array
    {
        $bills = [];

        // 1. Chi phí dự án & Chi phí công ty (Cost model - loại trừ chi phí đồng bộ từ phiếu vật tư / thầu phụ để tránh trùng)
        $costQuery = Cost::with([
            'project:id,name,code', 'creator:id,name', 'costGroup:id,name',
            'supplier:id,name', 'managementApprover:id,name', 'accountantApprover:id,name'
        ])->whereNull('material_bill_id')
          ->whereNull('subcontractor_payment_id');

        if ($role === 'management') {
            $costQuery->whereNotNull('management_approved_at');
        } elseif ($role === 'accountant') {
            $costQuery->whereNotNull('accountant_approved_at');
        } else {
            $costQuery->where(fn($q) => $q->whereNotNull('management_approved_at')->orWhereNotNull('accountant_approved_at')->orWhere('status', 'approved'));
        }

        if ($startDate) $costQuery->whereDate('cost_date', '>=', $startDate);
        if ($endDate) $costQuery->whereDate('cost_date', '<=', $endDate);

        foreach ($costQuery->orderByDesc('cost_date')->get() as $c) {
            $mgmt = $c->managementApprover ? ($c->managementApprover->name . ($c->management_approved_at ? ' (' . $c->management_approved_at->format('d/m/Y') . ')' : '')) : '—';
            $acc = $c->accountantApprover ? ($c->accountantApprover->name . ($c->accountant_approved_at ? ' (' . $c->accountant_approved_at->format('d/m/Y') . ')' : '')) : '—';
            $pName = $c->project ? ('[' . ($c->project->code ?: 'DA' . $c->project->id) . '] ' . $c->project->name) : 'Chi phí công ty';

            $bills[] = [
                'code' => 'COST-' . $c->id, 'name' => $c->name,
                'type_label' => $c->project_id ? 'Chi phí dự án' : 'Chi phí công ty',
                'project_name' => $pName, 'category_label' => $c->costGroup?->name ?? ($c->expense_category ? strtoupper($c->expense_category) : 'Chi phí'),
                'partner_name' => $c->supplier?->name ?? '—', 'amount' => (float) $c->amount,
                'date' => $c->cost_date ? $c->cost_date->format('d/m/Y') : $c->created_at->format('d/m/Y'),
                'creator_name' => $c->creator?->name ?? '—', 'management_approver' => $mgmt, 'accountant_approver' => $acc,
                'status_label' => $c->status === 'approved' ? 'Đã duyệt' : ($c->accountant_approved_at ? 'KT đã duyệt' : 'BĐH đã duyệt'),
                'description' => $c->description ?? '—',
            ];
        }

        return $this->collectOtherApprovedBills($bills, $startDate, $endDate, $role);
    }

    private function collectOtherApprovedBills(array $bills, ?string $startDate, ?string $endDate, string $role): array
    {
        // 2. Phiếu mua vật tư (MaterialBill)
        $mbQuery = MaterialBill::with(['project:id,name,code', 'creator:id,name', 'costGroup:id,name', 'supplier:id,name', 'managementApprover:id,name', 'accountantApprover:id,name']);
        if ($role === 'management') $mbQuery->whereNotNull('management_approved_at');
        elseif ($role === 'accountant') $mbQuery->whereNotNull('accountant_approved_at');
        else $mbQuery->where(fn($q) => $q->whereNotNull('management_approved_at')->orWhereNotNull('accountant_approved_at')->orWhere('status', 'approved'));
        if ($startDate) $mbQuery->whereDate('bill_date', '>=', $startDate);
        if ($endDate) $mbQuery->whereDate('bill_date', '<=', $endDate);

        foreach ($mbQuery->orderByDesc('bill_date')->get() as $mb) {
            $mgmt = $mb->managementApprover ? ($mb->managementApprover->name . ($mb->management_approved_at ? ' (' . $mb->management_approved_at->format('d/m/Y') . ')' : '')) : '—';
            $acc = $mb->accountantApprover ? ($mb->accountantApprover->name . ($mb->accountant_approved_at ? ' (' . $mb->accountant_approved_at->format('d/m/Y') . ')' : '')) : '—';
            $pName = $mb->project ? ('[' . ($mb->project->code ?: 'DA' . $mb->project->id) . '] ' . $mb->project->name) : '—';
            $bills[] = [
                'code' => $mb->bill_number ?: ('BILL-' . $mb->id), 'name' => 'Mua vật tư ' . ($mb->bill_number ?: ''),
                'type_label' => 'Mua vật tư', 'project_name' => $pName, 'category_label' => $mb->costGroup?->name ?? 'Vật tư',
                'partner_name' => $mb->supplier?->name ?? '—', 'amount' => (float) $mb->total_amount,
                'date' => $mb->bill_date ? $mb->bill_date->format('d/m/Y') : $mb->created_at->format('d/m/Y'),
                'creator_name' => $mb->creator?->name ?? '—', 'management_approver' => $mgmt, 'accountant_approver' => $acc,
                'status_label' => $mb->status === 'approved' ? 'Đã duyệt' : ($mb->accountant_approved_at ? 'KT đã duyệt' : 'BĐH đã duyệt'),
                'description' => $mb->notes ?? '—',
            ];
        }

        // 3. Thanh toán thầu phụ (SubcontractorPayment)
        $spQuery = SubcontractorPayment::with(['project:id,name,code', 'creator:id,name', 'approver:id,name', 'payer:id,name', 'subcontractor:id,name']);
        if ($role === 'management') $spQuery->whereNotNull('approved_at');
        elseif ($role === 'accountant') $spQuery->whereNotNull('paid_at');
        else $spQuery->where(fn($q) => $q->whereNotNull('approved_at')->orWhereNotNull('paid_at')->orWhereIn('status', ['approved', 'confirmed', 'paid']));
        if ($startDate) $spQuery->whereDate('payment_date', '>=', $startDate);
        if ($endDate) $spQuery->whereDate('payment_date', '<=', $endDate);

        foreach ($spQuery->orderByDesc('payment_date')->get() as $sp) {
            $mgmt = $sp->approver ? ($sp->approver->name . ($sp->approved_at ? ' (' . $sp->approved_at->format('d/m/Y') . ')' : '')) : '—';
            $acc = $sp->payer ? ($sp->payer->name . ($sp->paid_at ? ' (' . $sp->paid_at->format('d/m/Y') . ')' : '')) : '—';
            $pName = $sp->project ? ('[' . ($sp->project->code ?: 'DA' . $sp->project->id) . '] ' . $sp->project->name) : '—';
            $bills[] = [
                'code' => $sp->payment_number ?: ('SUB-' . $sp->id), 'name' => 'Thanh toán NTP đợt ' . ($sp->payment_stage ?: '1'),
                'type_label' => 'Thầu phụ', 'project_name' => $pName, 'category_label' => 'Chi phí thầu phụ',
                'partner_name' => $sp->subcontractor?->name ?? '—', 'amount' => (float) $sp->amount,
                'date' => $sp->payment_date ? \Carbon\Carbon::parse($sp->payment_date)->format('d/m/Y') : $sp->created_at->format('d/m/Y'),
                'creator_name' => $sp->creator?->name ?? '—', 'management_approver' => $mgmt, 'accountant_approver' => $acc,
                'status_label' => in_array($sp->status, ['confirmed', 'paid', 'approved']) ? 'Đã chi trả' : 'BĐH đã duyệt',
                'description' => $sp->description ?? '—',
            ];
        }

        // Sắp xếp toàn bộ chứng từ theo ngày giảm dần (chuyển dd/mm/yyyy về yyyy-mm-dd để so sánh)
        usort($bills, function (array $a, array $b): int {
            $dateA = implode('-', array_reverse(explode('/', $a['date'] ?? '')));
            $dateB = implode('-', array_reverse(explode('/', $b['date'] ?? '')));
            return strcmp($dateB, $dateA);
        });

        return $bills;
    }
}
