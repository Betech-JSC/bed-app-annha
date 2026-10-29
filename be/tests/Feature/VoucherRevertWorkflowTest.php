<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Cost;
use App\Models\Payroll;
use App\Models\User;
use App\Services\FinancialService;
use App\Services\PayrollService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class VoucherRevertWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    public function test_approved_cost_revert_requires_management_approval_and_logs_history(): void
    {
        $user = User::first() ?? User::factory()->create();
        $service = app(FinancialService::class);

        $cost = Cost::create([
            'name' => 'Chi phí kiểm thử hoàn duyệt',
            'amount' => 1500000,
            'cost_date' => now()->toDateString(),
            'status' => 'approved',
            'created_by' => $user->id,
            'management_approved_by' => $user->id,
            'management_approved_at' => now(),
            'accountant_approved_by' => $user->id,
            'accountant_approved_at' => now(),
        ]);

        // Step 1: Request revert on completed voucher -> pending_management_revert
        $service->revertCostToDraft($cost, $user, 'Sai số tiền thanh toán');
        $cost->refresh();

        $this->assertSame('pending_management_revert', $cost->status);
        $this->assertDatabaseHas('activity_logs', [
            'subject_type' => Cost::class,
            'subject_id' => $cost->id,
            'action' => 'request_revert',
        ]);

        // Step 2: Management approves revert -> draft
        $service->approveCostByManagement($cost, $user);
        $cost->refresh();

        $this->assertSame('draft', $cost->status);
        $this->assertNull($cost->management_approved_by);
        $this->assertNull($cost->accountant_approved_by);
        $this->assertDatabaseHas('activity_logs', [
            'subject_type' => Cost::class,
            'subject_id' => $cost->id,
            'action' => 'reverted_to_draft',
        ]);
    }

    public function test_approved_payroll_two_step_revert_and_logs_history(): void
    {
        $user = User::first() ?? User::factory()->create();
        $service = app(PayrollService::class);

        $payroll = Payroll::create([
            'user_id' => $user->id,
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'base_salary' => 15000000,
            'net_salary' => 15000000,
            'status' => 'approved',
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);

        $service->revertToDraft($payroll, $user, 'Bổ sung phụ cấp công trình');
        $this->assertSame('pending_management_revert', $payroll->fresh()->status);

        $service->approve($payroll->fresh(), $user);
        $this->assertSame('draft', $payroll->fresh()->status);
        $this->assertDatabaseHas('activity_logs', [
            'subject_type' => Payroll::class,
            'subject_id' => $payroll->id,
            'action' => 'reverted_to_draft',
        ]);
    }

    public function test_approved_warranty_two_step_revert_and_approval_center_reject(): void
    {
        $user = User::first() ?? User::factory()->create();
        $project = \App\Models\Project::firstOrFail();
        $warrantyService = app(\App\Services\ProjectWarrantyService::class);
        $approvalService = app(\App\Services\ApprovalActionService::class);

        $warranty = \App\Models\ProjectWarranty::create([
            'project_id' => $project->id,
            'handover_date' => '2026-10-29',
            'warranty_content' => 'Bảo hành hệ thống điện nước 12 tháng',
            'warranty_start_date' => '2026-10-29',
            'warranty_end_date' => '2027-10-29',
            'status' => 'approved',
            'created_by' => $user->id,
            'approved_by' => $user->id,
        ]);

        // Step 1: Request revert -> pending_management_revert
        $warrantyService->revertToDraft($warranty, $user, 'Cập nhật thời hạn bảo hành');
        $this->assertSame('pending_management_revert', $warranty->fresh()->status);

        // Reject revert via ApprovalActionService -> back to approved
        $res = $approvalService->reject($user, 'warranty', $warranty->id, 'Chưa đủ biên bản');
        $this->assertTrue($res['success']);
        $this->assertSame('approved', $warranty->fresh()->status);

        // Request revert again & Management approves -> draft
        $warrantyService->revertToDraft($warranty->fresh(), $user, 'Đã bổ sung biên bản');
        $warrantyService->updateStatus($warranty->fresh(), 'approved', $user);
        $this->assertSame('draft', $warranty->fresh()->status);
        $this->assertNull($warranty->fresh()->approved_by);
    }

    public function test_warehouse_bill_revert_with_admin_guard_and_reject_payload_normalization(): void
    {
        $user = User::first() ?? User::factory()->create();
        $project = \App\Models\Project::firstOrFail();
        $supplier = \App\Models\Supplier::firstOrFail();
        $sub = \App\Models\Subcontractor::where('project_id', $project->id)->first()
            ?? \App\Models\Subcontractor::firstOrFail();

        // Chỉ đăng nhập trên guard 'admin' giống phiên CRM thực tế (guard 'web' mặc định là null)
        \Illuminate\Support\Facades\Auth::shouldUse('web');
        \Illuminate\Support\Facades\Auth::guard('admin')->setUser($user);

        $bill = \App\Models\MaterialBill::create([
            'project_id' => null,
            'supplier_id' => $supplier->id,
            'bill_number' => 'WH-TEST-' . uniqid(),
            'bill_date' => '2026-10-29',
            'total_amount' => 500000,
            'status' => 'pending_management_revert',
            'created_by' => $user->id,
        ]);

        app(\App\Http\Controllers\Admin\CrmWarehouseInventoryController::class)->billApproveManagement($bill->id);
        $this->assertSame('draft', $bill->fresh()->status);

        $subPay = \App\Models\SubcontractorPayment::create([
            'project_id' => $project->id,
            'subcontractor_id' => $sub->id,
            'amount' => 1000000,
            'status' => 'pending_management_revert',
            'created_by' => $user->id,
        ]);
        app(\App\Http\Controllers\Admin\CrmProjectsController::class)
            ->rejectSubPayment(\Illuminate\Http\Request::create('/test', 'POST', []), (string) $project->id, (string) $sub->id, (string) $subPay->id);
        $this->assertSame('paid', $subPay->fresh()->status);
    }

    public function test_payment_revert_in_approval_center_and_equipment_purchase_linked_cost_cleanup(): void
    {
        $user = User::first() ?? User::factory()->create();
        $project = \App\Models\Project::firstOrFail();

        $payment = \App\Models\ProjectPayment::create([
            'project_id' => $project->id,
            'payment_number' => 99,
            'amount' => 2500000,
            'due_date' => '2026-10-29',
            'status' => 'pending_management_revert',
        ]);
        $dashData = app(\App\Services\ApprovalQueryService::class)->getApprovalData($user, 'all');
        $this->assertTrue(($dashData['payments_management'] ?? collect())->contains('id', $payment->id));
        $this->assertFalse(($dashData['payments_pending'] ?? collect())->contains('id', $payment->id));

        $res = app(\App\Services\ApprovalActionService::class)->approve($user, 'project_payment', $payment->id);
        $this->assertTrue($res['success']);
        $this->assertSame('draft', $payment->fresh()->status);

        $purchase = \App\Models\EquipmentPurchase::create([
            'project_id' => $project->id,
            'total_amount' => 3000000,
            'status' => 'pending_management_revert',
            'created_by' => $user->id,
        ]);
        $linkedCost = Cost::create([
            'project_id' => $project->id,
            'name' => 'Mua thiết bị test',
            'amount' => 3000000,
            'description' => "Từ phiếu mua thiết bị #{$purchase->id}. Test",
            'cost_date' => '2026-10-29',
            'status' => 'approved',
            'created_by' => $user->id,
        ]);
        app(\App\Services\EquipmentService::class)->revertPurchaseToDraft($purchase, $user);
        $this->assertNull(Cost::find($linkedCost->id));
        $syncedCost = Cost::where('equipment_purchase_id', $purchase->id)->first();
        $this->assertNotNull($syncedCost);
        $this->assertSame('draft', $syncedCost->status);
    }

    public function test_reverted_draft_warranty_can_be_resubmitted_and_reapproved_cleanly(): void
    {
        $user = User::first() ?? User::factory()->create();
        $project = \App\Models\Project::firstOrFail();
        \Illuminate\Support\Facades\Auth::guard('admin')->setUser($user);

        $warranty = \App\Models\ProjectWarranty::create([
            'project_id' => $project->id,
            'handover_date' => '2026-10-29',
            'warranty_content' => 'Bảo hành sau hiệu chỉnh',
            'warranty_start_date' => '2026-10-29',
            'warranty_end_date' => '2027-10-29',
            'status' => 'draft',
            'created_by' => $user->id,
        ]);

        $controller = app(\App\Http\Controllers\Admin\CrmProjectsController::class);
        $req = \Illuminate\Http\Request::create('/test', 'POST', []);

        // Bấm approve khi đang ở draft phải trả redirect an toàn thay vì văng Exception 500
        $controller->approveProjectWarranty($req, (string) $project->id, (string) $warranty->uuid);
        $this->assertSame('draft', $warranty->fresh()->status);

        // Gửi KH duyệt (draft -> pending_customer) rồi KH duyệt (pending_customer -> approved)
        $controller->submitProjectWarranty((string) $project->id, (string) $warranty->uuid);
        $this->assertSame('pending_customer', $warranty->fresh()->status);

        $controller->approveProjectWarranty($req, (string) $project->id, (string) $warranty->uuid);
        $this->assertSame('approved', $warranty->fresh()->status);
    }

    public function test_project_show_retains_vouchers_after_approval_redirect(): void
    {
        $user = User::first() ?? User::factory()->create();
        $project = \App\Models\Project::firstOrFail();

        $maintenance = \App\Models\ProjectMaintenance::create([
            'project_id' => $project->id,
            'maintenance_date' => '2026-10-29',
            'notes' => 'Bảo trì kiểm tra hiển thị sau khi duyệt',
            'status' => 'pending_customer',
            'created_by' => $user->id,
        ]);

        // Duyệt phiếu rồi gọi GET /projects/{id} giống hệt redirect return back()
        $this->actingAs($user, 'admin')
            ->from("/projects/{$project->id}?tab=maintenances")
            ->post("/projects/{$project->id}/maintenances/{$maintenance->uuid}/approve")
            ->assertRedirect("/projects/{$project->id}?tab=maintenances");

        $this->assertSame('approved', $maintenance->fresh()->status);

        $this->actingAs($user, 'admin')
            ->get("/projects/{$project->id}?tab=maintenances")
            ->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
                ->component('Crm/Projects/Show')
                ->has('otherData.warranties')
                ->has('otherData.maintenances')
                ->has('materialSummary')
            );
    }
}
