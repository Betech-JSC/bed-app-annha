<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Constants\Permissions;
use App\Models\Acceptance;
use App\Models\ActivityLog;
use App\Models\ConstructionLog;
use App\Models\Defect;
use App\Models\DefectHistory;
use App\Models\MonthlyPlan;
use App\Models\MonthlyTask;
use App\Models\Notification;
use App\Models\Project;
use App\Models\ProjectPersonnel;
use App\Models\ProjectProgress;
use App\Models\ProjectRisk;
use App\Models\ProjectTask;
use App\Models\ProjectTaskDependency;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

class ProjectsWriteToolsTest extends McpTestCase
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
     * 1. project_create_draft: dry_run rolls back Project, ProjectProgress, ProjectPersonnel;
     *    live creates status='planning' project + mcp_audit; passing status='completed' is rejected.
     */
    public function test_project_create_draft_dry_run_leaves_db_empty_and_live_creates_planning_project(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true);

        $actor = $this->createMcpUser();
        $this->grantGlobalPermissions($actor, [Permissions::PROJECT_CREATE]);
        $customer = $this->createMcpUser();
        $token = $this->createMcpToken($actor, ['mcp:read', 'mcp:write']);

        // Reject mass-assignment attempt: passing status='completed' must be blocked
        $rejectedRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'project_create_draft',
            'arguments' => [
                'name' => 'Unauthorized Status Project',
                'customer_id' => $customer->id,
                'status' => 'completed',
            ],
        ], $token->plainTextToken);

        $errorText = $this->assertToolError($rejectedRes);
        $this->assertStringContainsString('status', $errorText);

        // Snapshot table counts before dry_run
        $projectsBefore = Project::count();
        $progressBefore = ProjectProgress::count();
        $personnelBefore = ProjectPersonnel::count();
        $auditBefore = ActivityLog::where('log_type', 'mcp_audit')->count();

        $code = 'DRF-'.Str::upper(Str::random(6));

        // dry_run=true -> rolls back Project, ProjectProgress, ProjectPersonnel completely
        $dryRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'project_create_draft',
            'arguments' => [
                'name' => 'Dry Run Tower',
                'code' => $code,
                'description' => 'Testing dry run rollback',
                'customer_id' => $customer->id,
                'project_manager_id' => $actor->id,
                'start_date' => '2026-12-20',
                'end_date' => '2027-06-20',
                'dry_run' => true,
            ],
        ], $token->plainTextToken);

        $dryData = $this->decodeToolJson($dryRes);
        $this->assertTrue($dryData['dry_run']);
        $this->assertSame('preview', $dryData['status']);
        $this->assertSame('planning', $dryData['project']['status']);
        $this->assertTrue($dryData['side_effects']['progress_created']);
        $this->assertGreaterThanOrEqual(1, $dryData['side_effects']['personnel_created_count']);

        $this->assertSame($projectsBefore, Project::count());
        $this->assertSame($progressBefore, ProjectProgress::count());
        $this->assertSame($personnelBefore, ProjectPersonnel::count());
        $this->assertSame($auditBefore, ActivityLog::where('log_type', 'mcp_audit')->count());

        // dry_run=false -> creates status='planning' project + progress + personnel + mcp_audit
        $liveRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'project_create_draft',
            'arguments' => [
                'name' => 'Live Planning Tower',
                'code' => $code,
                'description' => 'Created via MCP live write',
                'customer_id' => $customer->id,
                'project_manager_id' => $actor->id,
                'start_date' => '2026-12-20',
                'end_date' => '2027-06-20',
                'dry_run' => false,
            ],
        ], $token->plainTextToken);

        $liveData = $this->decodeToolJson($liveRes);
        $this->assertFalse($liveData['dry_run']);
        $this->assertSame('created', $liveData['status']);
        $this->assertSame('planning', $liveData['project']['status']);

        $createdProjectId = (int) $liveData['project']['id'];
        $this->assertDatabaseHas('projects', [
            'id' => $createdProjectId,
            'code' => $code,
            'name' => 'Live Planning Tower',
            'status' => 'planning',
        ]);
        $this->assertDatabaseHas('project_progress', [
            'project_id' => $createdProjectId,
        ]);
        $this->assertGreaterThan($personnelBefore, ProjectPersonnel::count());
        $this->assertDatabaseHas('activity_logs', [
            'log_type' => 'mcp_audit',
            'action' => 'mcp:project_create_draft',
            'user_id' => $actor->id,
            'project_id' => $createdProjectId,
        ]);
    }

    /**
     * 2. wbs_task_upsert: creates tasks A -> B then tries B -> A -> returns clear validation error.
     */
    public function test_wbs_task_upsert_rejects_circular_dependency(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $actor = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $actor, [
            Permissions::PROJECT_TASK_CREATE,
            Permissions::PROJECT_TASK_UPDATE,
        ], $creator);
        $token = $this->createMcpToken($actor, ['mcp:read', 'mcp:write']);

        // Create Task A
        $resA = $this->mcpJsonRpc('tools/call', [
            'name' => 'wbs_task_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'name' => 'Task A - Foundation',
                'start_date' => '2026-12-20',
                'end_date' => '2026-12-25',
                'priority' => 'high',
            ],
        ], $token->plainTextToken);

        $dataA = $this->decodeToolJson($resA);
        $taskAId = (int) $dataA['after']['id'];

        // Create Task B depending on Task A (A -> B)
        $resB = $this->mcpJsonRpc('tools/call', [
            'name' => 'wbs_task_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'name' => 'Task B - Columns',
                'start_date' => '2026-12-26',
                'end_date' => '2026-12-30',
                'dependencies' => [
                    ['depends_on_task_id' => $taskAId, 'type' => 'FS'],
                ],
            ],
        ], $token->plainTextToken);

        $dataB = $this->decodeToolJson($resB);
        $taskBId = (int) $dataB['after']['id'];
        $this->assertDatabaseHas('project_task_dependencies', [
            'task_id' => $taskBId,
            'depends_on_task_id' => $taskAId,
            'dependency_type' => 'finish_to_start',
        ]);

        // Attempt to make Task A depend on Task B (B -> A) -> circular dependency error
        $circularRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'wbs_task_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'task_id' => $taskAId,
                'dependencies' => [
                    ['depends_on_task_id' => $taskBId, 'type' => 'FS'],
                ],
            ],
        ], $token->plainTextToken);

        $errMsg = $this->assertToolError($circularRes);
        $this->assertNotSame('', $errMsg);
        $this->assertDatabaseMissing('project_task_dependencies', [
            'task_id' => $taskAId,
            'depends_on_task_id' => $taskBId,
        ]);
    }

    /**
     * 3. construction_log_create: rejects parent task; completion_percentage=100 with dry_run=true
     *    warns about AcceptanceService::pushFromTask and leaves 0 Acceptance & 0 ConstructionLog records.
     */
    public function test_construction_log_create_enforces_leaf_task_and_warns_at_99_9_percent(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);

        $parentTask = ProjectTask::create([
            'project_id' => $project->id,
            'name' => 'Parent Task - Structure',
            'status' => 'in_progress',
            'order' => 1,
            'created_by' => $creator->id,
        ]);

        $leafTask = ProjectTask::create([
            'project_id' => $project->id,
            'parent_id' => $parentTask->id,
            'name' => 'Leaf Task - Pour Concrete Slab',
            'status' => 'in_progress',
            'order' => 1,
            'created_by' => $creator->id,
        ]);

        $actor = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $actor, [
            Permissions::LOG_CREATE,
            Permissions::LOG_UPDATE,
        ], $creator);
        $token = $this->createMcpToken($actor, ['mcp:read', 'mcp:write']);

        // Passing parent task must be rejected
        $parentRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'construction_log_create',
            'arguments' => [
                'project_id' => $project->id,
                'log_date' => '2026-12-15',
                'task_id' => $parentTask->id,
                'completion_percentage' => 50,
                'weather' => 'sunny',
                'workers_count' => 10,
                'notes' => 'Should fail on parent task',
            ],
        ], $token->plainTextToken);

        $parentErr = $this->assertToolError($parentRes);
        $this->assertStringContainsString('leaf task', $parentErr);

        $logsBefore = ConstructionLog::where('project_id', $project->id)->count();
        $acceptancesBefore = Acceptance::where('project_id', $project->id)->count();

        // Passing completion_percentage=100 on leaf task with dry_run=true -> warns & creates 0 records
        $dryRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'construction_log_create',
            'arguments' => [
                'project_id' => $project->id,
                'log_date' => '2026-12-15',
                'task_id' => $leafTask->id,
                'completion_percentage' => 100,
                'weather' => 'sunny',
                'workers_count' => 12,
                'notes' => 'Slab 100% completed dry-run',
                'dry_run' => true,
            ],
        ], $token->plainTextToken);

        $dryData = $this->decodeToolJson($dryRes);
        $this->assertTrue($dryData['dry_run']);
        $this->assertNotEmpty($dryData['warnings']);
        $this->assertStringContainsString(
            'AcceptanceService::pushFromTask',
            implode(' ', $dryData['warnings'])
        );

        // Zero Acceptance and zero ConstructionLog records created in DB
        $this->assertSame($logsBefore, ConstructionLog::where('project_id', $project->id)->count());
        $this->assertSame($acceptancesBefore, Acceptance::where('project_id', $project->id)->count());

        // Live write at 50% persists ConstructionLog and mcp_audit
        $liveRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'construction_log_create',
            'arguments' => [
                'project_id' => $project->id,
                'log_date' => '2026-12-15',
                'task_id' => $leafTask->id,
                'completion_percentage' => 50,
                'weather' => 'cloudy',
                'workers_count' => 8,
                'notes' => 'Halfway poured',
                'dry_run' => false,
            ],
        ], $token->plainTextToken);

        $liveData = $this->decodeToolJson($liveRes);
        $this->assertFalse($liveData['dry_run']);
        $this->assertSame(50.0, (float) $liveData['log']['completion_percentage']);
        $this->assertDatabaseHas('construction_logs', [
            'id' => $liveData['log']['id'],
            'project_id' => $project->id,
            'task_id' => $leafTask->id,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'log_type' => 'mcp_audit',
            'action' => 'mcp:construction_log_create',
            'project_id' => $project->id,
            'user_id' => $actor->id,
        ]);
    }

    /**
     * 4. defect_upsert & project_risk_upsert: dry_run suppresses DefectObserver notifications/pushes;
     *    live writes create Defect (+ DefectHistory), ProjectRisk (status='identified', then resolve=true), and mcp_audit logs.
     */
    public function test_defect_and_risk_upsert_write_audit_logs_and_suppress_observer_push_on_dry_run(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);

        // Another team member with DEFECT_UPDATE & fcm_token so DefectObserver would notify them on real create
        $recipient = $this->createMcpUser([
            'fcm_token' => 'ExponentPushToken[defect-observer-recipient]',
        ]);
        $this->assignProjectPersonnel($project, $recipient, [Permissions::DEFECT_UPDATE], $creator);

        $actor = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $actor, [
            Permissions::DEFECT_CREATE,
            Permissions::DEFECT_UPDATE,
            Permissions::DEFECT_VERIFY,
            Permissions::PROJECT_RISK_CREATE,
            Permissions::PROJECT_RISK_UPDATE,
        ], $creator);
        $token = $this->createMcpToken($actor, ['mcp:read', 'mcp:write']);

        $defectsBefore = Defect::count();
        $historiesBefore = DefectHistory::count();
        $notificationsBefore = Notification::count();

        // A. Defect dry_run=true -> DefectObserver push suppressed, 0 DB rows written
        $defectDryRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'defect_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'description' => 'Hairline crack on wall B2 (dry-run)',
                'severity' => 'high',
                'action' => 'upsert',
                'dry_run' => true,
            ],
        ], $token->plainTextToken);

        $defectDryData = $this->decodeToolJson($defectDryRes);
        $this->assertTrue($defectDryData['dry_run']);
        $this->assertGreaterThan(0, $defectDryData['notifications_suppressed']);
        $this->assertSame($defectsBefore, Defect::count());
        $this->assertSame($historiesBefore, DefectHistory::count());
        $this->assertSame($notificationsBefore, Notification::count());

        // B. Defect live create -> creates Defect + DefectHistory + mcp_audit
        $defectLiveRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'defect_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'description' => 'Concrete honeycombing at column C3',
                'severity' => 'high',
                'action' => 'upsert',
                'dry_run' => false,
            ],
        ], $token->plainTextToken);

        $defectLiveData = $this->decodeToolJson($defectLiveRes);
        $defectId = (int) $defectLiveData['defect']['id'];
        $this->assertFalse($defectLiveData['dry_run']);
        $this->assertDatabaseHas('defects', [
            'id' => $defectId,
            'project_id' => $project->id,
            'severity' => 'high',
        ]);
        $this->assertGreaterThanOrEqual(1, DefectHistory::where('defect_id', $defectId)->count());
        $this->assertDatabaseHas('activity_logs', [
            'log_type' => 'mcp_audit',
            'action' => 'mcp:defect_upsert',
            'project_id' => $project->id,
            'user_id' => $actor->id,
        ]);

        // C. ProjectRisk dry_run=true -> rolls back
        $risksBefore = ProjectRisk::count();
        $riskDryRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'project_risk_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'title' => 'Rain delay risk (dry-run)',
                'category' => 'external',
                'probability' => 'high',
                'impact' => 'medium',
                'dry_run' => true,
            ],
        ], $token->plainTextToken);

        $riskDryData = $this->decodeToolJson($riskDryRes);
        $this->assertTrue($riskDryData['dry_run']);
        $this->assertSame('identified', $riskDryData['preview']['status']);
        $this->assertSame($risksBefore, ProjectRisk::count());

        // D. ProjectRisk live create -> status='identified' + mcp_audit
        $riskCreateRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'project_risk_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'title' => 'Steel price surge risk',
                'description' => 'Market volatility in Q4',
                'category' => 'cost',
                'probability' => 'medium',
                'impact' => 'high',
                'mitigation_plan' => 'Lock fixed-price supplier contract',
                'dry_run' => false,
            ],
        ], $token->plainTextToken);

        $riskCreateData = $this->decodeToolJson($riskCreateRes);
        $riskId = (int) $riskCreateData['risk']['id'];
        $this->assertSame('identified', $riskCreateData['risk']['status']);
        $this->assertDatabaseHas('project_risks', [
            'id' => $riskId,
            'project_id' => $project->id,
            'status' => 'identified',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'log_type' => 'mcp_audit',
            'action' => 'mcp:project_risk_upsert',
            'project_id' => $project->id,
            'user_id' => $actor->id,
        ]);

        // E. ProjectRisk resolve=true -> status='closed' + resolved_date populated
        $riskResolveRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'project_risk_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'risk_id' => $riskId,
                'resolve' => true,
                'dry_run' => false,
            ],
        ], $token->plainTextToken);

        $riskResolveData = $this->decodeToolJson($riskResolveRes);
        $this->assertSame('resolve', $riskResolveData['action']);
        $this->assertSame('closed', $riskResolveData['risk']['status']);
        $this->assertNotNull($riskResolveData['risk']['resolved_date']);
        $this->assertDatabaseHas('project_risks', [
            'id' => $riskId,
            'status' => 'closed',
        ]);
    }

    /**
     * 5. MCP_ALLOW_WRITE=false blocks all write tools with forbidden error even with mcp:write token.
     */
    public function test_write_tools_blocked_when_mcp_allow_write_is_false(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: false);

        $actor = $this->createMcpUser([], owner: true);
        $project = $this->createMcpProject($actor);
        $token = $this->createMcpToken($actor, ['mcp:read', 'mcp:write']);

        $cases = [
            ['name' => 'project_create_draft', 'arguments' => ['name' => 'Blocked Project']],
            ['name' => 'project_update', 'arguments' => ['project_id' => $project->id, 'name' => 'Blocked Update']],
            ['name' => 'wbs_task_upsert', 'arguments' => ['project_id' => $project->id, 'name' => 'Blocked Task']],
            ['name' => 'wbs_task_delete', 'arguments' => ['project_id' => $project->id, 'task_id' => 1]],
            ['name' => 'construction_log_create', 'arguments' => ['project_id' => $project->id, 'log_date' => '2026-12-15']],
            ['name' => 'defect_upsert', 'arguments' => ['project_id' => $project->id, 'description' => 'Blocked']],
            ['name' => 'project_risk_upsert', 'arguments' => ['project_id' => $project->id, 'title' => 'Blocked']],
            ['name' => 'monthly_plan_upsert', 'arguments' => ['project_id' => $project->id, 'month' => 12, 'year' => 2026]],
        ];

        foreach ($cases as $case) {
            $res = $this->mcpJsonRpc('tools/call', $case, $token->plainTextToken);
            $errorText = $this->assertToolError($res);
            $this->assertStringContainsString('MCP_ALLOW_WRITE', $errorText, "Expected MCP_ALLOW_WRITE denial for {$case['name']}");
        }
    }

    /**
     * 6. project_update: whitelist blocks customer_id/status, dry_run previews without persisting,
     *    live update persists and records mcp_audit.
     */
    public function test_project_update_enforces_whitelist_and_writes_audit_log(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true);

        $creator = $this->createMcpUser();
        $otherCustomer = $this->createMcpUser();
        $project = $this->createMcpProject($creator, [
            'name' => 'Original Project Name',
            'status' => 'planning',
        ]);

        $actor = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $actor, [Permissions::PROJECT_UPDATE], $creator);
        $token = $this->createMcpToken($actor, ['mcp:read', 'mcp:write']);

        // Disallowed fields customer_id and status must be rejected
        $blockedCustomer = $this->mcpJsonRpc('tools/call', [
            'name' => 'project_update',
            'arguments' => [
                'project_id' => $project->id,
                'customer_id' => $otherCustomer->id,
            ],
        ], $token->plainTextToken);
        $this->assertStringContainsString('customer_id', $this->assertToolError($blockedCustomer));

        $blockedStatus = $this->mcpJsonRpc('tools/call', [
            'name' => 'project_update',
            'arguments' => [
                'project_id' => $project->id,
                'status' => 'completed',
            ],
        ], $token->plainTextToken);
        $this->assertStringContainsString('status', $this->assertToolError($blockedStatus));

        // dry_run=true previews without writing DB
        $dryRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'project_update',
            'arguments' => [
                'project_id' => $project->id,
                'name' => 'Preview Renamed Project',
                'dry_run' => true,
            ],
        ], $token->plainTextToken);

        $dryData = $this->decodeToolJson($dryRes);
        $this->assertTrue($dryData['dry_run']);
        $this->assertSame('Preview Renamed Project', $dryData['after']['name']);
        $this->assertContains('name', $dryData['changed_fields']);
        $this->assertSame('Original Project Name', $project->fresh()->name);

        // Live update succeeds + writes mcp_audit
        $liveRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'project_update',
            'arguments' => [
                'project_id' => $project->id,
                'name' => 'Updated Project Name',
                'description' => 'Updated description via MCP',
                'dry_run' => false,
            ],
        ], $token->plainTextToken);

        $liveData = $this->decodeToolJson($liveRes);
        $this->assertFalse($liveData['dry_run']);
        $this->assertSame('updated', $liveData['status']);
        $this->assertSame('Updated Project Name', $project->fresh()->name);
        $this->assertDatabaseHas('activity_logs', [
            'log_type' => 'mcp_audit',
            'action' => 'mcp:project_update',
            'project_id' => $project->id,
            'user_id' => $actor->id,
        ]);
    }

    /**
     * 7. wbs_task_delete: dry_run reports dependencies & dependents without deleting;
     *    live soft-deletes task and records mcp_audit.
     */
    public function test_wbs_task_delete_dry_run_previews_dependencies_and_live_soft_deletes(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);

        $taskA = ProjectTask::create([
            'project_id' => $project->id,
            'name' => 'Task A',
            'status' => 'not_started',
            'order' => 1,
            'created_by' => $creator->id,
        ]);
        $taskB = ProjectTask::create([
            'project_id' => $project->id,
            'name' => 'Task B (Middle)',
            'status' => 'not_started',
            'order' => 2,
            'created_by' => $creator->id,
        ]);
        $taskC = ProjectTask::create([
            'project_id' => $project->id,
            'name' => 'Task C',
            'status' => 'not_started',
            'order' => 3,
            'created_by' => $creator->id,
        ]);

        // A -> B -> C
        ProjectTaskDependency::create([
            'task_id' => $taskB->id,
            'depends_on_task_id' => $taskA->id,
            'dependency_type' => 'finish_to_start',
        ]);
        ProjectTaskDependency::create([
            'task_id' => $taskC->id,
            'depends_on_task_id' => $taskB->id,
            'dependency_type' => 'finish_to_start',
        ]);

        $actor = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $actor, [Permissions::PROJECT_TASK_DELETE], $creator);
        $token = $this->createMcpToken($actor, ['mcp:read', 'mcp:write']);

        // dry_run=true -> reports 1 dependency & 1 dependent without deleting
        $dryRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'wbs_task_delete',
            'arguments' => [
                'project_id' => $project->id,
                'task_id' => $taskB->id,
                'dry_run' => true,
            ],
        ], $token->plainTextToken);

        $dryData = $this->decodeToolJson($dryRes);
        $this->assertTrue($dryData['dry_run']);
        $this->assertTrue($dryData['soft_delete']);
        $this->assertSame(1, $dryData['impact']['dependencies_removed_count']);
        $this->assertSame(1, $dryData['impact']['dependents_removed_count']);
        $this->assertNotNull(ProjectTask::find($taskB->id));
        $this->assertSame(2, ProjectTaskDependency::whereIn('task_id', [$taskB->id, $taskC->id])->count());

        // dry_run=false -> soft-deletes Task B and logs mcp_audit
        $liveRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'wbs_task_delete',
            'arguments' => [
                'project_id' => $project->id,
                'task_id' => $taskB->id,
                'dry_run' => false,
            ],
        ], $token->plainTextToken);

        $liveData = $this->decodeToolJson($liveRes);
        $this->assertFalse($liveData['dry_run']);
        $this->assertSame('deleted', $liveData['status']);
        $this->assertNull(ProjectTask::find($taskB->id));
        $trashedB = ProjectTask::withTrashed()->find($taskB->id);
        $this->assertNotNull($trashedB);
        $this->assertNotNull($trashedB->deleted_at);
        $this->assertDatabaseHas('activity_logs', [
            'log_type' => 'mcp_audit',
            'action' => 'mcp:wbs_task_delete',
            'project_id' => $project->id,
            'user_id' => $actor->id,
        ]);
    }

    /**
     * 8. monthly_plan_upsert: dry_run rolls back MonthlyPlan & MonthlyTask;
     *    live creates MonthlyPlan + MonthlyTask items and records mcp_audit;
     *    also verifies tools/list exposes all 19 registered MCP tools.
     */
    public function test_monthly_plan_upsert_dry_run_rolls_back_and_live_persists_plan_and_tasks(): void
    {
        $this->configureMcpFlags(enabled: true, allowWrite: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);
        $assignee = $this->createMcpUser();

        $actor = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $actor, [
            Permissions::PROJECT_TASK_CREATE,
            Permissions::PROJECT_TASK_UPDATE,
        ], $creator);
        $token = $this->createMcpToken($actor, ['mcp:read', 'mcp:write']);

        // Confirm ErpMcpServer exposes at least all 19 Phase 1-3 tools (1 system + 10 read + 8 projects write)
        $listRes = $this->mcpJsonRpc('tools/list', [], $token->plainTextToken);
        $listRes->assertStatus(200);
        $tools = $listRes->json('result.tools');
        $this->assertGreaterThanOrEqual(19, count($tools));

        // Pick a unique future year/month to avoid colliding with any pre-existing rows
        $month = 11;
        $year = 2088;

        $plansBefore = MonthlyPlan::count();
        $tasksBefore = MonthlyTask::count();

        // dry_run=true -> rolls back MonthlyPlan & MonthlyTask
        $dryRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'monthly_plan_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'month' => $month,
                'year' => $year,
                'title' => 'Dry Run Monthly Plan 11/2088',
                'tasks' => [
                    [
                        'title' => 'Inspect steel delivery',
                        'assigned_to' => $assignee->id,
                        'due_date' => '2088-11-15',
                        'priority' => 'high',
                        'status' => 'todo',
                    ],
                ],
                'dry_run' => true,
            ],
        ], $token->plainTextToken);

        $dryData = $this->decodeToolJson($dryRes);
        $this->assertTrue($dryData['dry_run']);
        $this->assertSame(1, $dryData['preview']['upserted_tasks_count']);
        $this->assertSame($plansBefore, MonthlyPlan::count());
        $this->assertSame($tasksBefore, MonthlyTask::count());

        // dry_run=false -> creates MonthlyPlan + 2 MonthlyTask items + mcp_audit
        $liveRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'monthly_plan_upsert',
            'arguments' => [
                'project_id' => $project->id,
                'month' => $month,
                'year' => $year,
                'title' => 'Live Monthly Plan 11/2088',
                'tasks' => [
                    [
                        'title' => 'Complete formwork floor 3',
                        'assigned_to' => $assignee->id,
                        'due_date' => '2088-11-10',
                        'priority' => 'high',
                        'status' => 'in_progress',
                    ],
                    [
                        'title' => 'Submit QA inspection dossier',
                        'due_date' => '2088-11-25',
                        'status' => 'todo',
                    ],
                ],
                'dry_run' => false,
            ],
        ], $token->plainTextToken);

        $liveData = $this->decodeToolJson($liveRes);
        $this->assertFalse($liveData['dry_run']);
        $this->assertSame('create', $liveData['action']);
        $this->assertSame(2, $liveData['plan']['upserted_tasks_count']);

        $planId = (int) $liveData['plan']['id'];
        $this->assertDatabaseHas('monthly_plans', [
            'id' => $planId,
            'month' => $month,
            'year' => $year,
            'title' => 'Live Monthly Plan 11/2088',
        ]);
        $this->assertSame(2, MonthlyTask::where('monthly_plan_id', $planId)->count());
        $this->assertDatabaseHas('activity_logs', [
            'log_type' => 'mcp_audit',
            'action' => 'mcp:monthly_plan_upsert',
            'project_id' => $project->id,
            'user_id' => $actor->id,
        ]);
    }
}
