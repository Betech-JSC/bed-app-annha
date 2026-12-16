<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Constants\Permissions;
use App\Events\NotificationSent;
use App\Jobs\SendNotificationJob;
use App\Mcp\Support\ApprovalPermissionMap;
use App\Models\Acceptance;
use App\Models\ActivityLog;
use App\Models\ApprovalLog;
use App\Models\Attachment;
use App\Models\ChangeRequest;
use App\Models\Cost;
use App\Models\CostGroup;
use App\Models\Defect;
use App\Models\ProjectTask;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;

class ApprovalsAndAttachmentsTest extends McpTestCase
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
     * Create a sample project Cost in the given status.
     */
    private function createProjectCost(int $projectId, int $creatorId, string $status = 'pending_management_approval'): Cost
    {
        $costGroup = CostGroup::create([
            'name' => 'Nhóm chi phí MCP '.Str::random(5),
            'code' => 'CG-'.Str::upper(Str::random(6)),
            'is_active' => true,
            'created_by' => $creatorId,
        ]);

        return Cost::create([
            'project_id' => $projectId,
            'cost_group_id' => $costGroup->id,
            'name' => 'Chi phí kiểm thử MCP '.Str::random(5),
            'amount' => 15000000,
            'cost_date' => now()->toDateString(),
            'category' => 'construction_materials',
            'status' => $status,
            'created_by' => $creatorId,
        ]);
    }

    /**
     * Create an unlinked Attachment record for linking tests.
     */
    private function createAttachment(int $uploaderId, ?string $description = null): Attachment
    {
        $slug = Str::lower(Str::random(8));

        return Attachment::create([
            'original_name' => "hoa-don-{$slug}.pdf",
            'type' => 'document',
            'file_name' => "hoa-don-{$slug}.pdf",
            'file_path' => "attachments/hoa-don-{$slug}.pdf",
            'file_url' => "/storage/attachments/hoa-don-{$slug}.pdf",
            'file_size' => 20480,
            'mime_type' => 'application/pdf',
            'attachable_type' => '',
            'attachable_id' => 0,
            'uploaded_by' => $uploaderId,
            'description' => $description,
        ]);
    }

    /**
     * 1. Required test: MCP_ALLOW_APPROVE=false or token with only mcp:write -> denied.
     */
    public function test_approval_transition_requires_mcp_approve_flag_and_token_ability(): void
    {
        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $approver = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $approver, [
            Permissions::COST_APPROVE_MANAGEMENT,
        ], $creator);

        $cost = $this->createProjectCost($project->id, $creator->id, 'pending_management_approval');

        // Case A: MCP_ALLOW_APPROVE=false even with mcp:approve token -> denied
        $this->configureMcpFlags(enabled: true, allowWrite: true, allowApprove: false);
        $approveToken = $this->createMcpToken($approver, ['mcp:read', 'mcp:write', 'mcp:approve']);

        $resFlagOff = $this->mcpJsonRpc('tools/call', [
            'name' => 'approval_transition',
            'arguments' => [
                'type' => 'project_cost',
                'id' => $cost->id,
                'action' => 'approve',
                'dry_run' => true,
            ],
        ], $approveToken->plainTextToken, 1);

        $errFlagOff = $this->assertToolError($resFlagOff);
        $this->assertStringContainsString('MCP_ALLOW_APPROVE=false', $errFlagOff);
        $this->assertSame('pending_management_approval', $cost->fresh()->status);

        // Case B: MCP_ALLOW_APPROVE=true but token only has mcp:read + mcp:write -> denied
        $this->configureMcpFlags(enabled: true, allowWrite: true, allowApprove: true);
        $writeOnlyToken = $this->createMcpToken($approver, ['mcp:read', 'mcp:write']);

        $resNoAbility = $this->mcpJsonRpc('tools/call', [
            'name' => 'approval_transition',
            'arguments' => [
                'type' => 'project_cost',
                'id' => $cost->id,
                'action' => 'approve',
                'dry_run' => true,
            ],
        ], $writeOnlyToken->plainTextToken, 2);

        $errNoAbility = $this->assertToolError($resNoAbility);
        $this->assertStringContainsString('mcp:approve', $errNoAbility);
        $this->assertSame('pending_management_approval', $cost->fresh()->status);
    }

    /**
     * 2. Required test: dry_run: false without confirmed_by_human: true -> rejected with guidance.
     */
    public function test_approval_transition_requires_human_confirmation_when_not_dry_run(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true, allowApprove: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $approver = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $approver, [
            Permissions::COST_APPROVE_MANAGEMENT,
        ], $creator);

        $cost = $this->createProjectCost($project->id, $creator->id, 'pending_management_approval');
        $token = $this->createMcpToken($approver, ['mcp:read', 'mcp:write', 'mcp:approve']);

        $res = $this->mcpJsonRpc('tools/call', [
            'name' => 'approval_transition',
            'arguments' => [
                'type' => 'project_cost',
                'id' => $cost->id,
                'action' => 'approve',
                'dry_run' => false,
            ],
        ], $token->plainTextToken, 1);

        $err = $this->assertToolError($res);
        $this->assertStringContainsString('confirmed_by_human: true', $err);
        $this->assertSame('pending_management_approval', $cost->fresh()->status);
    }

    /**
     * 3. Required test: User without cost.approve.management -> denied, Cost status unchanged.
     */
    public function test_approval_transition_enforces_permission_map_before_calling_service(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true, allowApprove: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $unauthorizedActor = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $unauthorizedActor, [
            Permissions::COST_VIEW,
        ], $creator);

        $cost = $this->createProjectCost($project->id, $creator->id, 'pending_management_approval');
        $token = $this->createMcpToken($unauthorizedActor, ['mcp:read', 'mcp:write', 'mcp:approve']);

        $res = $this->mcpJsonRpc('tools/call', [
            'name' => 'approval_transition',
            'arguments' => [
                'type' => 'project_cost',
                'id' => $cost->id,
                'action' => 'approve',
                'dry_run' => false,
                'confirmed_by_human' => true,
            ],
        ], $token->plainTextToken, 1);

        $err = $this->assertToolError($res);
        $this->assertStringContainsString(Permissions::COST_APPROVE_MANAGEMENT, $err);
        $this->assertSame('pending_management_approval', $cost->fresh()->status);
    }

    /**
     * 4. Required test: dry_run=true rolls back despite ApprovalActionService inner DB::commit()
     *    and emits 0 ApprovalLog, 0 SendNotificationJob, 0 NotificationSent.
     */
    public function test_approval_transition_dry_run_rolls_back_despite_inner_commit_and_sends_zero_notifications(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true, allowApprove: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $approver = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $approver, [
            Permissions::COST_APPROVE_MANAGEMENT,
        ], $creator);

        $cost = $this->createProjectCost($project->id, $creator->id, 'pending_management_approval');
        $token = $this->createMcpToken($approver, ['mcp:read', 'mcp:write', 'mcp:approve']);

        $approvalLogCountBefore = ApprovalLog::count();
        $auditCountBefore = ActivityLog::where('log_type', 'mcp_audit')->count();

        Queue::fake([SendNotificationJob::class]);
        Event::fake([NotificationSent::class]);

        $res = $this->mcpJsonRpc('tools/call', [
            'name' => 'approval_transition',
            'arguments' => [
                'type' => 'project_cost',
                'id' => $cost->id,
                'action' => 'approve',
                'dry_run' => true,
            ],
        ], $token->plainTextToken, 1);

        $data = $this->decodeToolJson($res);
        $this->assertTrue($data['dry_run']);
        $this->assertSame('preview', $data['status']);
        $this->assertSame('pending_management_approval', $data['before_status']);
        $this->assertSame('pending_accountant_approval', $data['after_status']);
        $this->assertTrue($data['requires_human_confirmation']);

        // DB fully rolled back despite inner DB::commit()
        $this->assertSame('pending_management_approval', $cost->fresh()->status);
        $this->assertSame($approvalLogCountBefore, ApprovalLog::count());
        $this->assertSame($auditCountBefore, ActivityLog::where('log_type', 'mcp_audit')->count());

        // Zero notifications dispatched
        Queue::assertNotPushed(SendNotificationJob::class);
        Event::assertNotDispatched(NotificationSent::class);
    }

    /**
     * 5. Required test: live reject passes reason via request() bridge, persists rejected_reason,
     *    restores request context, and records mcp_audit.
     */
    public function test_approval_transition_live_passes_notes_and_reason_via_request_bridge(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true, allowApprove: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $approver = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $approver, [
            Permissions::COST_APPROVE_MANAGEMENT,
            Permissions::COST_APPROVE_ACCOUNTANT,
            Permissions::COST_REJECT,
        ], $creator);

        // Reject test
        $cost = $this->createProjectCost($project->id, $creator->id, 'pending_management_approval');
        $token = $this->createMcpToken($approver, ['mcp:read', 'mcp:write', 'mcp:approve']);

        $rejectRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'approval_transition',
            'arguments' => [
                'type' => 'project_cost',
                'id' => $cost->id,
                'action' => 'reject',
                'reason' => 'Thiếu hóa đơn',
                'dry_run' => false,
                'confirmed_by_human' => true,
            ],
        ], $token->plainTextToken, 1);

        $rejectData = $this->decodeToolJson($rejectRes);
        $this->assertFalse($rejectData['dry_run']);
        $this->assertSame('reject', $rejectData['action']);
        $this->assertSame('rejected', $rejectData['after_status']);

        $freshCost = $cost->fresh();
        $this->assertSame('rejected', $freshCost->status);
        $this->assertSame('Thiếu hóa đơn', $freshCost->rejected_reason);

        // Audit log recorded in mcp_audit
        $audit = ActivityLog::where('log_type', 'mcp_audit')
            ->where('action', 'mcp:approval_transition')
            ->where('subject_id', $cost->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame($approver->id, $audit->user_id);

        // Accountant approve with notes via request() bridge
        $costForAccountant = $this->createProjectCost($project->id, $creator->id, 'pending_accountant_approval');
        $att = $this->createAttachment($creator->id);
        $att->update([
            'attachable_type' => Cost::class,
            'attachable_id' => $costForAccountant->id,
        ]);

        $acctRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'approval_transition',
            'arguments' => [
                'type' => 'accountant',
                'id' => $costForAccountant->id,
                'action' => 'approve',
                'notes' => 'Đã đối chiếu chứng từ gốc',
                'dry_run' => false,
                'confirmed_by_human' => true,
            ],
        ], $token->plainTextToken, 2);

        $acctData = $this->decodeToolJson($acctRes);
        $this->assertSame('approved', $acctData['after_status']);
        $this->assertStringContainsString('Đã đối chiếu chứng từ gốc', (string) $costForAccountant->fresh()->description);
    }

    /**
     * 6. Required test: AcceptanceService reject auto-creates Defect and blocks approve with open defects.
     */
    public function test_acceptance_reject_auto_creates_defect_and_blocks_approve_with_open_defects(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true, allowApprove: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $supervisor = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $supervisor, [
            Permissions::ACCEPTANCE_UPDATE,
            Permissions::ACCEPTANCE_APPROVE_LEVEL_1,
            Permissions::ACCEPTANCE_APPROVE_LEVEL_3,
            Permissions::ACCEPTANCE_REVERT,
        ], $creator);

        $task = ProjectTask::create([
            'project_id' => $project->id,
            'name' => 'Nghiệm thu cột tầng 1',
            'status' => 'in_progress',
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(5)->toDateString(),
            'created_by' => $creator->id,
        ]);

        $acceptance = Acceptance::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'task_id' => $task->id,
            'name' => 'Phiếu nghiệm thu MCP',
            'workflow_status' => 'submitted',
            'submitted_by' => $creator->id,
            'submitted_at' => now(),
            'created_by' => $creator->id,
        ]);

        $token = $this->createMcpToken($supervisor, ['mcp:read', 'mcp:write', 'mcp:approve']);

        $defectsBefore = Defect::where('project_id', $project->id)->where('task_id', $task->id)->count();

        // Reject via acceptance_action -> auto-creates Defect
        $rejectRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'acceptance_action',
            'arguments' => [
                'action' => 'reject',
                'acceptance_id' => $acceptance->id,
                'reason' => 'Bê tông bị rỗ bề mặt',
                'dry_run' => false,
                'confirmed_by_human' => true,
            ],
        ], $token->plainTextToken, 1);

        $rejectData = $this->decodeToolJson($rejectRes);
        $this->assertSame('rejected', $rejectData['acceptance']['workflow_status']);
        $this->assertNotNull($rejectData['auto_created_defect']);

        $defectsAfter = Defect::where('project_id', $project->id)->where('task_id', $task->id)->count();
        $this->assertSame($defectsBefore + 1, $defectsAfter);

        // Move back to submitted while Defect is still open -> approve must be blocked
        $acceptance->refresh();
        $acceptance->update(['workflow_status' => 'submitted']);
        $this->assertTrue($acceptance->fresh()->has_open_defects);

        $approveRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'acceptance_action',
            'arguments' => [
                'action' => 'approve',
                'acceptance_id' => $acceptance->id,
                'level' => 1,
                'dry_run' => false,
                'confirmed_by_human' => true,
            ],
        ], $token->plainTextToken, 2);

        $approveErr = $this->assertToolError($approveRes);
        $this->assertNotSame('', $approveErr);
        $this->assertSame('submitted', $acceptance->fresh()->workflow_status);
    }

    /**
     * 7. Required test: attachment_link_existing validates entity allowlist and links existing IDs.
     */
    public function test_attachment_link_existing_validates_entity_allowlist_and_links_ids(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true, allowApprove: false);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $editor = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $editor, [
            Permissions::COST_UPDATE,
        ], $creator);

        $cost = $this->createProjectCost($project->id, $creator->id, 'draft');
        $att = $this->createAttachment($editor->id);
        $token = $this->createMcpToken($editor, ['mcp:read', 'mcp:write']);

        // Disallowed entity_type ('User' or 'Setting') -> rejected
        $badRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'attachment_link_existing',
            'arguments' => [
                'entity_type' => 'User',
                'entity_id' => $editor->id,
                'attachment_ids' => [$att->id],
            ],
        ], $token->plainTextToken, 1);

        $this->assertToolError($badRes);
        $this->assertSame(0, (int) $att->fresh()->attachable_id);

        // Valid entity_type ('cost') -> links attachment to Cost
        $okRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'attachment_link_existing',
            'arguments' => [
                'entity_type' => 'cost',
                'entity_id' => $cost->id,
                'attachment_ids' => [$att->id],
                'description' => 'invoice',
                'dry_run' => false,
            ],
        ], $token->plainTextToken, 2);

        $okData = $this->decodeToolJson($okRes);
        $this->assertFalse($okData['dry_run']);

        $freshAtt = $att->fresh();
        $this->assertSame(Cost::class, $freshAtt->attachable_type);
        $this->assertSame($cost->id, (int) $freshAtt->attachable_id);
        $this->assertSame('invoice', $freshAtt->description);
    }

    /**
     * 8. ApprovalPermissionMap covers all 36 types (36 approve, 35 reject, 27 revert)
     *    and rejects unknown types / unsupported actions with 422.
     */
    public function test_approval_permission_map_covers_all_36_types_and_rejects_unknown_with_422(): void
    {
        $this->assertCount(36, ApprovalPermissionMap::allTypes());
        $this->assertCount(36, ApprovalPermissionMap::supportedTypesForAction('approve'));
        $this->assertCount(35, ApprovalPermissionMap::supportedTypesForAction('reject'));
        $this->assertCount(27, ApprovalPermissionMap::supportedTypesForAction('revert'));

        $this->assertFalse(ApprovalPermissionMap::supports('project_payment_submit', 'reject'));
        $this->assertFalse(ApprovalPermissionMap::supports('change_request', 'revert'));
        $this->assertFalse(ApprovalPermissionMap::supports('non_existent_type', 'approve'));

        // Direct 422 exception check
        try {
            ApprovalPermissionMap::getDefinition('non_existent_type');
            $this->fail('Expected InvalidArgumentException (422) for unknown type');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(422, $e->getCode());
        }

        // Via MCP approval_transition tool -> returns error with [422]
        $this->configureMcpFlags(enabled: true, allowWrite: true, allowApprove: true);
        $owner = $this->createMcpUser([], owner: true);
        $token = $this->createMcpToken($owner, ['mcp:read', 'mcp:write', 'mcp:approve']);

        $unknownRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'approval_transition',
            'arguments' => [
                'type' => 'unknown_magic_type',
                'id' => 1,
                'action' => 'approve',
                'dry_run' => true,
            ],
        ], $token->plainTextToken, 1);

        $err = $this->assertToolError($unknownRes);
        $this->assertStringContainsString('422', $err);
    }

    /**
     * 9. approval_submit enforces Cost::hasAnyAttachments() and supports dry_run + live submit.
     */
    public function test_approval_submit_enforces_cost_attachments_and_submits_with_dry_run_and_live(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true, allowApprove: false);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $submitter = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $submitter, [
            Permissions::COST_SUBMIT,
        ], $creator);

        $cost = $this->createProjectCost($project->id, $creator->id, 'draft');
        $token = $this->createMcpToken($submitter, ['mcp:read', 'mcp:write']);

        // Without attachment -> rejected
        $noAttRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'approval_submit',
            'arguments' => [
                'entity_type' => 'cost',
                'entity_id' => $cost->id,
                'dry_run' => false,
            ],
        ], $token->plainTextToken, 1);

        $noAttErr = $this->assertToolError($noAttRes);
        $this->assertStringContainsString('chứng từ', $noAttErr);
        $this->assertSame('draft', $cost->fresh()->status);

        // Attach a file
        $att = $this->createAttachment($submitter->id);
        $att->update([
            'attachable_type' => Cost::class,
            'attachable_id' => $cost->id,
        ]);

        // dry_run=true -> preview transitions to pending_management_approval, DB remains draft
        $dryRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'approval_submit',
            'arguments' => [
                'entity_type' => 'cost',
                'entity_id' => $cost->id,
                'dry_run' => true,
            ],
        ], $token->plainTextToken, 2);

        $dryData = $this->decodeToolJson($dryRes);
        $this->assertTrue($dryData['dry_run']);
        $this->assertSame('draft', $dryData['before_status']);
        $this->assertSame('pending_management_approval', $dryData['after_status']);
        $this->assertSame('draft', $cost->fresh()->status);

        // Live submit -> status becomes pending_management_approval + mcp_audit logged
        $liveRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'approval_submit',
            'arguments' => [
                'entity_type' => 'cost',
                'entity_id' => $cost->id,
                'dry_run' => false,
            ],
        ], $token->plainTextToken, 3);

        $liveData = $this->decodeToolJson($liveRes);
        $this->assertFalse($liveData['dry_run']);
        $this->assertSame('submitted', $liveData['status']);
        $this->assertSame('pending_management_approval', $liveData['after_status']);
        $this->assertSame('pending_management_approval', $cost->fresh()->status);
    }

    /**
     * 10. change_request_upsert (draft) + change_request_transition (submit -> approve).
     */
    public function test_change_request_upsert_and_transition_lifecycle(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true, allowApprove: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $pm = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $pm, [
            Permissions::CHANGE_REQUEST_CREATE,
            Permissions::CHANGE_REQUEST_UPDATE,
            Permissions::CHANGE_REQUEST_APPROVE,
            Permissions::CHANGE_REQUEST_REJECT,
            Permissions::CHANGE_REQUEST_REVERT,
        ], $creator);

        $token = $this->createMcpToken($pm, ['mcp:read', 'mcp:write', 'mcp:approve']);

        // 1. Create draft ChangeRequest
        $upsertRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'change_request_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'title' => 'Thay đổi vật liệu ốp mặt tiền',
                'description' => 'Đổi từ đá granite sang đá marble theo yêu cầu chủ đầu tư.',
                'change_type' => 'scope',
                'priority' => 'high',
                'estimated_cost_impact' => 50000000,
                'dry_run' => false,
            ],
        ], $token->plainTextToken, 1);

        $upsertData = $this->decodeToolJson($upsertRes);
        $crId = (int) $upsertData['change_request']['id'];
        $this->assertSame('draft', $upsertData['change_request']['status']);

        // 2. Submit ChangeRequest
        $submitRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'change_request_transition',
            'arguments' => [
                'change_request_id' => $crId,
                'action' => 'submit',
                'dry_run' => false,
            ],
        ], $token->plainTextToken, 2);

        $submitData = $this->decodeToolJson($submitRes);
        $this->assertSame('submitted', $submitData['change_request']['status']);

        // 3. Approve ChangeRequest without confirmed_by_human -> blocked
        $noConfirmRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'change_request_transition',
            'arguments' => [
                'change_request_id' => $crId,
                'action' => 'approve',
                'dry_run' => false,
            ],
        ], $token->plainTextToken, 3);
        $this->assertToolError($noConfirmRes);

        // 4. Approve ChangeRequest with confirmed_by_human=true -> approved
        $approveRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'change_request_transition',
            'arguments' => [
                'change_request_id' => $crId,
                'action' => 'approve',
                'notes' => 'Đồng ý triển khai',
                'dry_run' => false,
                'confirmed_by_human' => true,
            ],
        ], $token->plainTextToken, 4);

        $approveData = $this->decodeToolJson($approveRes);
        $this->assertSame('approved', $approveData['change_request']['status']);
        $this->assertSame('approved', ChangeRequest::find($crId)?->status);
    }
}
