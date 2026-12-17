<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Constants\Permissions;
use App\Events\NotificationSent;
use App\Jobs\SendNotificationJob;
use App\Models\ActivityLog;
use App\Models\AdditionalCost;
use App\Models\Cost;
use App\Models\CostGroup;
use App\Models\Equipment;
use App\Models\EquipmentAllocation;
use App\Models\EquipmentRental;
use App\Models\Material;
use App\Models\MaterialBill;
use App\Models\MaterialBillItem;
use App\Models\MaterialTransaction;
use App\Models\Notification;
use App\Models\ProjectBudget;
use App\Models\ProjectPayment;
use App\Models\Subcontractor;
use App\Models\SubcontractorPayment;
use App\Models\Supplier;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

class FinanceProcurementWriteToolsTest extends McpTestCase
{
    /**
     * Decode JSON payload from a successful MCP tools/call response.
     *
     * @return array<string, mixed>
     */
    private function decodeToolJson(TestResponse $response): array
    {
        $response->assertStatus(200);
        $json = $response->json();
        $this->assertArrayNotHasKey('error', $json, 'Unexpected JSON-RPC error: '.json_encode($json));
        $this->assertFalse($json['result']['isError'] ?? false, 'Unexpected MCP tool error: '.json_encode($json));
        $text = $json['result']['content'][0]['text'] ?? '';
        $this->assertIsString($text);
        $this->assertNotSame('', $text);

        return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Assert an MCP tools/call returned an error (isError=true) and return the error text.
     */
    private function assertToolError(TestResponse $response): string
    {
        $response->assertStatus(200);
        $json = $response->json();
        $this->assertArrayNotHasKey('error', $json, 'Unexpected top-level JSON-RPC error: '.json_encode($json));
        $this->assertTrue(
            ($json['result']['isError'] ?? false) === true,
            'Expected MCP tool call to return isError=true, got: '.json_encode($json)
        );

        $text = $json['result']['content'][0]['text'] ?? '';
        $this->assertIsString($text);
        $this->assertNotSame('', $text);

        return $text;
    }

    /**
     * 1. cost_draft_upsert: passing status='approved' is rejected; dry_run rolls back;
     *    live creates status='draft' Cost + mcp_audit; editing an approved Cost is blocked.
     */
    public function test_cost_draft_create_forces_draft_status_and_blocks_status_injection(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $actor = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $actor, [
            Permissions::COST_CREATE,
            Permissions::COST_UPDATE,
        ], $creator);
        $token = $this->createMcpToken($actor, ['mcp:read', 'mcp:write']);

        $costGroup = CostGroup::create([
            'name' => 'Vật tư MCP '.Str::random(5),
            'code' => 'CG-'.Str::upper(Str::random(6)),
            'is_active' => true,
            'created_by' => $creator->id,
        ]);

        // Attempt status injection: passing status='approved' must be rejected by McpFieldWhitelist
        $injectedRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'cost_draft_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'name' => 'Injected Approved Cost',
                'amount' => 15000000,
                'cost_date' => '2026-12-15',
                'cost_group_id' => $costGroup->id,
                'status' => 'approved',
            ],
        ], $token->plainTextToken);

        $errText = $this->assertToolError($injectedRes);
        $this->assertStringContainsString('status', $errText);

        $costsBefore = Cost::count();
        $auditBefore = ActivityLog::where('log_type', 'mcp_audit')->count();

        // dry_run=true -> preview draft cost, rollback completely
        $dryRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'cost_draft_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'name' => 'Dry Run Steel Cost',
                'amount' => 25000000,
                'cost_date' => '2026-12-15',
                'cost_group_id' => $costGroup->id,
                'dry_run' => true,
            ],
        ], $token->plainTextToken);

        $dryData = $this->decodeToolJson($dryRes);
        $this->assertTrue($dryData['dry_run']);
        $this->assertSame('preview', $dryData['status']);
        $this->assertSame('draft', $dryData['cost']['status']);
        $this->assertSame($costsBefore, Cost::count());
        $this->assertSame($auditBefore, ActivityLog::where('log_type', 'mcp_audit')->count());

        // dry_run=false -> creates status='draft' cost + mcp_audit
        $liveRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'cost_draft_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'name' => 'Live Steel Cost Draft',
                'amount' => 25000000,
                'cost_date' => '2026-12-15',
                'cost_group_id' => $costGroup->id,
                'description' => 'Draft cost via MCP',
                'dry_run' => false,
            ],
        ], $token->plainTextToken);

        $liveData = $this->decodeToolJson($liveRes);
        $this->assertFalse($liveData['dry_run']);
        $this->assertSame('created', $liveData['status']);
        $this->assertSame('draft', $liveData['cost']['status']);

        $createdCostId = (int) $liveData['cost']['id'];
        $this->assertDatabaseHas('costs', [
            'id' => $createdCostId,
            'project_id' => $project->id,
            'name' => 'Live Steel Cost Draft',
            'status' => 'draft',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'log_type' => 'mcp_audit',
            'action' => 'mcp:cost_draft_upsert',
            'user_id' => $actor->id,
            'project_id' => $project->id,
        ]);

        // Editing an already-approved Cost must be blocked
        $approvedCost = Cost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'name' => 'Approved Cost Locked',
            'amount' => 10000000,
            'cost_date' => '2026-12-10',
            'cost_group_id' => $costGroup->id,
            'status' => 'approved',
            'created_by' => $creator->id,
        ]);

        $blockedEditRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'cost_draft_upsert',
            'arguments' => [
                'cost_id' => $approvedCost->id,
                'project_id' => $project->id,
                'name' => 'Tampered Approved Cost',
            ],
        ], $token->plainTextToken);

        $blockedErr = $this->assertToolError($blockedEditRes);
        $this->assertStringContainsString('approved', $blockedErr);
    }

    /**
     * 2. cost_draft_delete: dry_run previews CostObserver cascade targets (EquipmentRental)
     *    without deleting Cost or EquipmentRental and with 0 notifications dispatched.
     */
    public function test_cost_draft_delete_dry_run_previews_cascade_targets_without_deleting(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $actor = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $actor, [
            Permissions::COST_DELETE,
        ], $creator);
        $token = $this->createMcpToken($actor, ['mcp:read', 'mcp:write']);

        $rental = EquipmentRental::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'equipment_name' => 'Máy xúc Komatsu PC200',
            'quantity' => 1,
            'unit_price' => 5000000,
            'total_cost' => 15000000,
            'rental_start_date' => '2026-12-01',
            'rental_end_date' => '2026-12-03',
            'status' => 'draft',
            'created_by' => $creator->id,
        ]);

        $cost = Cost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'name' => 'Chi phí thuê máy xúc PC200',
            'amount' => 15000000,
            'cost_date' => '2026-12-01',
            'status' => 'draft',
            'equipment_rental_id' => $rental->id,
            'created_by' => $creator->id,
        ]);
        $rental->update(['cost_id' => $cost->id]);

        Queue::fake();
        Event::fake([NotificationSent::class]);
        $notificationsBefore = Notification::count();

        // dry_run=true -> previews EquipmentRental cascade target without deleting either record
        $dryRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'cost_draft_delete',
            'arguments' => [
                'cost_id' => $cost->id,
                'dry_run' => true,
            ],
        ], $token->plainTextToken);

        $dryData = $this->decodeToolJson($dryRes);
        $this->assertTrue($dryData['dry_run']);
        $this->assertSame('preview', $dryData['status']);
        $this->assertTrue($dryData['soft_delete']);
        $this->assertTrue($dryData['side_effects_preview']['will_cascade_delete']);
        $this->assertGreaterThanOrEqual(1, $dryData['side_effects_preview']['total_affected']);

        $cascadeRecords = $dryData['side_effects_preview']['cascade_deletes'];
        $rentalTargets = array_values(array_filter(
            $cascadeRecords,
            static fn (array $item): bool => ($item['model'] ?? null) === EquipmentRental::class
                && (int) ($item['id'] ?? 0) === (int) $rental->id
        ));
        $this->assertNotEmpty($rentalTargets, 'Expected EquipmentRental in side_effects_preview.cascade_deletes');

        // Both Cost and EquipmentRental remain intact (not soft-deleted) in DB
        $this->assertNotNull(Cost::find($cost->id));
        $this->assertNotNull(EquipmentRental::find($rental->id));
        $this->assertSame($notificationsBefore, Notification::count());
        Queue::assertNotPushed(SendNotificationJob::class);
        Event::assertNotDispatched(NotificationSent::class);

        // Live soft-delete (dry_run=false) -> soft-deletes Cost (NOT forceDelete) + logs mcp_audit
        $liveRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'cost_draft_delete',
            'arguments' => [
                'cost_id' => $cost->id,
                'dry_run' => false,
            ],
        ], $token->plainTextToken);

        $liveData = $this->decodeToolJson($liveRes);
        $this->assertFalse($liveData['dry_run']);
        $this->assertSame('deleted', $liveData['status']);
        $this->assertTrue($liveData['soft_delete']);
        $this->assertNull(Cost::find($cost->id));
        $this->assertNotNull(Cost::withTrashed()->find($cost->id), 'Cost must be soft-deleted, never force-deleted');
        $this->assertDatabaseHas('activity_logs', [
            'log_type' => 'mcp_audit',
            'action' => 'mcp:cost_draft_delete',
            'user_id' => $actor->id,
            'project_id' => $project->id,
        ]);
    }

    /**
     * 3. budget_draft_upsert: blocks editing approved budget; dry_run & live create draft budget with items.
     */
    public function test_budget_draft_upsert_blocks_editing_approved_budget(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $actor = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $actor, [
            Permissions::BUDGET_CREATE,
            Permissions::BUDGET_UPDATE,
        ], $creator);
        $token = $this->createMcpToken($actor, ['mcp:read', 'mcp:write']);

        $approvedBudget = ProjectBudget::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'name' => 'Approved Baseline Budget v1',
            'version' => '1.0',
            'budget_date' => '2026-12-01',
            'total_budget' => 500000000,
            'estimated_cost' => 500000000,
            'status' => 'approved',
            'created_by' => $creator->id,
        ]);

        // Attempt to edit approved budget -> business error
        $blockedRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'budget_draft_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'budget_id' => $approvedBudget->id,
                'name' => 'Tampered Approved Budget',
            ],
        ], $token->plainTextToken);

        $errText = $this->assertToolError($blockedRes);
        $this->assertStringContainsString('approved', $errText);
        $this->assertSame('Approved Baseline Budget v1', $approvedBudget->fresh()->name);

        // Creating a new draft budget with items: dry_run rolls back, live persists draft + audit
        $budgetsBefore = ProjectBudget::count();

        $dryRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'budget_draft_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'name' => 'Draft Budget v2',
                'version' => '2.0',
                'budget_date' => '2026-12-15',
                'items' => [
                    ['name' => 'Phần móng', 'estimated_amount' => 120000000],
                    ['name' => 'Phần thân', 'estimated_amount' => 280000000],
                ],
                'dry_run' => true,
            ],
        ], $token->plainTextToken);

        $dryData = $this->decodeToolJson($dryRes);
        $this->assertTrue($dryData['dry_run']);
        $this->assertSame('draft', $dryData['budget']['status']);
        $this->assertCount(2, $dryData['budget']['items']);
        $this->assertSame($budgetsBefore, ProjectBudget::count());

        $liveRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'budget_draft_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'name' => 'Draft Budget v2',
                'version' => '2.0',
                'budget_date' => '2026-12-15',
                'items' => [
                    ['name' => 'Phần móng', 'estimated_amount' => 120000000],
                ],
                'dry_run' => false,
            ],
        ], $token->plainTextToken);

        $liveData = $this->decodeToolJson($liveRes);
        $this->assertFalse($liveData['dry_run']);
        $this->assertSame('created', $liveData['status']);
        $this->assertSame('draft', $liveData['budget']['status']);
        $this->assertDatabaseHas('project_budgets', [
            'id' => (int) $liveData['budget']['id'],
            'project_id' => $project->id,
            'status' => 'draft',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'log_type' => 'mcp_audit',
            'action' => 'mcp:budget_draft_upsert',
            'user_id' => $actor->id,
            'project_id' => $project->id,
        ]);
    }

    /**
     * 4. material_bill_draft_upsert: validates items[]; dry_run rolls back both MaterialBill
     *    and 1:1 linked Cost; live creates both in draft status + mcp_audit.
     */
    public function test_material_bill_draft_create_validates_items_and_syncs_linked_cost(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $actor = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $actor, [
            Permissions::MATERIAL_CREATE,
            Permissions::MATERIAL_UPDATE,
        ], $creator);
        $token = $this->createMcpToken($actor, ['mcp:read', 'mcp:write']);

        $costGroup = CostGroup::create([
            'name' => 'Vật tư xây thô '.Str::random(5),
            'code' => 'CGM-'.Str::upper(Str::random(5)),
            'is_active' => true,
            'created_by' => $creator->id,
        ]);

        $material = Material::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Thép Hòa Phát D16',
            'code' => 'MAT-'.Str::upper(Str::random(6)),
            'unit' => 'kg',
            'category' => 'steel',
            'cost_group_id' => $costGroup->id,
            'unit_price' => 18500,
            'status' => 'active',
        ]);

        // Empty items[] must fail validation
        $emptyRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'material_bill_draft_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'bill_date' => '2026-12-15',
                'items' => [],
            ],
        ], $token->plainTextToken);

        $this->assertToolError($emptyRes);

        // Zero quantity must fail validation
        $badQtyRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'material_bill_draft_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'bill_date' => '2026-12-15',
                'items' => [
                    ['material_id' => $material->id, 'quantity' => 0, 'unit_price' => 18500],
                ],
            ],
        ], $token->plainTextToken);

        $this->assertToolError($badQtyRes);

        $billsBefore = MaterialBill::count();
        $itemsBefore = MaterialBillItem::count();
        $costsBefore = Cost::count();

        // dry_run=true -> previews MaterialBill + 1:1 linked Cost, then rolls back BOTH
        $dryRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'material_bill_draft_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'bill_date' => '2026-12-15',
                'cost_group_id' => $costGroup->id,
                'notes' => 'Dry run steel bill',
                'items' => [
                    ['material_id' => $material->id, 'quantity' => 1000, 'unit_price' => 18500],
                ],
                'dry_run' => true,
            ],
        ], $token->plainTextToken);

        $dryData = $this->decodeToolJson($dryRes);
        $this->assertTrue($dryData['dry_run']);
        $this->assertSame('preview', $dryData['status']);
        $this->assertSame('draft', $dryData['material_bill']['status']);
        $this->assertEquals(18500000.0, (float) $dryData['material_bill']['total_amount']);
        $this->assertNotNull($dryData['linked_cost']);
        $this->assertSame('draft', $dryData['linked_cost']['status']);

        $this->assertSame($billsBefore, MaterialBill::count());
        $this->assertSame($itemsBefore, MaterialBillItem::count());
        $this->assertSame($costsBefore, Cost::count());

        // dry_run=false -> persists MaterialBill (draft) + linked Cost (draft) + mcp_audit
        $liveRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'material_bill_draft_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'bill_date' => '2026-12-15',
                'cost_group_id' => $costGroup->id,
                'notes' => 'Live steel bill draft',
                'items' => [
                    ['material_id' => $material->id, 'quantity' => 1000, 'unit_price' => 18500],
                ],
                'dry_run' => false,
            ],
        ], $token->plainTextToken);

        $liveData = $this->decodeToolJson($liveRes);
        $this->assertFalse($liveData['dry_run']);
        $this->assertSame('created', $liveData['status']);
        $this->assertSame('draft', $liveData['material_bill']['status']);
        $this->assertNotNull($liveData['linked_cost']);
        $this->assertSame('draft', $liveData['linked_cost']['status']);

        $billId = (int) $liveData['material_bill']['id'];
        $linkedCostId = (int) $liveData['linked_cost']['id'];

        $this->assertDatabaseHas('material_bills', [
            'id' => $billId,
            'project_id' => $project->id,
            'status' => 'draft',
        ]);
        $this->assertDatabaseHas('costs', [
            'id' => $linkedCostId,
            'material_bill_id' => $billId,
            'project_id' => $project->id,
            'status' => 'draft',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'log_type' => 'mcp_audit',
            'action' => 'mcp:material_bill_draft_upsert',
            'user_id' => $actor->id,
            'project_id' => $project->id,
        ]);
    }

    /**
     * 5. subcontractor_payment_draft: rejects amount > remaining; allows valid amount <= remaining.
     */
    public function test_subcontractor_payment_draft_rejects_amount_exceeding_remaining(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $actor = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $actor, [
            Permissions::SUBCONTRACTOR_PAYMENT_CREATE,
            Permissions::SUBCONTRACTOR_PAYMENT_UPDATE,
        ], $creator);
        $token = $this->createMcpToken($actor, ['mcp:read', 'mcp:write']);

        // Ensure 'subcontractor' CostGroup exists for SubcontractorPayment::syncToCostTable()
        CostGroup::firstOrCreate(
            ['code' => 'subcontractor'],
            [
                'name' => 'Chi phí Nhà thầu phụ',
                'is_active' => true,
                'created_by' => $creator->id,
            ]
        );

        $subcontractor = Subcontractor::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'name' => 'Công ty Thầu phụ MEP Test',
            'category' => 'MEP',
            'total_quote' => 100000000,
            'advance_payment' => 0,
            'total_paid' => 60000000,
            'progress_status' => 'in_progress',
            'payment_status' => 'partial',
            'created_by' => $creator->id,
        ]);

        $paymentsBefore = SubcontractorPayment::count();

        // Remaining is 40,000,000 -> requesting 45,000,000 must be rejected
        $overRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'subcontractor_payment_draft',
            'arguments' => [
                'action' => 'payment',
                'project_id' => $project->id,
                'subcontractor_id' => $subcontractor->id,
                'payment_stage' => 'Đợt 2',
                'amount' => 45000000,
                'payment_date' => '2026-12-15',
            ],
        ], $token->plainTextToken);

        $errText = $this->assertToolError($overRes);
        $this->assertStringContainsString('vượt quá', $errText);
        $this->assertSame($paymentsBefore, SubcontractorPayment::count());

        // Valid amount <= remaining: dry_run rolls back, live creates draft payment + audit
        $dryRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'subcontractor_payment_draft',
            'arguments' => [
                'action' => 'payment',
                'project_id' => $project->id,
                'subcontractor_id' => $subcontractor->id,
                'payment_stage' => 'Đợt 2',
                'amount' => 20000000,
                'payment_date' => '2026-12-15',
                'payment_method' => 'bank_transfer',
                'dry_run' => true,
            ],
        ], $token->plainTextToken);

        $dryData = $this->decodeToolJson($dryRes);
        $this->assertTrue($dryData['dry_run']);
        $this->assertSame('draft', $dryData['payment']['status']);
        $this->assertEquals(40000000.0, (float) $dryData['remaining_before']);
        $this->assertEquals(20000000.0, (float) $dryData['remaining_after']);
        $this->assertSame($paymentsBefore, SubcontractorPayment::count());

        $liveRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'subcontractor_payment_draft',
            'arguments' => [
                'action' => 'payment',
                'project_id' => $project->id,
                'subcontractor_id' => $subcontractor->id,
                'payment_stage' => 'Đợt 2',
                'amount' => 20000000,
                'payment_date' => '2026-12-15',
                'payment_method' => 'bank_transfer',
                'dry_run' => false,
            ],
        ], $token->plainTextToken);

        $liveData = $this->decodeToolJson($liveRes);
        $this->assertFalse($liveData['dry_run']);
        $this->assertSame('created', $liveData['status']);
        $this->assertSame('draft', $liveData['payment']['status']);
        $this->assertDatabaseHas('subcontractor_payments', [
            'id' => (int) $liveData['payment']['id'],
            'subcontractor_id' => $subcontractor->id,
            'status' => 'draft',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'log_type' => 'mcp_audit',
            'action' => 'mcp:subcontractor_payment_draft',
            'user_id' => $actor->id,
            'project_id' => $project->id,
        ]);
    }

    /**
     * 6. project_payment_draft_upsert: dry_run rolls back ProjectPayment and suppresses
     *    100% of SendNotificationJob / NotificationSent / Notification DB writes.
     */
    public function test_project_payment_draft_dry_run_suppresses_payment_approve_notification(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);

        $actor = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $actor, [
            Permissions::PAYMENT_CREATE,
            Permissions::PAYMENT_UPDATE,
        ], $creator);

        // Assign a separate approver with PAYMENT_APPROVE to ensure notification recipients exist
        $approver = $this->createMcpUser();
        $this->grantGlobalPermissions($approver, [Permissions::PAYMENT_APPROVE]);
        $this->assignProjectPersonnel($project, $approver, [Permissions::PAYMENT_APPROVE], $creator, 'manager');

        $token = $this->createMcpToken($actor, ['mcp:read', 'mcp:write']);

        Queue::fake();
        Event::fake([NotificationSent::class]);

        $paymentsBefore = ProjectPayment::count();
        $notificationsBefore = Notification::count();

        $dryRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'project_payment_draft_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'payment_number' => 'PAY-DRY-01',
                'amount' => 150000000,
                'due_date' => '2026-12-30',
                'notes' => 'Dry run payment draft',
                'dry_run' => true,
            ],
        ], $token->plainTextToken);

        $dryData = $this->decodeToolJson($dryRes);
        $this->assertTrue($dryData['dry_run']);
        $this->assertSame('preview', $dryData['status']);
        $this->assertSame('draft', $dryData['payment']['status']);
        $this->assertGreaterThanOrEqual(1, (int) $dryData['notifications_suppressed']);
        $this->assertIsInt($dryData['jobs_suppressed']);
        $this->assertIsInt($dryData['broadcasts_suppressed']);

        $this->assertSame($paymentsBefore, ProjectPayment::count());
        $this->assertSame($notificationsBefore, Notification::count());
        Queue::assertNotPushed(SendNotificationJob::class);
        Event::assertNotDispatched(NotificationSent::class);
    }

    /**
     * 7. additional_cost_draft_upsert: dry_run rollback + live draft creation + audit log + non-draft block.
     */
    public function test_additional_cost_draft_upsert_dry_run_and_live_draft_with_audit(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $actor = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $actor, [
            Permissions::ADDITIONAL_COST_CREATE,
            Permissions::ADDITIONAL_COST_UPDATE,
        ], $creator);
        $token = $this->createMcpToken($actor, ['mcp:read', 'mcp:write']);

        Queue::fake();
        Event::fake([NotificationSent::class]);

        $beforeCount = AdditionalCost::count();
        $notificationsBefore = Notification::count();

        // dry_run=true -> rolls back AdditionalCost & suppresses AdditionalCostObserver notifications
        $dryRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'additional_cost_draft_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'amount' => 12500000,
                'description' => 'Phát sinh gia cố nền đất yếu (dry run)',
                'dry_run' => true,
            ],
        ], $token->plainTextToken);

        $dryData = $this->decodeToolJson($dryRes);
        $this->assertTrue($dryData['dry_run']);
        $this->assertSame('preview', $dryData['status']);
        $this->assertSame('draft', $dryData['additional_cost']['status']);
        $this->assertSame($beforeCount, AdditionalCost::count());
        $this->assertSame($notificationsBefore, Notification::count());
        Queue::assertNotPushed(SendNotificationJob::class);

        // dry_run=false -> persists AdditionalCost (draft) + mcp_audit
        $liveRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'additional_cost_draft_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'amount' => 12500000,
                'description' => 'Phát sinh gia cố nền đất yếu',
                'dry_run' => false,
            ],
        ], $token->plainTextToken);

        $liveData = $this->decodeToolJson($liveRes);
        $this->assertFalse($liveData['dry_run']);
        $this->assertSame('created', $liveData['status']);
        $this->assertSame('draft', $liveData['additional_cost']['status']);
        $this->assertDatabaseHas('additional_costs', [
            'id' => (int) $liveData['additional_cost']['id'],
            'project_id' => $project->id,
            'status' => 'draft',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'log_type' => 'mcp_audit',
            'action' => 'mcp:additional_cost_draft_upsert',
            'user_id' => $actor->id,
            'project_id' => $project->id,
        ]);
    }

    /**
     * 8. Smoke tests for material_transaction_draft, supplier_upsert, equipment_allocation_draft,
     *    confirmation that revertPurchaseToDraft is NOT exposed, and tools/list returns all 29 tools.
     */
    public function test_procurement_tools_smoke_and_tools_list_returns_all_29_tools(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $actor = $this->createMcpUser();
        $this->grantGlobalPermissions($actor, [
            Permissions::SUPPLIER_CREATE,
            Permissions::SUPPLIER_UPDATE,
            Permissions::EQUIPMENT_CREATE,
            Permissions::EQUIPMENT_UPDATE,
        ]);
        $this->assignProjectPersonnel($project, $actor, [
            Permissions::MATERIAL_CREATE,
            Permissions::EQUIPMENT_CREATE,
            Permissions::EQUIPMENT_UPDATE,
        ], $creator);
        $token = $this->createMcpToken($actor, ['mcp:read', 'mcp:write']);

        // 1) Verify tools/list returns all 43 tools (1 system + 18 read + 8 Phase 3 + 10 Phase 4 + 6 Phase 5)
        $listRes = $this->mcpJsonRpc('tools/list', [], $token->plainTextToken);
        $listRes->assertStatus(200);
        $tools = $listRes->json('result.tools');
        $this->assertCount(43, $tools);

        $toolNames = array_column($tools, 'name');
        $expectedPhase4Tools = [
            'cost_draft_upsert',
            'cost_draft_delete',
            'budget_draft_upsert',
            'additional_cost_draft_upsert',
            'project_payment_draft_upsert',
            'material_bill_draft_upsert',
            'material_transaction_draft',
            'supplier_upsert',
            'subcontractor_payment_draft',
            'equipment_allocation_draft',
        ];
        foreach ($expectedPhase4Tools as $expectedName) {
            $this->assertContains($expectedName, $toolNames, "Missing Phase 4 tool '{$expectedName}' in tools/list");
        }

        // Confirm no revertPurchaseToDraft / forceDelete tool is exposed
        foreach ($toolNames as $name) {
            $this->assertStringNotContainsString('revert', strtolower((string) $name));
            $this->assertStringNotContainsString('force', strtolower((string) $name));
        }

        // 2) material_transaction_draft (usage): dry_run rollback + live creation
        $material = Material::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Xi măng Hà Tiên PCB40',
            'code' => 'CEM-'.Str::upper(Str::random(6)),
            'unit' => 'bao',
            'category' => 'cement',
            'unit_price' => 95000,
            'status' => 'active',
        ]);

        $txBefore = MaterialTransaction::count();

        $txDryRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'material_transaction_draft',
            'arguments' => [
                'action' => 'usage',
                'project_id' => $project->id,
                'material_id' => $material->id,
                'quantity' => 50,
                'notes' => 'Dry run cement usage',
                'dry_run' => true,
            ],
        ], $token->plainTextToken);

        $txDryData = $this->decodeToolJson($txDryRes);
        $this->assertTrue($txDryData['dry_run']);
        $this->assertSame($txBefore, MaterialTransaction::count());

        $txLiveRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'material_transaction_draft',
            'arguments' => [
                'action' => 'usage',
                'project_id' => $project->id,
                'material_id' => $material->id,
                'quantity' => 50,
                'notes' => 'Live cement usage',
                'dry_run' => false,
            ],
        ], $token->plainTextToken);

        $txLiveData = $this->decodeToolJson($txLiveRes);
        $this->assertFalse($txLiveData['dry_run']);
        $this->assertSame('created', $txLiveData['status']);
        $this->assertDatabaseHas('material_transactions', [
            'id' => (int) $txLiveData['transaction']['id'],
            'project_id' => $project->id,
            'material_id' => $material->id,
        ]);

        // 3) supplier_upsert: dry_run rollback + live creation
        $suppliersBefore = Supplier::count();

        $supDryRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'supplier_upsert',
            'arguments' => [
                'action' => 'supplier',
                'name' => 'NCC Vật Liệu An Phát (Dry)',
                'phone' => '0909123456',
                'dry_run' => true,
            ],
        ], $token->plainTextToken);

        $supDryData = $this->decodeToolJson($supDryRes);
        $this->assertTrue($supDryData['dry_run']);
        $this->assertSame($suppliersBefore, Supplier::count());

        $supLiveRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'supplier_upsert',
            'arguments' => [
                'action' => 'supplier',
                'name' => 'NCC Vật Liệu An Phát',
                'phone' => '0909123456',
                'dry_run' => false,
            ],
        ], $token->plainTextToken);

        $supLiveData = $this->decodeToolJson($supLiveRes);
        $this->assertFalse($supLiveData['dry_run']);
        $this->assertSame('created', $supLiveData['status']);
        $this->assertDatabaseHas('suppliers', [
            'id' => (int) $supLiveData['supplier']['id'],
            'name' => 'NCC Vật Liệu An Phát',
        ]);

        // 4) equipment_allocation_draft: blocks revertPurchaseToDraft; equipment + allocation dry_run & live
        $revertRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'equipment_allocation_draft',
            'arguments' => [
                'action' => 'revertPurchaseToDraft',
                'purchase_id' => 1,
            ],
        ], $token->plainTextToken);
        $this->assertToolError($revertRes);

        $equipment = Equipment::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Máy trộn bê tông 350L',
            'code' => 'EQ-'.Str::upper(Str::random(6)),
            'category' => 'mixer',
            'type' => 'owned',
            'quantity' => 5,
            'status' => 'available',
            'created_by' => $creator->id,
        ]);

        $allocBefore = EquipmentAllocation::count();

        $allocDryRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'equipment_allocation_draft',
            'arguments' => [
                'action' => 'allocation',
                'project_id' => $project->id,
                'equipment_id' => $equipment->id,
                'allocation_type' => 'rent',
                'quantity' => 1,
                'start_date' => '2026-12-16',
                'end_date' => '2026-12-20',
                'daily_rate' => 300000,
                'dry_run' => true,
            ],
        ], $token->plainTextToken);

        $allocDryData = $this->decodeToolJson($allocDryRes);
        $this->assertTrue($allocDryData['dry_run']);
        $this->assertSame($allocBefore, EquipmentAllocation::count());

        $allocLiveRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'equipment_allocation_draft',
            'arguments' => [
                'action' => 'allocation',
                'project_id' => $project->id,
                'equipment_id' => $equipment->id,
                'allocation_type' => 'rent',
                'quantity' => 1,
                'start_date' => '2026-12-16',
                'end_date' => '2026-12-20',
                'daily_rate' => 300000,
                'dry_run' => false,
            ],
        ], $token->plainTextToken);

        $allocLiveData = $this->decodeToolJson($allocLiveRes);
        $this->assertFalse($allocLiveData['dry_run']);
        $this->assertSame('created', $allocLiveData['status']);
        $this->assertDatabaseHas('equipment_allocations', [
            'id' => (int) $allocLiveData['allocation']['id'],
            'project_id' => $project->id,
            'equipment_id' => $equipment->id,
        ]);
    }
}
