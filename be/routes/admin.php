<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\NotificationController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\PermissionController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\FileController;
use App\Http\Controllers\Admin\CrmSystemLogController;
use App\Http\Controllers\Admin\CrmActivityLogController;


// Admin Auth Routes (public)
Route::prefix('admin')->name('admin.')->group(function () {
    Route::middleware('guest:admin')->group(function () {
        Route::get('/login', [AuthController::class, 'showLoginForm'])->name('login');
        Route::post('/login', [AuthController::class, 'login']);
    });

    Route::middleware('auth:admin')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

        // Dashboard
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('/dashboard', [DashboardController::class, 'index']);

        // Users Management
        Route::prefix('users')->name('users.')->group(function () {
            Route::get('/', [UserController::class, 'index'])->name('index');
            Route::get('/{id}', [UserController::class, 'show'])->name('show');
            Route::put('/{id}', [UserController::class, 'update'])->name('update');
            Route::post('/{id}/ban', [UserController::class, 'ban'])->name('ban');
            Route::post('/{id}/unban', [UserController::class, 'unban'])->name('unban');
            Route::delete('/{id}', [UserController::class, 'destroy'])->name('destroy');
        });


        // Notifications Management
        Route::prefix('notifications')->name('notifications.')->group(function () {
            Route::get('/', [NotificationController::class, 'index'])->name('index');
            Route::get('/create', [NotificationController::class, 'create'])->name('create');
            Route::post('/broadcast', [NotificationController::class, 'broadcast'])->name('broadcast');
        });

        // Settings Management
        Route::prefix('settings')->name('settings.')->group(function () {
            Route::get('/', [SettingController::class, 'index'])->name('index');
            Route::post('/', [SettingController::class, 'store'])->name('store');
            Route::put('/', [SettingController::class, 'update'])->name('update');
            Route::delete('/{id}', [SettingController::class, 'destroy'])->name('destroy');
        });

        // Roles Management
        Route::prefix('roles')->name('roles.')->group(function () {
            Route::get('/', [RoleController::class, 'index'])->name('index');
            Route::get('/create', [RoleController::class, 'create'])->name('create');
            Route::post('/', [RoleController::class, 'store'])->name('store');
            Route::get('/{id}', [RoleController::class, 'show'])->name('show');
            Route::get('/{id}/edit', [RoleController::class, 'edit'])->name('edit');
            Route::put('/{id}', [RoleController::class, 'update'])->name('update');
            Route::delete('/{id}', [RoleController::class, 'destroy'])->name('destroy');
        });

        // Permissions Management
        Route::prefix('permissions')->name('permissions.')->group(function () {
            Route::get('/', [PermissionController::class, 'index'])->name('index');
            Route::get('/create', [PermissionController::class, 'create'])->name('create');
            Route::post('/', [PermissionController::class, 'store'])->name('store');
            Route::get('/{id}/edit', [PermissionController::class, 'edit'])->name('edit');
            Route::put('/{id}', [PermissionController::class, 'update'])->name('update');
            Route::delete('/{id}', [PermissionController::class, 'destroy'])->name('destroy');
            Route::get('/admin-roles', [PermissionController::class, 'manageAdminRoles'])->name('adminRoles');
            Route::put('/admins/{id}/roles', [PermissionController::class, 'updateAdminRole'])->name('updateAdminRole');
        });

        // Files Management
        Route::prefix('files')->name('files.')->group(function () {
            Route::get('/', [FileController::class, 'index'])->name('index');
            Route::post('/upload', [FileController::class, 'upload'])->name('upload');
            Route::get('/{id}/download', [FileController::class, 'download'])->name('download');
            Route::delete('/{id}', [FileController::class, 'destroy'])->name('destroy');
        });
    });
});

// ============================================================
// CRM Routes
// ============================================================
use App\Http\Controllers\Admin\CrmDashboardController;
use App\Http\Controllers\Admin\CrmProjectsController;
use App\Http\Controllers\Admin\CrmHrController;
use App\Http\Controllers\Admin\CrmPayrollController;
use App\Http\Controllers\Admin\CrmFinanceController;
use App\Http\Controllers\Admin\CrmMaterialsController;
use App\Http\Controllers\Admin\CrmOperationsController;
use App\Http\Controllers\Admin\CrmCostGroupsController;
use App\Http\Controllers\Admin\CrmEquipmentController;
use App\Http\Controllers\Admin\CrmGlobalEquipmentController;
use App\Http\Controllers\Admin\CrmSettingsController;
use App\Http\Controllers\Admin\CrmApprovalController;
use App\Http\Controllers\Admin\CrmWarehouseInventoryController;
use App\Http\Controllers\Admin\CrmRolesController;
use App\Http\Controllers\Admin\CrmNotificationController;
use App\Http\Controllers\Admin\CrmFilesController;
use App\Http\Controllers\Admin\CrmKpiController;
use App\Http\Controllers\Admin\CrmSubcontractorController;
use App\Http\Controllers\Admin\CrmSupplierController;
use App\Http\Controllers\Admin\CrmAcceptanceTemplateController;
use App\Http\Controllers\Admin\CrmAiChatController;
use App\Http\Controllers\Admin\CrmPettyCashController;
use App\Http\Controllers\Admin\CrmMonthlyPlanController;
use App\Http\Controllers\Admin\CrmReportsController;

