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
}
