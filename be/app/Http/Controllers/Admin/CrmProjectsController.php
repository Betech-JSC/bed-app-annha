<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\User;
use App\Models\Cost;
use App\Models\Contract;
use App\Models\ProjectPayment;
use App\Models\ProjectPersonnel;
use App\Models\Subcontractor;
use App\Models\SubcontractorPayment;
use App\Models\GlobalSubcontractor;
use App\Models\ConstructionLog;
use App\Models\ProjectComment;
use App\Models\Defect;
use App\Models\ChangeRequest;
use App\Models\ProjectBudget;
use App\Models\BudgetItem;
use App\Models\Invoice;
use App\Models\ProjectRisk;
use App\Models\AdditionalCost;
use App\Models\AcceptanceStage;
use App\Models\AcceptanceItem;
use App\Models\AcceptanceTemplate;
use App\Models\Attachment;
use App\Models\SubcontractorItem;
use App\Models\MaterialBill;
use App\Models\MaterialBillItem;
use App\Models\MaterialQuota;
use App\Models\ProjectWarranty;
use App\Models\ProjectMaintenance;
use App\Constants\Permissions;
use App\Services\AuthorizationService;
use App\Services\MaterialBillService;
use App\Services\AcceptanceService;
use App\Services\FinancialService;
use App\Services\EquipmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class CrmProjectsController extends Controller
{
    use CrmAuthorization;

    protected $authService;
    protected $materialBillService;
    protected $acceptanceService;
    protected $financialService;
    protected $equipmentService;
    protected $logService;
    protected $budgetService;
    protected $attendanceService;
    protected $productivityService;
    protected $attachmentService;
    protected $warrantyService;
    protected $defectService;
    protected $changeRequestService;
    protected $riskService;
    protected $personnelService;
    protected $taskService;
    protected $reportingService;
    protected $contractService;
    protected $subcontractorService;
    protected \App\Services\CashflowAnalyticsService $cashflowAnalyticsService;

    public function __construct(
        AuthorizationService $authService,
        MaterialBillService $materialBillService,
        AcceptanceService $acceptanceService,
        FinancialService $financialService,
        EquipmentService $equipmentService,
        \App\Services\ConstructionLogService $logService,
        \App\Services\ProjectBudgetService $budgetService,
        \App\Services\AttendanceService $attendanceService,
        \App\Services\LaborProductivityService $productivityService,
        \App\Services\AttachmentService $attachmentService,
        \App\Services\ProjectWarrantyService $warrantyService,
        \App\Services\DefectService $defectService,
        \App\Services\ChangeRequestService $changeRequestService,
        \App\Services\ProjectRiskService $riskService,
        \App\Services\ProjectPersonnelService $personnelService,
        \App\Services\ProjectTaskService $taskService,
        \App\Services\ProjectReportingService $reportingService,
        \App\Services\ContractService $contractService,
        \App\Services\SubcontractorService $subcontractorService,
        ?\App\Services\CashflowAnalyticsService $cashflowAnalyticsService = null
    ) {
        $this->authService = $authService;
        $this->materialBillService = $materialBillService;
        $this->acceptanceService = $acceptanceService;
        $this->financialService = $financialService;
        $this->equipmentService = $equipmentService;
        $this->logService = $logService;
        $this->budgetService = $budgetService;
        $this->attendanceService = $attendanceService;
        $this->productivityService = $productivityService;
        $this->attachmentService = $attachmentService;
        $this->warrantyService = $warrantyService;
        $this->defectService = $defectService;
        $this->changeRequestService = $changeRequestService;
        $this->riskService = $riskService;
        $this->personnelService = $personnelService;
        $this->taskService = $taskService;
        $this->reportingService = $reportingService;
        $this->contractService = $contractService;
        $this->subcontractorService = $subcontractorService;
        $this->cashflowAnalyticsService = $cashflowAnalyticsService ?? app(\App\Services\CashflowAnalyticsService::class);
    }

    /**
     * Danh sách dự án
     */
    public function index(Request $request)
    {
        $user = auth('admin')->user();
        
        $isGlobalAdmin = false;
        if ($user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) {
            $isGlobalAdmin = true;
        } elseif ($user instanceof \App\Models\User) {
            $isGlobalAdmin = $user->owner;
        }

        $canViewAll = $isGlobalAdmin || ($user && (
            $user->hasPermission(Permissions::PROJECT_MANAGE)
            || $user->hasPermission(Permissions::PROJECT_VIEW)
            || $user->hasPermission(Permissions::FINANCE_VIEW)
        ));

        $query = Project::with([
            'customer:id,name,email,phone',
            'projectManager:id,name,email',
            'contract:id,project_id,contract_value,status',
            'progress',
        ]);

        if (!$canViewAll && $user) {
            $query->where(function ($q) use ($user) {
                $q->where('customer_id', $user->id)
                  ->orWhere('project_manager_id', $user->id)
                  ->orWhere('supervisor_id', $user->id)
                  ->orWhereHas('personnel', function($p) use ($user) {
                      $p->where('user_id', $user->id);
                  });
            });
        }

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $projects = $query->orderByDesc('created_at')->paginate(20)->withQueryString();

        $stats = $this->reportingService->getGlobalProjectStats($user);
        $projectCashflowDual = $this->cashflowAnalyticsService->getProjectCashflowDualChart(null, 12);
        $perProjectOverview = $this->cashflowAnalyticsService->getPerProjectOverviewChart(15);

        return Inertia::render('Crm/Projects/Index', [
            'projects' => $projects,
            'stats' => $stats,
            'projectCashflowDual' => $projectCashflowDual,
            'perProjectOverview' => $perProjectOverview,
            'filters' => $request->only(['search', 'status']),
            // Users used for project managers / internal selections
            'users' => User::employees()->select('id', 'name', 'email', 'phone')->orderBy('name')->get(),
            // Customers list specifically for the customer picker (only customer users)
            'customers' => User::customers()->select('id', 'name', 'email', 'phone')->orderBy('name')->get(),
        ]);
    }

    /**
     * Chi tiết dự án — Optimized for performance
     */
    /**
     * Chi tiết dự án — Optimized SOA Architecture
     */
    public function show(string $id)
    {
        // 1. Fetch project with ONLY essential relationships for initial render
        $project = Project::with([
            'customer:id,name,email,image as avatar,phone',
            'projectManager:id,name,image as avatar',
            'supervisor:id,name,image as avatar',
            'progress',
            'phases:id,project_id,name,order',
            'contract.attachments'
        ])->findOrFail($id);

        // 1b. Tính lại tiến độ tổng thể (force=true để luôn fresh khi mở trang)
        if ($project->progress) {
            $project->progress->calculateOverall(true);
            $project->setRelation('progress', $project->progress->fresh());
        }

        // 2. Fast Counts for Tab Badges (Very efficient)
        $counts = [
            'tasks' => \App\Models\ProjectTask::where('project_id', $id)->whereNull('deleted_at')->count(),
            'costs' => \App\Models\Cost::where('project_id', $id)
                ->count(),
            'payments' => \App\Models\ProjectPayment::where('project_id', $id)->count(),
            'personnel' => \App\Models\ProjectPersonnel::where('project_id', $id)->count(),
            'subcontractors' => \App\Models\Subcontractor::where('project_id', $id)->count(),
            'construction_logs' => \App\Models\ConstructionLog::where('project_id', $id)->count(),
            'acceptance_stages' => \App\Models\Acceptance::where('project_id', $id)->count(),
            'defects' => \App\Models\Defect::where('project_id', $id)->count(),
            'change_requests' => \App\Models\ChangeRequest::where('project_id', $id)->count(),
            'additional_costs' => \App\Models\AdditionalCost::where('project_id', $id)->count(),
            'budgets' => \App\Models\ProjectBudget::where('project_id', $id)->count(),
            'warranties' => \App\Models\ProjectWarranty::where('project_id', $id)->count(),
            'maintenances' => \App\Models\ProjectMaintenance::where('project_id', $id)->count(),
            'invoices' => \App\Models\Invoice::where('project_id', $id)->count(),
            'risks' => \App\Models\ProjectRisk::where('project_id', $id)->count(),
            'material_bills' => \App\Models\MaterialBill::where('project_id', $id)->count(),
            'attachments' => \App\Models\Attachment::where('attachable_id', $id)->where('attachable_type', Project::class)->count(),
            'equipment' => \App\Models\EquipmentRental::where('project_id', $id)->count() + \App\Models\AssetUsage::where('project_id', $id)->count(),
            'comments' => \App\Models\ProjectComment::where('project_id', $id)->count(),
        ];

        // 3. User & Permissions (Required immediately)
        $admin = auth('admin')->user();
        $permissions = ($admin && method_exists($admin, 'isSuperAdmin') && $admin->isSuperAdmin())
            ? array_values(Permissions::all())
            : $this->authService->getProjectPermissions($admin, $project);

        // 4. Shared Global Lists (Optimized without cache)
        $users = User::employees()->select('id', 'name', 'email', 'image as avatar')->orderBy('name')->get();
        $customers = User::customers()->select('id', 'name', 'email', 'phone')->orderBy('name')->get();
        $costGroups = class_exists(\App\Models\CostGroup::class) ? \App\Models\CostGroup::where('is_active', true)->orderBy('name')->get(['id', 'name', 'code']) : [];
        $personnelRoles = class_exists(\App\Models\PersonnelRole::class) ? \App\Models\PersonnelRole::orderBy('name')->get(['id', 'name']) : [];
        $materials = class_exists(\App\Models\Material::class) ? \App\Models\Material::select('id', 'name', 'code', 'unit', 'unit_price', 'cost_group_id')->orderBy('name')->get() : [];
        $suppliers = \App\Models\Supplier::select('id', 'name', 'phone', 'email', 'bank_name', 'bank_account', 'bank_account_holder', 'tax_code', 'address')->orderBy('name')->get();
        $acceptanceTemplates = \App\Models\AcceptanceTemplate::with(['documents', 'images', 'criteria'])->select('id', 'name', 'standard', 'description')->orderBy('name')->get();
        $globalSubcontractors = class_exists(\App\Models\GlobalSubcontractor::class) ? \App\Models\GlobalSubcontractor::select('id', 'name', 'category', 'bank_name', 'bank_account_number', 'bank_account_name')->orderBy('name')->get() : [];

        return Inertia::render('Crm/Projects/Show', [
            'project' => $project,
            'contract' => $project->contract,
            'permissions' => $permissions,
            'users' => $users,
            'customers' => $customers,
            'counts' => $counts,
            'costGroups' => $costGroups,
            'personnelRoles' => $personnelRoles,
            'materials' => $materials,
            'suppliers' => $suppliers,
            'acceptanceTemplates' => $acceptanceTemplates,
            'globalSubcontractors' => $globalSubcontractors,

            // 5. DATA CLOSURES — Loaded on initial load AND available for partial reloads
            'financeData' => [
                'payments' => $project->payments()
                    ->select('id', 'project_id', 'payment_number', 'amount', 'status', 'due_date', 'contract_id', 'notes', 'created_at', 'actual_amount', 'paid_date', 'confirmed_by', 'confirmed_at', 'customer_approved_by', 'customer_approved_at')
                    ->with([
                        'attachments:id,attachable_id,attachable_type,file_name,original_name,file_size,file_url,mime_type,description',
                        'confirmer:id,name',
                        'customerApprover:id,name'
                    ])
                    ->orderByDesc('payment_number')->get(),
                'costs' => $project->costs()
                    ->select('id', 'project_id', 'name', 'amount', 'status', 'category', 'description', 'quantity', 'unit', 'material_id', 'attendance_id', 'cost_date', 'created_by', 'management_approved_by', 'management_approved_at', 'accountant_approved_by', 'accountant_approved_at', 'rejected_reason', 'cost_group_id', 'subcontractor_id', 'supplier_id', 'budget_item_id', 'created_at', 'material_bill_id', 'subcontractor_payment_id', 'equipment_rental_id', 'equipment_allocation_id', 'additional_cost_id')
                    ->with([
                        'creator:id,name',
                        'costGroup:id,name,code',
                        'supplier:id,name,phone,bank_name,bank_account,bank_account_holder',
                        'subcontractor:id,name,total_quote,total_paid,payment_status',
                        'material:id,name,unit',
                        'attachments:id,attachable_id,attachable_type,file_name,original_name,file_size,file_url,mime_type,description',
                        'managementApprover:id,name',
                        'accountantApprover:id,name',
                        'materialBill' => function($q) {
                            $q->select('id', 'project_id', 'cost_group_id', 'status', 'bill_number', 'bill_date', 'notes', 'supplier_id', 'total_amount', 'management_approved_at', 'accountant_approved_at')
                              ->with([
                                  'supplier:id,name,phone,bank_name,bank_account,bank_account_holder,tax_code,address',
                                  'items.material:id,name,unit,code',
                                  'attachments:id,attachable_id,attachable_type,file_name,original_name,file_size,file_url,mime_type,description'
                              ]);
                        },
                        'subcontractorPayment' => function($q) {
                            $q->select('id', 'project_id', 'subcontractor_id', 'payment_number', 'payment_date', 'payment_stage', 'description', 'approved_by', 'approved_at', 'paid_by', 'paid_at', 'rejection_reason')
                              ->with(['attachments:id,attachable_id,attachable_type,file_name,original_name,file_size,file_url,mime_type,description']);
                        },
                        'additionalCost.attachments:id,attachable_id,attachable_type,file_name,original_name,file_size,file_url,mime_type,description',
                        'equipmentRental.attachments:id,attachable_id,attachable_type,file_name,original_name,file_size,file_url,mime_type,description'
                    ])
                    ->orderByDesc('cost_date')->orderByDesc('created_at')->get(),
                'invoices' => $project->invoices()->select('id', 'project_id', 'invoice_number', 'subtotal', 'total_amount', 'invoice_date', 'description')->get(),
                'budgets' => $project->budgets()->select('id', 'project_id', 'name', 'status', 'total_budget', 'actual_cost', 'budget_date', 'version', 'created_by', 'approved_at', 'created_at', 'contract_value', 'profit_percentage', 'profit_amount')->with(['items.costGroup', 'creator:id,name'])->get(),
            ],

            'scheduleData' => [
                'allTasks' => \App\Models\ProjectTask::where('project_id', $id)->whereNull('deleted_at')->orderBy('order')
                    ->with([
                        'assignedUser:id,name',
                        'acceptance:id,task_id,workflow_status',
                        'children.assignedUser:id,name',
                        'children.acceptance:id,task_id,workflow_status'
                    ])->get(),
                'materialBills' => \App\Models\MaterialBill::where('project_id', $id)->with(['items.material.costGroup', 'supplier', 'creator', 'attachments', 'costGroup'])->get(),
            ],

            'monitorData' => [
                'logs' => $project->constructionLogs()->with(['creator', 'task', 'attachments'])->orderByDesc('log_date')->get(),
                'acceptances' => $project->acceptances()->with(['task.parent', 'template.criteria', 'template.images', 'template.documents', 'supervisorApprover', 'customerApprover', 'rejector', 'submitter', 'defects.attachments', 'attachments'])->get(),
                'defects' => $project->defects()->with('attachments')->get(),
                'additional_costs' => $project->additionalCosts()->with(['proposer', 'attachments'])->latest()->get(),
                'change_requests' => $project->changeRequests()->with(['requester', 'attachments'])->latest()->get(),
            ],

            'teamData' => [
                'personnel' => $project->personnel()->with(['user:id,name,email,image as avatar,phone', 'personnelRole:id,name'])->get(),
                'subcontractors' => $project->subcontractors()->with([
                    'attachments', 
                    'costs',
                    'payments.attachments', 
                    'progress' => fn($q) => $q->with(['attachments', 'reporter', 'verifier'])->orderByDesc('progress_date')
                ])->get(),
            ],

            'equipmentData' => fn() => [
                'rentals' => class_exists(\App\Models\EquipmentRental::class) ? \App\Models\EquipmentRental::where('project_id', $project->id)->with(['equipment', 'supplier', 'creator', 'attachments'])->latest()->get() : [],
                'purchases' => class_exists(\App\Models\EquipmentPurchase::class) ? \App\Models\EquipmentPurchase::where('project_id', $project->id)->with(['items', 'creator', 'attachments'])->latest()->get() : [],
                'usages' => class_exists(\App\Models\AssetUsage::class) ? \App\Models\AssetUsage::where('project_id', $project->id)->with(['asset', 'receiver', 'creator', 'attachments'])->latest()->get() : [],
                'allEquipment' => class_exists(\App\Models\Equipment::class) ? \App\Models\Equipment::select('id', 'name', 'code', 'type', 'status', 'quantity')->orderBy('name')->get() : [],
                'companyAssets' => class_exists(\App\Models\CompanyAsset::class) ? \App\Models\CompanyAsset::where('quantity', '>', 0)->select('id', 'name', 'code', 'category', 'unit')->orderBy('name')->get() : [],
            ],

            // Dùng closure chuẩn thay vì Inertia::lazy để không bị xóa dữ liệu tab sau redirect return back()
            'otherData' => fn() => [
                'comments' => $project->comments()->whereNull('parent_id')->with(['user', 'replies.user'])->latest()->get(),
                'risks' => $project->risks()->with('owner')->get(),
                'warranties' => $project->warranties()->with(['attachments', 'creator'])->get(),
                'maintenances' => $project->maintenances()->with(['attachments', 'creator'])->get(),
                'attachments' => $project->attachments()->latest()->get(),
            ],
            'materialSummary' => fn() => $this->calculateProjectMaterialSummary($id),
        ]);
    }

    /**
     * Tạo dự án mới
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'customer_id' => 'required|integer|exists:users,id',
            'project_manager_id' => 'nullable|integer|exists:users,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'status' => ['nullable', Rule::in(['planning', 'in_progress', 'completed', 'cancelled'])],
        ]);

        try {
            DB::beginTransaction();

            $project = Project::create([
                ...$validated,
                'created_by' => auth('admin')->id(),
                'status' => $validated['status'] ?? 'planning',
            ]);

            $project->progress()->create([
                'overall_percentage' => 0,
                'calculated_from' => 'manual',
            ]);

            DB::commit();

            return redirect()->route('crm.projects.index')
                ->with('success', 'Dự án đã được tạo thành công.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withErrors(['error' => 'Có lỗi xảy ra: ' . $e->getMessage()]);
        }
    }

    /**
     * Cập nhật dự án
     */
    public function update(Request $request, string $id)
    {
        $project = Project::findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'customer_id' => 'sometimes|integer|exists:users,id',
            'project_manager_id' => 'nullable|integer|exists:users,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'status' => ['sometimes', Rule::in(['planning', 'in_progress', 'completed', 'cancelled'])],
        ]);

        $project->update([
            ...$validated,
            'updated_by' => auth('admin')->id(),
        ]);

        return back()->with('success', 'Dự án đã được cập nhật.');
    }

    /**
     * Xóa dự án
     */
    public function destroy(string $id)
    {
        $project = Project::findOrFail($id);
        $project->delete();

        return redirect()->route('crm.projects.index')
            ->with('success', 'Dự án đã được xóa.');
    }

    // ===================================================================
    // SUB-ITEM CRUD — Costs
    // ===================================================================

    public function storeCost(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::COST_CREATE, $project);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0',
            'description' => 'nullable|string',
            'cost_date' => 'required|date',
            'cost_group_id' => 'nullable|exists:cost_groups,id',
            'budget_item_id' => 'nullable|exists:budget_items,id',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'subcontractor_id' => 'nullable|exists:subcontractors,id',
            'material_id' => 'nullable|exists:materials,id',
            'quantity' => 'nullable|numeric|min:0.01',
            'unit' => 'nullable|string|max:20',
        ]);

        // Auto-detect cost group & category (matching APP logic)
        $costData = [
            'project_id' => $project->id,
            'created_by' => $user->id,
            'status' => 'pending_management_approval',
            ...$validated,
        ];

        if (class_exists(\App\Services\CostGroupAutoDetectService::class)) {
            $autoDetectService = app(\App\Services\CostGroupAutoDetectService::class);
            if (empty($costData['cost_group_id'])) {
                $costData['cost_group_id'] = $autoDetectService->detectCostGroup($costData);
            }
            $costData['category'] = $autoDetectService->detectCategory($costData);
        }

        DB::beginTransaction();
        try {
            $cost = Cost::create($costData);

            // Handle file uploads directly in the same request - MANDATORY for costs
            $this->attachFilesToEntity($request, $cost, "costs/{$project->id}/{$cost->id}", true);

            DB::commit();
            return back()->with('success', 'Đã tạo phiếu chi.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi khi tạo phiếu chi: ' . $e->getMessage());
        }
    }

    public function updateCost(Request $request, string $projectId, string $costId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::COST_UPDATE, $project);

        $cost = Cost::where('project_id', $project->id)->findOrFail($costId);

        $allowedStatuses = ['draft', 'rejected'];
        if ($user->hasPermission(Permissions::COST_APPROVE_MANAGEMENT)) $allowedStatuses[] = 'pending_management_approval';
        if ($user->hasPermission(Permissions::COST_APPROVE_ACCOUNTANT)) $allowedStatuses[] = 'pending_accountant_approval';

        // Draft-only guard (allow Admin override or specific approvers)
        if ($cost->status === 'cancelled') {
            return back()->with('error', 'Phiếu chi đã hủy không thể chỉnh sửa.');
        }
        if (!($user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) && !in_array($cost->status, $allowedStatuses)) {
            return back()->with('error', 'Chỉ có thể cập nhật phiếu chi ở trạng thái nháp hoặc khi đang chờ bạn duyệt.');
        }

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'amount' => 'sometimes|numeric|min:0',
            'description' => 'nullable|string',
            'cost_date' => 'sometimes|date',
            'cost_group_id' => 'nullable|exists:cost_groups,id',
            'budget_item_id' => 'nullable|exists:budget_items,id',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'subcontractor_id' => 'nullable|exists:subcontractors,id',
            'material_id' => 'nullable|exists:materials,id',
            'quantity' => 'nullable|numeric|min:0.01',
            'unit' => 'nullable|string|max:20',
        ]);

        DB::beginTransaction();
        try {
            $cost->update($validated);

            // Handle file deletions via SOA
            $this->attachmentService->handleDeletedRequest($request, $cost);

            // Handle file uploads during update
            $this->attachmentService->handleCrmUpload($request, $cost, "costs/{$project->id}/{$cost->id}", false);

            DB::commit();
            return back()->with('success', 'Đã cập nhật phiếu chi.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi khi cập nhật phiếu chi: ' . $e->getMessage());
        }
    }

    public function destroyCost(string $projectId, string $costId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::COST_DELETE, $project);

        $cost = Cost::where('project_id', $project->id)->findOrFail($costId);

        // Draft-only guard (matching APP — allow SuperAdmin override)
        if ($cost->status === 'cancelled') {
            return back()->with('error', 'Phiếu chi đã hủy không thể xóa.');
        }
        if (!($user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) && $cost->status !== 'draft') {
            return back()->with('error', 'Chỉ có thể xóa phiếu chi ở trạng thái nháp.');
        }

        if ($cost->material_bill_id) {
            $bill = \App\Models\MaterialBill::find($cost->material_bill_id);
            if ($bill) {
                $this->materialBillService->delete($bill);
                return back()->with('success', 'Đã xóa phiếu vật tư.');
            }
        }

        $cost->delete();
        return back()->with('success', 'Đã xóa phiếu chi.');
    }

    public function submitCost(Request $request, string $projectId, string $costId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::COST_SUBMIT, $project);

        $cost = Cost::where('project_id', $project->id)->findOrFail($costId);
        if ($cost->status !== 'draft') {
            return back()->with('error', 'Chỉ có thể gửi duyệt phiếu chi ở trạng thái nháp.');
        }

        try {
            if ($request->filled('comment')) {
                $comment = trim($request->input('comment'));
                $cost->description = ($cost->description ? $cost->description . "\n" : "") . "Hiệu chỉnh: " . $comment;
                $cost->save();
            }

            // Handle file uploads first if any (Web specific)
            if ($request->hasFile('files')) {
                $this->attachFilesToEntity($request, $cost, "costs/{$project->id}/{$cost->id}");
            }

            $this->financialService->submitCost($cost, $user);
            return back()->with('success', 'Đã gửi phiếu chi để duyệt.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function revertCostToDraft(Request $request, string $projectId, string $costId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        
        $cost = Cost::where('project_id', $project->id)->findOrFail($costId);
        
        $isSuperAdmin = method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();
        
        $canRevert = $isSuperAdmin 
            || $user->can(Permissions::COST_REVERT)
            || (in_array($cost->status, ['pending_management_approval', 'rejected', 'approved']) && $cost->created_by === $user->id)
            || ($cost->status === 'approved' && $user->can(Permissions::COST_APPROVE_ACCOUNTANT))
            || (in_array($cost->status, ['pending_accountant_approval', 'pending_management_revert']) && $user->can(Permissions::COST_APPROVE_MANAGEMENT));

        if (!$canRevert) {
            return back()->with('error', 'Bạn không có quyền hoàn duyệt phiếu chi ở trạng thái này.');
        }

        try {
            $this->financialService->revertCostToDraft($cost, $user, $request->input('reason'));
            $msg = match ($cost->status) {
                'pending_management_revert' => 'Đã gửi yêu cầu hiệu chỉnh chờ BĐH duyệt.',
                'pending_accountant_approval' => 'Đã đưa phiếu chi về trạng thái chờ Kế toán xác nhận.',
                default => 'Đã đưa phiếu chi về trạng thái nháp.',
            };
            return back()->with('success', $msg);
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function cancelCost(string $projectId, string $costId)
    {
        $project = Project::findOrFail($projectId);
        $cost = Cost::where('project_id', $project->id)->findOrFail($costId);

        if ($cost->status !== 'rejected') {
            return back()->with('error', 'Chỉ có thể hủy chi phí ở trạng thái từ chối.');
        }

        try {
            $cost->status = 'cancelled';
            $cost->save();
            return back()->with('success', 'Đã xác nhận từ chối và hủy phiếu chi.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function approveCostManagement(string $projectId, string $costId)
    {
        $project = Project::findOrFail($projectId);
        $admin = auth('admin')->user();
        $this->crmRequire($admin, Permissions::COST_APPROVE_MANAGEMENT, $project);

        $cost = Cost::where('project_id', $project->id)->findOrFail($costId);
        try {
            $this->financialService->approveCostByManagement($cost, $admin);
            return back()->with('success', 'Đã duyệt phiếu chi (Ban điều hành).');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function approveCostAccountant(Request $request, string $projectId, string $costId)
    {
        $project = Project::findOrFail($projectId);
        $admin = auth('admin')->user();
        $this->crmRequire($admin, Permissions::COST_APPROVE_ACCOUNTANT, $project);

        $cost = Cost::where('project_id', $project->id)->findOrFail($costId);

        try {
            DB::transaction(function () use ($request, $project, $cost, $admin) {
                $request->merge(['description' => 'after']);
                $this->attachFilesToEntity($request, $cost, "costs/{$project->id}/{$cost->id}", true);

                if ($request->filled('budget_item_id')) {
                    $cost->update(['budget_item_id' => $request->budget_item_id]);
                }

                if ($request->filled('notes')) {
                    $cost->description = ($cost->description ? $cost->description . "\n" : '') . "Kế toán: " . $request->notes;
                    $cost->save();
                }

                $this->financialService->approveCostByAccountant($cost, [], $admin);
            });
            return back()->with('success', 'Đã xác nhận phiếu chi (Kế toán).');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function rejectCost(Request $request, string $projectId, string $costId)
    {
        $project = Project::findOrFail($projectId);
        $admin = auth('admin')->user();
        $this->crmRequire($admin, Permissions::COST_REJECT, $project);

        $cost = Cost::where('project_id', $project->id)->findOrFail($costId);
        // Đồng bộ tên trường lý do từ chối giữa trang Dự án và Trung tâm duyệt
        $reason = $request->input('rejected_reason') ?? $request->input('rejection_reason') ?? $request->input('reason');
        $request->merge(['rejected_reason' => $reason]);
        $validated = $request->validate(['rejected_reason' => 'required|string|max:500']);

        try {
            $this->financialService->rejectCost($cost, $validated['rejected_reason'], $admin);
            return back()->with('success', 'Đã từ chối phiếu chi.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    // ===================================================================
    // SUB-ITEM CRUD — Payments
    // ===================================================================

    public function storePayment(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::PAYMENT_CREATE, $project);

        $validated = $request->validate([
            'payment_number' => 'nullable|max:50',
            'contract_id' => 'nullable|exists:contracts,id',
            'notes' => 'nullable|string|max:2000',
            'amount' => 'required|numeric|min:0',
            'due_date' => 'required|date',
        ]);

        // Auto-generate payment_number if not provided
        if (empty($validated['payment_number'])) {
            $count = ProjectPayment::where('project_id', $project->id)->count();
            $validated['payment_number'] = $count + 1;
        }

        try {
            DB::beginTransaction();
            // CRM: Default to draft so payment goes through proper workflow
            // Force status to 'draft' for all new payments regardless of input
            $paymentData = array_merge($validated, [
                'project_id' => $project->id,
                'status' => 'draft',
            ]);

            $payment = $this->financialService->upsertProjectPayment($paymentData, null, $user);

            // Handle file uploads
            $this->attachFilesToEntity($request, $payment, "project-payments/{$project->id}/{$payment->id}", true);

            DB::commit();
            return back()->with('success', 'Đã thêm đợt thanh toán thành công.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * CRM: Gửi yêu cầu thanh toán cho khách hàng (pending → customer_pending_approval)
     */
    public function submitPayment(Request $request, string $projectId, string $paymentId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::PAYMENT_UPDATE, $project);

        $payment = ProjectPayment::where('project_id', $project->id)->findOrFail($paymentId);

        if (!in_array($payment->status, ['draft', 'pending', 'overdue'])) {
            return back()->with('error', 'Chỉ có thể gửi yêu cầu thanh toán ở trạng thái nháp hoặc chờ xử lý.');
        }

        try {
            if (!$payment->submit()) {
                return back()->with('error', 'Không thể gửi yêu cầu thanh toán. Vui lòng thử lại.');
            }
            return back()->with('success', 'Đã gửi yêu cầu thanh toán cho khách hàng xem xét.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function destroyPayment(string $projectId, string $paymentId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::PAYMENT_DELETE, $project);

        $payment = ProjectPayment::where('project_id', $project->id)->findOrFail($paymentId);

        try {
            $this->financialService->deleteProjectPayment($payment);
            return back()->with('success', 'Đã xóa thanh toán.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * CRM: Cập nhật thanh toán
     */
    public function updatePayment(Request $request, string $projectId, string $paymentId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::PAYMENT_UPDATE, $project);

        $payment = ProjectPayment::where('project_id', $project->id)->findOrFail($paymentId);

        // Status guard: only edit when draft
        if (!($user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) && $payment->status !== 'draft') {
            return back()->with('error', 'Chỉ có thể chỉnh sửa thanh toán ở trạng thái nháp.');
        }

        $validated = $request->validate([
            'amount' => 'sometimes|numeric|min:0',
            'notes' => 'nullable|string|max:2000',
            'due_date' => 'sometimes|date',
        ]);

        try {
            $this->financialService->upsertProjectPayment($validated, $payment, $user);

            // Handle file deletions
            $this->attachmentService->handleDeletedRequest($request, $payment);

            // Handle file uploads during update
            $this->attachFilesToEntity($request, $payment, "project-payments/{$project->id}/{$payment->id}", false);

            return back()->with('success', 'Đã cập nhật thanh toán.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * CRM: KH đánh dấu đã thanh toán (pending → customer_paid)
     * Yêu cầu phải upload chứng từ thanh toán (giống luồng APP)
     */
    public function markPaymentPaidByCustomer(Request $request, string $projectId, string $paymentId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();

        $payment = ProjectPayment::where('project_id', $project->id)->findOrFail($paymentId);
        if (!in_array($payment->status, ['pending', 'overdue', 'customer_pending_approval', 'customer_approved'])) {
            return back()->with('error', 'Thanh toán không ở trạng thái chờ thanh toán.');
        }

        $validated = $request->validate([
            'paid_date' => 'nullable|date',
            'actual_amount' => 'nullable|numeric|min:0',
            'files' => 'required|array|min:1',
            'files.*' => 'required|file|max:10240|mimes:jpg,jpeg,png,pdf,doc,docx,xls,xlsx',
        ], [
            'files.required' => 'Vui lòng tải lên chứng từ thanh toán.',
            'files.min' => 'Cần ít nhất 1 file chứng từ thanh toán.',
        ]);

        try {
            DB::beginTransaction();

            // Upload & attach files (chứng từ thanh toán)
            if ($request->hasFile('files')) {
                /** @var \Illuminate\Filesystem\FilesystemAdapter $disk */
                $disk = \Illuminate\Support\Facades\Storage::disk('public');
                foreach ($request->file('files') as $file) {
                    $path = $file->store("projects/{$project->id}/payments", 'public');
                    \App\Models\Attachment::create([
                        'original_name' => $file->getClientOriginalName(),
                        'file_name' => basename($path),
                        'file_path' => $path,
                        'file_url' => $disk->url($path),
                        'mime_type' => $file->getClientMimeType(),
                        'file_size' => $file->getSize(),
                        'type' => 'payment_proof',
                        'description' => 'after',
                        'attachable_type' => ProjectPayment::class,
                        'attachable_id' => $payment->id,
                        'uploaded_by' => $user->id,
                    ]);
                }
            }

            // Advance to customer_pending_approval first if still in initial state
            if (in_array($payment->status, ['pending', 'overdue'])) {
                $payment->submit();
            }

            // Mark as paid by customer
            $payment->markAsPaidByCustomer(
                $user,
                $validated['paid_date'] ?? null,
                $validated['actual_amount'] ?? null
            );

            DB::commit();
            return back()->with('success', 'Đã đánh dấu khách hàng đã thanh toán. Chờ KT xác nhận.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * CRM: Kế toán xác nhận thanh toán (customer_paid → paid)
     */
    public function confirmPayment(Request $request, string $projectId, string $paymentId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::PAYMENT_CONFIRM, $project);

        $payment = ProjectPayment::where('project_id', $project->id)->findOrFail($paymentId);

        if ($payment->status !== 'customer_paid') {
            return back()->with('error', 'Yêu cầu thanh toán không ở trạng thái khách hàng đã chuyển khoản. Trạng thái hiện tại: ' . ($payment->status ?? 'Nháp'));
        }

        $validated = $request->validate([
            'paid_date' => 'nullable|date',
        ]);

        try {
            // Mandatorily attach uploaded files to the Project Payment (UNC/Sao kê báo có) if present
            $request->merge(['description' => 'after']);
            $this->attachFilesToEntity($request, $payment, "project-payments/{$project->id}/{$payment->id}", false);

            if ($request->filled('notes')) {
                $payment->notes = ($payment->notes ? $payment->notes . "\n" : '') . "Kế toán: " . $request->notes;
                $payment->save();
            }

            $this->financialService->confirmProjectPayment($payment, $user);
            if (!empty($validated['paid_date'])) {
                $payment->update(['paid_date' => $validated['paid_date']]);
            }
            return back()->with('success', 'Đã xác nhận thanh toán (Kế toán).');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * CRM: Kế toán từ chối thanh toán (customer_paid → pending)
     */
    public function rejectPayment(Request $request, string $projectId, string $paymentId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $payment = ProjectPayment::where('project_id', $project->id)->findOrFail($paymentId);

        if ($payment->status === 'pending_management_revert') {
            if (!($user->isSuperAdmin() || $user->can(Permissions::COST_APPROVE_MANAGEMENT) || $user->can(Permissions::PAYMENT_APPROVE))) {
                $this->crmRequire($user, Permissions::COST_APPROVE_MANAGEMENT, $project);
            }
            $validated = $request->validate(['reason' => 'nullable|string|max:1000']);
            $payment->update([
                'status' => 'paid',
                'notes' => ($payment->notes ? $payment->notes . "\n" : '') . '[Từ chối hiệu chỉnh]: ' . ($validated['reason'] ?? ''),
            ]);
            \App\Services\ActivityLogService::log('rejected', $payment, ['status' => 'pending_management_revert'], ['status' => 'paid', 'reason' => $validated['reason'] ?? null]);
            return back()->with('success', 'Đã từ chối yêu cầu hiệu chỉnh đợt thanh toán.');
        }

        $this->crmRequire($user, Permissions::PAYMENT_CONFIRM, $project);
        if ($payment->status !== 'customer_paid') {
            return back()->with('error', 'Chỉ từ chối được khi KH đã đánh dấu thanh toán.');
        }

        $validated = $request->validate([
            'reason' => 'required|string|max:1000',
        ]);

        try {
            DB::beginTransaction();
            $payment->update([
                'status' => 'pending',
                'notes' => ($payment->notes ? $payment->notes . "\n\n" : '') . "KT từ chối — " . $validated['reason'],
            ]);
            DB::commit();
            return back()->with('success', 'Đã từ chối thanh toán.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * CRM: Hoàn duyệt thanh toán (customer_approved/customer_paid/paid → draft)
     */
    public function revertPaymentToPending(Request $request, string $projectId, string $paymentId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $canRevert = $this->crmCan($user, Permissions::PAYMENT_REVERT, $project)
            || $this->crmCan($user, Permissions::PAYMENT_CONFIRM, $project)
            || $this->crmCan($user, Permissions::PAYMENT_APPROVE, $project)
            || $this->crmCan($user, Permissions::COST_APPROVE_ACCOUNTANT, $project)
            || $this->crmCan($user, Permissions::COST_APPROVE_MANAGEMENT, $project);
        if (!$canRevert) {
            $this->crmRequire($user, Permissions::PAYMENT_REVERT, $project);
        }

        $payment = ProjectPayment::where('project_id', $project->id)->findOrFail($paymentId);

        try {
            $wasPaid = in_array($payment->status, ['paid', 'confirmed']);
            $this->financialService->revertProjectPaymentToDraft($payment, $user, $request->input('reason'));
            return back()->with('success', $wasPaid
                ? 'Đã gửi yêu cầu xin hiệu chỉnh đợt thanh toán đến Ban điều hành.'
                : 'Đã hoàn duyệt đợt thanh toán về trạng thái nháp.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * CRM: Upload hình ảnh xác nhận chuyển khoản (matching APP uploadPaymentProof)
     * Flow: pending → customer_pending_approval (đợi KH duyệt hình)
     */
    public function uploadPaymentProof(Request $request, string $projectId, string $paymentId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();

        $payment = ProjectPayment::where('project_id', $project->id)->findOrFail($paymentId);

        $request->validate([
            'files' => 'required|array|min:1',
            'files.*' => 'required|file|max:20480',
        ]);

        try {
            DB::beginTransaction();

            $count = 0;
            foreach ($request->file('files') as $file) {
                $path = $file->store("payment-proofs/{$project->id}/{$paymentId}", 'public');
                Attachment::create([
                    'original_name' => $file->getClientOriginalName(),
                    'file_name' => $file->getClientOriginalName(),
                    'file_path' => $path,
                    'file_url' => '/storage/' . $path,
                    'file_size' => $file->getSize(),
                    'mime_type' => $file->getClientMimeType(),
                    'type' => $file->getClientOriginalExtension(),
                    'attachable_type' => ProjectPayment::class,
                    'attachable_id' => $payment->id,
                    'uploaded_by' => $user->id ?? null,
                ]);
                $count++;
            }

            // Mark payment proof as uploaded (pending → customer_pending_approval)
            if ($count > 0) {
                $payment->markPaymentProofUploaded();
            }

            DB::commit();

            $payment->notifyEvent('proof_uploaded', $user);

            return back()->with('success', "Đã upload {$count} hình xác nhận. Đang chờ khách hàng duyệt.");
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi upload: ' . $e->getMessage());
        }
    }

    /**
     * CRM: Khách hàng duyệt thanh toán (matching APP approveByCustomer)
     * Flow: customer_pending_approval → customer_approved
     */
    public function approvePaymentByCustomer(Request $request, string $projectId, string $paymentId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();

        $payment = ProjectPayment::where('project_id', $project->id)->findOrFail($paymentId);

        try {
            $this->financialService->approveProjectPaymentByCustomer($payment, null);
            $payment->notifyEvent('customer_approved', $user);
            return back()->with('success', 'Đã duyệt thanh toán (Khách hàng).');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * CRM: Khách hàng từ chối thanh toán (matching APP rejectByCustomer)
     * Flow: customer_pending_approval → pending (reset, yêu cầu upload lại)
     */
    public function rejectPaymentByCustomer(Request $request, string $projectId, string $paymentId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();

        $payment = ProjectPayment::where('project_id', $project->id)->findOrFail($paymentId);
        if ($payment->status !== 'customer_pending_approval') {
            return back()->with('error', 'Thanh toán không ở trạng thái chờ KH duyệt.');
        }

        $validated = $request->validate([
            'rejection_reason' => 'required|string|max:1000',
        ]);

        $payment->update([
            'status' => 'pending',
            'notes' => ($payment->notes ? $payment->notes . "\n\n" : '') . "KH từ chối — " . $validated['rejection_reason'],
        ]);

        $payment->notifyEvent('customer_rejected', $user, ['reason' => $validated['rejection_reason']]);

        return back()->with('success', 'Đã từ chối thanh toán (Khách hàng).');
    }

    // ===================================================================
    // SUB-ITEM — Construction Log Approval (matching APP)
    // ===================================================================

    /**
     * CRM: Duyệt nhật ký thi công (matching APP logs/{id}/approve)
     */
    public function approveLog(string $projectId, string $logId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::LOG_APPROVE, $project);

        $log = ConstructionLog::where('project_id', $project->id)->findOrFail($logId);

        try {
            $this->logService->approve($log, ['status' => 'approved'], $user);

            $this->notifyFromCrm($project, 'log_approved', "Nhật ký thi công ngày {$log->log_date} đã được duyệt.");

            return back()->with('success', 'Đã duyệt nhật ký thi công.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function revertLogToDraft(string $projectId, string $logId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $isSuperAdmin = method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();

        $log = ConstructionLog::where('project_id', $project->id)->findOrFail($logId);

        if (!$isSuperAdmin && $log->created_by !== $user->id && !$user->can(Permissions::LOG_REVERT)) {
            return back()->with('error', 'Bạn không có quyền hoàn duyệt nhật ký này.');
        }

        try {
            $this->logService->revertToDraft($log, $user);
            return back()->with('success', 'Đã hoàn duyệt nhật ký thi công.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    // ===================================================================
    // FILE ATTACHMENTS — Generic helper + specific endpoints
    // ===================================================================

    /**
     * Helper: Attach uploaded files to any attachable model
     */
    private function attachFilesToEntity(Request $request, $entity, string $storagePath, bool $validate = true): int
    {
        return $this->attachmentService->handleCrmUpload($request, $entity, $storagePath, $validate);
    }

    /**
     * CRM: Đính kèm file vào Chi phí
     */
    public function attachFilesToCost(Request $request, string $projectId, string $costId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::COST_CREATE, $project);

        $cost = Cost::where('project_id', $project->id)->findOrFail($costId);
        $count = $this->attachFilesToEntity($request, $cost, "costs/{$project->id}/{$costId}");
        return back()->with('success', "Đã đính kèm {$count} file vào phiếu chi.");
    }

    /**
     * CRM: Đính kèm file vào Thanh toán (chứng từ thanh toán)
     */
    public function attachFilesToPayment(Request $request, string $projectId, string $paymentId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();

        $payment = ProjectPayment::where('project_id', $project->id)->findOrFail($paymentId);

        if (!($user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) && $payment->status !== 'draft') {
            return back()->with('error', 'Chỉ có thể đính kèm chứng từ ở trạng thái nháp.');
        }

        $count = $this->attachFilesToEntity($request, $payment, "payments/{$project->id}/{$paymentId}");
        return back()->with('success', "Đã đính kèm {$count} chứng từ thanh toán.");
    }

    /**
     * CRM: Đính kèm file vào Chi phí phát sinh
     */
    public function attachFilesToAdditionalCost(Request $request, string $projectId, string $acId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::ADDITIONAL_COST_CREATE, $project);

        $ac = AdditionalCost::where('project_id', $project->id)->findOrFail($acId);
        $count = $this->attachFilesToEntity($request, $ac, "additional-costs/{$project->id}/{$acId}");
        return back()->with('success', "Đã đính kèm {$count} file vào CP phát sinh.");
    }

    /**
     * CRM: Đính kèm file vào Lỗi (hình ảnh, tài liệu)
     */
    public function attachFilesToDefect(Request $request, string $projectId, string $defectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::DEFECT_CREATE, $project);

        $defect = Defect::where('project_id', $project->id)->findOrFail($defectId);
        $count = $this->attachFilesToEntity($request, $defect, "defects/{$project->id}/{$defectId}");
        return back()->with('success', "Đã đính kèm {$count} file vào lỗi.");
    }

    /**
     * CRM: Đính kèm file vào Nghiệm thu (matching APP)
     */
    public function attachFilesToAcceptance(Request $request, string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();

        $acceptance = \App\Models\Acceptance::where('project_id', $project->id)->findOrFail($id);

        if (in_array($acceptance->workflow_status, ['customer_approved'])) {
            return back()->with('error', 'Không thể đính kèm file — Nghiệm thu đã hoàn tất.');
        }

        $count = $this->attachFilesToEntity($request, $acceptance, "acceptances/{$project->id}/{$id}");
        return back()->with('success', "Đã đính kèm {$count} file vào nghiệm thu.");
    }

    /**
     * CRM: Đính kèm file vào Nhật ký thi công (matching APP)
     */
    public function attachFilesToLog(Request $request, string $projectId, string $logId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::LOG_CREATE, $project);

        $log = ConstructionLog::where('project_id', $project->id)->findOrFail($logId);
        $count = $this->attachFilesToEntity($request, $log, "logs/{$project->id}/{$logId}");
        return back()->with('success', "Đã đính kèm {$count} file vào nhật ký.");
    }

    // ===================================================================
    // SUB-ITEM CRUD — Personnel
    // ===================================================================

    public function storePersonnel(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::PERSONNEL_ASSIGN, $project);

        $validated = $request->validate([
            'user_id' => 'required|exists:users,id',
            'personnel_role_id' => 'nullable|exists:personnel_roles,id',
            'role_id' => 'nullable|exists:personnel_roles,id',
            'permissions' => 'nullable|array',
        ]);

        // Accept either field name from the frontend
        $roleId = $validated['personnel_role_id'] ?? $validated['role_id'] ?? null;

        try {
            $this->personnelService->assign(
                $project,
                $validated['user_id'],
                $roleId,
                $validated['permissions'] ?? null,
                $user
            );
            return back()->with('success', 'Đã phân công nhân sự.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function destroyPersonnel(string $projectId, string $personnelId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::PERSONNEL_REMOVE, $project);

        $this->personnelService->removeById((int) $personnelId);
        return back()->with('success', 'Đã gỡ nhân sự.');
    }

    // ===================================================================
    // SUB-ITEM CRUD — Construction Logs (matching Mobile API)
    // ===================================================================

    public function storeLog(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::LOG_CREATE, $project);

        $validated = $request->validate([
            'log_date' => 'required|date',
            'task_id' => 'nullable|exists:project_tasks,id',
            'weather' => 'nullable|string|max:100',
            'personnel_count' => 'nullable|integer|min:0',
            'completion_percentage' => 'nullable|numeric|min:0|max:100',
            'notes' => 'nullable|string|max:2000',
        ]);

        try {
            DB::beginTransaction();
            $log = $this->logService->upsert(array_merge($validated, ['project_id' => $project->id]), null, $user);

            // Handle multi-file upload for CRM
            $this->attachmentService->handleCrmUpload($request, $log, "projects/{$project->id}/logs", false);

            DB::commit();
            return back()->with('success', 'Đã thêm nhật ký thi công.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi khi thêm nhật ký: ' . $e->getMessage());
        }
    }

    public function updateLog(Request $request, string $projectId, string $logId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $log = ConstructionLog::where('project_id', $project->id)->findOrFail($logId);

        // Allow creator or anyone with LOG_UPDATE permission
        if ($log->created_by !== $user->id) {
            $this->crmRequire($user, Permissions::LOG_UPDATE, $project);
        }

        $validated = $request->validate([
            'task_id' => 'nullable|exists:project_tasks,id',
            'weather' => 'nullable|string|max:100',
            'personnel_count' => 'nullable|integer|min:0',
            'completion_percentage' => 'nullable|numeric|min:0|max:100',
            'notes' => 'nullable|string|max:2000',
        ]);

        try {
            DB::beginTransaction();
            $this->logService->upsert(array_merge($validated, ['project_id' => $project->id]), $log, $user);

            // Handle file deletions
            $this->attachmentService->handleDeletedRequest($request, $log);

            // Handle multi-file upload for CRM
            $this->attachmentService->handleCrmUpload($request, $log, "projects/{$project->id}/logs", false);

            DB::commit();
            return back()->with('success', 'Đã cập nhật nhật ký thi công.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi khi cập nhật nhật ký: ' . $e->getMessage());
        }
    }

    public function destroyLog(string $projectId, string $logId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::LOG_DELETE, $project);

        $log = ConstructionLog::where('project_id', $project->id)->findOrFail($logId);

        try {
            $this->logService->delete($log);
            return back()->with('success', 'Đã xóa nhật ký.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    // ===================================================================
    // SUB-ITEM CRUD — Comments
    // ===================================================================

    public function storeComment(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::PROJECT_COMMENT_CREATE, $project);

        $validated = $request->validate([
            'content' => 'required|string|max:2000',
            'parent_id' => 'nullable|exists:project_comments,id',
        ]);

        ProjectComment::create([
            'project_id' => $project->id,
            'user_id' => $user->id,
            'parent_id' => $validated['parent_id'] ?? null,
            ...$validated,
        ]);

        return back()->with('success', 'Đã thêm bình luận.');
    }

    public function destroyComment(string $projectId, string $commentId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::PROJECT_COMMENT_DELETE, $project);

        ProjectComment::where('project_id', $project->id)->findOrFail($commentId)->delete();
        return back()->with('success', 'Đã xóa bình luận.');
    }

    // ===================================================================
    // SUB-ITEM CRUD — Defects
    // ===================================================================

    public function storeDefect(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::DEFECT_CREATE, $project);

        $validated = $request->validate([
            'description' => 'required|string',
            'severity' => 'required|in:low,medium,high,critical',
            'status' => 'nullable|string|in:open,in_progress,fixed,verified',
            'task_id' => 'nullable|exists:project_tasks,id',
            'acceptance_stage_id' => 'nullable|exists:acceptance_stages,id',
            'defect_type' => 'nullable|in:standard_violation,acceptance,other',
        ]);

        try {
            DB::beginTransaction();
            $data = array_merge($validated, ['project_id' => $project->id]);
            $defect = $this->defectService->upsertDefect($data, null, $user);

            // Handle multi-file upload for CRM — tag as 'before' (ảnh lỗi trước khi sửa)
            $request->merge(['description' => 'before']);
            $this->attachmentService->handleCrmUpload($request, $defect, "defects/{$project->id}", false);

            DB::commit();
            return back()->with('success', 'Đã ghi nhận lỗi công trình.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function updateDefect(Request $request, string $projectId, string $defectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::DEFECT_UPDATE, $project);

        $defect = Defect::where('project_id', $project->id)->findOrFail($defectId);

        // Status guard: only edit description/severity when open or rejected
        if (!($user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) && !in_array($defect->status, ['open', 'rejected']) && !$request->has('status')) {
            return back()->with('error', 'Chỉ có thể chỉnh sửa lỗi ở trạng thái mới tạo hoặc từ chối.');
        }

        $validated = $request->validate([
            'description' => 'sometimes|string',
            'severity' => 'sometimes|in:low,medium,high,critical',
            'status' => 'sometimes|string|in:open,in_progress,fixed,verified',
            'rejection_reason' => 'nullable|string|max:1000',
        ]);

        try {
            DB::beginTransaction();
            if (isset($validated['status'])) {
                $this->defectService->transitionStatus($defect, $validated['status'], $user, $validated);
            }
            $this->defectService->upsertDefect(array_merge($validated, ['project_id' => $project->id]), $defect, $user);
            $this->attachmentService->handleDeletedRequest($request, $defect);
            // Tag new uploads as 'before' (ảnh lỗi — chỉ update khi status=open/rejected)
            $request->merge(['description' => 'before']);
            $this->attachmentService->handleCrmUpload($request, $defect, "defects/{$project->id}", false);

            DB::commit();
            return back()->with('success', 'Đã cập nhật lỗi.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function destroyDefect(string $projectId, string $defectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::DEFECT_DELETE, $project);

        Defect::where('project_id', $project->id)->findOrFail($defectId)->delete();
        return back()->with('success', 'Đã xóa lỗi.');
    }

    // ===================================================================
    // DEFECT WORKFLOW ACTIONS (matching APP flow)
    // Flow: open → in_progress → fixed → verified
    //       ↑ rejectFix ←─────────────┘
    // ===================================================================

    public function markDefectInProgress(Request $request, string $projectId, string $defectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::DEFECT_UPDATE, $project);

        $defect = Defect::where('project_id', $project->id)->findOrFail($defectId);
        $this->defectService->transitionStatus($defect, 'in_progress', $user, $request->all());

        return back()->with('success', 'Đã nhận xử lý lỗi.');
    }

    public function markDefectFixed(Request $request, string $projectId, string $defectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::DEFECT_UPDATE, $project);

        $defect = Defect::where('project_id', $project->id)->findOrFail($defectId);

        DB::beginTransaction();
        try {
            // Handle file uploads (After images)
            // We use description='after' to distinguish from initial 'before' images
            $request->merge(['description' => 'after']);
            $this->attachmentService->handleCrmUpload($request, $defect, "defects/{$project->id}/{$defect->id}/after", false);

            $this->defectService->transitionStatus($defect, 'fixed', $user, $request->only(['rectification_details', 'rectification_plan']));

            DB::commit();
            return back()->with('success', 'Đã đánh dấu lỗi đã sửa — kèm hình ảnh minh chứng.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function verifyDefect(Request $request, string $projectId, string $defectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::DEFECT_VERIFY, $project);

        $defect = Defect::where('project_id', $project->id)->findOrFail($defectId);
        $this->defectService->transitionStatus($defect, 'verified', $user);

        return back()->with('success', 'Đã xác nhận lỗi đã sửa xong.');
    }

    public function rejectDefectFix(Request $request, string $projectId, string $defectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::DEFECT_VERIFY, $project);

        $defect = Defect::where('project_id', $project->id)->findOrFail($defectId);
        $this->defectService->transitionStatus($defect, 'in_progress', $user, ['rejection_reason' => $request->input('rejection_reason') ?: $request->input('reason')]);

        return back()->with('success', 'Đã từ chối sửa lỗi — yêu cầu sửa lại.');
    }

    // ===================================================================
    // SUB-ITEM CRUD — Change Requests
    // ===================================================================

    public function storeChangeRequest(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::CHANGE_REQUEST_CREATE, $project);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'required|string|max:5000',
            'change_type' => 'required|in:scope,schedule,cost,quality,resource,other',
            'priority' => 'required|in:low,medium,high,urgent',
            'reason' => 'nullable|string|max:2000',
            'impact_analysis' => 'nullable|string|max:5000',
            'estimated_cost_impact' => 'nullable|numeric|min:0',
            'estimated_schedule_impact_days' => 'nullable|integer|min:0',
            'implementation_plan' => 'nullable|string|max:5000',
        ]);

        $this->changeRequestService->upsert(array_merge($validated, ['project_id' => $project->id]), null, $user);

        return back()->with('success', 'Đã tạo yêu cầu thay đổi.');
    }

    public function updateChangeRequest(Request $request, string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::CHANGE_REQUEST_UPDATE, $project);

        $cr = ChangeRequest::where('project_id', $project->id)->findOrFail($id);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'required|string|max:5000',
            'change_type' => 'required|in:scope,schedule,cost,quality,resource,other',
            'priority' => 'required|in:low,medium,high,urgent',
            'reason' => 'nullable|string|max:2000',
            'impact_analysis' => 'nullable|string|max:5000',
            'estimated_cost_impact' => 'nullable|numeric|min:0',
            'estimated_schedule_impact_days' => 'nullable|integer|min:0',
            'implementation_plan' => 'nullable|string|max:5000',
        ]);

        $this->changeRequestService->upsert($validated, $cr, $user);

        return back()->with('success', 'Đã cập nhật yêu cầu thay đổi.');
    }

    public function submitChangeRequest(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $cr = ChangeRequest::where('project_id', $project->id)->findOrFail($id);

        try {
            $this->changeRequestService->submit($cr, $user);
            return back()->with('success', 'Đã gửi yêu cầu thay đổi để duyệt.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function approveChangeRequest(Request $request, string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::CHANGE_REQUEST_APPROVE, $project);

        $cr = ChangeRequest::where('project_id', $project->id)->findOrFail($id);

        try {
            $this->changeRequestService->approve($cr, $user, $request->input('notes'));
            return back()->with('success', 'Đã duyệt yêu cầu thay đổi.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function revertChangeRequestToDraft(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $isSuperAdmin = method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();

        $cr = ChangeRequest::where('project_id', $project->id)->findOrFail($id);

        if (!$isSuperAdmin && $cr->requested_by !== $user->id && !$user->can(Permissions::CHANGE_REQUEST_REVERT)) {
            return back()->with('error', 'Bạn không có quyền hoàn duyệt yêu cầu này.');
        }

        try {
            $this->changeRequestService->revertToDraft($cr, $user);
            return back()->with('success', 'Đã hoàn duyệt yêu cầu thay đổi.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function rejectChangeRequest(Request $request, string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();

        $cr = ChangeRequest::where('project_id', $project->id)->findOrFail($id);

        try {
            $this->changeRequestService->reject($cr, $user, $request->input('reason', 'Không đồng ý'));
            return back()->with('success', 'Đã từ chối yêu cầu thay đổi.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function implementChangeRequest(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $cr = ChangeRequest::where('project_id', $project->id)->findOrFail($id);

        try {
            $this->changeRequestService->markAsImplemented($cr);
            return back()->with('success', 'Đã đánh dấu đã triển khai.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function destroyChangeRequest(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::CHANGE_REQUEST_DELETE, $project);

        $cr = ChangeRequest::where('project_id', $project->id)->findOrFail($id);
        if (!in_array($cr->status, ['draft', 'cancelled'])) {
            return back()->with('error', 'Chỉ có thể xóa yêu cầu ở trạng thái nháp hoặc đã hủy.');
        }
        $cr->delete();
        return back()->with('success', 'Đã xóa yêu cầu thay đổi.');
    }

    // ===================================================================
    // SUB-ITEM CRUD — Risks
    // ===================================================================

    public function storeRisk(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::PROJECT_RISK_CREATE, $project);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'category' => 'required|in:schedule,cost,quality,scope,resource,technical,external,other',
            'probability' => 'required|in:very_low,low,medium,high,very_high',
            'impact' => 'required|in:very_low,low,medium,high,very_high',
            'risk_type' => 'nullable|in:threat,opportunity',
            'mitigation_plan' => 'nullable|string|max:5000',
            'contingency_plan' => 'nullable|string|max:5000',
            'owner_id' => 'nullable|exists:users,id',
            'target_resolution_date' => 'nullable|date',
        ]);

        $this->riskService->upsert(array_merge($validated, ['project_id' => $project->id]), null, $user);

        return back()->with('success', 'Đã thêm rủi ro.');
    }

    public function updateRisk(Request $request, string $projectId, string $riskId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::PROJECT_RISK_UPDATE, $project);

        $risk = ProjectRisk::where('project_id', $project->id)->findOrFail($riskId);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'category' => 'required|in:schedule,cost,quality,scope,resource,technical,external,other',
            'probability' => 'required|in:very_low,low,medium,high,very_high',
            'impact' => 'required|in:very_low,low,medium,high,very_high',
            'status' => 'nullable|in:identified,analyzed,mitigated,monitored,closed',
            'risk_type' => 'nullable|in:threat,opportunity',
            'mitigation_plan' => 'nullable|string|max:5000',
            'contingency_plan' => 'nullable|string|max:5000',
            'owner_id' => 'nullable|exists:users,id',
            'target_resolution_date' => 'nullable|date',
        ]);

        $this->riskService->upsert($validated, $risk, $user);

        return back()->with('success', 'Đã cập nhật rủi ro.');
    }

    public function resolveRisk(string $projectId, string $riskId)
    {
        $project = Project::findOrFail($projectId);
        $risk = ProjectRisk::where('project_id', $project->id)->findOrFail($riskId);

        $this->riskService->resolve($risk);

        return back()->with('success', 'Đã đánh dấu rủi ro đã xử lý.');
    }

    public function destroyRisk(string $projectId, string $riskId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::PROJECT_RISK_DELETE, $project);

        ProjectRisk::where('project_id', $project->id)->findOrFail($riskId)->delete();
        return back()->with('success', 'Đã xóa rủi ro.');
    }

    // ===================================================================
    // SUB-ITEM CRUD — Tasks (Tiến độ dự án)
    // ===================================================================

    public function storeTask(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::PROJECT_TASK_CREATE, $project);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'parent_id' => 'nullable|exists:project_tasks,id',
            'phase_id' => 'nullable|exists:project_phases,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'duration' => 'nullable|numeric|min:0',
            'priority' => 'nullable|in:low,medium,high,urgent',
            'status' => 'nullable|in:not_started,in_progress,completed,delayed,on_hold',
            'progress_percentage' => 'nullable|numeric|min:0|max:100',
            'assigned_to' => 'nullable|exists:users,id',
        ]);

        try {
            $this->taskService->upsert(
                array_merge($validated, ['project_id' => $project->id]),
                null,
                $user
            );
            return back()->with('success', 'Đã thêm công việc.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi khi thêm công việc: ' . $e->getMessage());
        }
    }

    public function updateTask(Request $request, string $projectId, string $taskId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::PROJECT_TASK_UPDATE, $project);

        $task = \App\Models\ProjectTask::where('project_id', $project->id)->findOrFail($taskId);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'parent_id' => 'nullable|exists:project_tasks,id',
            'phase_id' => 'nullable|exists:project_phases,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'duration' => 'nullable|numeric|min:0',
            'priority' => 'nullable|in:low,medium,high,urgent',
            'status' => 'nullable|in:not_started,in_progress,completed,delayed,on_hold',
            'progress_percentage' => 'nullable|numeric|min:0|max:100',
            'assigned_to' => 'nullable|exists:users,id',
        ]);

        try {
            $this->taskService->upsert($validated, $task, $user);
            return back()->with('success', 'Đã cập nhật công việc.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi khi cập nhật công việc: ' . $e->getMessage());
        }
    }

    public function destroyTask(string $projectId, string $taskId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::PROJECT_TASK_DELETE, $project);

        $task = \App\Models\ProjectTask::where('project_id', $project->id)->findOrFail($taskId);

        try {
            $this->taskService->delete($task);
            return back()->with('success', 'Đã xóa công việc.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi khi xóa công việc: ' . $e->getMessage());
        }
    }

    public function recalculateAllTasks(string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::PROJECT_TASK_UPDATE, $project);

        try {
            $this->taskService->recalculateProject($project->id);
            return response()->json(['message' => 'Đã tính toán lại toàn bộ tiến độ công việc']);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Lỗi khi tính toán lại tiến độ: ' . $e->getMessage()
            ], 500);
        }
    }

    // ===================================================================
    // SUB-ITEM CRUD — Contract
    // ===================================================================

    public function storeContract(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::CONTRACT_CREATE, $project);

        $validated = $request->validate([
            'contract_value' => 'required|numeric|min:0',
            'signed_date' => 'nullable|date',
            'status' => 'nullable|string',
        ]);

        try {
            $contract = $this->contractService->upsert(
                array_merge($validated, ['project_id' => $project->id]),
                null,
                $user
            );

            // Handle file uploads
            $this->attachFilesToEntity($request, $contract, "contracts/{$project->id}", true);

            return back()->with('success', 'Đã tạo hợp đồng.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function updateContract(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::CONTRACT_UPDATE, $project);

        $contract = Contract::where('project_id', $project->id)->firstOrFail();

        if ($contract->status === 'approved' && !($user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin())) {
            return back()->with('error', 'Hợp đồng đã được duyệt, không thể chỉnh sửa.');
        }
        $validated = $request->validate([
            'contract_value' => 'sometimes|numeric|min:0',
            'signed_date' => 'nullable|date',
            'status' => 'nullable|string',
        ]);

        try {
            $this->contractService->upsert($validated, $contract, $user);

            // Handle file deletions
            $this->attachmentService->handleDeletedRequest($request, $contract);

            // Handle file uploads during update
            $this->attachFilesToEntity($request, $contract, "contracts/{$project->id}", false);

            return back()->with('success', 'Đã cập nhật hợp đồng.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * CRM: Đính kèm file vào Hợp đồng
     */
    public function attachFilesToContract(Request $request, string $projectId, string $contractId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::CONTRACT_UPDATE, $project);

        $contract = Contract::where('project_id', $project->id)->findOrFail($contractId);
        $count = $this->attachFilesToEntity($request, $contract, "contracts/{$project->id}/{$contractId}");
        return back()->with('success', "Đã đính kèm {$count} file vào hợp đồng.");
    }

    /**
     * Hoàn duyệt hợp đồng về trạng thái nháp
     */
    public function revertContractToDraft(string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::CONTRACT_REVERT, $project);

        $contract = Contract::where('project_id', $project->id)->firstOrFail();

        $revertibleStatuses = ['pending_customer_approval', 'approved', 'rejected', 'confirmed', 'signed'];
        if (!in_array($contract->status, $revertibleStatuses)) {
            return back()->with('error', 'Không thể hoàn duyệt hợp đồng ở trạng thái hiện tại.');
        }

        $contract->update([
            'status' => 'draft',
            'approved_by' => null,
            'approved_at' => null,
            'rejected_reason' => null,
        ]);

        return back()->with('success', 'Đã hoàn duyệt hợp đồng về trạng thái nháp.');
    }

    // ===================================================================
    // SUB-ITEM CRUD — Subcontractors (Gap 1)
    // ===================================================================

    public function storeSubcontractor(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_CREATE, $project);

        $validated = $request->validate([
            'global_subcontractor_id' => 'nullable|exists:global_subcontractors,id',
            'name' => 'required_without:global_subcontractor_id|string|max:255',
            'category' => 'nullable|string|max:255',
            'bank_name' => 'nullable|string|max:255',
            'bank_account_number' => 'nullable|string|max:255',
            'bank_account_name' => 'nullable|string|max:255',
            'total_quote' => 'required|numeric|min:0',
            'progress_start_date' => 'nullable|date',
            'progress_end_date' => 'nullable|date|after_or_equal:progress_start_date',
            'progress_status' => ['nullable', 'in:not_started,in_progress,completed,delayed'],
            'create_cost' => 'nullable|boolean',
            'cost_group_id' => 'nullable|exists:cost_groups,id',
        ]);

        // Pull from global subcontractor if selected
        if (!empty($validated['global_subcontractor_id'])) {
            $gs = GlobalSubcontractor::findOrFail($validated['global_subcontractor_id']);
            $validated['name'] = $gs->name;
            $validated['bank_name'] = $validated['bank_name'] ?? $gs->bank_name;
            $validated['bank_account_number'] = $validated['bank_account_number'] ?? $gs->bank_account_number;
            $validated['bank_account_name'] = $validated['bank_account_name'] ?? $gs->bank_account_name;
        }

        try {
            $subData = collect($validated)->except(['create_cost', 'cost_group_id'])->toArray();
            $subcontractor = $this->subcontractorService->upsert(
                array_merge($subData, ['project_id' => $project->id]),
                null,
                $user
            );

            if ($request->input('create_cost') && $request->input('cost_group_id')) {
                \App\Models\Cost::create([
                    'project_id' => $project->id,
                    'subcontractor_id' => $subcontractor->id,
                    'name' => "Hợp đồng thầu phụ: " . $subcontractor->name,
                    'amount' => 0, // Placeholder — thanh toán thực tế sẽ qua phiếu SubcontractorPayment
                    'cost_date' => $subcontractor->progress_start_date ?: now(),
                    'cost_group_id' => $request->input('cost_group_id'),
                    'category' => 'other',
                    'status' => 'pending',
                    'created_by' => $user->id,
                ]);
            }

            // Handle file uploads
            $this->attachFilesToEntity($request, $subcontractor, "subcontractors/{$project->id}/{$subcontractor->id}", false);

            return back()->with('success', 'Đã thêm nhà thầu phụ.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function updateSubcontractor(Request $request, string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_UPDATE, $project);

        $sub = Subcontractor::where('project_id', $project->id)->findOrFail($id);
        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'category' => 'nullable|string|max:255',
            'bank_name' => 'nullable|string|max:255',
            'bank_account_number' => 'nullable|string|max:255',
            'bank_account_name' => 'nullable|string|max:255',
            'total_quote' => 'sometimes|numeric|min:0',
            'progress_start_date' => 'nullable|date',
            'progress_end_date' => 'nullable|date',
            'progress_status' => ['sometimes', 'in:not_started,in_progress,completed,delayed'],
            'create_cost' => 'nullable|boolean',
            'cost_group_id' => 'nullable|exists:cost_groups,id',
        ]);

        try {
            DB::beginTransaction();

            $subData = collect($validated)->except(['create_cost', 'cost_group_id'])->toArray();
            $this->subcontractorService->upsert($subData, $sub, $user);

            // Sync Cost record:
            if ($request->input('create_cost') && $request->input('cost_group_id')) {
                $cost = \App\Models\Cost::where('subcontractor_id', $sub->id)->first();
                if ($cost) {
                    $cost->update([
                        'cost_group_id' => $request->input('cost_group_id'),
                        'name' => "Hợp đồng thầu phụ: " . $sub->name,
                        // Không đồng bộ amount từ total_quote — giá trị thực tế qua phiếu thanh toán
                    ]);
                } else {
                    \App\Models\Cost::create([
                        'project_id' => $sub->project_id,
                        'subcontractor_id' => $sub->id,
                        'name' => "Hợp đồng thầu phụ: " . $sub->name,
                        'amount' => 0, // Placeholder — thanh toán thực tế sẽ qua phiếu SubcontractorPayment
                        'cost_date' => $sub->progress_start_date ?: now(),
                        'cost_group_id' => $request->input('cost_group_id'),
                        'category' => 'other',
                        'status' => 'draft',
                        'created_by' => $user->id,
                    ]);
                }
            } else {
                \App\Models\Cost::where('subcontractor_id', $sub->id)->delete();
            }

            // Handle file deletions
            $this->attachmentService->handleDeletedRequest($request, $sub);

            // Handle file uploads on update
            $this->attachFilesToEntity($request, $sub, "subcontractors/{$project->id}/{$sub->id}", false);

            DB::commit();
            return back()->with('success', 'Đã cập nhật nhà thầu phụ.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function approveSubcontractor(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $admin = auth('admin')->user();
        $this->crmRequire($admin, Permissions::SUBCONTRACTOR_APPROVE, $project);

        $sub = Subcontractor::where('project_id', $project->id)->findOrFail($id);

        try {
            $this->subcontractorService->approve($sub, null); // Pass null as User to match current admin logic
            if ($sub->progress_status === 'not_started' || empty($sub->progress_status)) {
                $sub->progress_status = 'in_progress';
                if (!$sub->progress_start_date) {
                    $sub->progress_start_date = now()->toDateString();
                }
                $sub->save();
            }
            return back()->with('success', 'Đã duyệt và bắt đầu thi công nhà thầu phụ.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * Chuyển trạng thái tiến độ thi công của NTP (not_started, in_progress, completed, delayed)
     */
    public function updateSubcontractorProgressStatus(Request $request, string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $admin = auth('admin')->user();
        $this->crmRequire($admin, Permissions::SUBCONTRACTOR_UPDATE, $project);

        $sub = Subcontractor::where('project_id', $project->id)->findOrFail($id);
        $isSettle = $request->input('progress_status') === 'completed';
        $validated = $request->validate(array_merge([
            'progress_status' => 'required|in:not_started,in_progress,completed,delayed',
        ], $isSettle ? [
            'total_quote' => 'required|numeric|min:' . (float) $sub->total_paid,
            'files' => 'required|array|min:1',
            'files.*' => 'required|file|max:102400',
        ] : []));

        try {
            $status = $validated['progress_status'];
            DB::transaction(function () use ($request, $project, $sub, $admin, &$status, $validated) {
                if ($status === 'in_progress') {
                    $sub->progress_status = 'in_progress';
                    $sub->progress_end_date = null;
                    $sub->progress_start_date = $sub->progress_start_date ?: now()->toDateString();
                    if (!$sub->approved_at) {
                        $sub->approved_at = now();
                        $sub->approved_by = $admin->id ?? null;
                    }
                } elseif ($status === 'completed') {
                    $sub->total_quote = (float) $validated['total_quote'];
                    $sub->progress_end_date = $sub->progress_end_date ?: now()->toDateString();
                    $status = ((float) $sub->total_paid >= (float) $sub->total_quote) ? 'completed' : 'in_progress';
                    $sub->progress_status = $status;
                    $sub->save();
                    $request->merge(['description' => 'settlement']);
                    $this->attachmentService->handleCrmUpload($request, $sub, "subcontractors/{$project->id}/{$sub->id}", false);
                    $pending = (float) $sub->payments()->whereNotIn('status', ['rejected', 'cancelled', 'paid'])->sum('amount');
                    $remaining = round((float) $sub->total_quote - (float) $sub->total_paid - $pending, 2);
                    if ($remaining > 0) {
                        $payment = $this->financialService->upsertSubPayment([
                            'project_id' => $project->id, 'subcontractor_id' => $sub->id, 'payment_stage' => 'Quyết toán',
                            'amount' => $remaining, 'payment_date' => now()->toDateString(),
                            'payment_method' => 'bank_transfer', 'description' => 'Phiếu thanh toán quyết toán cuối công trình',
                        ], null, $admin);
                        $request->merge(['description' => null]);
                        $this->attachmentService->handleCrmUpload($request, $payment, "sub-payments/{$project->id}/{$payment->id}", false);
                        $this->financialService->submitSubPayment($payment, $admin);
                    }
                    return;
                } else {
                    $sub->progress_status = $status;
                }
                $sub->save();
            });

            if ($isSettle && $status !== 'completed') {
                return back()->with('success', 'Đã chốt quyết toán và gửi phiếu thanh toán chờ Kế toán xác nhận.');
            }

            $statusLabels = [
                'not_started' => 'Chưa bắt đầu',
                'in_progress' => 'Đang thi công',
                'completed' => 'Hoàn thành',
                'delayed' => 'Chậm tiến độ',
            ];

            return back()->with('success', 'Đã chuyển trạng thái NTP sang: ' . ($statusLabels[$status] ?? $status));
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * CRM: Hoàn duyệt nhà thầu phụ (approved → draft)
     */
    public function revertSubcontractorToDraft(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $admin = auth('admin')->user();
        $this->crmRequire($admin, Permissions::SUBCONTRACTOR_REVERT, $project);

        $sub = Subcontractor::where('project_id', $project->id)->findOrFail($id);

        try {
            $this->subcontractorService->revertToDraft($sub);
            return back()->with('success', 'Đã đưa nhà thầu phụ về trạng thái nháp.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function destroySubcontractor(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_DELETE, $project);

        $sub = Subcontractor::where('project_id', $project->id)->findOrFail($id);

        try {
            $this->subcontractorService->delete($sub);
            return back()->with('success', 'Đã xóa nhà thầu phụ.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    // ===================================================================
    // SUB-ITEM CRUD — Subcontractor Payments (Synced from APP)
    // ===================================================================

    public function storeSubPayment(Request $request, string $projectId, string $subId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_PAYMENT_CREATE, $project);

        $sub = Subcontractor::where('project_id', $project->id)->findOrFail($subId);

        $isLabor = $sub->category && trim(mb_strtolower($sub->category)) === 'nhân công';
        if ($isLabor && !$request->hasFile('files')) {
            return back()->with('error', 'Bắt buộc phải tải lên chứng từ/phiếu chi cho nhà thầu phụ thuộc danh mục Nhân công.');
        }

        $validated = $request->validate([
            'payment_stage' => 'nullable|string|max:255',
            'amount' => 'required|numeric|min:0',
            'payment_date' => 'nullable|date',
            'payment_method' => 'required|in:cash,bank_transfer,check,other',
            'reference_number' => 'nullable|string|max:255',
            'description' => 'nullable|string',
        ]);

        try {
            $payment = $this->financialService->upsertSubPayment(
                array_merge($validated, [
                    'project_id' => $project->id,
                    'subcontractor_id' => $sub->id,
                ]),
                null,
                $user
            );

            // Web specific: handle file uploads from request if any
            if ($request->hasFile('files')) {
                $this->attachFilesToEntity($request, $payment, "sub-payments/{$project->id}/{$payment->id}");
            }

            return back()->with('success', 'Đã tạo phiếu thanh toán NTP.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function updateSubPayment(Request $request, string $projectId, string $subId, string $paymentId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_PAYMENT_UPDATE, $project);

        $sub = Subcontractor::where('project_id', $project->id)->findOrFail($subId);
        $payment = SubcontractorPayment::where('project_id', $project->id)->findOrFail($paymentId);

        if ($payment->status !== 'draft') {
            return back()->with('error', 'Chỉ có thể cập nhật phiếu thanh toán ở trạng thái nháp.');
        }

        $isLabor = $sub->category && trim(mb_strtolower($sub->category)) === 'nhân công';
        if ($isLabor && !$request->hasFile('files') && $payment->attachments()->count() === 0) {
            return back()->with('error', 'Bắt buộc phải có ít nhất một chứng từ/phiếu chi cho nhà thầu phụ thuộc danh mục Nhân công.');
        }

        $validated = $request->validate([
            'payment_stage' => 'nullable|string|max:255',
            'amount' => 'required|numeric|min:0',
            'payment_date' => 'nullable|date',
            'payment_method' => 'required|in:cash,bank_transfer,check,other',
            'reference_number' => 'nullable|string|max:255',
            'description' => 'nullable|string',
        ]);

        try {
            $this->financialService->upsertSubPayment(
                array_merge($validated, [
                    'project_id' => $project->id,
                    'subcontractor_id' => $sub->id,
                ]),
                $payment,
                $user
            );

            // Web specific: handle file uploads from request if any
            if ($request->hasFile('files')) {
                $this->attachFilesToEntity($request, $payment, "sub-payments/{$project->id}/{$payment->id}");
            }

            return back()->with('success', 'Đã cập nhật phiếu thanh toán NTP.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function submitSubPayment(Request $request, string $projectId, string $subId, string $paymentId)
    {
        $project = Project::findOrFail($projectId);
        $payment = SubcontractorPayment::where('project_id', $project->id)->findOrFail($paymentId);

        try {
            if ($request->filled('comment')) {
                $comment = trim($request->input('comment'));
                $payment->description = ($payment->description ? $payment->description . "\n" : "") . "Hiệu chỉnh: " . $comment;
                $payment->save();
            }
            $this->financialService->submitSubPayment($payment, auth('admin')->user());
            return back()->with('success', 'Đã gửi phiếu chi để duyệt.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function approveSubPayment(string $projectId, string $subId, string $paymentId)
    {
        $project = Project::findOrFail($projectId);
        $admin = auth('admin')->user();
        if (!$this->crmCan($admin, Permissions::SUBCONTRACTOR_PAYMENT_APPROVE, $project)) {
            $this->crmRequire($admin, Permissions::COST_APPROVE_MANAGEMENT, $project);
        }
        $payment = SubcontractorPayment::where('project_id', $project->id)->findOrFail($paymentId);

        try {
            $this->financialService->approveSubPayment($payment, $admin);
            return back()->with('success', 'Đã duyệt phiếu thanh toán NTP.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function rejectSubPayment(Request $request, string $projectId, string $subId, string $paymentId)
    {
        $project = Project::findOrFail($projectId);
        $admin = auth('admin')->user();
        $payment = SubcontractorPayment::where('project_id', $project->id)->findOrFail($paymentId);
        if (!$this->crmCan($admin, Permissions::SUBCONTRACTOR_PAYMENT_APPROVE, $project) && !$this->crmCan($admin, Permissions::SUBCONTRACTOR_PAYMENT_MARK_PAID, $project)) {
            $this->crmRequire($admin, Permissions::COST_APPROVE_MANAGEMENT, $project);
        }
        $reason = trim((string) ($request->input('rejection_reason') ?? $request->input('reason') ?? '')) ?: 'Không đồng ý';

        try {
            $this->financialService->rejectSubPayment($payment, $reason, $admin);
            return back()->with('success', 'Đã từ chối phiếu thanh toán.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function revertSubPaymentToDraft(Request $request, string $projectId, string $subId, string $paymentId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        
        $payment = SubcontractorPayment::where('project_id', $project->id)->findOrFail($paymentId);

        // Permission: Requires dedicated revert permission or being the creator/accountant/BĐH
        $isSuperAdmin = method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();
        $canRevert = $isSuperAdmin 
            || $user->can(Permissions::SUBCONTRACTOR_PAYMENT_REVERT)
            || (in_array($payment->status, ['pending_management_approval', 'rejected', 'paid']) && $payment->created_by === $user->id)
            || ($payment->status === 'paid' && $user->can(Permissions::COST_APPROVE_ACCOUNTANT))
            || ($payment->status === 'pending_management_revert' && $user->can(Permissions::COST_APPROVE_MANAGEMENT));

        if (!$canRevert) {
            return back()->with('error', 'Bạn không có quyền hoàn duyệt phiếu thanh toán này.');
        }

        try {
            $this->financialService->revertSubPaymentToDraft($payment, $user, $request->input('reason'));
            $msg = $payment->status === 'pending_management_revert'
                ? 'Đã gửi yêu cầu hiệu chỉnh chờ BĐH duyệt.'
                : 'Đã đưa phiếu thanh toán về trạng thái nháp.';
            return back()->with('success', $msg);
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function cancelSubPayment(string $projectId, string $subId, string $paymentId)
    {
        $project = Project::findOrFail($projectId);
        $payment = SubcontractorPayment::where('project_id', $project->id)->findOrFail($paymentId);

        if ($payment->status !== 'rejected') {
            return back()->with('error', 'Chỉ có thể hủy thanh toán ở trạng thái từ chối.');
        }

        try {
            $payment->status = 'cancelled';
            $payment->save();
            return back()->with('success', 'Đã xác nhận từ chối và hủy phiếu thanh toán.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function confirmSubPayment(Request $request, string $projectId, string $subId, string $paymentId)
    {
        $project = Project::findOrFail($projectId);
        $admin = auth('admin')->user();
        $this->crmRequire($admin, Permissions::COST_APPROVE_ACCOUNTANT, $project);
        $payment = SubcontractorPayment::where('project_id', $project->id)->findOrFail($paymentId);

        try {
            if ($request->filled('budget_item_id') && is_numeric($request->budget_item_id)) {
                $payment->budget_item_id = $request->budget_item_id;
                $payment->save();
            }

            // Mandatorily attach uploaded files to the payment

            $request->merge(['description' => 'after']);
            $this->attachFilesToEntity($request, $payment, "sub-payments/{$project->id}/{$payment->id}", false);

            if ($request->filled('notes')) {
                $payment->description = ($payment->description ? $payment->description . "\n" : '') . "Kế toán: " . $request->notes;
                $payment->save();
            }

            $this->financialService->processSubPayment($payment, $request->all(), $admin);
            return back()->with('success', 'Đã xác nhận thanh toán thầu phụ.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function destroySubPayment(string $projectId, string $subId, string $paymentId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();

        $payment = SubcontractorPayment::where('project_id', $project->id)->findOrFail($paymentId);
        
        $isSuperAdmin = $user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();
        if ($payment->status === 'cancelled') {
            return back()->with('error', 'Phiếu thanh toán đã hủy không thể xóa.');
        }
        if (!$isSuperAdmin && $payment->status === 'paid') {
            return back()->with('error', 'Không thể xóa phiếu đã thanh toán.');
        }

        $payment->delete();
        return back()->with('success', 'Đã xóa phiếu thanh toán.');
    }

    public function attachFilesToSubcontractor(Request $request, string $projectId, string $subId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_UPDATE, $project);

        $sub = Subcontractor::where('project_id', $project->id)->findOrFail($subId);
        $count = $this->attachFilesToEntity($request, $sub, "subcontractors/{$project->id}/{$subId}");
        return back()->with('success', "Đã đính kèm {$count} file vào NTP.");
    }

    public function storeSubProgress(Request $request, string $projectId, string $subId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_UPDATE, $project);

        $sub = Subcontractor::where('project_id', $project->id)->findOrFail($subId);

        $validated = $request->validate([
            'progress_date' => 'required|date',
            'planned_progress' => 'nullable|numeric|min:0|max:100',
            'actual_progress' => 'required|numeric|min:0|max:100',
            'completed_volume' => 'nullable|numeric|min:0',
            'volume_unit' => 'nullable|string|max:20',
            'work_description' => 'nullable|string',
            'next_week_plan' => 'nullable|string',
            'issues_and_risks' => 'nullable|string',
            'status' => 'nullable|in:on_schedule,delayed,ahead_of_schedule,at_risk',
        ]);

        try {
            $progress = $this->subcontractorService->upsertProgress(
                array_merge($validated, [
                    'project_id' => $project->id,
                    'subcontractor_id' => $sub->id,
                ]),
                null,
                $user
            );

            if ($request->hasFile('files')) {
                $this->attachFilesToEntity($request, $progress, "subcontractor-progress/{$project->id}/{$progress->id}");
            }

            return back()->with('success', 'Đã lưu báo cáo tiến độ nhà thầu phụ.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function updateSubProgress(Request $request, string $projectId, string $subId, string $progressId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_UPDATE, $project);

        $sub = Subcontractor::where('project_id', $project->id)->findOrFail($subId);
        $progress = \App\Models\SubcontractorProgress::where('project_id', $project->id)->where('subcontractor_id', $sub->id)->findOrFail($progressId);

        $validated = $request->validate([
            'progress_date' => 'required|date',
            'planned_progress' => 'nullable|numeric|min:0|max:100',
            'actual_progress' => 'required|numeric|min:0|max:100',
            'completed_volume' => 'nullable|numeric|min:0',
            'volume_unit' => 'nullable|string|max:20',
            'work_description' => 'nullable|string',
            'next_week_plan' => 'nullable|string',
            'issues_and_risks' => 'nullable|string',
            'status' => 'nullable|in:on_schedule,delayed,ahead_of_schedule,at_risk',
        ]);

        try {
            $this->subcontractorService->upsertProgress($validated, $progress, $user);

            if ($request->hasFile('files')) {
                $this->attachFilesToEntity($request, $progress, "subcontractor-progress/{$project->id}/{$progress->id}");
            }

            return back()->with('success', 'Đã cập nhật tiến độ nhà thầu phụ.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function verifySubProgress(Request $request, string $projectId, string $subId, string $progressId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_APPROVE, $project);

        $sub = Subcontractor::where('project_id', $project->id)->findOrFail($subId);
        $progress = \App\Models\SubcontractorProgress::where('project_id', $project->id)->where('subcontractor_id', $sub->id)->findOrFail($progressId);

        try {
            $this->subcontractorService->verifyProgress($progress, $user);
            return back()->with('success', 'Đã duyệt báo cáo tiến độ nhà thầu phụ.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function destroySubProgress(Request $request, string $projectId, string $subId, string $progressId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_DELETE, $project);

        $sub = Subcontractor::where('project_id', $project->id)->findOrFail($subId);
        $progress = \App\Models\SubcontractorProgress::where('project_id', $project->id)->where('subcontractor_id', $sub->id)->findOrFail($progressId);

        if ($progress->verified_at) {
            return back()->with('error', 'Không thể xóa báo cáo tiến độ đã được xác nhận.');
        }

        try {
            $progress->delete();
            return back()->with('success', 'Đã xóa báo cáo tiến độ.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    // ===================================================================
    // SUB-ITEM CRUD — Additional Costs (Gap 2)
    // ===================================================================

    public function storeAdditionalCost(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::ADDITIONAL_COST_CREATE, $project);

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0',
            'description' => 'required|string|max:1000',
            'status' => 'nullable|in:draft,pending_approval',
            'defect_id' => 'nullable|exists:defects,id',
            'task_id' => 'nullable|exists:project_tasks,id',
        ]);

        DB::beginTransaction();
        try {
            $cost = AdditionalCost::create([
                'project_id' => $project->id,
                'proposed_by' => $user->id,
                'status' => $validated['status'] ?? 'draft',
                'amount' => $validated['amount'],
                'description' => $validated['description'],
                'defect_id' => $validated['defect_id'] ?? null,
                'task_id' => $validated['task_id'] ?? null,
            ]);

            // Handle file uploads if any
            $this->attachFilesToEntity($request, $cost, "additional-costs/{$project->id}/{$cost->id}", true);

            DB::commit();
            return back()->with('success', 'Đã tạo chi phí phát sinh.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi khi tạo chi phí phát sinh: ' . $e->getMessage());
        }
    }

    public function updateAdditionalCost(Request $request, string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::ADDITIONAL_COST_UPDATE, $project);

        $cost = AdditionalCost::where('project_id', $project->id)->findOrFail($id);
        if (!in_array($cost->status, ['draft', 'rejected'])) {
            return back()->with('error', 'Chỉ có thể cập nhật chi phí phát sinh khi ở trạng thái Nháp hoặc Bị từ chối.');
        }

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0',
            'description' => 'required|string|max:1000',
            'status' => 'nullable|in:draft,pending_approval',
            'defect_id' => 'nullable|exists:defects,id',
            'task_id' => 'nullable|exists:project_tasks,id',
        ]);

        DB::beginTransaction();
        try {
            $cost->update([
                'amount' => $validated['amount'],
                'description' => $validated['description'],
                'status' => $validated['status'] ?? $cost->status,
                'defect_id' => $validated['defect_id'] ?? $cost->defect_id,
                'task_id' => $validated['task_id'] ?? $cost->task_id,
            ]);

            // Clean up old status metadata if sending for approval again
            if (($validated['status'] ?? null) === 'pending_approval') {
                $cost->rejected_reason = null;
                $cost->save();
            }

            // Handle file attachments
            $this->attachmentService->handleDeletedRequest($request, $cost);
            $this->attachFilesToEntity($request, $cost, "additional-costs/{$project->id}/{$cost->id}", false);

            DB::commit();
            return back()->with('success', 'Đã cập nhật chi phí phát sinh.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi cập nhật chi phí phát sinh: ' . $e->getMessage());
        }
    }

    public function submitAdditionalCost(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::ADDITIONAL_COST_UPDATE, $project);

        $cost = AdditionalCost::where('project_id', $project->id)->findOrFail($id);
        if ($cost->status !== 'draft') {
            return back()->with('error', 'Chỉ có thể gửi duyệt từ trạng thái Nháp.');
        }

        $cost->status = 'pending_approval';
        $cost->save();

        return back()->with('success', 'Đã gửi duyệt chi phí phát sinh.');
    }

    public function approveAdditionalCost(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $admin = auth('admin')->user();
        $this->crmRequire($admin, Permissions::ADDITIONAL_COST_APPROVE, $project);

        $cost = AdditionalCost::where('project_id', $project->id)->findOrFail($id);
        if (!in_array($cost->status, ['pending_approval', 'pending'])) {
            return back()->with('error', 'CP phát sinh không ở trạng thái chờ duyệt.');
        }

        DB::beginTransaction();
        try {
            $cost->status = 'approved';
            // Don't set approved_by — FK constraint to users table, Admin ID would violate it
            $cost->approved_at = now();
            // Giữ cố định contract_value gốc, không cộng CP phát sinh vào hợp đồng để tránh nhân đôi doanh thu
            $cost->save();
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi duyệt CP phát sinh: ' . $e->getMessage());
        }

        return back()->with('success', 'Đã duyệt chi phí phát sinh.');
    }

    public function rejectAdditionalCost(Request $request, string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $admin = auth('admin')->user();
        $this->crmRequire($admin, Permissions::ADDITIONAL_COST_REJECT, $project);

        $cost = AdditionalCost::where('project_id', $project->id)->findOrFail($id);
        if (!in_array($cost->status, ['pending_approval', 'pending'])) {
            return back()->with('error', 'CP phát sinh không ở trạng thái chờ duyệt.');
        }
        $validated = $request->validate(['rejected_reason' => 'required|string|max:500']);
        $cost->reject($validated['rejected_reason'], $admin);
        return back()->with('success', 'Đã từ chối chi phí phát sinh.');
    }

    public function destroyAdditionalCost(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::ADDITIONAL_COST_DELETE, $project);

        $cost = AdditionalCost::where('project_id', $project->id)->findOrFail($id);
        
        $isSuperAdmin = $user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();
        if (!$isSuperAdmin && !in_array($cost->status, ['draft', 'pending_approval', 'rejected', 'approved'])) {
            return back()->with('error', 'Chỉ xóa được CP phát sinh ở trạng thái Nháp, Chờ duyệt hoặc Bị từ chối.');
        }

        DB::beginTransaction();
        try {
            $cost->delete();
            DB::commit();
            return back()->with('success', 'Đã xóa chi phí phát sinh.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi khi xóa chi phí phát sinh: ' . $e->getMessage());
        }
    }

    public function revertAdditionalCostToDraft(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::ADDITIONAL_COST_REVERT, $project);

        $cost = AdditionalCost::where('project_id', $project->id)->findOrFail($id);
        if (!in_array($cost->status, ['approved', 'rejected', 'pending_approval', 'pending'])) {
            return back()->with('error', 'Trạng thái hiện tại không thể hoàn duyệt.');
        }

        DB::beginTransaction();
        try {
            $cost->status = 'draft';
            $cost->approved_at = null;
            $cost->rejected_reason = null;
            $cost->save();

            DB::commit();
            return back()->with('success', 'Đã chuyển chi phí phát sinh về trạng thái Nháp.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi hoàn duyệt CP phát sinh: ' . $e->getMessage());
        }
    }


    // ===================================================================
    // SUB-ITEM CRUD — Budgets (Gap 3)
    // ===================================================================

    public function storeBudget(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::BUDGET_CREATE, $project);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'budget_date' => 'required|date',
            'version' => 'nullable|string|max:20',
            'notes' => 'nullable|string',
            'contract_value' => 'nullable|numeric|min:0',
            'profit_percentage' => 'nullable|numeric|min:0',
            'profit_amount' => 'nullable|numeric|min:0',
            'items' => 'required|array|min:1',
            'items.*.name' => 'required|string|max:255',
            'items.*.estimated_amount' => 'required|numeric|min:0',
            'items.*.cost_group_id' => 'nullable|exists:cost_groups,id',
            'items.*.percentage' => 'nullable|numeric|min:0',
        ]);

        try {
            $this->budgetService->upsert([
                'project_id' => $project->id,
                ...$validated,
            ], null, $user);

            return back()->with('success', 'Đã tạo ngân sách.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function updateBudget(Request $request, string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::BUDGET_UPDATE, $project);

        $budget = ProjectBudget::where('project_id', $project->id)->findOrFail($id);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'budget_date' => 'required|date',
            'version' => 'nullable|string|max:20',
            'notes' => 'nullable|string',
            'contract_value' => 'nullable|numeric|min:0',
            'profit_percentage' => 'nullable|numeric|min:0',
            'profit_amount' => 'nullable|numeric|min:0',
            'items' => 'required|array|min:1',
            'items.*.name' => 'required|string|max:255',
            'items.*.estimated_amount' => 'required|numeric|min:0',
            'items.*.cost_group_id' => 'nullable|exists:cost_groups,id',
            'items.*.percentage' => 'nullable|numeric|min:0',
        ]);

        try {
            $this->budgetService->upsert([
                'project_id' => $project->id,
                ...$validated,
            ], $budget, $user);

            return back()->with('success', 'Đã cập nhật ngân sách.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function submitBudget(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::BUDGET_UPDATE, $project);

        $budget = ProjectBudget::where('project_id', $project->id)->findOrFail($id);

        if (!in_array($budget->status, ['draft', 'rejected'])) {
            return back()->with('error', 'Chỉ có thể gửi duyệt ngân sách ở trạng thái Nháp hoặc Bị từ chối.');
        }

        $budget->update(['status' => 'pending_approval']);

        return back()->with('success', "Đã gửi duyệt ngân sách \"{$budget->name}\"");
    }

    /**
     * CRM: Hoàn duyệt ngân sách (approved/pending → draft)
     */
    public function recalculateBudget(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $budget = ProjectBudget::where('project_id', $project->id)->findOrFail($id);
        
        $syncService = app(\App\Services\BudgetSyncService::class);
        $syncService->syncBudget($budget);

        return back()->with('success', 'Đã cập nhật lại số liệu ngân sách.');
    }

    public function revertBudgetToDraft(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::BUDGET_REVERT, $project);

        $budget = ProjectBudget::where('project_id', $project->id)->findOrFail($id);

        try {
            $this->budgetService->revertToDraft($budget);
            return back()->with('success', 'Đã đưa ngân sách về trạng thái nháp.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function approveBudgetManual(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::BUDGET_APPROVE, $project);

        $budget = ProjectBudget::where('project_id', $project->id)->findOrFail($id);

        try {
            $this->budgetService->approve($budget, $user);
            return back()->with('success', 'Đã duyệt ngân sách.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function rejectBudget(Request $request, string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::BUDGET_APPROVE, $project);

        $budget = ProjectBudget::where('project_id', $project->id)->findOrFail($id);

        $request->validate(['rejected_reason' => 'required|string|max:500']);

        $budget->update([
            'status' => 'rejected',
            'rejected_reason' => $request->rejected_reason
        ]);

        return back()->with('success', "Đã từ chối ngân sách \"{$budget->name}\"");
    }

    public function activateBudget(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::BUDGET_APPROVE, $project);

        $budget = ProjectBudget::where('project_id', $project->id)->findOrFail($id);

        if ($budget->status !== 'approved') {
            return back()->with('error', 'Chỉ có thể áp dụng ngân sách đã được duyệt.');
        }

        // Lưu trữ các ngân sách đang active khác nếu cần? 
        // Thường chỉ 1 ngân sách active tại 1 thời điểm.
        ProjectBudget::where('project_id', $project->id)
            ->where('status', 'active')
            ->update(['status' => 'archived']);

        $budget->update(['status' => 'active']);

        return back()->with('success', "Đã áp dụng ngân sách \"{$budget->name}\" thành công.");
    }


    public function destroyBudget(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::BUDGET_DELETE, $project);

        $budget = ProjectBudget::where('project_id', $project->id)->findOrFail($id);
        if (in_array($budget->status, ['active', 'archived'])) {
            return back()->with('error', 'Không thể xóa ngân sách đã kích hoạt.');
        }
        $budget->delete();
        return back()->with('success', 'Đã xóa ngân sách.');
    }

    // ===================================================================
    // SUB-ITEM CRUD — Invoices (Gap 4)
    // ===================================================================

    public function storeInvoice(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::INVOICE_CREATE, $project);

        $validated = $request->validate([
            'invoice_date' => 'required|date',
            'cost_group_id' => 'nullable|exists:cost_groups,id',
            'subtotal' => 'required|numeric|min:0',
            'tax_amount' => 'nullable|numeric|min:0',
            'discount_amount' => 'nullable|numeric|min:0',
            'description' => 'nullable|string|max:2000',
            'notes' => 'nullable|string|max:2000',
        ]);

        $totalAmount = $validated['subtotal'] + ($validated['tax_amount'] ?? 0) - ($validated['discount_amount'] ?? 0);

        DB::beginTransaction();
        try {
            $invoice = Invoice::create([
                'project_id' => $project->id,
                'customer_id' => $project->customer_id,
                'total_amount' => $totalAmount,
                'created_by' => $user->id,
                ...$validated,
            ]);

            // Handle file uploads - MANDATORY
            $this->attachFilesToEntity($request, $invoice, "invoices/{$project->id}/{$invoice->id}", true);

            DB::commit();
            return back()->with('success', 'Đã tạo hóa đơn/chi phí.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi khi tạo hóa đơn: ' . $e->getMessage());
        }
    }

    public function updateInvoice(Request $request, string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::INVOICE_UPDATE, $project);

        $invoice = Invoice::where('project_id', $project->id)->findOrFail($id);
        $validated = $request->validate([
            'invoice_date' => 'sometimes|date',
            'cost_group_id' => 'nullable|exists:cost_groups,id',
            'subtotal' => 'sometimes|numeric|min:0',
            'tax_amount' => 'nullable|numeric|min:0',
            'discount_amount' => 'nullable|numeric|min:0',
            'description' => 'nullable|string|max:2000',
            'notes' => 'nullable|string|max:2000',
        ]);

        if (array_key_exists('subtotal', $validated) || array_key_exists('tax_amount', $validated) || array_key_exists('discount_amount', $validated)) {
            $subtotal = $validated['subtotal'] ?? $invoice->subtotal;
            $tax = $validated['tax_amount'] ?? $invoice->tax_amount;
            $discount = $validated['discount_amount'] ?? $invoice->discount_amount;
            $validated['total_amount'] = $subtotal + $tax - $discount;
        }

        DB::beginTransaction();
        try {
            $invoice->update($validated);

            // Handle file deletions
            $this->attachmentService->handleDeletedRequest($request, $invoice);

            // Handle file uploads during update
            $this->attachFilesToEntity($request, $invoice, "invoices/{$project->id}", false);

            DB::commit();
            return back()->with('success', 'Đã cập nhật hóa đơn.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi khi cập nhật hóa đơn: ' . $e->getMessage());
        }
    }

    public function destroyInvoice(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::INVOICE_DELETE, $project);

        Invoice::where('project_id', $project->id)->findOrFail($id)->delete();
        return back()->with('success', 'Đã xóa hóa đơn.');
    }

    // ===================================================================
    // SUB-ITEM CRUD — Acceptance Stages (Gap 5)
    // ===================================================================

    public function storeAcceptance(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::ACCEPTANCE_CREATE, $project);

        // Cast string "null" from FormData to actual null
        foreach (['description', 'acceptance_template_id'] as $field) {
            if ($request->input($field) === 'null') {
                $request->merge([$field => null]);
            }
        }

        $validated = $request->validate([
            'task_id' => 'required|exists:project_tasks,id',
            'acceptance_template_id' => 'nullable|exists:acceptance_templates,id',
            'name' => 'nullable|string|max:255',
            'description' => 'nullable|string',
        ]);

        $task = \App\Models\ProjectTask::where('project_id', $project->id)->findOrFail($validated['task_id']);

        if (\App\Models\Acceptance::where('task_id', $task->id)->exists()) {
            return back()->with('error', 'Hạng mục này đã có phiếu nghiệm thu.');
        }

        if (empty($validated['name'])) {
            $validated['name'] = $task->name;
        }

        DB::beginTransaction();
        try {
            $acceptance = \App\Models\Acceptance::create([
                'uuid' => \Illuminate\Support\Str::uuid()->toString(),
                'project_id' => $project->id,
                'task_id' => $task->id,
                'acceptance_template_id' => $validated['acceptance_template_id'] ?? null,
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'order' => $project->acceptances()->max('order') + 1,
            ]);

            $this->attachFilesToEntity($request, $acceptance, "acceptances/{$project->id}/{$acceptance->id}", false);

            DB::commit();
            return back()->with('success', 'Đã tạo phiếu nghiệm thu.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi khi tạo phiếu nghiệm thu: ' . $e->getMessage());
        }
    }

    public function updateAcceptance(Request $request, string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::ACCEPTANCE_UPDATE, $project);

        $acceptance = \App\Models\Acceptance::where('project_id', $project->id)->findOrFail($id);

        // Cast string "null" from FormData to actual null
        foreach (['description', 'notes', 'acceptance_template_id', 'task_id'] as $field) {
            if ($request->input($field) === 'null') {
                $request->merge([$field => null]);
            }
        }

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'notes' => 'nullable|string',
            'acceptance_template_id' => 'nullable|exists:acceptance_templates,id',
            'task_id' => 'nullable|exists:project_tasks,id',
        ]);

        DB::beginTransaction();
        try {
            $acceptance->update($validated);
            
            $this->attachmentService->handleDeletedRequest($request, $acceptance);
            $this->attachFilesToEntity($request, $acceptance, "acceptances/{$project->id}/{$acceptance->id}", false);

            DB::commit();
            return back()->with('success', 'Đã cập nhật phiếu nghiệm thu.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi khi cập nhật phiếu nghiệm thu: ' . $e->getMessage());
        }
    }

    public function approveAcceptanceSupervisor(Request $request, string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $admin = auth('admin')->user();
        $this->crmRequire($admin, Permissions::ACCEPTANCE_APPROVE_LEVEL_1, $project);

        $acceptance = \App\Models\Acceptance::where('project_id', $project->id)->findOrFail($id);

        try {
            $this->acceptanceService->approve($acceptance, $admin, 1);
            return back()->with('success', 'Giám sát đã xác nhận nghiệm thu.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function approveAcceptanceCustomer(Request $request, string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $admin = auth('admin')->user();
        $this->crmRequire($admin, Permissions::ACCEPTANCE_APPROVE_LEVEL_3, $project);

        $acceptance = \App\Models\Acceptance::where('project_id', $project->id)->findOrFail($id);

        try {
            $this->acceptanceService->approve($acceptance, $admin, 3);
            return back()->with('success', 'Khách hàng đã duyệt nghiệm thu.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function rejectAcceptance(Request $request, string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();

        $acceptance = \App\Models\Acceptance::where('project_id', $project->id)->findOrFail($id);

        $validated = $request->validate([
            'reason' => 'required|string|max:1000',
        ]);

        try {
            $this->acceptanceService->reject($acceptance, $user, $validated['reason']);
            return back()->with('success', 'Đã từ chối phiếu nghiệm thu. Lỗi ghi nhận đã được tự động tạo.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function destroyAcceptance(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::ACCEPTANCE_DELETE, $project);

        $acceptance = \App\Models\Acceptance::where('project_id', $project->id)->findOrFail($id);

        \Illuminate\Support\Facades\DB::transaction(function () use ($acceptance, $project) {
            // Reset associated ProjectTask status & progress if linked
            if ($acceptance->task_id) {
                $task = \App\Models\ProjectTask::find($acceptance->task_id);
                if ($task) {
                    $task->update([
                        'status' => 'in_progress',
                        'progress_percentage' => 0,
                    ]);
                }
            }

            // Delete (Soft Delete) acceptance record
            $acceptance->delete();

            // Recalculate project progress
            if ($project->progress) {
                $project->progress->calculateOverall(true);
            }
        });

        return back()->with('success', 'Đã xóa phiếu nghiệm thu và cập nhật lại tiến độ dự án.');
    }


    // ============ DOCUMENT CRUD ============

    public function storeDocument(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::PROJECT_DOCUMENT_UPLOAD, $project);

        $request->validate([
            'file' => 'required|file|max:20480', // max 20MB
            'description' => 'nullable|string|max:1000',
        ]);

        $file = $request->file('file');
        $path = $file->store('project-documents/' . $project->id, 'public');

        Attachment::create([
            'original_name' => $file->getClientOriginalName(),
            'file_name' => $file->getClientOriginalName(),
            'file_path' => $path,
            'file_url' => '/storage/' . $path,
            'file_size' => $file->getSize(),
            'mime_type' => $file->getClientMimeType(),
            'type' => $file->getClientOriginalExtension(),
            'attachable_type' => Project::class,
            'attachable_id' => $project->id,
            'uploaded_by' => $user->id ?? null,
            'description' => $request->input('description'),
        ]);

        return back()->with('success', 'Đã upload tài liệu.');
    }

    public function updateDocument(Request $request, string $projectId, string $docId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::PROJECT_DOCUMENT_UPLOAD, $project);

        $attachment = Attachment::where('attachable_type', Project::class)
            ->where('attachable_id', $project->id)
            ->findOrFail($docId);

        $validated = $request->validate([
            'description' => 'nullable|string|max:1000',
        ]);

        $attachment->update(['description' => $validated['description'] ?? null]);
        return back()->with('success', 'Đã cập nhật mô tả tài liệu.');
    }

    public function destroyDocument(Request $request, string $projectId, string $docId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::PROJECT_DOCUMENT_DELETE, $project);

        $attachment = Attachment::where('attachable_type', Project::class)
            ->where('attachable_id', $project->id)
            ->findOrFail($docId);

        // Delete file from storage
        if ($attachment->file_path) {
            \Storage::disk('public')->delete($attachment->file_path);
        }

        $attachment->delete();
        return back()->with('success', 'Đã xóa tài liệu.');
    }

    // ============================================
    // PROJECT MATERIALS — Batch Transaction (Giống APP)
    // ============================================

    public function storeMaterialBatch(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::MATERIAL_CREATE, $project);

        $validated = $request->validate([
            'transaction_date' => 'required|date',
            'cost_group_id' => 'required|exists:cost_groups,id',
            'items' => 'required|array|min:1',
            'items.*.material_id' => 'required|exists:materials,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.amount' => 'required|numeric|min:0',
            'items.*.notes' => 'nullable|string|max:500',
        ]);

        $totalAmount = collect($validated['items'])->sum('amount');
        $itemNames = [];

        \DB::transaction(function () use ($project, $validated, $totalAmount, $user, &$itemNames) {
            // 1. Create a project cost entry
            $cost = \App\Models\Cost::create([
                'project_id' => $project->id,
                'name' => 'Chi phí vật liệu - ' . now()->format('d/m/Y'),
                'amount' => $totalAmount,
                'cost_date' => $validated['transaction_date'],
                'cost_group_id' => $validated['cost_group_id'],
                'category' => 'construction_materials',
                'status' => 'draft',
                'created_by' => $user->id ?? null,
            ]);

            // 2. Create material transactions
            foreach ($validated['items'] as $item) {
                $material = \App\Models\Material::find($item['material_id']);
                $itemNames[] = $material->name;

                \App\Models\MaterialTransaction::create([
                    'uuid' => \Illuminate\Support\Str::uuid()->toString(),
                    'material_id' => $item['material_id'],
                    'project_id' => $project->id,
                    'cost_id' => $cost->id,
                    'type' => 'out',
                    'quantity' => -abs($item['quantity']),
                    'unit_price' => $material->unit_price ?? ($item['amount'] / max($item['quantity'], 1)),
                    'total_amount' => $item['amount'],
                    'transaction_date' => $validated['transaction_date'],
                    'notes' => $item['notes'] ?? null,
                    'created_by' => $user->id ?? null,
                    'status' => 'approved',
                    'approved_by' => $user->id ?? null,
                    'approved_at' => now(),
                ]);

                // NOTE: Inventory stock tracking removed — materials module is cost-only
            }
        });

        return back()->with('success', 'Đã ghi nhận ' . count($validated['items']) . ' vật liệu sử dụng: ' . implode(', ', $itemNames));
    }

    // ============================================
    // PROJECT EQUIPMENT — Allocate (Giống APP)
    // ============================================

    public function storeEquipmentAllocation(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::EQUIPMENT_CREATE, $project);

        $validated = $request->validate([
            'equipment_id' => 'required|exists:equipment,id',
            'allocation_type' => 'required|in:rent,buy',
            'quantity' => 'required|integer|min:1',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'notes' => 'nullable|string|max:1000',
            // For buy (owned)
            'manager_id' => 'nullable|exists:users,id',
            'handover_date' => 'nullable|date',
            'return_date' => 'nullable|date',
            // For rent
            'rental_fee' => 'nullable|numeric|min:0',
        ]);

        try {
            $validated['project_id'] = $project->id;
            $this->equipmentService->upsertAllocation($validated, null, $user);
            return back()->with('success', "Đã phân bổ thiết bị thành công.");
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function returnEquipment(Request $request, string $projectId, string $allocationId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::EQUIPMENT_UPDATE, $project);

        $allocation = \App\Models\EquipmentAllocation::where('project_id', $project->id)->findOrFail($allocationId);

        $allocation->update([
            'status' => 'returned',
            'return_date' => now()->toDateString(),
        ]);

        // Check if equipment has other active allocations
        $otherActive = \App\Models\EquipmentAllocation::where('equipment_id', $allocation->equipment_id)
            ->where('id', '!=', $allocation->id)
            ->where('status', 'active')
            ->exists();

        if (!$otherActive) {
            $allocation->equipment->update(['status' => 'available']);
        }

        return back()->with('success', 'Đã hoàn trả thiết bị.');
    }

    // ============================================
    // PROJECT EQUIPMENT RENTAL — Thuê thiết bị (Giống APP)
    // ============================================

    public function updateEquipmentRental(Request $request, string $projectId, string $rentalId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::EQUIPMENT_UPDATE, $project);

        $rental = \App\Models\EquipmentRental::where('project_id', $project->id)->findOrFail($rentalId);

        $validated = $request->validate([
            'equipment_name' => 'required|string|max:255',
            'equipment_id' => 'nullable|exists:equipment,id',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'quantity' => 'nullable|integer|min:1',
            'unit_price' => 'nullable|numeric|min:0',
            'rental_start_date' => 'required|date',
            'rental_end_date' => 'required|date|after_or_equal:rental_start_date',
            'total_cost' => 'required|numeric|min:0',
            'notes' => 'nullable|string',
        ]);

        try {
            $this->equipmentService->upsertRental($validated, $rental, $user);

            $this->attachmentService->handleDeletedRequest($request, $rental);

            // Handle file uploads (append)
            $this->attachFilesToEntity($request, $rental, "equipment-rentals/{$project->id}/{$rental->id}", true);

            return back()->with('success', 'Đã cập nhật phiếu thuê thiết bị.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function storeEquipmentRental(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::EQUIPMENT_CREATE, $project);

        $validated = $request->validate([
            'equipment_name' => 'required|string|max:255',
            'equipment_id' => 'nullable|exists:equipment,id',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'quantity' => 'nullable|integer|min:1',
            'unit_price' => 'nullable|numeric|min:0',
            'rental_start_date' => 'required|date',
            'rental_end_date' => 'required|date|after_or_equal:rental_start_date',
            'total_cost' => 'required|numeric|min:0',
            'notes' => 'nullable|string',
        ]);

        try {
            $validated['project_id'] = $project->id;
            $rental = $this->equipmentService->upsertRental($validated, null, $user);

            // Handle file uploads
            $this->attachFilesToEntity($request, $rental, "equipment-rentals/{$project->id}/{$rental->id}", true);

            return back()->with('success', 'Đã tạo phiếu thuê thiết bị.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function submitEquipmentRental(string $projectId, string $rentalId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::EQUIPMENT_CREATE, $project);

        $rental = \App\Models\EquipmentRental::where('project_id', $project->id)->findOrFail($rentalId);

        try {
            $this->equipmentService->submitRental($rental);
            return back()->with('success', 'Đã gửi phiếu thuê để BĐH duyệt.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function approveRentalManagement(string $projectId, string $rentalId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::COST_APPROVE_MANAGEMENT, $project);

        $rental = \App\Models\EquipmentRental::where('project_id', $project->id)->findOrFail($rentalId);

        if (!in_array($rental->status, ['pending_management', 'pending_management_revert'])) {
            return back()->with('error', 'Phiếu thuê thiết bị không ở trạng thái chờ Ban điều hành duyệt. Trạng thái hiện tại: ' . ($rental->status ?? 'Nháp'));
        }

        $wasRevert = $rental->status === 'pending_management_revert';
        if ($this->equipmentService->approveRentalByManagement($rental, $user)) {
            return back()->with('success', $wasRevert
                ? 'Ban điều hành đã duyệt hiệu chỉnh phiếu thuê thiết bị về Nháp.'
                : 'BĐH đã duyệt. Chuyển sang Kế toán.');
        }
        return back()->with('error', 'Thao tác không thành công.');
    }

    public function confirmRentalAccountant(Request $request, string $projectId, string $rentalId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::COST_APPROVE_ACCOUNTANT, $project);

        $rental = \App\Models\EquipmentRental::where('project_id', $project->id)->findOrFail($rentalId);

        if ($rental->status !== 'pending_accountant') {
            return back()->with('error', 'Phiếu thuê thiết bị không ở trạng thái chờ Kế toán xác nhận. Trạng thái hiện tại: ' . ($rental->status ?? 'Nháp'));
        }

        try {
            if ($request->filled('budget_item_id')) {
                $rental->budget_item_id = $request->budget_item_id;
                $rental->save();
            }

            // Mandatorily attach uploaded files to the Equipment Rental

            $request->merge(['description' => 'after']);
            $this->attachFilesToEntity($request, $rental, "equipment-rentals/{$project->id}/{$rental->id}", true);

            if ($request->filled('notes')) {
                $rental->notes = ($rental->notes ? $rental->notes . "\n" : '') . "Kế toán: " . $request->notes;
                $rental->save();
            }

            if ($this->equipmentService->confirmRentalByAccountant($rental, $user)) {
                return back()->with('success', 'Kế toán đã xác nhận. Thiết bị chuyển sang Đang sử dụng.');
            }
            return back()->with('error', 'Thao tác không thành công.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function revertRentalToDraft(Request $request, string $projectId, string $rentalId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $isSuperAdmin = method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();

        $rental = \App\Models\EquipmentRental::where('project_id', $project->id)->findOrFail($rentalId);

        if (!$isSuperAdmin && $rental->created_by !== $user->id && !$user->can(Permissions::EQUIPMENT_REVERT) && !$user->can(Permissions::COST_APPROVE_ACCOUNTANT) && !$user->can(Permissions::COST_APPROVE_MANAGEMENT)) {
            return back()->with('error', 'Bạn không có quyền hoàn duyệt phiếu thuê này.');
        }

        try {
            $wasActive = in_array($rental->status, ['in_use', 'returned', 'completed']);
            $this->equipmentService->revertRentalToDraft($rental, $user, $request->input('reason'));
            return back()->with('success', $wasActive
                ? 'Đã gửi yêu cầu xin hiệu chỉnh phiếu thuê thiết bị đến Ban điều hành.'
                : 'Đã hoàn duyệt phiếu thuê thiết bị về Nháp.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function rejectEquipmentRental(Request $request, string $projectId, string $rentalId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::COST_REJECT, $project);

        $rental = \App\Models\EquipmentRental::where('project_id', $project->id)->findOrFail($rentalId);
        $validated = $request->validate(['reason' => 'required|string|max:500']);

        if ($this->equipmentService->rejectRental($rental, $validated['reason'], $user)) {
            return back()->with('success', 'Đã từ chối phiếu thuê.');
        }
        return back()->with('error', 'Thao tác không thành công.');
    }

    // ─── Rental: Người lập đánh dấu đã trả (in_use → pending_return) ───
    public function requestReturnRental(string $projectId, string $rentalId)
    {
        $project = Project::findOrFail($projectId);
        $rental = \App\Models\EquipmentRental::where('project_id', $project->id)->findOrFail($rentalId);

        try {
            $this->equipmentService->requestReturnRental($rental);
            return back()->with('success', 'Đã gửi yêu cầu trả thiết bị thuê.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    // ─── Rental: KT xác nhận trả (pending_return → returned) ───
    public function confirmReturnRental(string $projectId, string $rentalId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::COST_APPROVE_ACCOUNTANT, $project);

        $rental = \App\Models\EquipmentRental::where('project_id', $project->id)->findOrFail($rentalId);

        if ($this->equipmentService->confirmReturnRental($rental, $user)) {
            return back()->with('success', 'Đã xác nhận trả thiết bị thuê.');
        }
        return back()->with('error', 'Thao tác không thành công.');
    }

    public function destroyEquipmentRental(string $projectId, string $rentalId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::EQUIPMENT_DELETE, $project);

        $rental = \App\Models\EquipmentRental::where('project_id', $project->id)->findOrFail($rentalId);
        if ($rental->status !== 'draft' && !($user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin())) {
            return back()->with('error', 'Chỉ có thể xóa thuê thiết bị ở trạng thái nháp.');
        }

        // Delete linked cost if exists
        if ($rental->cost_id) {
            Cost::where('id', $rental->cost_id)->delete();
        }

        $rental->delete();
        return back()->with('success', 'Đã xóa phiếu thuê.');
    }

    // ============================================
    // PROJECT EQUIPMENT PURCHASE — Mua thiết bị (Giống APP)
    // ============================================

    public function updateEquipmentPurchase(Request $request, string $projectId, string $purchaseId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::EQUIPMENT_UPDATE, $project);

        $purchase = \App\Models\EquipmentPurchase::where('project_id', $project->id)->findOrFail($purchaseId);

        $validated = $request->validate([
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.name' => 'required|string|max:255',
            'items.*.code' => 'nullable|string|max:100',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'required|numeric|min:0',
        ]);

        try {
            $this->equipmentService->upsertPurchase($validated, $purchase, $user);

            $this->attachmentService->handleDeletedRequest($request, $purchase);

            // Handle file uploads (append)
            $this->attachFilesToEntity($request, $purchase, "equipment-purchases/{$project->id}/{$purchase->id}", true);

            return back()->with('success', 'Đã cập nhật phiếu mua thiết bị.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function storeEquipmentPurchase(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::EQUIPMENT_CREATE, $project);

        $validated = $request->validate([
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.name' => 'required|string|max:255',
            'items.*.code' => 'nullable|string|max:100',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'required|numeric|min:0',
        ]);

        try {
            $validated['project_id'] = $project->id;
            $purchase = $this->equipmentService->upsertPurchase($validated, null, $user);

            // Handle file uploads
            $this->attachFilesToEntity($request, $purchase, "equipment-purchases/{$project->id}/{$purchase->id}", true);

            return back()->with('success', 'Đã tạo phiếu mua thiết bị.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function submitEquipmentPurchase(string $projectId, string $purchaseId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::EQUIPMENT_CREATE, $project);

        $purchase = \App\Models\EquipmentPurchase::where('project_id', $project->id)->findOrFail($purchaseId);

        try {
            $this->equipmentService->submitPurchase($purchase);
            return back()->with('success', 'Đã gửi phiếu mua để BĐH duyệt.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function approvePurchaseManagement(string $projectId, string $purchaseId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::COST_APPROVE_MANAGEMENT, $project);

        $purchase = \App\Models\EquipmentPurchase::where('project_id', $project->id)->findOrFail($purchaseId);

        if (!in_array($purchase->status, ['pending_management', 'pending_management_revert'])) {
            return back()->with('error', 'Phiếu mua thiết bị không ở trạng thái chờ Ban điều hành duyệt. Trạng thái hiện tại: ' . ($purchase->status ?? 'Nháp'));
        }

        $wasRevert = $purchase->status === 'pending_management_revert';
        if ($this->equipmentService->approvePurchaseByManagement($purchase, $user)) {
            return back()->with('success', $wasRevert ? 'BĐH đã duyệt hoàn phiếu mua thiết bị về nháp.' : 'BĐH đã duyệt. Chuyển sang Kế toán.');
        }
        return back()->with('error', 'Thao tác không thành công.');
    }

    public function confirmPurchaseAccountant(Request $request, string $projectId, string $purchaseId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::COST_APPROVE_ACCOUNTANT, $project);

        $purchase = \App\Models\EquipmentPurchase::where('project_id', $project->id)
            ->with('items')
            ->findOrFail($purchaseId);

        if ($purchase->status !== 'pending_accountant') {
            return back()->with('error', 'Phiếu mua thiết bị không ở trạng thái chờ Kế toán xác nhận. Trạng thái hiện tại: ' . ($purchase->status ?? 'Nháp'));
        }

        try {
            // Mandatorily attach uploaded files to the Equipment Purchase
            $request->merge(['description' => 'after']);
            $this->attachFilesToEntity($request, $purchase, "equipment-purchases/{$project->id}/{$purchase->id}", true);

            $this->equipmentService->confirmPurchaseByAccountant($purchase, $user);

            // Create global project cost for reporting
            $costGroup = \App\Models\CostGroup::where('code', 'equipment')
                ->orWhere('name', 'like', '%thiết bị%')
                ->where('is_active', true)
                ->first();

            Cost::create([
                'project_id' => $project->id,
                'cost_group_id' => $costGroup ? $costGroup->id : null,
                'category' => 'equipment',
                'name' => "Mua thiết bị cho DA: {$project->name}",
                'amount' => $purchase->total_amount,
                'description' => "Từ phiếu mua thiết bị #{$purchase->id}. " . ($purchase->notes ?? ""),
                'cost_date' => now(),
                'status' => 'approved',
                'created_by' => $purchase->created_by,
                'management_approved_by' => $purchase->approved_by,
                'management_approved_at' => $purchase->approved_at,
                'accountant_approved_by' => $user->id,
                'accountant_approved_at' => now(),
            ]);

            return back()->with('success', 'Kế toán xác nhận. Thiết bị đã nhập kho.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function rejectEquipmentPurchase(Request $request, string $projectId, string $purchaseId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::COST_REJECT, $project);

        $purchase = \App\Models\EquipmentPurchase::where('project_id', $project->id)->findOrFail($purchaseId);
        $validated = $request->validate(['reason' => 'required|string|max:500']);

        if ($this->equipmentService->rejectPurchase($purchase, $validated['reason'], $user)) {
            return back()->with('success', 'Đã từ chối phiếu mua.');
        }
        return back()->with('error', 'Thao tác không thành công.');
    }

    public function destroyEquipmentPurchase(string $projectId, string $purchaseId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::EQUIPMENT_DELETE, $project);

        $purchase = \App\Models\EquipmentPurchase::where('project_id', $project->id)->findOrFail($purchaseId);
        if ($purchase->status !== 'draft' && !($user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin())) {
            return back()->with('error', 'Chỉ có thể xóa phiếu mua vật tư ở trạng thái nháp.');
        }

        $purchase->items()->delete();
        $purchase->delete();
        return back()->with('success', 'Đã xóa phiếu mua.');
    }

    // ============================================
    // PROJECT ASSET USAGE — Sử dụng thiết bị kho (Giống APP)
    // ============================================

    public function updateAssetUsage(Request $request, string $projectId, string $usageId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::EQUIPMENT_UPDATE, $project);

        $usage = \App\Models\AssetUsage::where('project_id', $project->id)->findOrFail($usageId);

        $validated = $request->validate([
            'equipment_id' => 'required|exists:equipment,id',
            'quantity' => 'required|integer|min:1',
            'receiver_id' => 'required|exists:users,id',
            'received_date' => 'required|date',
            'notes' => 'nullable|string',
        ]);

        try {
            $this->equipmentService->upsertUsage($validated, $usage, $user);

            $this->attachmentService->handleDeletedRequest($request, $usage);

            // Handle file uploads (append)
            $this->attachFilesToEntity($request, $usage, "asset-usages/{$project->id}/{$usage->id}", true);

            return back()->with('success', 'Đã cập nhật phiếu mượn thiết bị.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function storeAssetUsage(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::EQUIPMENT_CREATE, $project);

        $validated = $request->validate([
            'equipment_id' => 'required|exists:equipment,id',
            'quantity' => 'required|integer|min:1',
            'receiver_id' => 'required|exists:users,id',
            'received_date' => 'required|date',
            'notes' => 'nullable|string',
        ]);

        try {
            $validated['project_id'] = $project->id;
            $usage = $this->equipmentService->upsertUsage($validated, null, $user);

            // Handle file uploads
            $this->attachFilesToEntity($request, $usage, "asset-usages/{$project->id}/{$usage->id}", true);

            return back()->with('success', 'Đã tạo phiếu sử dụng thiết bị.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    // ─── Asset Usage: Gửi duyệt (draft/rejected → pending_management) ───
    public function submitAssetUsage(string $projectId, string $usageId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::EQUIPMENT_UPDATE, $project);

        $usage = \App\Models\AssetUsage::where('project_id', $project->id)->findOrFail($usageId);

        try {
            $this->equipmentService->submitUsage($usage);
            return back()->with('success', 'Đã gửi phiếu yêu cầu sử dụng thiết bị (chờ Kế toán xác nhận).');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    // ─── Asset Usage: BĐH duyệt (pending_management → pending_accountant) ───
    public function approveAssetUsageManagement(string $projectId, string $usageId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::COST_APPROVE_MANAGEMENT, $project);

        $usage = \App\Models\AssetUsage::where('project_id', $project->id)->findOrFail($usageId);

        if (!in_array($usage->status, ['pending_management', 'pending_management_revert'])) {
            return back()->with('error', 'Yêu cầu sử dụng tài sản không ở trạng thái chờ Ban điều hành duyệt. Trạng thái hiện tại: ' . ($usage->status ?? 'Nháp'));
        }

        $wasRevert = $usage->status === 'pending_management_revert';
        if ($this->equipmentService->approveUsageByManagement($usage, $user)) {
            return back()->with('success', $wasRevert
                ? 'Ban điều hành đã duyệt hiệu chỉnh phiếu mượn thiết bị về Nháp.'
                : 'BĐH đã duyệt. Chuyển sang Kế toán xác nhận.');
        }
        return back()->with('error', 'Thao tác không thành công.');
    }

    // ─── Asset Usage: KT xác nhận (pending_accountant → in_use) ───
    public function confirmAssetUsageAccountant(Request $request, string $projectId, string $usageId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::COST_APPROVE_ACCOUNTANT, $project);

        $usage = \App\Models\AssetUsage::where('project_id', $project->id)->findOrFail($usageId);

        if ($usage->status !== 'pending_accountant') {
            return back()->with('error', 'Yêu cầu sử dụng tài sản không ở trạng thái chờ Kế toán xác nhận. Trạng thái hiện tại: ' . ($usage->status ?? 'Nháp'));
        }

        try {
            // Mandatorily attach uploaded files to the Asset Usage
            $request->merge(['description' => 'after']);
            $this->attachFilesToEntity($request, $usage, "asset-usages/{$project->id}/{$usage->id}", true);

            if ($request->filled('notes')) {
                $usage->notes = ($usage->notes ? $usage->notes . "\n" : '') . "Kế toán: " . $request->notes;
                $usage->save();
            }

            if ($this->equipmentService->confirmUsageByAccountant($usage, $user)) {
                return back()->with('success', 'KT đã xác nhận. Thiết bị chuyển sang Đang sử dụng.');
            }
            return back()->with('error', 'Thao tác không thành công.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function revertAssetUsageToDraft(Request $request, string $projectId, string $usageId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $isSuperAdmin = method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();

        $usage = \App\Models\AssetUsage::where('project_id', $project->id)->findOrFail($usageId);

        if (!$isSuperAdmin && $usage->created_by !== $user->id && !$user->can(Permissions::EQUIPMENT_REVERT) && !$user->can(Permissions::COST_APPROVE_ACCOUNTANT) && !$user->can(Permissions::COST_APPROVE_MANAGEMENT)) {
            return back()->with('error', 'Bạn không có quyền hoàn duyệt phiếu mượn này.');
        }

        try {
            $wasActive = in_array($usage->status, ['in_use', 'returned', 'approved']);
            $this->equipmentService->revertUsageToDraft($usage, $user, $request->input('reason'));
            return back()->with('success', $wasActive
                ? 'Đã gửi yêu cầu xin hiệu chỉnh phiếu mượn thiết bị đến Ban điều hành.'
                : 'Đã hoàn duyệt phiếu mượn thiết bị về Nháp.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    // ─── Asset Usage: Từ chối ───
    public function rejectAssetUsage(Request $request, string $projectId, string $usageId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();

        $usage = \App\Models\AssetUsage::where('project_id', $project->id)->findOrFail($usageId);
        $request->merge(['rejection_reason' => $request->input('rejection_reason') ?? $request->input('reason')]);
        $validated = $request->validate(['rejection_reason' => 'required|string']);

        if ($this->equipmentService->rejectUsage($usage, $validated['rejection_reason'], $user)) {
            return back()->with('success', 'Đã từ chối phiếu sử dụng thiết bị.');
        }
        return back()->with('error', 'Thao tác không thành công.');
    }

    // ─── Asset Usage: Yêu cầu trả (in_use → pending_return) ───
    public function requestReturnAsset(string $projectId, string $usageId)
    {
        $project = Project::findOrFail($projectId);
        $usage = \App\Models\AssetUsage::where('project_id', $project->id)->findOrFail($usageId);

        try {
            $this->equipmentService->requestReturnUsage($usage);
            return back()->with('success', 'Đã gửi yêu cầu trả thiết bị.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    // ─── Asset Usage: Xác nhận trả (pending_return → returned) — KT only ───
    public function confirmReturnAsset(string $projectId, string $usageId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::COST_APPROVE_ACCOUNTANT, $project);

        $usage = \App\Models\AssetUsage::where('project_id', $project->id)->findOrFail($usageId);
        if ($usage->status !== 'pending_return') {
            return back()->with('error', 'Phiếu không ở trạng thái chờ xác nhận trả.');
        }

        try {
            if ($this->equipmentService->confirmReturnUsage($usage, $user)) {
                return back()->with('success', 'Đã xác nhận trả thiết bị. Thiết bị đã về kho.');
            }
            return back()->with('error', 'Thao tác không thành công.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    // ─── Asset Usage: Xóa (draft/rejected) ───
    public function destroyAssetUsage(string $projectId, string $usageId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::EQUIPMENT_DELETE, $project);

        $usage = \App\Models\AssetUsage::where('project_id', $project->id)->findOrFail($usageId);
        
        $isSuperAdmin = $user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();
        if (!$isSuperAdmin && !in_array($usage->status, ['draft', 'rejected'])) {
            return back()->with('error', 'Chỉ có thể xóa phiếu ở trạng thái Nháp hoặc Từ chối.');
        }

        $usage->delete();
        return back()->with('success', 'Đã xóa phiếu sử dụng thiết bị.');
    }
    // ===================================================================

    public function storeAcceptanceItem(Request $request, string $projectId, string $stageId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::ACCEPTANCE_CREATE, $project);

        $stage = AcceptanceStage::where('project_id', $project->id)->findOrFail($stageId);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'task_id' => 'nullable|exists:project_tasks,id',
            'acceptance_template_id' => 'nullable|exists:acceptance_templates,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'order' => 'nullable|integer|min:0',
        ]);

        try {
            $this->acceptanceService->upsertItem(array_merge($validated, [
                'acceptance_stage_id' => $stage->id,
            ]), null, $user);

            return back()->with('success', 'Đã thêm hạng mục nghiệm thu.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function updateAcceptanceItem(Request $request, string $projectId, string $stageId, string $itemId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::ACCEPTANCE_UPDATE, $project);

        $stage = AcceptanceStage::where('project_id', $project->id)->findOrFail($stageId);
        $item = AcceptanceItem::where('acceptance_stage_id', $stage->id)->findOrFail($itemId);

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'task_id' => 'nullable|exists:project_tasks,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'order' => 'nullable|integer|min:0',
            'notes' => 'nullable|string',
        ]);

        try {
            $this->acceptanceService->upsertItem($validated, $item, $user);
            return back()->with('success', 'Đã cập nhật hạng mục nghiệm thu.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function destroyAcceptanceItem(string $projectId, string $stageId, string $itemId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::ACCEPTANCE_DELETE, $project);

        $stage = AcceptanceStage::where('project_id', $project->id)->findOrFail($stageId);
        $item = AcceptanceItem::where('acceptance_stage_id', $stage->id)->findOrFail($itemId);

        try {
            $this->acceptanceService->deleteItem($item);
            return back()->with('success', 'Đã xóa hạng mục nghiệm thu.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Submit acceptance item for supervisor approval
     * Flow: draft → submitted → supervisor_approved → pm_approved → customer_approved
     */
    public function submitAcceptanceItem(string $projectId, string $stageId, string $itemId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();

        $stage = AcceptanceStage::where('project_id', $project->id)->findOrFail($stageId);
        $item = AcceptanceItem::where('acceptance_stage_id', $stage->id)->findOrFail($itemId);

        try {
            $this->acceptanceService->submitItem($item, $user);
            return back()->with('success', 'Đã gửi hạng mục để duyệt.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Supervisor approves acceptance item (Level 1)
     */
    public function approveAcceptanceItemSupervisor(string $projectId, string $stageId, string $itemId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::ACCEPTANCE_APPROVE_LEVEL_1, $project);

        $stage = AcceptanceStage::where('project_id', $project->id)->findOrFail($stageId);
        $item = AcceptanceItem::where('acceptance_stage_id', $stage->id)->findOrFail($itemId);

        try {
            $this->acceptanceService->approveItem($item, $user, 1);
            return back()->with('success', 'Đã duyệt (Giám sát).');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * DEPRECATED: Cấp duyệt QLDA (Cấp 2) đã bị bãi bỏ.
     * Flow mới: GS xác nhận → KH duyệt.
     */
    public function approveAcceptanceItemPM(string $projectId, string $stageId, string $itemId)
    {
        return back()->with('error', 'Cấp duyệt QLDA đã bị bãi bỏ. Vui lòng dùng quy trình GS → KH.');
    }

    public function submitAcceptance(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        
        $acceptance = \App\Models\Acceptance::where('project_id', $project->id)->findOrFail($id);

        $this->crmRequire($user, Permissions::ACCEPTANCE_UPDATE, $project);

        try {
            $this->acceptanceService->submit($acceptance, $user);
            return back()->with('success', 'Đã gửi phiếu nghiệm thu để duyệt.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function revertAcceptanceToDraft(string $projectId, string $id)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        
        $acceptance = \App\Models\Acceptance::where('project_id', $project->id)->findOrFail($id);

        // Permission: Dedicated revert permission
        $this->crmRequire($user, Permissions::ACCEPTANCE_REVERT, $project);

        try {
            $this->acceptanceService->revertToDraft($acceptance, $user);
            return back()->with('success', 'Đã đưa phiếu nghiệm thu về trạng thái nháp.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * Customer approves acceptance item (Level 3 — final)
     */
    public function approveAcceptanceItemCustomer(string $projectId, string $stageId, string $itemId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::ACCEPTANCE_APPROVE_LEVEL_3, $project);

        $stage = AcceptanceStage::where('project_id', $project->id)->findOrFail($stageId);
        $item = AcceptanceItem::where('acceptance_stage_id', $stage->id)->findOrFail($itemId);

        try {
            $this->acceptanceService->approveItem($item, $user, 3);
            return back()->with('success', 'Đã nghiệm thu (Khách hàng).');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Reject acceptance item (from any approval level)
     */
    public function rejectAcceptanceItem(Request $request, string $projectId, string $stageId, string $itemId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();

        $stage = AcceptanceStage::where('project_id', $project->id)->findOrFail($stageId);
        $item = AcceptanceItem::where('acceptance_stage_id', $stage->id)->findOrFail($itemId);

        $validated = $request->validate([
            'rejection_reason' => 'required|string|max:1000',
        ]);

        try {
            $this->acceptanceService->rejectItem($item, $user, $validated['rejection_reason']);
            return back()->with('success', 'Đã từ chối hạng mục nghiệm thu. Lỗi ghi nhận đã được tự động tạo.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Attach files to acceptance item
     */
    public function attachFilesToAcceptanceItem(Request $request, string $projectId, string $stageId, string $itemId)
    {
        $project = Project::findOrFail($projectId);
        $stage = AcceptanceStage::where('project_id', $project->id)->findOrFail($stageId);
        $item = AcceptanceItem::where('acceptance_stage_id', $stage->id)->findOrFail($itemId);

        $count = $this->attachFilesToEntity($request, $item, "acceptance-items/{$project->id}/{$stageId}/{$itemId}");
        return back()->with('success', "Đã đính kèm {$count} file vào hạng mục nghiệm thu.");
    }

    /**
     * Batch approve all items in a stage
     */
    public function approveAllAcceptanceItems(string $projectId, string $stageId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();

        $stage = AcceptanceStage::where('project_id', $project->id)->findOrFail($stageId);

        try {
            $count = $this->acceptanceService->approveAllInStage($stage, $user);
            if ($count > 0) {
                return back()->with('success', "Đã duyệt nhanh {$count} hạng mục.");
            }
            return back()->with('info', 'Không có hạng mục nào được duyệt.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    // ===================================================================
    // SUB-ITEM CRUD — Subcontractor Items (matching APP SubcontractorItemController)
    // ===================================================================

    public function storeSubcontractorItem(Request $request, string $projectId, string $subId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_CREATE, $project);

        $sub = Subcontractor::where('project_id', $project->id)->findOrFail($subId);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'unit_price' => 'required|numeric|min:0',
            'quantity' => 'required|numeric|min:0.01',
            'unit' => 'required|string|max:20',
            'order' => 'nullable|integer|min:0',
        ]);

        SubcontractorItem::create([
            'subcontractor_id' => $sub->id,
            ...$validated,
        ]);
        // Model boot auto-calculates total_amount and updates subcontractor.total_quote

        return back()->with('success', 'Đã thêm hạng mục nhà thầu phụ.');
    }

    public function updateSubcontractorItem(Request $request, string $projectId, string $subId, string $itemId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_UPDATE, $project);

        $sub = Subcontractor::where('project_id', $project->id)->findOrFail($subId);
        $item = SubcontractorItem::where('subcontractor_id', $sub->id)->findOrFail($itemId);

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'unit_price' => 'sometimes|numeric|min:0',
            'quantity' => 'sometimes|numeric|min:0.01',
            'unit' => 'sometimes|string|max:20',
            'order' => 'nullable|integer|min:0',
        ]);

        $item->update($validated);
        // Model boot auto-recalculates total_amount and updates subcontractor.total_quote

        return back()->with('success', 'Đã cập nhật hạng mục nhà thầu phụ.');
    }

    public function destroySubcontractorItem(string $projectId, string $subId, string $itemId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_DELETE, $project);

        $sub = Subcontractor::where('project_id', $project->id)->findOrFail($subId);
        $item = SubcontractorItem::where('subcontractor_id', $sub->id)->findOrFail($itemId);
        $item->delete();
        // Model boot auto-recalculates subcontractor.total_quote on delete

        return back()->with('success', 'Đã xóa hạng mục nhà thầu phụ.');
    }

    // ===================================================================
    // SUB-ITEM CRUD — Material Bills (matching APP MaterialBillController)
    // ===================================================================

    public function storeMaterialBill(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::MATERIAL_CREATE, $project);

        try {
            $data = $request->all();
            $data['project_id'] = $projectId;

            $bill = $this->materialBillService->upsert($data, null, $user);

            // Handle file uploads during creation (Web/Mobile)
            $this->attachFilesToEntity($request, $bill, "material-bills/{$project->id}/{$bill->id}", false);

            return back()->with('success', "Đã tạo phiếu vật tư.");
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function updateMaterialBill(Request $request, string $projectId, string $billId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::MATERIAL_UPDATE, $project);

        $bill = MaterialBill::where('project_id', $project->id)->findOrFail($billId);

        $allowedStatuses = ['draft', 'rejected'];
        if ($user->hasPermission(Permissions::MATERIAL_APPROVE_MANAGEMENT)) $allowedStatuses[] = 'pending_management_approval';
        if ($user->hasPermission(Permissions::MATERIAL_APPROVE_ACCOUNTANT)) $allowedStatuses[] = 'pending_accountant_approval';

        if ($bill->status === 'cancelled') {
            return back()->with('error', 'Phiếu vật tư đã hủy không thể chỉnh sửa.');
        }
        if (!($user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) && !in_array($bill->status, $allowedStatuses)) {
            return back()->with('error', 'Chỉ có thể cập nhật phiếu ở trạng thái nháp hoặc khi đang chờ bạn duyệt.');
        }

        try {
            // Handle logical file deletions before update
            $this->attachmentService->handleDeletedRequest($request, $bill);

            $this->materialBillService->upsert($request->all(), $bill, $user);

            // Handle file uploads during update (Web only)
            $this->attachFilesToEntity($request, $bill, "material-bills/{$project->id}/{$bill->id}", false);

            return back()->with('success', 'Đã cập nhật phiếu vật tư.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function destroyMaterialBill(string $projectId, string $billId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::MATERIAL_DELETE, $project);

        $bill = MaterialBill::where('project_id', $project->id)->findOrFail($billId);

        try {
            $this->materialBillService->delete($bill);
            return back()->with('success', 'Đã xóa phiếu vật tư.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function submitMaterialBill(Request $request, string $projectId, string $billId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::MATERIAL_UPDATE, $project);

        $bill = MaterialBill::where('project_id', $project->id)->findOrFail($billId);

        try {
            if ($request->filled('comment')) {
                $comment = trim($request->input('comment'));
                $bill->notes = ($bill->notes ? $bill->notes . "\n" : "") . "Hiệu chỉnh: " . $comment;
                $bill->save();
            }
            $this->materialBillService->submit($bill, $user);
            return back()->with('success', 'Đã gửi phiếu vật tư để duyệt.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function approveMaterialBillManagement(string $projectId, string $billId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::COST_APPROVE_MANAGEMENT, $project);

        $bill = MaterialBill::where('project_id', $project->id)->findOrFail($billId);

        if (!in_array($bill->status, ['pending_management', 'pending_management_revert'])) {
            return back()->with('error', 'Phiếu vật tư không ở trạng thái chờ Ban điều hành duyệt. Trạng thái hiện tại: ' . ($bill->status ?? 'Nháp'));
        }

        try {
            $this->materialBillService->approve($bill, $user);
            return back()->with('success', 'Đã duyệt phiếu vật tư (BĐH).');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function approveMaterialBillAccountant(Request $request, string $projectId, string $billId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::COST_APPROVE_ACCOUNTANT, $project);

        $bill = MaterialBill::where('project_id', $project->id)->findOrFail($billId);

        if ($bill->status !== 'pending_accountant') {
            return back()->with('error', 'Phiếu vật tư không ở trạng thái chờ Kế toán xác nhận. Trạng thái hiện tại: ' . ($bill->status ?? 'Nháp'));
        }

        try {
            // Mandatorily attach uploaded files to the material bill

            $request->merge(['description' => 'after']);
            $this->attachFilesToEntity($request, $bill, "material-bills/{$project->id}/{$bill->id}", true);

            if ($request->filled('notes')) {
                $bill->notes = ($bill->notes ? $bill->notes . "\n" : '') . "Kế toán: " . $request->notes;
                $bill->save();
            }

            $this->materialBillService->approve($bill, $user, $request->only('budget_item_id'));
            return back()->with('success', 'Đã xác nhận phiếu vật tư. Dữ liệu đã đẩy qua Chi phí dự án.');
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function revertMaterialBillToDraft(Request $request, string $projectId, string $billId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $isSuperAdmin = method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();

        $bill = MaterialBill::where('project_id', $project->id)->findOrFail($billId);

        $canRevert = $isSuperAdmin 
            || $user->can(Permissions::MATERIAL_REVERT) || $user->can(Permissions::COST_REVERT)
            || (in_array($bill->status, ['pending_management', 'rejected', 'approved']) && $bill->created_by === $user->id)
            || ($bill->status === 'approved' && ($user->can(Permissions::MATERIAL_APPROVE_ACCOUNTANT) || $user->can(Permissions::COST_APPROVE_ACCOUNTANT)))
            || (in_array($bill->status, ['pending_accountant', 'pending_management_revert']) && ($user->can(Permissions::MATERIAL_APPROVE_MANAGEMENT) || $user->can(Permissions::COST_APPROVE_MANAGEMENT)));

        if (!$canRevert) {
            return back()->with('error', 'Bạn không có quyền hoàn duyệt phiếu vật tư ở trạng thái này.');
        }

        try {
            $this->materialBillService->revertToDraft($bill, $user, $request->input('reason'));
            
            $msg = match ($bill->status) {
                'pending_management_revert' => 'Đã gửi yêu cầu hiệu chỉnh chờ BĐH duyệt.',
                'pending_accountant' => 'Đã đưa phiếu vật tư về trạng thái chờ Kế toán xác nhận.',
                default => 'Đã đưa phiếu vật tư về trạng thái nháp.',
            };
                
            return back()->with('success', $msg);
        } catch (\Exception $e) {
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function cancelMaterialBill(string $projectId, string $billId)
    {
        $project = Project::findOrFail($projectId);
        $bill = MaterialBill::where('project_id', $project->id)->findOrFail($billId);

        if ($bill->status !== 'rejected') {
            return back()->with('error', 'Chỉ có thể hủy phiếu vật tư ở trạng thái từ chối.');
        }

        try {
            $bill->status = 'cancelled';
            $bill->save();
            return back()->with('success', 'Đã xác nhận từ chối và hủy phiếu vật tư.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Retroactively sync Cost records for approved MaterialBills that were approved
     * before the Cost-creation logic was implemented.
     */
    public function attachFilesToMaterialBill(Request $request, string $projectId, string $billId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::MATERIAL_CREATE, $project);

        $bill = MaterialBill::where('project_id', $project->id)->findOrFail($billId);
        $count = $this->attachFilesToEntity($request, $bill, "material-bills/{$project->id}/{$billId}");
        return back()->with('success', "Đã đính kèm {$count} file vào phiếu vật tư.");
    }

    public function syncMaterialBillCosts(string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();

        // Get ALL bills for this project (not just approved)
        $bills = MaterialBill::with(['items.material', 'supplier'])
            ->where('project_id', $project->id)
            ->get();

        $synced = 0;

        // Map bill status to cost status
        $statusMap = [
            'draft' => 'draft',
            'pending_management' => 'pending_management_approval',
            'pending_accountant' => 'pending_accountant_approval',
            'approved' => 'approved',
            'rejected' => 'rejected',
        ];

        foreach ($bills as $bill) {
            try {
                // Tự động phân tách và đồng bộ các bản ghi Cost theo từng nhóm vật tư liên kết
                $this->materialBillService->ensureLinkedCost($bill, $user);
                $synced++;
            } catch (\Exception $e) {
                \Log::error("Sync material bill cost failed for bill #{$bill->id}: " . $e->getMessage());
            }
        }

        if ($synced > 0) {
            return back()->with('success', "Đã đồng bộ {$synced} phiếu vật tư sang chi phí dự án.");
        }

        return back()->with('info', 'Tất cả phiếu vật tư đã được đồng bộ.');
    }

    /**
     * Helper: Find and update linked Cost record for a MaterialBill
     */
    private function updateLinkedMaterialCost(int $projectId, string $billNumber, string $newStatus, array $extra = []): ?\App\Models\Cost
    {
        $cost = \App\Models\Cost::where('project_id', $projectId)
            ->where('category', 'construction_materials')
            ->where('name', 'LIKE', "%#{$billNumber}%")
            ->first();

        if ($cost) {
            $cost->update(array_merge(['status' => $newStatus], $extra));
        }

        return $cost;
    }

    public function rejectMaterialBill(Request $request, string $projectId, string $billId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::COST_REJECT, $project);

        $bill = MaterialBill::where('project_id', $project->id)->findOrFail($billId);

        $request->validate([
            'reason' => 'nullable|string|max:500',
            'rejected_reason' => 'nullable|string|max:500'
        ]);

        $reason = $request->reason ?? $request->rejected_reason;

        try {
            $this->materialBillService->reject($bill, $user, $reason);
            return back()->with('success', 'Đã từ chối phiếu vật tư.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    // ===================================================================
    // SUB-ITEM CRUD — Material Quotas (matching APP MaterialQuotaController)
    // ===================================================================

    public function storeMaterialQuota(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::MATERIAL_CREATE, $project);

        $validated = $request->validate([
            'material_id' => 'required|exists:materials,id',
            'task_id' => 'nullable|exists:project_tasks,id',
            'planned_quantity' => 'required|numeric|min:0.001',
            'unit' => 'required|string|max:20',
            'notes' => 'nullable|string',
        ]);

        $quota = MaterialQuota::create([
            'project_id' => $project->id,
            'created_by' => $user->id,
            ...$validated,
        ]);

        // Sync actual from existing transactions
        $quota->syncActualQuantity();

        return back()->with('success', 'Đã tạo định mức vật tư.');
    }

    public function updateMaterialQuota(Request $request, string $projectId, string $quotaId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::MATERIAL_UPDATE, $project);

        $quota = MaterialQuota::where('project_id', $project->id)->findOrFail($quotaId);

        $validated = $request->validate([
            'planned_quantity' => 'sometimes|numeric|min:0.001',
            'unit' => 'sometimes|string|max:20',
            'notes' => 'nullable|string',
            'task_id' => 'nullable|exists:project_tasks,id',
        ]);

        $quota->update($validated);
        $quota->syncActualQuantity();

        return back()->with('success', 'Đã cập nhật định mức vật tư.');
    }

    public function destroyMaterialQuota(string $projectId, string $quotaId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::MATERIAL_DELETE, $project);

        MaterialQuota::where('project_id', $project->id)->findOrFail($quotaId)->delete();

        return back()->with('success', 'Đã xóa định mức vật tư.');
    }

    /**
     * Tính toán tổng hợp vật tư của dự án
     */
    private function calculateProjectMaterialSummary(string $projectId): \Illuminate\Support\Collection
    {
        $actualItems = \Illuminate\Support\Facades\DB::table('material_bill_items')
            ->join('material_bills', 'material_bills.id', '=', 'material_bill_items.material_bill_id')
            ->where('material_bills.project_id', $projectId)
            ->where('material_bills.status', 'approved')
            ->select(
                'material_bill_items.material_id',
                \Illuminate\Support\Facades\DB::raw('SUM(material_bill_items.quantity) as actual_quantity'),
                \Illuminate\Support\Facades\DB::raw('SUM(material_bill_items.total_price) as total_amount')
            )
            ->groupBy('material_bill_items.material_id')
            ->get()
            ->keyBy('material_id');

        $quotas = \Illuminate\Support\Facades\DB::table('material_quotas')
            ->where('project_id', $projectId)
            ->select('material_id', \Illuminate\Support\Facades\DB::raw('SUM(planned_quantity) as planned_quantity'))
            ->groupBy('material_id')
            ->get()
            ->keyBy('material_id');

        $materialIds = $actualItems->keys()->merge($quotas->keys())->filter()->unique();

        $materials = \App\Models\Material::whereIn('id', $materialIds)->get(['id', 'name', 'code', 'unit', 'unit_price'])->keyBy('id');

        return $materialIds->map(function ($materialId) use ($actualItems, $quotas, $materials) {
            $material = $materials->get($materialId);
            $actual = $actualItems->get($materialId);
            $quota = $quotas->get($materialId);

            $plannedQty = $quota ? (float) $quota->planned_quantity : 0.0;
            $actualQty = $actual ? (float) $actual->actual_quantity : 0.0;
            $totalAmount = $actual ? (float) $actual->total_amount : 0.0;
            $avgPrice = $actualQty > 0 ? $totalAmount / $actualQty : ($material ? (float) $material->unit_price : 0.0);

            return [
                'material_id' => $materialId,
                'material_name' => $material ? $material->name : 'N/A',
                'material_code' => $material ? $material->code : 'N/A',
                'unit' => $material ? $material->unit : 'N/A',
                'planned_quantity' => $plannedQty,
                'actual_quantity' => $actualQty,
                'average_unit_price' => $avgPrice,
                'total_amount' => $totalAmount,
                'is_exceeded' => $plannedQty > 0 && $actualQty > $plannedQty,
                'variance_quantity' => $actualQty - $plannedQty,
                'variance_percentage' => $plannedQty > 0 ? round((($actualQty - $plannedQty) / $plannedQty) * 100, 2) : 0,
            ];
        })->values();
    }

    /**
     * Xuất Excel báo cáo tổng hợp vật tư của dự án
     */
    public function exportMaterialSummary(string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::MATERIAL_VIEW, $project);

        $summary = $this->calculateProjectMaterialSummary($projectId);

        $fileName = 'Tong_hop_vat_tu_' . \Illuminate\Support\Str::slug($project->name, '_') . '_' . date('Ymd_His') . '.xlsx';

        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Exports\ProjectMaterialSummaryExport($summary, $project->name),
            $fileName
        );
    }

    /**
     * Xuất Excel báo cáo Lãi/Lỗ của dự án
     */
    public function exportPnLSummary(string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::FINANCE_VIEW, $project);

        $financeService = app(\App\Services\FinanceService::class);
        $pnlData = $financeService->getProfitLoss($projectId);

        $fileName = 'Bao_cao_lai_lo_' . \Illuminate\Support\Str::slug($project->name, '_') . '_' . date('Ymd_His') . '.xlsx';

        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Exports\ProjectPnLSummaryExport($project, $pnlData),
            $fileName
        );
    }

    /**
     * Xuất Excel báo cáo Dòng tiền của dự án
     */
    public function exportCashFlowSummary(string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::FINANCE_VIEW, $project);

        $financeService = app(\App\Services\FinanceService::class);
        $cashFlowData = $financeService->getCashFlow($projectId);

        $actualPayments = \App\Models\ProjectPayment::where('project_id', $projectId)
            ->whereIn('status', ['paid', 'confirmed'])
            ->latest('paid_date')
            ->get();

        $actualCosts = \App\Models\Cost::where('project_id', $projectId)
            ->where('status', 'approved')
            ->with(['supplier', 'subcontractor'])
            ->latest('cost_date')
            ->get();

        $fileName = 'Bao_cao_dong_tien_' . \Illuminate\Support\Str::slug($project->name, '_') . '_' . date('Ymd_His') . '.xlsx';

        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Exports\ProjectCashFlowSummaryExport($project, $cashFlowData, $actualPayments, $actualCosts),
            $fileName
        );
    }

    public function getCashFlow(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $this->crmRequire(auth('admin')->user(), Permissions::FINANCE_VIEW, $project);
        $data = app(\App\Services\FinanceService::class)->getCashFlow($project->id, $request->query('from'), $request->query('to'));
        return response()->json(['success' => true, 'data' => $data]);
    }

    public function getProfitLoss(string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $this->crmRequire(auth('admin')->user(), Permissions::FINANCE_VIEW, $project);
        $data = app(\App\Services\FinanceService::class)->getProfitLoss($project->id);
        return response()->json(['success' => true, 'data' => $data]);
    }

    public function getBudgetVsActual(string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $this->crmRequire(auth('admin')->user(), Permissions::FINANCE_VIEW, $project);
        $data = app(\App\Services\FinanceService::class)->getBudgetVsActual($project->id);
        return response()->json(['success' => true, 'data' => $data]);
    }

    public function getSubcontractorDebt(string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $this->crmRequire(auth('admin')->user(), Permissions::FINANCE_VIEW, $project);
        $data = app(\App\Services\FinanceService::class)->getSubcontractorDebt($project->id);
        return response()->json(['success' => true, 'data' => $data]);
    }

    public function getSupplierDebt(string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $this->crmRequire(auth('admin')->user(), Permissions::FINANCE_VIEW, $project);
        $data = app(\App\Services\FinanceService::class)->getSupplierDebt($project->id);
        return response()->json(['success' => true, 'data' => $data]);
    }

    public function getWarrantyRetentions(string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $this->crmRequire(auth('admin')->user(), Permissions::FINANCE_VIEW, $project);
        $data = app(\App\Services\FinanceService::class)->getWarrantyRetentions($project->id);
        return response()->json(['success' => true, 'data' => $data]);
    }


    // ===================================================================
    // HELPER — CRM Notification dispatch (matching APP NotificationService)
    // ===================================================================

    /**
     * Sync subcontractor total_paid + payment_status after cost approval
     * Replicates Cost model's updateSubcontractorStatus() for Admin context
     */
    private function syncSubcontractorPaymentFromCost(Cost $cost): void
    {
        if (!$cost->subcontractor_id)
            return;

        $sub = \App\Models\Subcontractor::find($cost->subcontractor_id);
        if (!$sub)
            return;

        $totalPaid = Cost::where('subcontractor_id', $sub->id)
            ->where('status', 'approved')
            ->sum('amount');

        $sub->total_paid = $totalPaid;
        $sub->payment_status = $totalPaid >= $sub->total_quote
            ? 'completed'
            : ($totalPaid > 0 ? 'partial' : 'pending');

        if ($sub->payment_status === 'completed' && $sub->progress_end_date) {
            $sub->progress_status = 'completed';
        } elseif (in_array($sub->progress_status, ['not_started', null])) {
            $sub->progress_status = 'in_progress';
        }

        $sub->save();
    }

    /**
     * Send notification from CRM to project team
     * Wraps NotificationService for CRM context (Admin user, not User)
     */
    private function notifyFromCrm(Project $project, string $type, string $message): void
    {
        try {
            $notificationService = app(\App\Services\NotificationService::class);
            $notificationService->sendToProjectTeam(
                $project->id,
                $type,
                \App\Models\Notification::CATEGORY_STATUS_CHANGE,
                $message,
                $message,
                ['project_id' => $project->id, 'source' => 'crm'],
                \App\Models\Notification::PRIORITY_MEDIUM,
                "/projects/{$project->id}",
                true,
                null // don't exclude anyone
            );
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning('CRM notification failed: ' . $e->getMessage());
            // Don't throw — notifications are non-critical
        }
    }

    // ===================================================================
    // CRM PROXY — Attendance, Shifts, Labor Productivity
    // These routes exist in api.php under auth:sanctum for mobile APP.
    // CRM admin users need the same endpoints under auth:admin.
    // ===================================================================

    public function getAttendance(Request $request, string $projectId)
    {
        $admin = auth('admin')->user();
        $project = Project::findOrFail($projectId);
        $this->crmRequire($admin, Permissions::ATTENDANCE_VIEW, $project);

        $query = \App\Models\Attendance::with(['user:id,name,email', 'project:id,name', 'approver:id,name', 'laborCost'])
            ->forProject($projectId);

        if ($request->user_id)
            $query->forUser($request->user_id);
        if ($request->month && $request->year) {
            $query->forMonth($request->year, $request->month);
        } elseif ($request->date) {
            $query->forDate($request->date);
        }
        if ($request->status)
            $query->where('status', $request->status);

        $records = $query->orderByDesc('work_date')->orderByDesc('id')->paginate($request->per_page ?? 30);

        // Anti-Gravity: Self-healing logic for legacy negative hours
        foreach ($records->items() as $item) {
            $changed = false;
            if ($item->hours_worked < 0) {
                $item->hours_worked = abs($item->hours_worked);
                $changed = true;
            }
            if ($item->overtime_hours < 0) {
                $item->overtime_hours = abs($item->overtime_hours);
                $changed = true;
            }
            if ($changed) {
                $item->save();
            }
        }

        return response()->json($records);
    }

    public function storeAttendance(Request $request, string $projectId)
    {
        $admin = auth('admin')->user();
        $project = Project::findOrFail($projectId);
        $this->crmRequire($admin, Permissions::ATTENDANCE_MANAGE, $project);

        try {
            $data = array_merge($request->all(), ['project_id' => $projectId]);
            $attendance = $this->attendanceService->upsert($data, $admin);

            return response()->json([
                'message' => 'Lưu chấm công thành công',
                'data' => $attendance->load(['user:id,name', 'project:id,name']),
            ]);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Lỗi: ' . $e->getMessage()], 500);
        }
    }

    public function approveAttendance(Request $request, string $projectId, string $id)
    {
        $admin = auth('admin')->user();
        $project = Project::findOrFail($projectId);
        $this->crmRequire($admin, Permissions::ATTENDANCE_APPROVE, $project);

        $attendance = \App\Models\Attendance::findOrFail($id);
        $this->attendanceService->approve($attendance, $admin);

        return response()->json(['message' => 'Đã duyệt chấm công', 'data' => $attendance->fresh()]);
    }

    /**
     * CRM: Hoàn duyệt chấm công (approved/rejected → submitted)
     */
    public function revertAttendance(string $projectId, string $id)
    {
        $admin = auth('admin')->user();
        $project = Project::findOrFail($projectId);
        $this->crmRequire($admin, Permissions::ATTENDANCE_REVERT, $project);

        $attendance = \App\Models\Attendance::findOrFail($id);

        try {
            $this->attendanceService->revertToSubmitted($attendance, $admin);
            return response()->json(['message' => 'Đã hoàn duyệt chấm công', 'data' => $attendance->fresh()]);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Lỗi: ' . $e->getMessage()], 400);
        }
    }

    public function rejectAttendance(Request $request, string $projectId, string $id)
    {
        $admin = auth('admin')->user();
        $project = Project::findOrFail($projectId);
        $this->crmRequire($admin, Permissions::ATTENDANCE_APPROVE, $project);

        $request->validate(['reason' => 'required|string|max:500']);

        $attendance = \App\Models\Attendance::findOrFail($id);
        $this->attendanceService->reject($attendance, $admin, $request->reason);

        return response()->json(['message' => 'Đã từ chối chấm công', 'data' => $attendance->fresh()]);
    }

    public function attendanceStatistics(Request $request, string $projectId)
    {
        $data = $this->attendanceService->getMonthlyStatistics(
            (int) $request->year,
            (int) $request->month,
            (int) $projectId,
            $request->user_id ? (int) $request->user_id : null
        );
        return response()->json($data);
    }

    public function getShifts(Request $request, string $projectId)
    {
        $query = \App\Models\WorkShift::where('project_id', $projectId);
        if ($request->active_only)
            $query->where('is_active', true);
        return response()->json($query->orderBy('start_time')->get());
    }

    public function storeShift(Request $request, string $projectId)
    {
        $data = array_merge($request->all(), ['project_id' => $projectId]);
        $shift = $this->attendanceService->createShift($data);
        return response()->json(['message' => 'Tạo ca thành công', 'data' => $shift], 201);
    }

    public function getLaborProductivity(Request $request, string $projectId)
    {
        $query = \App\Models\LaborProductivity::with(['user:id,name', 'task:id,name', 'creator:id,name'])
            ->forProject($projectId);

        if ($request->user_id)
            $query->forUser($request->user_id);
        if ($request->task_id)
            $query->where('task_id', $request->task_id);
        if ($request->from)
            $query->where('record_date', '>=', $request->from);
        if ($request->to)
            $query->where('record_date', '<=', $request->to);

        return response()->json($query->orderByDesc('record_date')->paginate($request->per_page ?? 20));
    }

    public function storeLaborProductivity(Request $request, string $projectId)
    {
        $admin = auth('admin')->user();
        $record = $this->productivityService->upsert(
            array_merge($request->all(), ['project_id' => $projectId]),
            null,
            $admin
        );

        return response()->json([
            'message' => 'Ghi nhận năng suất thành công',
            'data' => $record,
        ], 201);
    }

    public function destroyLaborProductivity(string $projectId, string $id)
    {
        \App\Models\LaborProductivity::where('project_id', $projectId)->findOrFail($id)->delete();
        return response()->json(['message' => 'Đã xóa']);
    }

    public function laborProductivityDashboard(Request $request, string $projectId)
    {
        $data = $this->productivityService->getDashboardData((int) $projectId, $request->all());
        return response()->json($data);
    }

    /**
     * Tổng hợp chi phí nhân công từ chấm công theo tháng
     */
    public function generateLaborCosts(Request $request, string $projectId)
    {
        $admin = auth('admin')->user();
        $project = Project::findOrFail($projectId);

        $validated = $request->validate([
            'year' => 'required|integer|min:2020|max:2030',
            'month' => 'required|integer|min:1|max:12',
        ]);

        try {
            $result = $this->attendanceService->generateBatchLaborCosts(
                (int) $project->id,
                (int) $validated['year'],
                (int) $validated['month'],
                $admin
            );

            return response()->json([
                'message' => "Đã tạo {$result['created']} chi phí nhân công, tổng " . number_format($result['total_amount'], 0, ',', '.') . 'đ',
                'data' => $result,
            ]);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Lỗi: ' . $e->getMessage()], 500);
        }
    }

    // ===================================================================
    // WARRANTY & MAINTENANCE MODULE
    // ===================================================================

    /**
     * Store a new project warranty
     */
    public function storeProjectWarranty(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::WARRANTY_CREATE, $project);

        $validated = $request->validate([
            'handover_date' => 'required|date',
            'warranty_content' => 'required|string',
            'warranty_start_date' => 'required|date',
            'warranty_end_date' => 'required|date|after_or_equal:warranty_start_date',
            'notes' => 'nullable|string',
        ]);

        try {
            DB::beginTransaction();
            $data = array_merge($validated, ['project_id' => $project->id]);
            $warranty = $this->warrantyService->upsertWarranty($data, null, $user);
            $this->attachmentService->handleCrmUpload($request, $warranty, "projects/{$project->id}/warranties", false);

            DB::commit();
            return back()->with('success', 'Đã lưu thông tin bảo hành.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * Update project warranty
     */
    public function updateProjectWarranty(Request $request, string $projectId, string $uuid)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::WARRANTY_UPDATE, $project);

        $warranty = \App\Models\ProjectWarranty::where('project_id', $project->id)->where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))->firstOrFail();

        if (!in_array($warranty->status, ['draft', 'rejected'])) {
            return back()->with('error', 'Chỉ sửa được phiếu bảo hành ở trạng thái nháp hoặc từ chối.');
        }

        $validated = $request->validate([
            'handover_date' => 'required|date',
            'warranty_content' => 'required|string',
            'warranty_start_date' => 'required|date',
            'warranty_end_date' => 'required|date|after_or_equal:warranty_start_date',
            'notes' => 'nullable|string',
            'status' => 'nullable|string',
        ]);

        try {
            DB::beginTransaction();
            $data = array_merge($validated, ['project_id' => $project->id]);
            $this->warrantyService->upsertWarranty($data, $warranty, $user);
            $this->attachmentService->handleDeletedRequest($request, $warranty);
            $this->attachmentService->handleCrmUpload($request, $warranty, "projects/{$project->id}/warranties", false);

            DB::commit();
            return back()->with('success', 'Đã cập nhật phiếu bảo hành.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * Submit project warranty for customer approval (draft/rejected → pending_customer)
     */
    public function submitProjectWarranty(string $projectId, string $uuid)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::WARRANTY_UPDATE, $project);

        $warranty = \App\Models\ProjectWarranty::where('project_id', $project->id)->where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))->firstOrFail();

        try {
            $this->warrantyService->updateStatus($warranty, \App\Models\ProjectWarranty::STATUS_PENDING_CUSTOMER, $user);
            return back()->with('success', 'Đã gửi phiếu bảo hành cho khách hàng duyệt.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Approve project warranty (Khách hàng duyệt hoặc BĐH duyệt hiệu chỉnh)
     */
    public function approveProjectWarranty(Request $request, string $projectId, string $uuid)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $warranty = \App\Models\ProjectWarranty::where('project_id', $project->id)->where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))->firstOrFail();
        $wasRevert = $warranty->status === 'pending_management_revert';
        $perm = $wasRevert ? Permissions::COST_APPROVE_MANAGEMENT : Permissions::WARRANTY_APPROVE;
        if (!$this->crmCan($user, Permissions::WARRANTY_APPROVE, $project)) {
            $this->crmRequire($user, $perm, $project);
        }

        try {
            $this->warrantyService->updateStatus($warranty, \App\Models\ProjectWarranty::STATUS_APPROVED, $user);
            return back()->with('success', $wasRevert ? 'BĐH đã duyệt hoàn phiếu bảo hành về nháp.' : 'Đã duyệt phiếu bảo hành.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function revertProjectWarrantyToDraft(Request $request, string $projectId, string $uuid)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $isSuperAdmin = method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();

        $warranty = \App\Models\ProjectWarranty::where('project_id', $project->id)->where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))->firstOrFail();

        if (!$isSuperAdmin && $warranty->created_by !== $user->id && !$user->can(Permissions::WARRANTY_REVERT) && !$user->can(Permissions::WARRANTY_APPROVE) && !$user->can(Permissions::COST_APPROVE_MANAGEMENT)) {
            return back()->with('error', 'Bạn không có quyền hoàn duyệt phiếu này.');
        }

        try {
            $wasApproved = $warranty->status === 'approved';
            $this->warrantyService->revertToDraft($warranty, $user, $request->input('reason'));
            return back()->with('success', $wasApproved
                ? 'Đã gửi yêu cầu xin hiệu chỉnh phiếu bảo hành đến Ban điều hành.'
                : 'Đã hoàn duyệt phiếu bảo hành về trạng thái nháp.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Reject project warranty
     */
    public function rejectProjectWarranty(Request $request, string $projectId, string $uuid)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $warranty = \App\Models\ProjectWarranty::where('project_id', $project->id)->where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))->firstOrFail();
        $perm = $warranty->status === 'pending_management_revert' ? Permissions::COST_APPROVE_MANAGEMENT : Permissions::WARRANTY_APPROVE;
        if (!$this->crmCan($user, Permissions::WARRANTY_APPROVE, $project)) {
            $this->crmRequire($user, $perm, $project);
        }

        try {
            $this->warrantyService->reject($warranty, $user, $request->input('reason'));
            return back()->with('success', 'Đã từ chối phiếu bảo hành.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Delete project warranty
     */
    public function destroyProjectWarranty(string $projectId, string $uuid)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::WARRANTY_DELETE, $project);

        \App\Models\ProjectWarranty::where('project_id', $project->id)->where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))->firstOrFail()->delete();

        return back()->with('success', 'Đã xóa phiếu bảo hành.');
    }

    /**
     * Store project maintenance
     */
    public function storeProjectMaintenance(Request $request, string $projectId)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::WARRANTY_CREATE, $project);

        $validated = $request->validate([
            'maintenance_date' => 'required|date',
            'notes' => 'nullable|string',
        ]);

        try {
            DB::beginTransaction();
            $data = array_merge($validated, ['project_id' => $project->id]);
            $maintenance = $this->warrantyService->upsertMaintenance($data, null, $user);
            $this->attachmentService->handleCrmUpload($request, $maintenance, "projects/{$project->id}/maintenance", false);

            DB::commit();
            return back()->with('success', 'Đã tạo phiếu bảo trì.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    public function updateProjectMaintenance(Request $request, string $projectId, string $uuid)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::WARRANTY_UPDATE, $project);

        $maintenance = \App\Models\ProjectMaintenance::where('project_id', $project->id)->where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))->firstOrFail();

        if (!in_array($maintenance->status, ['draft', 'rejected'])) {
            return back()->with('error', 'Chỉ sửa được phiếu ở trạng thái nháp hoặc từ chối.');
        }

        $validated = $request->validate([
            'maintenance_date' => 'required|date',
            'notes' => 'nullable|string',
        ]);

        try {
            DB::beginTransaction();
            $data = array_merge($validated, ['project_id' => $project->id]);
            $this->warrantyService->upsertMaintenance($data, $maintenance, $user);
            $this->attachmentService->handleDeletedRequest($request, $maintenance);
            $this->attachmentService->handleCrmUpload($request, $maintenance, "projects/{$project->id}/maintenance", false);

            DB::commit();
            return back()->with('success', 'Đã cập nhật phiếu bảo trì.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Lỗi: ' . $e->getMessage());
        }
    }

    /**
     * Submit project maintenance for customer approval (draft → pending_customer)
     */
    public function submitProjectMaintenance(string $projectId, string $uuid)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::WARRANTY_UPDATE, $project);

        $maintenance = \App\Models\ProjectMaintenance::where('project_id', $project->id)->where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))->firstOrFail();

        try {
            $this->warrantyService->updateStatus($maintenance, \App\Models\ProjectMaintenance::STATUS_PENDING_CUSTOMER, $user);
            return back()->with('success', 'Đã gửi phiếu bảo trì cho khách hàng duyệt.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Approve project maintenance (pending_customer → approved hoặc BĐH duyệt hiệu chỉnh)
     */
    public function approveProjectMaintenance(Request $request, string $projectId, string $uuid)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $maintenance = \App\Models\ProjectMaintenance::where('project_id', $project->id)->where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))->firstOrFail();
        $wasRevert = $maintenance->status === 'pending_management_revert';
        $perm = $wasRevert ? Permissions::COST_APPROVE_MANAGEMENT : Permissions::WARRANTY_APPROVE;
        if (!$this->crmCan($user, Permissions::WARRANTY_APPROVE, $project)) {
            $this->crmRequire($user, $perm, $project);
        }

        try {
            $this->warrantyService->updateStatus($maintenance, \App\Models\ProjectMaintenance::STATUS_APPROVED, $user);
            return back()->with('success', $wasRevert ? 'BĐH đã duyệt hoàn phiếu bảo trì về nháp.' : 'Đã duyệt phiếu bảo trì.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function revertProjectMaintenanceToDraft(Request $request, string $projectId, string $uuid)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $isSuperAdmin = method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();

        $maintenance = \App\Models\ProjectMaintenance::where('project_id', $project->id)->where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))->firstOrFail();

        if (!$isSuperAdmin && $maintenance->created_by !== $user->id && !$user->can(Permissions::WARRANTY_REVERT) && !$user->can(Permissions::WARRANTY_APPROVE) && !$user->can(Permissions::COST_APPROVE_MANAGEMENT)) {
            return back()->with('error', 'Bạn không có quyền hoàn duyệt phiếu này.');
        }

        try {
            $wasPendingRevert = $maintenance->status === 'pending_management_revert';
            $this->warrantyService->revertToDraft($maintenance, $user, $request->input('reason'));
            $msg = $wasPendingRevert
                ? 'Ban điều hành đã duyệt hoàn phiếu bảo trì về nháp.'
                : ($maintenance->fresh()->status === 'pending_management_revert'
                    ? 'Đã gửi yêu cầu xin hiệu chỉnh phiếu bảo trì lên Ban điều hành.'
                    : 'Đã hoàn duyệt phiếu bảo trì về nháp.');
            return back()->with('success', $msg);
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Reject project maintenance (pending_customer → rejected)
     */
    public function rejectProjectMaintenance(Request $request, string $projectId, string $uuid)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $maintenance = \App\Models\ProjectMaintenance::where('project_id', $project->id)->where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))->firstOrFail();
        $perm = $maintenance->status === 'pending_management_revert' ? Permissions::COST_APPROVE_MANAGEMENT : Permissions::WARRANTY_APPROVE;
        if (!$this->crmCan($user, Permissions::WARRANTY_APPROVE, $project)) {
            $this->crmRequire($user, $perm, $project);
        }

        try {
            $this->warrantyService->reject($maintenance, $user, $request->input('reason'));
            return back()->with('success', 'Đã từ chối phiếu bảo trì.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Delete project maintenance
     */
    public function destroyProjectMaintenance(string $projectId, string $uuid)
    {
        $project = Project::findOrFail($projectId);
        $user = auth('admin')->user();
        $this->crmRequire($user, Permissions::WARRANTY_DELETE, $project);

        $maintenance = \App\Models\ProjectMaintenance::where('project_id', $project->id)->where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))->firstOrFail();

        if (!in_array($maintenance->status, ['draft', 'rejected'])) {
            return back()->with('error', 'Chỉ xóa được phiếu ở trạng thái nháp hoặc từ chối.');
        }

        $maintenance->delete();

        return back()->with('success', 'Đã xóa phiếu bảo trì.');
    }
}