Route::name('crm.')->middleware(['auth:admin'])->group(function () {

    // Dashboard
    Route::get('/', [CrmDashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard', [CrmDashboardController::class, 'index']);
    Route::get('/dashboard/realtime-data', [CrmDashboardController::class, 'realtimeData'])->name('dashboard.realtime-data');

    // Reports (Báo cáo tổng quan — 5 hạng mục đầu sidebar, strictly READ-ONLY)
    Route::prefix('reports')->name('reports.')->group(function () {
        Route::get('/projects', [CrmReportsController::class, 'projects'])->name('projects');
        Route::get('/cashflow', [CrmReportsController::class, 'cashflow'])->name('cashflow');
        Route::get('/cashflow/realtime-data', [CrmReportsController::class, 'cashflowRealtimeData'])->name('cashflow.realtime-data');
        Route::get('/materials', [CrmReportsController::class, 'materials'])->name('materials');
        Route::get('/subcontractors', [CrmReportsController::class, 'subcontractors'])->name('subcontractors');
        Route::get('/suppliers', [CrmReportsController::class, 'suppliers'])->name('suppliers');
    });

    // Global Search
    Route::get('/search-global', [CrmDashboardController::class, 'searchGlobal'])->name('search-global');

    // AI Chat — Disabled (Phase 3: CRM AI bot hidden, keep controller/service intact)
    // Route::post('/ai-chat/send', [CrmAiChatController::class, 'send'])->name('ai-chat.send');

    // Approval Center (Trung tâm duyệt yêu cầu)
    Route::prefix('approvals')->name('approvals.')->group(function () {
        Route::get('/', [CrmApprovalController::class, 'index'])->name('index');
        Route::get('/export-excel', [CrmApprovalController::class, 'exportApprovedBills'])->name('export-excel');
        Route::post('/{id}/approve-management', [CrmApprovalController::class, 'approveManagement'])->name('approve.management');
        Route::post('/{id}/approve-accountant', [CrmApprovalController::class, 'approveAccountant'])->name('approve.accountant');
        Route::post('/{id}/reject', [CrmApprovalController::class, 'reject'])->name('reject');

        // Customer Acceptance
        Route::post('/acceptance/{id}/approve', [CrmApprovalController::class, 'approveCustomerAcceptance'])->name('acceptance.approve');
        Route::post('/acceptance/{id}/reject', [CrmApprovalController::class, 'rejectAcceptance'])->name('acceptance.reject');

        // Supervisor Acceptance (GS duyệt nghiệm thu)
        Route::post('/acceptance-supervisor/{id}/approve', [CrmApprovalController::class, 'approveSupervisorAcceptance'])->name('acceptance-supervisor.approve');
        Route::post('/acceptance-supervisor/{id}/reject', [CrmApprovalController::class, 'rejectSupervisorAcceptance'])->name('acceptance-supervisor.reject');

        // PM Acceptance (QLDA duyệt nghiệm thu)
        Route::post('/acceptance-pm/{id}/approve', [CrmApprovalController::class, 'approvePMAcceptance'])->name('acceptance-pm.approve');
        Route::post('/acceptance-pm/{id}/reject', [CrmApprovalController::class, 'rejectPMAcceptance'])->name('acceptance-pm.reject');

        // Change Request
        Route::post('/change-request/{id}/approve', [CrmApprovalController::class, 'approveChangeRequest'])->name('change-request.approve');
        Route::post('/change-request/{id}/reject', [CrmApprovalController::class, 'rejectChangeRequest'])->name('change-request.reject');

        // Additional Cost
        Route::post('/additional-cost/{id}/approve', [CrmApprovalController::class, 'approveAdditionalCost'])->name('additional-cost.approve');
        Route::post('/additional-cost/{id}/reject', [CrmApprovalController::class, 'rejectAdditionalCost'])->name('additional-cost.reject');

        // Subcontractor Payment
        Route::post('/sub-payment/{id}/approve', [CrmApprovalController::class, 'approveSubPayment'])->name('sub-payment.approve');
        Route::post('/sub-payment/{id}/confirm', [CrmApprovalController::class, 'confirmSubPayment'])->name('sub-payment.confirm');
        Route::post('/sub-payment/{id}/reject', [CrmApprovalController::class, 'rejectSubPayment'])->name('sub-payment.reject');

        // Contract (KH duyệt hợp đồng)
        Route::post('/contract/{id}/approve', [CrmApprovalController::class, 'approveContract'])->name('contract.approve');
        Route::post('/contract/{id}/reject', [CrmApprovalController::class, 'rejectContract'])->name('contract.reject');

        // Project Payment (KH duyệt thanh toán)
        Route::post('/payment/{id}/approve', [CrmApprovalController::class, 'approvePayment'])->name('payment.approve');
        Route::post('/payment/{id}/confirm', [CrmApprovalController::class, 'confirmProjectPayment'])->name('payment.confirm');
        Route::post('/payment/{id}/reject', [CrmApprovalController::class, 'rejectPayment'])->name('payment.reject');

        // Material Bill (Phiếu vật tư)
        Route::post('/material-bill/{id}/approve', [CrmApprovalController::class, 'approveMaterialBill'])->name('material-bill.approve');
        Route::post('/material-bill/{id}/reject', [CrmApprovalController::class, 'rejectMaterialBill'])->name('material-bill.reject');

        // Subcontractor Acceptance (Nghiệm thu NTP)
        Route::post('/sub-acceptance/{id}/approve', [CrmApprovalController::class, 'approveSubAcceptance'])->name('sub-acceptance.approve');
        Route::post('/sub-acceptance/{id}/reject', [CrmApprovalController::class, 'rejectSubAcceptance'])->name('sub-acceptance.reject');

        // Supplier Acceptance (Nghiệm thu NCC)
        Route::post('/supplier-acceptance/{id}/approve', [CrmApprovalController::class, 'approveSupplierAcceptance'])->name('supplier-acceptance.approve');
        Route::post('/supplier-acceptance/{id}/reject', [CrmApprovalController::class, 'rejectSupplierAcceptance'])->name('supplier-acceptance.reject');

        // Construction Log (Nhật ký công trường)
        Route::post('/construction-log/{id}/approve', [CrmApprovalController::class, 'approveConstructionLog'])->name('construction-log.approve');
        Route::post('/construction-log/{id}/reject', [CrmApprovalController::class, 'rejectConstructionLog'])->name('construction-log.reject');

        // Schedule Adjustment (Điều chỉnh tiến độ)
        Route::post('/schedule-adjustment/{id}/approve', [CrmApprovalController::class, 'approveScheduleAdjustment'])->name('schedule-adjustment.approve');
        Route::post('/schedule-adjustment/{id}/reject', [CrmApprovalController::class, 'rejectScheduleAdjustment'])->name('schedule-adjustment.reject');

        // Defect Verify (Xác nhận lỗi đã sửa)
        Route::post('/defect/{id}/verify', [CrmApprovalController::class, 'verifyDefectFromApproval'])->name('defect.verify');
        Route::post('/defect/{id}/reject', [CrmApprovalController::class, 'rejectDefectFromApproval'])->name('defect.reject');

        // Project Budget (Ngân sách dự án)
        Route::post('/budget/{id}/approve', [CrmApprovalController::class, 'approveBudget'])->name('budget.approve');
        Route::post('/budget/{id}/reject', [CrmApprovalController::class, 'rejectBudget'])->name('budget.reject');

        // Warehouse Export (Xuất kho)
        Route::post('/warehouse-export/{id}/approve', [CrmApprovalController::class, 'approveWarehouseExport'])->name('warehouse-export.approve');
        Route::post('/warehouse-export/{id}/reject', [CrmApprovalController::class, 'rejectWarehouseExport'])->name('warehouse-export.reject');

        // Equipment Purchase
        Route::post('/equipment-purchase/{id}/approve-management', [CrmApprovalController::class, 'approveEquipmentPurchaseManagement'])->name('equipment-purchase.approve-management');
        Route::post('/equipment-purchase/{id}/confirm-accountant', [CrmApprovalController::class, 'approveEquipmentPurchaseAccountant'])->name('equipment-purchase.confirm-accountant');
        Route::post('/equipment-purchase/{id}/reject', [CrmApprovalController::class, 'rejectEquipmentPurchase'])->name('equipment-purchase.reject');

        // Attendance (Chấm công — HR)
        Route::post('/attendance/{id}/approve', [CrmApprovalController::class, 'approveAttendance'])->name('attendance.approve');
        Route::post('/attendance/{id}/reject', [CrmApprovalController::class, 'rejectAttendance'])->name('attendance.reject');

        // Maintenance
        Route::post('/maintenance/{id}/approve', [CrmApprovalController::class, 'approveMaintenance'])->name('maintenance.approve');
        Route::post('/maintenance/{id}/reject', [CrmApprovalController::class, 'rejectMaintenance'])->name('maintenance.reject');

        // Warranty
        Route::post('/warranty/{id}/approve', [CrmApprovalController::class, 'approveWarranty'])->name('warranty.approve');
        Route::post('/warranty/{id}/reject', [CrmApprovalController::class, 'rejectWarranty'])->name('warranty.reject');

        // Payroll
        Route::post('/payroll/{id}/approve', [CrmApprovalController::class, 'approvePayroll'])->name('payroll.approve');
        Route::post('/payroll/{id}/reject', [CrmApprovalController::class, 'rejectPayroll'])->name('payroll.reject');
    });


    // Roles & Permissions (Phân quyền vai trò)
    Route::prefix('roles')->name('roles.')->group(function () {
        Route::get('/', [CrmRolesController::class, 'index'])->name('index');
        Route::post('/', [CrmRolesController::class, 'store'])->name('store');
        Route::put('/{id}', [CrmRolesController::class, 'update'])->name('update');
        Route::delete('/{id}', [CrmRolesController::class, 'destroy'])->name('destroy');
        Route::post('/{id}/assign-user', [CrmRolesController::class, 'assignUser'])->name('assign-user');
        Route::post('/{id}/remove-user', [CrmRolesController::class, 'removeUser'])->name('remove-user');
    });

    // Notifications (Thông báo hệ thống)
    Route::prefix('notifications')->name('notifications.')->group(function () {
        Route::get('/', [CrmNotificationController::class, 'index'])->name('index');
        Route::post('/send', [CrmNotificationController::class, 'send'])->name('send');
        Route::put('/{id}/read', [CrmNotificationController::class, 'markAsRead'])->name('read');
        Route::put('/read-all', [CrmNotificationController::class, 'markAllRead'])->name('read-all');
        Route::delete('/{id}', [CrmNotificationController::class, 'destroy'])->name('destroy');
        Route::post('/bulk-delete', [CrmNotificationController::class, 'bulkDestroy'])->name('bulk-destroy');
    });

    // Files (Tổng hợp File)
    Route::prefix('files')->name('files.')->group(function () {
        Route::get('/', [CrmFilesController::class, 'index'])->name('index');
        Route::get('/{id}/download', [CrmFilesController::class, 'download'])->name('download');
        Route::delete('/{id}', [CrmFilesController::class, 'destroy'])->name('destroy');
        Route::post('/bulk-delete', [CrmFilesController::class, 'bulkDestroy'])->name('bulk-destroy');
    });

    // System Logs (Nhật ký hệ thống)
    Route::prefix('system-logs')->name('system-logs.')->group(function () {
        Route::get('/', [CrmSystemLogController::class, 'index'])->name('index');
        Route::post('/clear', [CrmSystemLogController::class, 'clear'])->name('clear');
        Route::get('/download', [CrmSystemLogController::class, 'download'])->name('download');
    });

    // Activity Logs & Audit Trail (Nhật ký thao tác & Truy xuất dữ liệu)
    Route::get('/admin/activity-logs', fn() => redirect('/activity-logs'));
    Route::get('/admin/system-logs', fn() => redirect('/system-logs'));
    Route::prefix('activity-logs')->name('activity-logs.')->group(function () {
        Route::get('/', [CrmActivityLogController::class, 'index'])->name('index');
        Route::get('/show/{id}', [CrmActivityLogController::class, 'show'])->name('show');
        Route::get('/deleted', [CrmActivityLogController::class, 'deletedRecords'])->name('deleted');
        Route::post('/restore', [CrmActivityLogController::class, 'restoreRecord'])->name('restore');
        Route::get('/export', [CrmActivityLogController::class, 'export'])->name('export');
    });

    // Petty Cash (Quản lý Tiền mặt)
    Route::get('/admin/petty-cash', fn() => redirect('/petty-cash'));
    Route::prefix('petty-cash')->name('petty-cash.')->group(function () {
        Route::get('/', [CrmPettyCashController::class, 'index'])->name('index');
        Route::post('/', [CrmPettyCashController::class, 'store'])->name('store');
        Route::put('/{id}', [CrmPettyCashController::class, 'update'])->name('update');
        Route::delete('/{id}', [CrmPettyCashController::class, 'destroy'])->name('destroy');
        Route::post('/{id}/approve', [CrmPettyCashController::class, 'approve'])->name('approve');
        Route::post('/{id}/reject', [CrmPettyCashController::class, 'reject'])->name('reject');
        Route::get('/export', [CrmPettyCashController::class, 'export'])->name('export');
    });



    // User Guide (Hướng dẫn sử dụng)
    Route::get('/user-guide', function () {
        return \Inertia\Inertia::render('Crm/UserGuide/Index');
    })->name('user-guide');

    // Projects
    Route::prefix('projects')->name('projects.')->group(function () {
        Route::get('/', [CrmProjectsController::class, 'index'])->name('index');
        Route::post('/', [CrmProjectsController::class, 'store'])->name('store');
        Route::get('/{id}', [CrmProjectsController::class, 'show'])->name('show');
        Route::put('/{id}', [CrmProjectsController::class, 'update'])->name('update');
        Route::delete('/{id}', [CrmProjectsController::class, 'destroy'])->name('destroy');

        // Sub-item CRUD (nested under project)
        // Costs
        Route::post('/{project}/costs', [CrmProjectsController::class, 'storeCost'])->name('costs.store');
        Route::get('/{project}/costs/{cost}', function ($project) {
            return redirect("/projects/{$project}");
        })->name('costs.show');
        Route::put('/{project}/costs/{cost}', [CrmProjectsController::class, 'updateCost'])->name('costs.update');
        Route::delete('/{project}/costs/{cost}', [CrmProjectsController::class, 'destroyCost'])->name('costs.destroy');
        Route::post('/{project}/costs/{cost}/submit', [CrmProjectsController::class, 'submitCost'])->name('costs.submit');
        Route::post('/{project}/costs/{cost}/approve-management', [CrmProjectsController::class, 'approveCostManagement'])->name('costs.approve.management');
        Route::post('/{project}/costs/{cost}/approve-accountant', [CrmProjectsController::class, 'approveCostAccountant'])->name('costs.approve.accountant');
        Route::post('/{project}/costs/{cost}/reject', [CrmProjectsController::class, 'rejectCost'])->name('costs.reject');
        Route::post('/{project}/costs/{cost}/revert', [CrmProjectsController::class, 'revertCostToDraft'])->name('costs.revert');
        Route::post('/{project}/costs/{cost}/cancel', [CrmProjectsController::class, 'cancelCost'])->name('costs.cancel');
        Route::post('/{project}/costs/{cost}/attach-files', [CrmProjectsController::class, 'attachFilesToCost'])->name('costs.attach-files');

        // Payments
        Route::post('/{project}/payments', [CrmProjectsController::class, 'storePayment'])->name('payments.store');
        Route::post('/{project}/payments/{payment}/submit', [CrmProjectsController::class, 'submitPayment'])->name('payments.submit');
        Route::put('/{project}/payments/{payment}', [CrmProjectsController::class, 'updatePayment'])->name('payments.update');
        Route::post('/{project}/payments/{payment}/mark-paid', [CrmProjectsController::class, 'markPaymentPaidByCustomer'])->name('payments.mark-paid');
        Route::post('/{project}/payments/{payment}/upload-proof', [CrmProjectsController::class, 'uploadPaymentProof'])->name('payments.upload-proof');
        Route::post('/{project}/payments/{payment}/customer-approve', [CrmProjectsController::class, 'approvePaymentByCustomer'])->name('payments.customer-approve');
        Route::post('/{project}/payments/{payment}/customer-reject', [CrmProjectsController::class, 'rejectPaymentByCustomer'])->name('payments.customer-reject');
        Route::post('/{project}/payments/{payment}/confirm', [CrmProjectsController::class, 'confirmPayment'])->name('payments.confirm');
        Route::post('/{project}/payments/{payment}/reject', [CrmProjectsController::class, 'rejectPayment'])->name('payments.reject');
        Route::post('/{project}/payments/{payment}/revert', [CrmProjectsController::class, 'revertPaymentToPending'])->name('payments.revert');
        Route::delete('/{project}/payments/{payment}', [CrmProjectsController::class, 'destroyPayment'])->name('payments.destroy');
        Route::post('/{project}/payments/{payment}/attach-files', [CrmProjectsController::class, 'attachFilesToPayment'])->name('payments.attach-files');

        // Personnel
        Route::post('/{project}/personnel', [CrmProjectsController::class, 'storePersonnel'])->name('personnel.store');
        Route::delete('/{project}/personnel/{personnel}', [CrmProjectsController::class, 'destroyPersonnel'])->name('personnel.destroy');

        // Construction Logs
        Route::post('/{project}/logs', [CrmProjectsController::class, 'storeLog'])->name('logs.store');
        Route::put('/{project}/logs/{log}', [CrmProjectsController::class, 'updateLog'])->name('logs.update');
        Route::post('/{project}/logs/{log}/approve', [CrmProjectsController::class, 'approveLog'])->name('logs.approve');
        Route::post('/{project}/logs/{log}/revert', [CrmProjectsController::class, 'revertLogToDraft'])->name('logs.revert');
        Route::delete('/{project}/logs/{log}', [CrmProjectsController::class, 'destroyLog'])->name('logs.destroy');
        Route::post('/{project}/logs/{log}/attach-files', [CrmProjectsController::class, 'attachFilesToLog'])->name('logs.attach-files');

        // Comments
        Route::post('/{project}/comments', [CrmProjectsController::class, 'storeComment'])->name('comments.store');
        Route::delete('/{project}/comments/{comment}', [CrmProjectsController::class, 'destroyComment'])->name('comments.destroy');

        // Defects
        Route::post('/{project}/defects', [CrmProjectsController::class, 'storeDefect'])->name('defects.store');
        Route::put('/{project}/defects/{defect}', [CrmProjectsController::class, 'updateDefect'])->name('defects.update');
        Route::delete('/{project}/defects/{defect}', [CrmProjectsController::class, 'destroyDefect'])->name('defects.destroy');
        Route::post('/{project}/defects/{defect}/attach-files', [CrmProjectsController::class, 'attachFilesToDefect'])->name('defects.attach-files');
        // Defect Workflow Actions (matching APP)
        Route::post('/{project}/defects/{defect}/mark-in-progress', [CrmProjectsController::class, 'markDefectInProgress'])->name('defects.mark-in-progress');
        Route::post('/{project}/defects/{defect}/mark-fixed', [CrmProjectsController::class, 'markDefectFixed'])->name('defects.mark-fixed');
        Route::post('/{project}/defects/{defect}/verify', [CrmProjectsController::class, 'verifyDefect'])->name('defects.verify');
        Route::post('/{project}/defects/{defect}/reject-fix', [CrmProjectsController::class, 'rejectDefectFix'])->name('defects.reject-fix');

        // Change Requests
        Route::post('/{project}/change-requests', [CrmProjectsController::class, 'storeChangeRequest'])->name('change-requests.store');
        Route::put('/{project}/change-requests/{cr}', [CrmProjectsController::class, 'updateChangeRequest'])->name('change-requests.update');
        Route::post('/{project}/change-requests/{cr}/submit', [CrmProjectsController::class, 'submitChangeRequest'])->name('change-requests.submit');
        Route::post('/{project}/change-requests/{cr}/approve', [CrmProjectsController::class, 'approveChangeRequest'])->name('change-requests.approve');
        Route::post('/{project}/change-requests/{cr}/revert', [CrmProjectsController::class, 'revertChangeRequestToDraft'])->name('change-requests.revert');
        Route::post('/{project}/change-requests/{cr}/reject', [CrmProjectsController::class, 'rejectChangeRequest'])->name('change-requests.reject');
        Route::post('/{project}/change-requests/{cr}/implement', [CrmProjectsController::class, 'implementChangeRequest'])->name('change-requests.implement');
        Route::delete('/{project}/change-requests/{cr}', [CrmProjectsController::class, 'destroyChangeRequest'])->name('change-requests.destroy');

        // Risks
        Route::post('/{project}/risks', [CrmProjectsController::class, 'storeRisk'])->name('risks.store');
        Route::put('/{project}/risks/{risk}', [CrmProjectsController::class, 'updateRisk'])->name('risks.update');
        Route::post('/{project}/risks/{risk}/resolve', [CrmProjectsController::class, 'resolveRisk'])->name('risks.resolve');
        Route::delete('/{project}/risks/{risk}', [CrmProjectsController::class, 'destroyRisk'])->name('risks.destroy');

        // Tasks (Tiến độ)
        Route::post('/{project}/tasks', [CrmProjectsController::class, 'storeTask'])->name('tasks.store');
        Route::put('/{project}/tasks/{task}', [CrmProjectsController::class, 'updateTask'])->name('tasks.update');
        Route::delete('/{project}/tasks/{task}', [CrmProjectsController::class, 'destroyTask'])->name('tasks.destroy');
        Route::post('/{project}/tasks/recalculate-all', [CrmProjectsController::class, 'recalculateAllTasks'])->name('tasks.recalculate-all');

        // Contract
        Route::post('/{project}/contract', [CrmProjectsController::class, 'storeContract'])->name('contract.store');
        Route::put('/{project}/contract', [CrmProjectsController::class, 'updateContract'])->name('contract.update');
        Route::post('/{project}/contracts/{contract}/attach-files', [CrmProjectsController::class, 'attachFilesToContract'])->name('contracts.attach-files');
        Route::post('/{project}/contract/revert', [CrmProjectsController::class, 'revertContractToDraft'])->name('contract.revert');

        // Subcontractors
        Route::post('/{project}/subcontractors', [CrmProjectsController::class, 'storeSubcontractor'])->name('subcontractors.store');
        Route::put('/{project}/subcontractors/{sub}', [CrmProjectsController::class, 'updateSubcontractor'])->name('subcontractors.update');
        Route::post('/{project}/subcontractors/{sub}/approve', [CrmProjectsController::class, 'approveSubcontractor'])->name('subcontractors.approve');
        Route::post('/{project}/subcontractors/{sub}/progress-status', [CrmProjectsController::class, 'updateSubcontractorProgressStatus'])->name('subcontractors.progress-status');
        Route::post('/{project}/subcontractors/{sub}/revert', [CrmProjectsController::class, 'revertSubcontractorToDraft'])->name('subcontractors.revert');
        Route::delete('/{project}/subcontractors/{sub}', [CrmProjectsController::class, 'destroySubcontractor'])->name('subcontractors.destroy');
        Route::post('/{project}/subcontractors/{sub}/attach-files', [CrmProjectsController::class, 'attachFilesToSubcontractor'])->name('subcontractors.attach-files');

        // Subcontractor Items (matching APP SubcontractorItemController)
        Route::post('/{project}/subcontractors/{sub}/items', [CrmProjectsController::class, 'storeSubcontractorItem'])->name('subcontractors.items.store');
        Route::put('/{project}/subcontractors/{sub}/items/{item}', [CrmProjectsController::class, 'updateSubcontractorItem'])->name('subcontractors.items.update');
        Route::delete('/{project}/subcontractors/{sub}/items/{item}', [CrmProjectsController::class, 'destroySubcontractorItem'])->name('subcontractors.items.destroy');

        // Subcontractor Payments
        Route::post('/{project}/subcontractors/{sub}/payments', [CrmProjectsController::class, 'storeSubPayment'])->name('subcontractors.payments.store');
        Route::put('/{project}/subcontractors/{sub}/payments/{payment}', [CrmProjectsController::class, 'updateSubPayment'])->name('subcontractors.payments.update');
        Route::post('/{project}/subcontractors/{sub}/payments/{payment}/submit', [CrmProjectsController::class, 'submitSubPayment'])->name('subcontractors.payments.submit');
        Route::post('/{project}/subcontractors/{sub}/payments/{payment}/approve', [CrmProjectsController::class, 'approveSubPayment'])->name('subcontractors.payments.approve');
        Route::post('/{project}/subcontractors/{sub}/payments/{payment}/reject', [CrmProjectsController::class, 'rejectSubPayment'])->name('subcontractors.payments.reject');
        Route::post('/{project}/subcontractors/{sub}/payments/{payment}/confirm', [CrmProjectsController::class, 'confirmSubPayment'])->name('subcontractors.payments.confirm');
        Route::post('/{project}/subcontractors/{sub}/payments/{payment}/revert', [CrmProjectsController::class, 'revertSubPaymentToDraft'])->name('subcontractors.payments.revert');
        Route::post('/{project}/subcontractors/{sub}/payments/{payment}/cancel', [CrmProjectsController::class, 'cancelSubPayment'])->name('subcontractors.payments.cancel');
        Route::delete('/{project}/subcontractors/{sub}/payments/{payment}', [CrmProjectsController::class, 'destroySubPayment'])->name('subcontractors.payments.destroy');

        // Subcontractor Progress
        Route::post('/{project}/subcontractors/{sub}/progress', [CrmProjectsController::class, 'storeSubProgress'])->name('subcontractors.progress.store');
        Route::put('/{project}/subcontractors/{sub}/progress/{progress}', [CrmProjectsController::class, 'updateSubProgress'])->name('subcontractors.progress.update');
        Route::post('/{project}/subcontractors/{sub}/progress/{progress}/verify', [CrmProjectsController::class, 'verifySubProgress'])->name('subcontractors.progress.verify');
        Route::delete('/{project}/subcontractors/{sub}/progress/{progress}', [CrmProjectsController::class, 'destroySubProgress'])->name('subcontractors.progress.destroy');

        // Additional Costs
        Route::post('/{project}/additional-costs', [CrmProjectsController::class, 'storeAdditionalCost'])->name('additional-costs.store');
        Route::put('/{project}/additional-costs/{ac}', [CrmProjectsController::class, 'updateAdditionalCost'])->name('additional-costs.update');
        Route::post('/{project}/additional-costs/{ac}/submit', [CrmProjectsController::class, 'submitAdditionalCost'])->name('additional-costs.submit');
        Route::post('/{project}/additional-costs/{ac}/approve', [CrmProjectsController::class, 'approveAdditionalCost'])->name('additional-costs.approve');
        Route::post('/{project}/additional-costs/{ac}/reject', [CrmProjectsController::class, 'rejectAdditionalCost'])->name('additional-costs.reject');
        Route::delete('/{project}/additional-costs/{ac}', [CrmProjectsController::class, 'destroyAdditionalCost'])->name('additional-costs.destroy');
        Route::post('/{project}/additional-costs/{ac}/attach-files', [CrmProjectsController::class, 'attachFilesToAdditionalCost'])->name('additional-costs.attach-files');
        Route::post('/{project}/additional-costs/{ac}/revert', [CrmProjectsController::class, 'revertAdditionalCostToDraft'])->name('additional-costs.revert');

        // Budgets
        Route::post('/{project}/budgets', [CrmProjectsController::class, 'storeBudget'])->name('budgets.store');
        Route::put('/{project}/budgets/{budget}', [CrmProjectsController::class, 'updateBudget'])->name('budgets.update');
        Route::post('/{project}/budgets/{budget}/submit', [CrmProjectsController::class, 'submitBudget'])->name('budgets.submit');
        Route::post('/{project}/budgets/{budget}/approve', [CrmProjectsController::class, 'approveBudgetManual'])->name('budgets.approve_manual');
        Route::post('/{project}/budgets/{budget}/reject', [CrmProjectsController::class, 'rejectBudget'])->name('budgets.reject');
        Route::post('/{project}/budgets/{budget}/recalculate', [CrmProjectsController::class, 'recalculateBudget'])->name('budgets.recalculate');
        Route::post('/{project}/budgets/{budget}/revert', [CrmProjectsController::class, 'revertBudgetToDraft'])->name('budgets.revert');
        Route::post('/{project}/budgets/{budget}/activate', [CrmProjectsController::class, 'activateBudget'])->name('budgets.activate');
        Route::delete('/{project}/budgets/{budget}', [CrmProjectsController::class, 'destroyBudget'])->name('budgets.destroy');

        // Invoices
        Route::post('/{project}/invoices', [CrmProjectsController::class, 'storeInvoice'])->name('invoices.store');
        Route::put('/{project}/invoices/{invoice}', [CrmProjectsController::class, 'updateInvoice'])->name('invoices.update');
        Route::delete('/{project}/invoices/{invoice}', [CrmProjectsController::class, 'destroyInvoice'])->name('invoices.destroy');

        // Acceptance Workflow
        Route::get('/{project}/acceptances', fn($project) => redirect("/projects/{$project}?tab=acceptance"))->name('acceptance.index');
        Route::post('/{project}/acceptances', [CrmProjectsController::class, 'storeAcceptance'])->name('acceptance.store');
        Route::put('/{project}/acceptances/{id}', [CrmProjectsController::class, 'updateAcceptance'])->name('acceptance.update');
        Route::post('/{project}/acceptances/{id}/approve', [CrmProjectsController::class, 'approveAcceptance'])->name('acceptance.approve');
        Route::delete('/{project}/acceptances/{id}', [CrmProjectsController::class, 'destroyAcceptance'])->name('acceptance.destroy');
        
        // Match Vue frontend exact URLs
        Route::post('/{project}/acceptances/{id}/supervisor-approve', [CrmProjectsController::class, 'approveAcceptanceSupervisor'])->name('acceptances.supervisor-approve');
        Route::post('/{project}/acceptances/{id}/customer-approve', [CrmProjectsController::class, 'approveAcceptanceCustomer'])->name('acceptances.customer-approve');
        Route::post('/{project}/acceptances/{id}/submit', [CrmProjectsController::class, 'submitAcceptance'])->name('acceptances.submit');
        Route::post('/{project}/acceptances/{id}/attach-files', [CrmProjectsController::class, 'attachFilesToAcceptance'])->name('acceptances.attach-files');
        Route::post('/{project}/acceptances/{id}/revert', [CrmProjectsController::class, 'revertAcceptanceToDraft'])->name('acceptances.revert');
        Route::post('/{project}/acceptances/{id}/reject', [CrmProjectsController::class, 'rejectAcceptance'])->name('acceptances.reject');

        // Documents
        Route::post('/{project}/documents', [CrmProjectsController::class, 'storeDocument'])->name('documents.store');
        Route::put('/{project}/documents/{doc}', [CrmProjectsController::class, 'updateDocument'])->name('documents.update');
        Route::delete('/{project}/documents/{doc}', [CrmProjectsController::class, 'destroyDocument'])->name('documents.destroy');

        // Project Materials (batch transaction — matching mobile APP)
        Route::post('/{project}/materials/batch', [CrmProjectsController::class, 'storeMaterialBatch'])->name('materials.batch');

        // Project Equipment (allocation — matching mobile APP)
        Route::post('/{project}/equipment/allocate', [CrmProjectsController::class, 'storeEquipmentAllocation'])->name('equipment.allocate');
        Route::post('/{project}/equipment/{allocation}/return', [CrmProjectsController::class, 'returnEquipment'])->name('equipment.return');

        // Equipment Rentals (Thuê thiết bị — matching APP EquipmentRentalController)
        Route::post('/{project}/equipment-rentals', [CrmProjectsController::class, 'storeEquipmentRental'])->name('equipment-rentals.store');
        Route::put('/{project}/equipment-rentals/{rental}', [CrmProjectsController::class, 'updateEquipmentRental'])->name('equipment-rentals.update');
        Route::post('/{project}/equipment-rentals/{rental}/submit', [CrmProjectsController::class, 'submitEquipmentRental'])->name('equipment-rentals.submit');
        Route::post('/{project}/equipment-rentals/{rental}/approve-management', [CrmProjectsController::class, 'approveRentalManagement'])->name('equipment-rentals.approve.management');
        Route::post('/{project}/equipment-rentals/{rental}/revert', [CrmProjectsController::class, 'revertRentalToDraft'])->name('equipment-rentals.revert');
        Route::post('/{project}/equipment-rentals/{rental}/confirm-accountant', [CrmProjectsController::class, 'confirmRentalAccountant'])->name('equipment-rentals.confirm.accountant');
        Route::post('/{project}/equipment-rentals/{rental}/reject', [CrmProjectsController::class, 'rejectEquipmentRental'])->name('equipment-rentals.reject');
        Route::post('/{project}/equipment-rentals/{rental}/request-return', [CrmProjectsController::class, 'requestReturnRental'])->name('equipment-rentals.request-return');
        Route::post('/{project}/equipment-rentals/{rental}/confirm-return', [CrmProjectsController::class, 'confirmReturnRental'])->name('equipment-rentals.confirm-return');
        Route::delete('/{project}/equipment-rentals/{rental}', [CrmProjectsController::class, 'destroyEquipmentRental'])->name('equipment-rentals.destroy');

        // Equipment Purchases — DISABLED: Mua sắm chuyển sang module Kho thiết bị (toàn công ty)
        // Route::post('/{project}/equipment-purchases', [CrmProjectsController::class, 'storeEquipmentPurchase'])->name('equipment-purchases.store');
        // Route::put('/{project}/equipment-purchases/{purchase}', [CrmProjectsController::class, 'updateEquipmentPurchase'])->name('equipment-purchases.update');
        // Route::post('/{project}/equipment-purchases/{purchase}/submit', [CrmProjectsController::class, 'submitEquipmentPurchase'])->name('equipment-purchases.submit');
        // Route::post('/{project}/equipment-purchases/{purchase}/approve-management', [CrmProjectsController::class, 'approvePurchaseManagement'])->name('equipment-purchases.approve.management');
        // Route::post('/{project}/equipment-purchases/{purchase}/confirm-accountant', [CrmProjectsController::class, 'confirmPurchaseAccountant'])->name('equipment-purchases.confirm.accountant');
        // Route::post('/{project}/equipment-purchases/{purchase}/reject', [CrmProjectsController::class, 'rejectEquipmentPurchase'])->name('equipment-purchases.reject');
        // Route::delete('/{project}/equipment-purchases/{purchase}', [CrmProjectsController::class, 'destroyEquipmentPurchase'])->name('equipment-purchases.destroy');

        // Asset Usages — 3-level approval workflow (Sử dụng thiết bị từ kho)
        Route::post('/{project}/asset-usages', [CrmProjectsController::class, 'storeAssetUsage'])->name('asset-usages.store');
        Route::put('/{project}/asset-usages/{usage}', [CrmProjectsController::class, 'updateAssetUsage'])->name('asset-usages.update');
        Route::post('/{project}/asset-usages/{usage}/submit', [CrmProjectsController::class, 'submitAssetUsage'])->name('asset-usages.submit');
        Route::post('/{project}/asset-usages/{usage}/approve-management', [CrmProjectsController::class, 'approveAssetUsageManagement'])->name('asset-usages.approve.management');
        Route::post('/{project}/asset-usages/{usage}/revert', [CrmProjectsController::class, 'revertAssetUsageToDraft'])->name('asset-usages.revert');
        Route::post('/{project}/asset-usages/{usage}/confirm-accountant', [CrmProjectsController::class, 'confirmAssetUsageAccountant'])->name('asset-usages.confirm.accountant');
        Route::post('/{project}/asset-usages/{usage}/reject', [CrmProjectsController::class, 'rejectAssetUsage'])->name('asset-usages.reject');
        Route::post('/{project}/asset-usages/{usage}/request-return', [CrmProjectsController::class, 'requestReturnAsset'])->name('asset-usages.request-return');
        Route::post('/{project}/asset-usages/{usage}/confirm-return', [CrmProjectsController::class, 'confirmReturnAsset'])->name('asset-usages.confirm-return');
        Route::delete('/{project}/asset-usages/{usage}', [CrmProjectsController::class, 'destroyAssetUsage'])->name('asset-usages.destroy');

        // Material Bills (matching APP MaterialBillController)
        Route::post('/{project}/material-bills', [CrmProjectsController::class, 'storeMaterialBill'])->name('material-bills.store');
        Route::put('/{project}/material-bills/{bill}', [CrmProjectsController::class, 'updateMaterialBill'])->name('material-bills.update');
        Route::delete('/{project}/material-bills/{bill}', [CrmProjectsController::class, 'destroyMaterialBill'])->name('material-bills.destroy');
        Route::post('/{project}/material-bills/{bill}/submit', [CrmProjectsController::class, 'submitMaterialBill'])->name('material-bills.submit');
        Route::post('/{project}/material-bills/{bill}/approve-management', [CrmProjectsController::class, 'approveMaterialBillManagement'])->name('material-bills.approve.management');
        Route::post('/{project}/material-bills/{bill}/approve-accountant', [CrmProjectsController::class, 'approveMaterialBillAccountant'])->name('material-bills.approve.accountant');
        Route::post('/{project}/material-bills/{bill}/revert', [CrmProjectsController::class, 'revertMaterialBillToDraft'])->name('material-bills.revert');
        Route::post('/{project}/material-bills/{bill}/cancel', [CrmProjectsController::class, 'cancelMaterialBill'])->name('material-bills.cancel');
        Route::post('/{project}/material-bills/{bill}/reject', [CrmProjectsController::class, 'rejectMaterialBill'])->name('material-bills.reject');
        Route::post('/{project}/material-bills/{bill}/attach-files', [CrmProjectsController::class, 'attachFilesToMaterialBill'])->name('material-bills.attach-files');
        Route::post('/{project}/material-bills/sync-costs', [CrmProjectsController::class, 'syncMaterialBillCosts'])->name('material-bills.sync-costs');

        // Material Quotas (matching APP MaterialQuotaController)
        Route::post('/{project}/material-quotas', [CrmProjectsController::class, 'storeMaterialQuota'])->name('material-quotas.store');
        Route::put('/{project}/material-quotas/{quota}', [CrmProjectsController::class, 'updateMaterialQuota'])->name('material-quotas.update');
        Route::delete('/{project}/material-quotas/{quota}', [CrmProjectsController::class, 'destroyMaterialQuota'])->name('material-quotas.destroy');
        Route::get('/{project}/materials/export', [CrmProjectsController::class, 'exportMaterialSummary'])->name('materials.export');
        Route::get('/{project}/finance/pnl/export', [CrmProjectsController::class, 'exportPnLSummary'])->name('finance.pnl.export');
        Route::get('/{project}/finance/cashflow/export', [CrmProjectsController::class, 'exportCashFlowSummary'])->name('finance.cashflow.export');
        Route::get('/{project}/finance/cash-flow', [CrmProjectsController::class, 'getCashFlow'])->name('finance.cash-flow');
        Route::get('/{project}/finance/profit-loss', [CrmProjectsController::class, 'getProfitLoss'])->name('finance.profit-loss');
        Route::get('/{project}/finance/budget-vs-actual', [CrmProjectsController::class, 'getBudgetVsActual'])->name('finance.budget-vs-actual');
        Route::get('/{project}/finance/subcontractor-debt', [CrmProjectsController::class, 'getSubcontractorDebt'])->name('finance.subcontractor-debt');
        Route::get('/{project}/finance/supplier-debt', [CrmProjectsController::class, 'getSupplierDebt'])->name('finance.supplier-debt');
        Route::get('/{project}/finance/warranty-retentions', [CrmProjectsController::class, 'getWarrantyRetentions'])->name('finance.warranty-retentions');


        // Attendance (CRM proxy for API AttendanceController — auth:admin)
        Route::get('/{project}/attendance/statistics', [CrmProjectsController::class, 'attendanceStatistics'])->name('attendance.statistics');
        Route::get('/{project}/attendance', [CrmProjectsController::class, 'getAttendance'])->name('attendance.index');
        Route::post('/{project}/attendance/{id}/approve', [CrmProjectsController::class, 'approveAttendance'])->name('attendance.approve');
        Route::post('/{project}/attendance/{id}/reject', [CrmProjectsController::class, 'rejectAttendance'])->name('attendance.reject');
        Route::post('/{project}/attendance/{id}/revert', [CrmProjectsController::class, 'revertAttendance'])->name('attendance.revert');
        Route::post('/{project}/attendance', [CrmProjectsController::class, 'storeAttendance'])->name('attendance.store');

        // Shifts (CRM proxy)
        Route::get('/{project}/shifts', [CrmProjectsController::class, 'getShifts'])->name('shifts.index');
        Route::post('/{project}/shifts', [CrmProjectsController::class, 'storeShift'])->name('shifts.store');

        // Labor Productivity (CRM proxy)
        Route::get('/{project}/labor-productivity/dashboard', [CrmProjectsController::class, 'laborProductivityDashboard'])->name('labor-productivity.dashboard');
        Route::get('/{project}/labor-productivity', [CrmProjectsController::class, 'getLaborProductivity'])->name('labor-productivity.index');
        Route::post('/{project}/labor-productivity', [CrmProjectsController::class, 'storeLaborProductivity'])->name('labor-productivity.store');
        Route::delete('/{project}/labor-productivity/{id}', [CrmProjectsController::class, 'destroyLaborProductivity'])->name('labor-productivity.destroy');

        // Generate Labor Costs from Attendance (Tổng hợp lương tháng)
        Route::post('/{project}/attendance/generate-labor-costs', [CrmProjectsController::class, 'generateLaborCosts'])->name('attendance.generate-labor-costs');

        // Notification Redirection Routes
        // Ensures that clicking a notification generated by an API or app action redirects to the correct CRM tab
        Route::get('/{project}/additional-costs', fn($project) => redirect("/projects/{$project}?tab=additional_costs"))->name('additional-costs.index');
        Route::get('/{project}/additional-costs/{ac}', fn($project) => redirect("/projects/{$project}?tab=additional_costs"))->name('additional-costs.show');
        Route::get('/{project}/change-requests', fn($project) => redirect("/projects/{$project}?tab=change_requests"))->name('change-requests.index');

        // Warranty & Maintenance
        Route::prefix('/{project}')->group(function () {
            Route::post('/warranties', [CrmProjectsController::class, 'storeProjectWarranty'])->name('warranties.store');
            Route::put('/warranties/{uuid}', [CrmProjectsController::class, 'updateProjectWarranty'])->name('warranties.update');
            Route::post('/warranties/{uuid}/submit', [CrmProjectsController::class, 'submitProjectWarranty'])->name('warranties.submit');
            Route::post('/warranties/{uuid}/approve', [CrmProjectsController::class, 'approveProjectWarranty'])->name('warranties.approve');
            Route::post('/warranties/{uuid}/revert', [CrmProjectsController::class, 'revertProjectWarrantyToDraft'])->name('warranties.revert');
            Route::post('/warranties/{uuid}/reject', [CrmProjectsController::class, 'rejectProjectWarranty'])->name('warranties.reject');
            Route::delete('/warranties/{uuid}', [CrmProjectsController::class, 'destroyProjectWarranty'])->name('warranties.destroy');

            Route::post('/maintenances', [CrmProjectsController::class, 'storeProjectMaintenance'])->name('maintenances.store');
            Route::put('/maintenances/{uuid}', [CrmProjectsController::class, 'updateProjectMaintenance'])->name('maintenances.update');
            Route::post('/maintenances/{uuid}/submit', [CrmProjectsController::class, 'submitProjectMaintenance'])->name('maintenances.submit');
            Route::post('/maintenances/{uuid}/approve', [CrmProjectsController::class, 'approveProjectMaintenance'])->name('maintenances.approve');
            Route::post('/maintenances/{uuid}/revert', [CrmProjectsController::class, 'revertProjectMaintenanceToDraft'])->name('maintenances.revert');
            Route::post('/maintenances/{uuid}/reject', [CrmProjectsController::class, 'rejectProjectMaintenance'])->name('maintenances.reject');
            Route::delete('/maintenances/{uuid}', [CrmProjectsController::class, 'destroyProjectMaintenance'])->name('maintenances.destroy');
        });
        Route::get('/{project}/change-requests/{cr}', fn($project) => redirect("/projects/{$project}?tab=change_requests"))->name('change-requests.show');
        Route::get('/{project}/subcontractors/{sub}', fn($project) => redirect("/projects/{$project}?tab=subcontractors"))->name('subcontractors.show');
        Route::get('/{project}/subcontractors/{sub}/payments/{payment}', fn($project) => redirect("/projects/{$project}?tab=subcontractors"))->name('subcontractors.payments.show');
        Route::get('/{project}/material-bills/{bill}', fn($project) => redirect("/projects/{$project}?tab=materials"))->name('material-bills.show');
        Route::get('/{project}/acceptance/{stage}/items/{item}', fn($project) => redirect("/projects/{$project}?tab=acceptance"))->name('acceptance.items.show');
        Route::get('/{project}/defects/{defect}', fn($project) => redirect("/projects/{$project}?tab=defects"))->name('defects.show');
        Route::get('/{project}/risks/{risk}', fn($project) => redirect("/projects/{$project}?tab=risks"))->name('risks.show');
    });

    // HR
    Route::prefix('hr')->name('hr.')->group(function () {
        Route::get('/employees', [CrmHrController::class, 'employees'])->name('employees');
        Route::post('/employees', [CrmHrController::class, 'storeEmployee'])->name('employees.store');
        Route::put('/employees/{id}', [CrmHrController::class, 'updateEmployee'])->name('employees.update');
        Route::delete('/employees/{id}', [CrmHrController::class, 'destroyEmployee'])->name('employees.destroy');
        Route::get('/employees/{id}/detail', [CrmHrController::class, 'employeeDetail'])->name('employees.detail');
        
        // Salary Config
        Route::get('/employees/{id}/salary', [CrmHrController::class, 'salaryConfig'])->name('employees.salary');
        Route::post('/employees/{id}/salary', [CrmHrController::class, 'updateSalaryConfig'])->name('employees.salary.update');

        Route::get('/departments', [CrmHrController::class, 'departments'])->name('departments');
        Route::post('/departments', [CrmHrController::class, 'storeDepartment'])->name('departments.store');
        Route::put('/departments/{id}', [CrmHrController::class, 'updateDepartment'])->name('departments.update');
        Route::delete('/departments/{id}', [CrmHrController::class, 'destroyDepartment'])->name('departments.destroy');

        // Org Chart
        Route::get('/org-chart', [CrmHrController::class, 'orgChart'])->name('org-chart');

        // Chấm công (Attendance)
        Route::get('/attendance', [CrmHrController::class, 'attendance'])->name('attendance');
        Route::post('/attendance', [CrmHrController::class, 'storeAttendanceHr'])->name('attendance.store');
        Route::post('/attendance/{id}/approve', [CrmHrController::class, 'approveAttendanceHr'])->name('attendance.approve');
        Route::post('/attendance/{id}/reject', [CrmHrController::class, 'rejectAttendanceHr'])->name('attendance.reject');
        Route::post('/attendance/{id}/revert', [CrmHrController::class, 'revertAttendanceHr'])->name('attendance.revert');
        Route::post('/attendance/generate-labor-costs', [CrmHrController::class, 'generateLaborCostsHr'])->name('attendance.generate-costs');

        // Payroll
        Route::get('/payrolls', [CrmPayrollController::class, 'index'])->name('payrolls');
        Route::post('/payrolls', [CrmPayrollController::class, 'store'])->name('payrolls.store');
        Route::put('/payrolls/{id}', [CrmPayrollController::class, 'update'])->name('payrolls.update');
        Route::delete('/payrolls/{id}', [CrmPayrollController::class, 'destroy'])->name('payrolls.destroy');
        Route::post('/payrolls/{id}/submit', [CrmPayrollController::class, 'submit'])->name('payrolls.submit');
        Route::post('/payrolls/{id}/revert', [CrmPayrollController::class, 'revert'])->name('payrolls.revert');

        // KPI
        Route::get('/kpi', [CrmKpiController::class, 'index'])->name('kpi');
        Route::post('/kpi', [CrmKpiController::class, 'store'])->name('kpi.store');
        Route::put('/kpi/{id}', [CrmKpiController::class, 'update'])->name('kpi.update');
        Route::delete('/kpi/{id}', [CrmKpiController::class, 'destroy'])->name('kpi.destroy');
        Route::patch('/kpi/{id}/verify', [CrmKpiController::class, 'verify'])->name('kpi.verify');
        Route::patch('/kpi/{id}/progress', [CrmKpiController::class, 'updateProgress'])->name('kpi.progress');
    });

    // Subcontractors
    Route::prefix('subcontractors')->name('subcontractors.')->group(function () {
        Route::get('/', [CrmSubcontractorController::class, 'index'])->name('index');
        Route::get('/detail', [CrmSubcontractorController::class, 'detail'])->name('detail');
        Route::post('/', [CrmSubcontractorController::class, 'store'])->name('store');
        Route::put('/{id}', [CrmSubcontractorController::class, 'update'])->name('update');
        Route::delete('/{id}', [CrmSubcontractorController::class, 'destroy'])->name('destroy');
    });

    // Suppliers
    Route::prefix('suppliers')->name('suppliers.')->group(function () {
        Route::get('/', [CrmSupplierController::class, 'index'])->name('index');
        Route::get('/{id}/history', [CrmSupplierController::class, 'history'])->name('history');
        Route::post('/', [CrmSupplierController::class, 'store'])->name('store');
        Route::put('/{id}', [CrmSupplierController::class, 'update'])->name('update');
        Route::delete('/{id}', [CrmSupplierController::class, 'destroy'])->name('destroy');
    });

    // Acceptance Templates (Bộ tài liệu nghiệm thu)
    Route::prefix('acceptance-templates')->name('acceptance-templates.')->group(function () {
        Route::get('/', [CrmAcceptanceTemplateController::class, 'index'])->name('index');
        Route::get('/{id}', [CrmAcceptanceTemplateController::class, 'show'])->name('show');
        Route::post('/', [CrmAcceptanceTemplateController::class, 'store'])->name('store');
        Route::put('/{id}', [CrmAcceptanceTemplateController::class, 'update'])->name('update');
        Route::put('/{id}/toggle-active', [CrmAcceptanceTemplateController::class, 'toggleActive'])->name('toggle-active');
        Route::post('/{id}/upload-documents', [CrmAcceptanceTemplateController::class, 'uploadDocuments'])->name('upload-documents');
        Route::delete('/{id}', [CrmAcceptanceTemplateController::class, 'destroy'])->name('destroy');
    });

    // Finance
    Route::prefix('finance')->name('finance.')->group(function () {
        Route::get('/', [CrmFinanceController::class, 'index'])->name('index');
        Route::get('/company-costs', [CrmFinanceController::class, 'companyCosts'])->name('company-costs');
        Route::get('/company-costs/export-excel', [CrmFinanceController::class, 'exportCompanyCosts'])->name('company-costs.export-excel');
        Route::get('/company-costs/{id}', function ($id) {
            return redirect("/finance/company-costs?id={$id}");
        })->name('company-costs.show');
        Route::post('/company-costs', [CrmFinanceController::class, 'storeCompanyCost'])->name('company-costs.store');
        Route::put('/company-costs/{id}', [CrmFinanceController::class, 'updateCompanyCost'])->name('company-costs.update');
        Route::delete('/company-costs/{id}', [CrmFinanceController::class, 'destroyCompanyCost'])->name('company-costs.destroy');
        Route::post('/company-costs/{id}/submit', [CrmFinanceController::class, 'submitCompanyCost'])->name('company-costs.submit');
        Route::post('/company-costs/{id}/revert', [CrmFinanceController::class, 'revertCompanyCostToDraft'])->name('company-costs.revert');
        Route::post('/company-costs/{id}/approve', [CrmFinanceController::class, 'approveCompanyCost'])->name('company-costs.approve');
        Route::post('/company-costs/{id}/reject', [CrmFinanceController::class, 'rejectCompanyCost'])->name('company-costs.reject');
    });

    // Top-level alias for company-costs
    Route::get('/company-costs/export-excel', [CrmFinanceController::class, 'exportCompanyCosts']);
    Route::get('/company-costs', function () {
        $query = request()->getQueryString();
        return redirect('/finance/company-costs' . ($query ? "?{$query}" : ''));
    });
    Route::get('/company-costs/{id}', function ($id) {
        return redirect("/finance/company-costs?id={$id}");
    });

    // Materials
    Route::prefix('materials')->name('materials.')->group(function () {
        Route::get('/', [CrmMaterialsController::class, 'index'])->name('index');
        Route::post('/', [CrmMaterialsController::class, 'store'])->name('store');
        Route::get('/{id}/price-history', [CrmMaterialsController::class, 'priceHistory'])->name('price-history');
        Route::put('/{id}', [CrmMaterialsController::class, 'update'])->name('update');
        Route::delete('/{id}', [CrmMaterialsController::class, 'destroy'])->name('destroy');
    });

    // Warehouse Inventory
    Route::prefix('warehouse-inventory')->name('warehouse-inventory.')->group(function () {
        Route::get('/', [CrmWarehouseInventoryController::class, 'index'])->name('index');
        Route::post('/export', [CrmWarehouseInventoryController::class, 'exportStore'])->name('export');
        
        // Warehouse Bills CRUD & Approvals
        Route::post('/bills', [CrmWarehouseInventoryController::class, 'billStore'])->name('bills.store');
        Route::put('/bills/{id}', [CrmWarehouseInventoryController::class, 'billUpdate'])->name('bills.update');
        Route::post('/bills/{id}/submit', [CrmWarehouseInventoryController::class, 'billSubmit'])->name('bills.submit');
        Route::post('/bills/{id}/approve-management', [CrmWarehouseInventoryController::class, 'billApproveManagement'])->name('bills.approve-management');
        Route::post('/bills/{id}/approve-accountant', [CrmWarehouseInventoryController::class, 'billApproveAccountant'])->name('bills.approve-accountant');
        Route::post('/bills/{id}/reject', [CrmWarehouseInventoryController::class, 'billReject'])->name('bills.reject');
        Route::post('/bills/{id}/revert', [CrmWarehouseInventoryController::class, 'billRevert'])->name('bills.revert');
        Route::delete('/bills/{id}', [CrmWarehouseInventoryController::class, 'billDestroy'])->name('bills.destroy');
    });

    // Cost Groups
    Route::prefix('cost-groups')->name('cost-groups.')->group(function () {
        Route::get('/', [CrmCostGroupsController::class, 'index'])->name('index');
        Route::post('/', [CrmCostGroupsController::class, 'store'])->name('store');
        Route::put('/{id}', [CrmCostGroupsController::class, 'update'])->name('update');
        Route::put('/{id}/toggle-active', [CrmCostGroupsController::class, 'toggleActive'])->name('toggle-active');
        Route::delete('/{id}', [CrmCostGroupsController::class, 'destroy'])->name('destroy');
    });

    // Equipment (Kho thiết bị)
    Route::prefix('equipment')->name('equipment.')->group(function () {
        Route::get('/', [CrmEquipmentController::class, 'index'])->name('index');
        Route::post('/', [CrmEquipmentController::class, 'store'])->name('store');

        // Catalog management (Thiết bị mẫu)
        Route::get('/catalog', [CrmGlobalEquipmentController::class, 'index'])->name('catalog.index');
        Route::post('/catalog', [CrmGlobalEquipmentController::class, 'store'])->name('catalog.store');
        Route::put('/catalog/{id}', [CrmGlobalEquipmentController::class, 'update'])->name('catalog.update');
        Route::delete('/catalog/{id}', [CrmGlobalEquipmentController::class, 'destroy'])->name('catalog.destroy');

        // Wildcard ID routes
        Route::put('/{id}', [CrmEquipmentController::class, 'update'])->name('update');
        Route::delete('/{id}', [CrmEquipmentController::class, 'destroy'])->name('destroy');
        Route::delete('/{id}/items/{itemId}', [CrmEquipmentController::class, 'destroyItem'])->name('destroy-item');
        // Approval workflow
        Route::post('/{id}/submit', [CrmEquipmentController::class, 'submit'])->name('submit');
        Route::post('/{id}/approve-management', [CrmEquipmentController::class, 'approveManagement'])->name('approve.management');
        Route::post('/{id}/confirm-accountant', [CrmEquipmentController::class, 'confirmAccountant'])->name('confirm.accountant');
        Route::post('/{id}/reject', [CrmEquipmentController::class, 'reject'])->name('reject');
        Route::post('/{id}/revert', [CrmEquipmentController::class, 'revertToDraft'])->name('revert');
        Route::post('/{id}/export', [CrmEquipmentController::class, 'export'])->name('export');
    });

    // Settings
    Route::prefix('settings')->name('settings.')->group(function () {
        Route::get('/', [CrmSettingsController::class, 'index'])->name('index');
        Route::put('/update', [CrmSettingsController::class, 'updateSetting'])->name('update');
        Route::put('/branding', [CrmSettingsController::class, 'updateBranding'])->name('branding');
        Route::post('/logo', [CrmSettingsController::class, 'uploadLogo'])->name('logo');
        Route::put('/smtp', [CrmSettingsController::class, 'updateSmtp'])->name('smtp');
        Route::post('/smtp/test', [CrmSettingsController::class, 'testSmtp'])->name('smtp.test');
        Route::put('/operating-cost-categories', [CrmSettingsController::class, 'updateOperatingCostCategories'])->name('operating-cost-categories.update');
        // AI Config — Disabled (Phase 3: CRM AI bot hidden, keep controller/service intact)
        // Route::put('/ai-config', [CrmSettingsController::class, 'updateAiConfig'])->name('ai-config');
        // Route::post('/ai-config/test', [CrmSettingsController::class, 'testAiChat'])->name('ai-config.test');
    });

    // Operations (Vận hành — Dòng tiền, Nguồn vốn, Tài sản)
    Route::prefix('operations')->name('operations.')->group(function () {
        Route::get('/', [CrmOperationsController::class, 'index'])->name('index');
        Route::get('/realtime-data', [CrmOperationsController::class, 'realtimeData'])->name('realtime-data');

        // Shareholders
        Route::get('/shareholders', [CrmOperationsController::class, 'shareholders'])->name('shareholders');
        Route::post('/shareholders', [CrmOperationsController::class, 'storeShareholder'])->name('shareholders.store');
        Route::put('/shareholders/{id}', [CrmOperationsController::class, 'updateShareholder'])->name('shareholders.update');
        Route::delete('/shareholders/{id}', [CrmOperationsController::class, 'destroyShareholder'])->name('shareholders.destroy');
        Route::post('/shareholders/issue', [CrmOperationsController::class, 'storeShareIssuance'])->name('shareholders.issue');

        // Assets
        Route::get('/assets', [CrmOperationsController::class, 'assets'])->name('assets');
        Route::post('/assets', [CrmOperationsController::class, 'storeAsset'])->name('assets.store');
        Route::put('/assets/{id}', [CrmOperationsController::class, 'updateAsset'])->name('assets.update');
        Route::delete('/assets/{id}', [CrmOperationsController::class, 'destroyAsset'])->name('assets.destroy');
        Route::post('/assets/{id}/assign', [CrmOperationsController::class, 'assignAsset'])->name('assets.assign');
        Route::post('/assets/run-depreciation', [CrmOperationsController::class, 'runDepreciation'])->name('assets.depreciation');
    });

    // Monthly Plans & General Tasks
    Route::prefix('monthly-plans')->name('monthly-plans.')->group(function () {
        Route::get('/', [CrmMonthlyPlanController::class, 'index'])->name('index');
        Route::post('/', [CrmMonthlyPlanController::class, 'store'])->name('store');
        Route::get('/{id}', [CrmMonthlyPlanController::class, 'show'])->name('show');
        Route::put('/{id}', [CrmMonthlyPlanController::class, 'update'])->name('update');
        Route::delete('/{id}', [CrmMonthlyPlanController::class, 'destroy'])->name('destroy');
        Route::post('/{planId}/tasks', [CrmMonthlyPlanController::class, 'storeTask'])->name('tasks.store');
        Route::put('/{planId}/tasks/{taskId}', [CrmMonthlyPlanController::class, 'updateTask'])->name('tasks.update');
        Route::put('/{planId}/tasks/{taskId}/status', [CrmMonthlyPlanController::class, 'updateTaskStatus'])->name('tasks.status');
        Route::put('/{planId}/tasks/{taskId}/evaluate', [CrmMonthlyPlanController::class, 'evaluateTask'])->name('tasks.evaluate');
        Route::delete('/{planId}/tasks/{taskId}', [CrmMonthlyPlanController::class, 'destroyTask'])->name('tasks.destroy');
    });
});

