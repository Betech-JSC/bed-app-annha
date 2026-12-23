<?php

namespace Tests\Feature\Admin;

use App\Models\Attachment;
use App\Models\Cost;
use App\Models\CostGroup;
use App\Models\Project;
use App\Models\Role;
use App\Models\Subcontractor;
use App\Models\SubcontractorPayment;
use App\Models\User;
use App\Services\FinancialService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class SubcontractorFinancialsTest extends TestCase
{
    use DatabaseTransactions;

    protected User $owner;
    protected CostGroup $costGroup;
    protected FinancialService $financialService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['owner' => true]);
        $superAdminRole = Role::firstOrCreate(
            ['name' => 'super_admin'],
            ['description' => 'Super Admin']
        );
        $this->owner->roles()->syncWithoutDetaching([$superAdminRole->id]);

        $this->costGroup = CostGroup::firstOrCreate(
            ['code' => 'subcontractor'],
            [
                'name' => 'Nhà thầu phụ',
                'is_active' => true,
            ]
        );
        CostGroup::firstOrCreate(
            ['code' => 'NC'],
            [
                'name' => 'Nhân công',
                'is_active' => true,
            ]
        );

        $this->financialService = app(FinancialService::class);
    }

    private function createProject(string $name): Project
    {
        return Project::create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'code' => 'DA-SUB-' . uniqid(),
            'status' => 'in_progress',
            'customer_id' => $this->owner->id,
            'created_by' => $this->owner->id,
        ]);
    }

    private function attachDummyFile(SubcontractorPayment $payment): void
    {
        Attachment::create([
            'attachable_type' => SubcontractorPayment::class,
            'attachable_id' => $payment->id,
            'file_name' => 'unc-test.png',
            'original_name' => 'unc-test.png',
            'file_path' => 'sub-payments/test/unc-test.png',
            'file_url' => '/storage/sub-payments/test/unc-test.png',
            'mime_type' => 'image/png',
            'file_size' => 1024,
            'uploaded_by' => $this->owner->id,
        ]);
    }

    /**
     * Regression test for Image 3 (10M vs 5M mismatch):
     * Approving a synced Cost via Cost::approveByAccountant() must NOT double-count subcontractors.total_paid,
     * and deleting a paid payment must recalculate total_paid accurately.
     */
    public function test_cost_approval_and_payment_confirmation_never_double_count_total_paid(): void
    {
        $project = $this->createProject('Dự án 10/29 Triệu Quang Phục Test');
        $uniqueName = 'Đội MEP Test ' . uniqid();

        $sub = Subcontractor::create([
            'project_id' => $project->id,
            'name' => $uniqueName,
            'category' => 'MEP',
            'total_quote' => 30475200,
            'advance_payment' => 0,
            'total_paid' => 0,
            'progress_status' => 'in_progress',
            'created_by' => $this->owner->id,
        ]);

        // Legacy contract placeholder cost (subcontractor_payment_id = null) must NEVER be auto-approved or counted
        $legacyPlaceholder = Cost::create([
            'project_id' => $project->id,
            'subcontractor_id' => $sub->id,
            'subcontractor_payment_id' => null,
            'cost_group_id' => $this->costGroup->id,
            'name' => 'Hợp đồng thầu phụ: ' . $uniqueName,
            'amount' => 30475200,
            'cost_date' => '2026-08-08',
            'status' => 'draft',
            'created_by' => $this->owner->id,
        ]);

        // Payment 1: 5,000,000 (Tạm ứng đợt 1)
        $pay1 = $this->financialService->upsertSubPayment([
            'project_id' => $project->id,
            'subcontractor_id' => $sub->id,
            'payment_stage' => 'Tạm ứng đợt 1',
            'amount' => 5000000,
            'payment_date' => '2026-08-08',
            'payment_method' => 'bank_transfer',
        ], null, $this->owner);
        $this->attachDummyFile($pay1);
        $this->financialService->submitSubPayment($pay1, $this->owner);
        $this->financialService->approveSubPayment($pay1, $this->owner);

        // Payment 2: 10,000,000 (Tạm ứng TQP đợt 2 — still pending management approval)
        $pay2 = $this->financialService->upsertSubPayment([
            'project_id' => $project->id,
            'subcontractor_id' => $sub->id,
            'payment_stage' => 'Tạm ứng TQP đợt 2',
            'amount' => 10000000,
            'payment_date' => '2026-12-10',
            'payment_method' => 'bank_transfer',
        ], null, $this->owner);
        $this->attachDummyFile($pay2);
        $this->financialService->submitSubPayment($pay2, $this->owner);

        // Trigger the exact bug path: approve synced Cost via Cost::approveByAccountant()
        $syncedCost1 = Cost::where('subcontractor_payment_id', $pay1->id)->firstOrFail();
        $this->assertEquals('pending_accountant_approval', $syncedCost1->status);
        $this->assertTrue($syncedCost1->approveByAccountant($this->owner));

        $sub->refresh();
        $pay1->refresh();

        $this->assertEquals('paid', $pay1->status);
        $this->assertEquals(5000000.0, (float) $sub->total_paid, 'Must be 5M, never double-counted to 10M');
        $this->assertEquals(25475200.0, (float) $sub->remaining_amount);

        // Verify /subcontractors/detail JSON matches exactly
        $detailRes = $this->actingAs($this->owner, 'admin')
            ->getJson('/subcontractors/detail?name=' . urlencode($uniqueName));
        $detailRes->assertOk();
        $detailRes->assertJsonPath('subcontractor.total_paid', 5000000);
        $detailRes->assertJsonPath('subcontractor.remaining_amount', 25475200);
        $detailRes->assertJsonPath('projects.0.total_paid', 5000000);
        $detailRes->assertJsonPath('projects.0.remaining_amount', 25475200);
        $detailRes->assertJsonPath('projects.0.pending_amount', 10000000);

        // Now confirm Payment 2 via FinancialService::processSubPayment() -> total_paid must be 15M
        $this->financialService->approveSubPayment($pay2, $this->owner);
        $this->financialService->processSubPayment($pay2, [], $this->owner);

        $sub->refresh();
        $this->assertEquals(15000000.0, (float) $sub->total_paid);
        $this->assertEquals(15475200.0, (float) $sub->remaining_amount);

        // Deleting a paid payment must recalculate total_paid back to 5M
        $pay2->delete();
        $sub->refresh();
        $this->assertEquals(5000000.0, (float) $sub->total_paid);
        $this->assertEquals('draft', $legacyPlaceholder->fresh()->status);
    }

    /**
     * Regression test for Image 1 ("Tính âm") & Settlement reconciliation:
     * - Payments exceeding total_quote are allowed and yield negative remaining_amount.
     * - CEO Dashboard does NOT silently mutate total_quote and clamps per-sub payable to >= 0.
     * - Final settlement reconciles total_quote to final value so remaining_amount === 0.
     */
    public function test_overpayment_calculates_negative_remaining_and_reconciles_on_settlement(): void
    {
        Storage::fake('public');

        $project = $this->createProject('Dự án Tính Âm Test');
        $uniqueName = 'Thầu XDCB A Hùng Test ' . uniqid();

        $sub = Subcontractor::create([
            'project_id' => $project->id,
            'name' => $uniqueName,
            'category' => 'Nhân công',
            'total_quote' => 309666000,
            'advance_payment' => 0,
            'total_paid' => 0,
            'progress_status' => 'in_progress',
            'created_by' => $this->owner->id,
        ]);

        // Legacy placeholder cost should NOT be auto-approved even when payment_status becomes 'completed'
        $legacyPlaceholder = Cost::create([
            'project_id' => $project->id,
            'subcontractor_id' => $sub->id,
            'subcontractor_payment_id' => null,
            'cost_group_id' => $this->costGroup->id,
            'name' => 'Hợp đồng thầu phụ: ' . $uniqueName,
            'amount' => 309666000,
            'cost_date' => '2026-08-08',
            'status' => 'draft',
            'created_by' => $this->owner->id,
        ]);

        // Payment 1: 309,105,000 (leaves 561,000 remaining)
        $pay1 = $this->financialService->upsertSubPayment([
            'project_id' => $project->id,
            'subcontractor_id' => $sub->id,
            'payment_stage' => 'Đợt 1..9',
            'amount' => 309105000,
            'payment_date' => '2026-10-01',
            'payment_method' => 'bank_transfer',
        ], null, $this->owner);
        $this->attachDummyFile($pay1);
        $this->financialService->submitSubPayment($pay1, $this->owner);
        $this->financialService->approveSubPayment($pay1, $this->owner);
        $this->financialService->processSubPayment($pay1, [], $this->owner);

        $sub->refresh();
        $this->assertEquals(561000.0, (float) $sub->remaining_amount);

        // Payment 2: 10,000,000 (exceeds 561,000 remaining -> MUST SUCCEED and produce -9,439,000!)
        $pay2 = $this->financialService->upsertSubPayment([
            'project_id' => $project->id,
            'subcontractor_id' => $sub->id,
            'payment_stage' => 'Phát sinh chưa quyết toán',
            'amount' => 10000000,
            'payment_date' => '2026-10-15',
            'payment_method' => 'bank_transfer',
        ], null, $this->owner);
        $this->attachDummyFile($pay2);
        $this->financialService->submitSubPayment($pay2, $this->owner);
        $this->financialService->approveSubPayment($pay2, $this->owner);
        $this->financialService->processSubPayment($pay2, [], $this->owner);

        $sub->refresh();
        $this->assertEquals(319105000.0, (float) $sub->total_paid);
        $this->assertEquals(-9439000.0, (float) $sub->remaining_amount);
        $this->assertEquals('draft', $legacyPlaceholder->fresh()->status);

        $inertiaVersion = (new \App\Http\Middleware\HandleInertiaRequests())->version(request()) ?? '';

        // /subcontractors index returns negative remaining_amount (NOT clamped to 0)
        $indexRes = $this->actingAs($this->owner, 'admin')
            ->get('/subcontractors?search=' . urlencode($uniqueName), [
                'X-Inertia' => 'true',
                'X-Inertia-Version' => $inertiaVersion,
                'X-Requested-With' => 'XMLHttpRequest',
            ]);
        $indexRes->assertOk();
        $rows = $indexRes->json('props.subcontractors.data') ?? [];
        $this->assertCount(1, $rows);
        $this->assertEquals(-9439000.0, (float) $rows[0]['remaining_amount']);

        // /subcontractors/detail returns negative remaining_amount for both summary and project
        $detailRes = $this->actingAs($this->owner, 'admin')
            ->getJson('/subcontractors/detail?name=' . urlencode($uniqueName));
        $detailRes->assertOk();
        $detailRes->assertJsonPath('subcontractor.remaining_amount', -9439000);
        $detailRes->assertJsonPath('projects.0.remaining_amount', -9439000);

        // /dashboard MUST NOT mutate total_quote and keeps totalPayables >= 0
        $dashRes = $this->actingAs($this->owner, 'admin')
            ->get('/dashboard?project_id=' . $project->id, [
                'X-Inertia' => 'true',
                'X-Inertia-Version' => $inertiaVersion,
                'X-Requested-With' => 'XMLHttpRequest',
            ]);
        $dashRes->assertOk();
        $this->assertEquals(0.0, (float) $dashRes->json('props.stats.totalPayables'));
        $this->assertEquals(309666000.0, (float) $sub->fresh()->total_quote, 'Dashboard must NOT overwrite total_quote');

        // Final Settlement (Quyết toán) with final quote matching paid amount -> remaining becomes 0
        $settleRes = $this->actingAs($this->owner, 'admin')
            ->post("/projects/{$project->id}/subcontractors/{$sub->id}/progress-status", [
                'progress_status' => 'completed',
                'total_quote' => 319105000,
                'files' => [UploadedFile::fake()->create('quyet-toan.pdf', 100, 'application/pdf')],
            ]);
        $settleRes->assertRedirect();

        $sub->refresh();
        $this->assertEquals(319105000.0, (float) $sub->total_quote);
        $this->assertEquals(319105000.0, (float) $sub->total_paid);
        $this->assertEquals(0.0, (float) $sub->remaining_amount);
        $this->assertEquals('completed', $sub->progress_status);
        $this->assertEquals('completed', $sub->payment_status);
    }

    /**
     * Verify 2-step revert of a paid SubcontractorPayment recalculates total_paid cleanly in both directions.
     */
    public function test_reverting_and_rejecting_revert_of_paid_subcontractor_payment_keeps_total_paid_exact(): void
    {
        $project = $this->createProject('Dự án Hoàn Duyệt NTP Test');
        $sub = Subcontractor::create([
            'project_id' => $project->id,
            'name' => 'Thầu Hoàn Duyệt ' . uniqid(),
            'category' => 'MEP',
            'total_quote' => 50000000,
            'advance_payment' => 0,
            'total_paid' => 0,
            'progress_status' => 'in_progress',
            'created_by' => $this->owner->id,
        ]);

        $payment = $this->financialService->upsertSubPayment([
            'project_id' => $project->id,
            'subcontractor_id' => $sub->id,
            'payment_stage' => 'Đợt 1',
            'amount' => 20000000,
            'payment_date' => '2026-10-01',
            'payment_method' => 'bank_transfer',
        ], null, $this->owner);
        $this->attachDummyFile($payment);
        $this->financialService->submitSubPayment($payment, $this->owner);
        $this->financialService->approveSubPayment($payment, $this->owner);
        $this->financialService->processSubPayment($payment, [], $this->owner);

        $this->assertEquals(20000000.0, (float) $sub->fresh()->total_paid);

        // Step 1: Request revert -> pending_management_revert -> total_paid drops to 0
        $this->financialService->revertSubPaymentToDraft($payment->fresh(), $this->owner, 'Kiểm tra lại số liệu');
        $this->assertEquals('pending_management_revert', $payment->fresh()->status);
        $this->assertEquals(0.0, (float) $sub->fresh()->total_paid);

        // Reject revert -> back to paid -> total_paid restored to exact 20M (NOT 40M!)
        $this->financialService->rejectSubPayment($payment->fresh(), 'Số liệu đúng rồi', $this->owner);
        $this->assertEquals('paid', $payment->fresh()->status);
        $this->assertEquals(20000000.0, (float) $sub->fresh()->total_paid);

        // Step 1 + Step 2: Approve revert -> draft -> total_paid drops to 0
        $this->financialService->revertSubPaymentToDraft($payment->fresh(), $this->owner, 'Cần sửa chứng từ');
        $this->financialService->approveSubPayment($payment->fresh(), $this->owner);
        $this->assertEquals('draft', $payment->fresh()->status);
        $this->assertEquals(0.0, (float) $sub->fresh()->total_paid);
    }
}
