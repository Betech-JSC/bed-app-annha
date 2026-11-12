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

    public function test_material_bill_revert_reverses_stock_and_excludes_draft_from_supplier_debt(): void
    {
        $admin = User::first() ?? User::factory()->create();
        $project = \App\Models\Project::firstOrFail();
        $supplier = \App\Models\Supplier::create(['name' => 'NCC Revert ' . uniqid(), 'status' => 'active']);
        $material = \App\Models\Material::create(['name' => 'Xi măng ' . uniqid(), 'unit' => 'bao', 'unit_price' => 100000]);
        $bill = \App\Models\MaterialBill::create([
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'bill_number' => 'MB-REV-' . uniqid(), 'bill_date' => '2026-10-29',
            'total_amount' => 1000000, 'status' => 'draft', 'created_by' => $admin->id,
        ]);
        $item = \App\Models\MaterialBillItem::create([
            'material_bill_id' => $bill->id, 'material_id' => $material->id,
            'quantity' => 10, 'unit_price' => 100000, 'total_price' => 1000000,
        ]);
        $this->assertEquals(0.0, (float) $supplier->fresh()->total_debt);

        $bill->update(['status' => 'approved', 'accountant_approved_by' => $admin->id, 'accountant_approved_at' => now()]);
        $bill->fresh()->triggerApprovalSideEffects();
        $inv = \App\Models\MaterialInventory::where('project_id', $project->id)->where('material_id', $material->id)->firstOrFail();
        $this->assertEquals(10.0, (float) $inv->fresh()->current_stock);
        $this->assertEquals(1000000.0, (float) $supplier->fresh()->total_debt);

        $svc = app(\App\Services\MaterialBillService::class);
        $svc->revertToDraft($bill->fresh(), $admin, 'Nhập nhầm số lượng');
        $svc->revertToDraft($bill->fresh(), $admin);
        $this->assertEquals(0.0, (float) $inv->fresh()->current_stock);
        $this->assertEquals(0.0, (float) $supplier->fresh()->total_debt);

        $item->update(['quantity' => 4, 'total_price' => 400000]);
        $bill->fresh()->update(['total_amount' => 400000, 'status' => 'approved']);
        $bill->fresh()->triggerApprovalSideEffects();
        $this->assertEquals(4.0, (float) $inv->fresh()->current_stock);
        $this->assertEquals(400000.0, (float) $supplier->fresh()->total_debt);
    }

    public function test_equipment_revert_restores_asset_and_blocks_non_management_step_two(): void
    {
        $admin = User::first() ?? User::factory()->create(['owner' => true]);
        $staff = User::factory()->create(['owner' => false]);
        $project = \App\Models\Project::firstOrFail();
        $eq = \App\Models\Equipment::create(['name' => 'Máy cắt ' . uniqid(), 'status' => 'in_use', 'quantity' => 1]);
        $usage = \App\Models\AssetUsage::create([
            'project_id' => $project->id, 'equipment_id' => $eq->id, 'quantity' => 1,
            'receiver_id' => $staff->id, 'received_date' => '2026-10-29', 'status' => 'in_use', 'created_by' => $staff->id,
        ]);
        $svc = app(\App\Services\EquipmentService::class);
        $svc->revertUsageToDraft($usage, $staff, 'Chọn nhầm máy');
        $this->assertSame('pending_management_revert', $usage->fresh()->status);

        try {
            $svc->revertUsageToDraft($usage->fresh(), $staff);
            $this->fail('User không có quyền BĐH không được duyệt Bước 2.');
        } catch (\Exception $e) {
            $this->assertSame('pending_management_revert', $usage->fresh()->status);
        }

        $svc->revertUsageToDraft($usage->fresh(), $admin);
        $this->assertSame('draft', $usage->fresh()->status);
        $this->assertSame('available', $eq->fresh()->status);

        $returnedUsage = \App\Models\AssetUsage::create([
            'project_id' => $project->id, 'equipment_id' => $eq->id, 'quantity' => 1,
            'receiver_id' => $staff->id, 'received_date' => '2026-10-28', 'returned_date' => '2026-10-29',
            'status' => 'returned', 'created_by' => $staff->id,
        ]);
        $svc->revertUsageToDraft($returnedUsage, $staff, 'Xin mở lại');
        $returnedUsage->fresh()->reject($admin, 'Đã chốt trả kho');
        $this->assertSame('returned', $returnedUsage->fresh()->status);
    }

    public function test_step_two_management_guard_across_payment_payroll_purchase_rental_and_api_warranty(): void
    {
        $admin = User::first() ?? User::factory()->create(['owner' => true]);
        $staff = User::factory()->create(['owner' => false]);
        $project = \App\Models\Project::firstOrFail();

        $payment = \App\Models\ProjectPayment::create(['project_id' => $project->id, 'payment_number' => 98, 'amount' => 1000000, 'due_date' => '2026-10-29', 'status' => 'pending_management_revert']);
        $payroll = Payroll::create(['user_id' => $staff->id, 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'base_salary' => 8000000, 'net_salary' => 8000000, 'status' => 'pending_management_revert']);
        $purchase = \App\Models\EquipmentPurchase::create(['project_id' => $project->id, 'total_amount' => 1200000, 'status' => 'pending_management_revert', 'created_by' => $staff->id]);
        $rental = \App\Models\EquipmentRental::create(['project_id' => $project->id, 'equipment_name' => 'Xe cẩu', 'quantity' => 1, 'unit_price' => 500000, 'total_cost' => 500000, 'rental_start_date' => '2026-10-28', 'rental_end_date' => '2026-10-29', 'status' => 'completed', 'created_by' => $staff->id]);
        app(\App\Services\EquipmentService::class)->revertRentalToDraft($rental, $staff, 'Sửa đơn giá');

        foreach ([
            fn() => app(FinancialService::class)->revertProjectPaymentToDraft($payment->fresh(), $staff),
            fn() => app(PayrollService::class)->revertToDraft($payroll->fresh(), $staff),
            fn() => app(\App\Services\EquipmentService::class)->revertPurchaseToDraft($purchase->fresh(), $staff),
            fn() => app(\App\Services\EquipmentService::class)->revertRentalToDraft($rental->fresh(), $staff),
        ] as $call) {
            $blocked = false;
            try { $call(); } catch (\Exception $e) { $blocked = true; }
            $this->assertTrue($blocked);
        }
        $rental->fresh()->reject($admin, 'Đã thanh lý hợp đồng thuê');
        $this->assertSame('completed', $rental->fresh()->status);

        $warranty = \App\Models\ProjectWarranty::create(['project_id' => $project->id, 'handover_date' => '2026-10-29', 'warranty_content' => 'BH API', 'warranty_start_date' => '2026-10-29', 'warranty_end_date' => '2027-10-29', 'status' => 'approved', 'created_by' => $staff->id]);
        $res1 = app(\App\Services\ApprovalActionService::class)->revert($staff, 'warranty', $warranty->id);
        $this->assertTrue($res1['success']);
        $this->assertSame('pending_management_revert', $warranty->fresh()->status);
        $res2 = app(\App\Services\ApprovalActionService::class)->revert($staff, 'warranty', $warranty->id);
        $this->assertFalse($res2['success']);
        $this->assertSame('pending_management_revert', $warranty->fresh()->status);
    }

    public function test_warehouse_material_bill_approval_updates_supplier_paid_and_clears_remaining_debt(): void
    {
        $admin = User::first() ?? User::factory()->create();
        $supplier = \App\Models\Supplier::create(['name' => 'Cửa Hàng Tân Châu ' . uniqid(), 'status' => 'active']);
        $bill = \App\Models\MaterialBill::create([
            'project_id' => null, 'supplier_id' => $supplier->id,
            'bill_number' => 'PVT-KHO-' . uniqid(), 'bill_date' => '2026-11-03',
            'total_amount' => 1650000, 'status' => 'pending_accountant', 'created_by' => $admin->id,
        ]);

        // Khi đang chờ kế toán duyệt: công nợ 1.650.000đ, đã thanh toán 0đ, còn nợ 1.650.000đ
        $this->assertEquals(1650000.0, (float) $supplier->fresh()->total_debt);
        $this->assertEquals(0.0, (float) $supplier->fresh()->total_paid);
        $this->assertEquals(1650000.0, (float) $supplier->fresh()->remaining_debt);

        // Khi kế toán duyệt chi thành công: đã thanh toán = 1.650.000đ, còn nợ = 0đ
        $bill->approveByAccountant($admin);
        $bill->triggerApprovalSideEffects();
        $this->assertEquals(1650000.0, (float) $supplier->fresh()->total_debt);
        $this->assertEquals(1650000.0, (float) $supplier->fresh()->total_paid);
        $this->assertEquals(0.0, (float) $supplier->fresh()->remaining_debt);
    }

    public function test_supplier_history_and_mobile_apis_sync_warehouse_and_draft_debts_accurately(): void
    {
        $admin = User::first() ?? User::factory()->create(['owner' => true]);
        \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);
        \Illuminate\Support\Facades\Auth::setUser($admin);
        $project = \App\Models\Project::firstOrFail();
        $supplier = \App\Models\Supplier::create(['name' => 'NCC Kiểm Thử QA ' . uniqid(), 'status' => 'active']);

        // Tạo 1 phiếu kho đã duyệt (1.650.000đ) + 1 chi phí nháp (500.000đ) + 1 phiếu dự án nháp (300.000đ)
        $whBill = \App\Models\MaterialBill::create([
            'project_id' => null, 'supplier_id' => $supplier->id, 'bill_number' => 'PVT-KHO-QA-' . uniqid(),
            'bill_date' => '2026-11-03', 'total_amount' => 1650000, 'status' => 'approved', 'created_by' => $admin->id,
        ]);
        Cost::create(['supplier_id' => $supplier->id, 'name' => 'Chi nháp', 'amount' => 500000, 'cost_date' => '2026-11-03', 'status' => 'draft', 'created_by' => $admin->id]);
        \App\Models\MaterialBill::create([
            'project_id' => $project->id, 'supplier_id' => $supplier->id, 'bill_number' => 'PVT-DA-QA-' . uniqid(),
            'bill_date' => '2026-11-03', 'total_amount' => 300000, 'status' => 'draft', 'created_by' => $admin->id,
        ]);

        // 1) Web History phải giữ nguyên chuỗi 'mb_...' (không ép về 0) và loại bỏ bản ghi nháp
        $history = app(\App\Http\Controllers\Admin\CrmSupplierController::class)->history($supplier->id)->getData(true);
        $this->assertCount(1, $history['costs']);
        $this->assertSame('mb_' . $whBill->id, $history['costs'][0]['id']);

        // 2) Giả lập dữ liệu cũ bị lệch trong DB (như NCC-018) rồi gọi API Mobile danh sách & chi tiết
        \Illuminate\Support\Facades\DB::table('suppliers')->where('id', $supplier->id)->update(['total_paid' => 0]);
        $paged = app(\App\Services\SupplierService::class)->getSuppliers(['search' => $supplier->name]);
        $this->assertEquals(0.0, (float) $paged->items()[0]->remaining_debt);
        \Illuminate\Support\Facades\DB::table('suppliers')->where('id', $supplier->id)->update(['total_paid' => 0]);
        $stats = app(\App\Http\Controllers\Api\SupplierController::class)->debtStatistics((string) $supplier->id)->getData(true)['data']['statistics'];
        $this->assertEquals(1650000.0, (float) $stats['total_debt']);
        $this->assertEquals(0.0, (float) $stats['remaining_debt']);

        // 3) Báo cáo công nợ cấp Dự án không được tính phiếu vật tư nháp
        $projDebts = collect(app(\App\Services\FinanceService::class)->getSupplierDebt($project->id)['suppliers']);
        $this->assertEquals(0.0, (float) ($projDebts->firstWhere('id', $supplier->id)['remaining'] ?? 0));
    }
}
