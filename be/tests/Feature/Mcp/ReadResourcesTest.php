<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Constants\Permissions;
use App\Mcp\Support\McpAuditLogger;
use App\Mcp\Support\McpContext;
use App\Models\Attachment;
use App\Models\ConstructionLog;
use App\Models\Payroll;
use App\Models\Project;
use App\Models\ProjectPhase;
use App\Models\ProjectTask;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

class ReadResourcesTest extends McpTestCase
{
    /**
     * Helper to decode JSON payload from an MCP resources/read response.
     *
     * @return array<string, mixed>
     */
    private function decodeResourceJson(TestResponse $response): array
    {
        $response->assertStatus(200);
        $json = $response->json();
        $this->assertArrayNotHasKey('error', $json, 'Unexpected JSON-RPC error: '.json_encode($json));
        $text = $json['result']['contents'][0]['text'] ?? '';
        $this->assertIsString($text);
        $this->assertNotSame('', $text);

        return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Helper to decode JSON payload from an MCP tools/call response.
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
     * Helper to assert that a resources/read call returned an MCP/JSON-RPC error (e.g., RBAC denied).
     */
    private function assertResourceDenied(TestResponse $response): void
    {
        $response->assertStatus(200);
        $json = $response->json();

        $hasJsonRpcError = isset($json['error']);
        $hasResultError = ($json['result']['isError'] ?? false) === true;

        $this->assertTrue(
            $hasJsonRpcError || $hasResultError,
            'Expected MCP resource call to be denied with an error, got: '.json_encode($json)
        );
    }

    /**
     * 1. User A sees only assigned project; User B unassigned gets empty/error on bedcrm://projects/{id}/wbs.
     */
    public function test_projects_resource_filters_by_project_rbac(): void
    {
        $this->configureMcpFlags(enabled: true);

        $creator = $this->createMcpUser();
        $projectA = $this->createMcpProject($creator, ['name' => 'Alpha Tower']);
        $projectB = $this->createMcpProject($creator, ['name' => 'Beta Bridge']);

        $phase = ProjectPhase::create([
            'project_id' => $projectA->id,
            'name' => 'Foundation Phase',
            'order' => 1,
            'status' => 'in_progress',
            'created_by' => $creator->id,
        ]);

        ProjectTask::create([
            'project_id' => $projectA->id,
            'phase_id' => $phase->id,
            'name' => 'Excavation Works',
            'status' => 'in_progress',
            'order' => 1,
            'created_by' => $creator->id,
        ]);

        // User A is assigned ONLY to Project A with project.view and project.task.view
        $userA = $this->createMcpUser();
        $this->assignProjectPersonnel(
            $projectA,
            $userA,
            [Permissions::PROJECT_VIEW, Permissions::PROJECT_TASK_VIEW],
            $creator
        );
        $tokenA = $this->createMcpToken($userA, ['mcp:read']);

        // User B is NOT assigned to any project
        $userB = $this->createMcpUser();
        $tokenB = $this->createMcpToken($userB, ['mcp:read']);

        // User A reads bedcrm://projects -> sees Project A, NOT Project B
        $projectsResA = $this->mcpJsonRpc('resources/read', [
            'uri' => 'bedcrm://projects',
        ], $tokenA->plainTextToken);

        $projectsDataA = $this->decodeResourceJson($projectsResA);
        $returnedIdsA = array_column($projectsDataA['projects'], 'id');

        $this->assertContains($projectA->id, $returnedIdsA);
        $this->assertNotContains($projectB->id, $returnedIdsA);

        // User B reads bedcrm://projects -> sees neither Project A nor Project B
        $projectsResB = $this->mcpJsonRpc('resources/read', [
            'uri' => 'bedcrm://projects',
        ], $tokenB->plainTextToken);

        $projectsDataB = $this->decodeResourceJson($projectsResB);
        $returnedIdsB = array_column($projectsDataB['projects'], 'id');

        $this->assertNotContains($projectA->id, $returnedIdsB);
        $this->assertNotContains($projectB->id, $returnedIdsB);

        // User A reads bedcrm://projects/{projectA.id}/wbs -> PASS with phases & tasks
        $wbsResA = $this->mcpJsonRpc('resources/read', [
            'uri' => "bedcrm://projects/{$projectA->id}/wbs",
        ], $tokenA->plainTextToken);

        $wbsDataA = $this->decodeResourceJson($wbsResA);
        $this->assertSame($projectA->id, $wbsDataA['project']['id']);
        $this->assertGreaterThanOrEqual(1, $wbsDataA['summary']['phases_count']);
        $this->assertGreaterThanOrEqual(1, $wbsDataA['summary']['tasks_count']);

        // User B reads bedcrm://projects/{projectA.id}/wbs -> DENIED
        $wbsResB = $this->mcpJsonRpc('resources/read', [
            'uri' => "bedcrm://projects/{$projectA->id}/wbs",
        ], $tokenB->plainTextToken);

        $this->assertResourceDenied($wbsResB);
    }

    /**
     * 2. bedcrm://settings/public exposes allowlisted app_name and NEVER exposes API keys or SMTP password.
     */
    public function test_public_settings_resource_never_exposes_api_keys_or_smtp_password(): void
    {
        $this->configureMcpFlags(enabled: true);

        Setting::updateOrCreate(
            ['key' => 'app_name'],
            ['value' => 'BED CRM Production', 'type' => 'string', 'description' => 'Public App Name']
        );
        Setting::updateOrCreate(
            ['key' => 'gemini_api_key'],
            ['value' => 'AIza-SUPER-SECRET-GEMINI-KEY', 'type' => 'string', 'description' => 'Secret Gemini']
        );
        Setting::updateOrCreate(
            ['key' => 'openai_api_key'],
            ['value' => 'sk-SUPER-SECRET-OPENAI-KEY', 'type' => 'string', 'description' => 'Secret OpenAI']
        );
        Setting::updateOrCreate(
            ['key' => 'smtp_password'],
            ['value' => 'SUPER-SECRET-SMTP-PASS', 'type' => 'string', 'description' => 'Secret SMTP']
        );

        $user = $this->createMcpUser();
        $this->grantGlobalPermissions($user, [Permissions::SETTINGS_VIEW]);
        $token = $this->createMcpToken($user, ['mcp:read']);

        $response = $this->mcpJsonRpc('resources/read', [
            'uri' => 'bedcrm://settings/public',
        ], $token->plainTextToken);

        $data = $this->decodeResourceJson($response);
        $rawBody = $response->getContent();

        $keys = array_column($data['settings'], 'key');
        $this->assertContains('app_name', $keys);
        $this->assertNotContains('gemini_api_key', $keys);
        $this->assertNotContains('openai_api_key', $keys);
        $this->assertNotContains('smtp_password', $keys);

        $this->assertStringContainsString('BED CRM Production', (string) $rawBody);
        $this->assertStringNotContainsString('AIza-SUPER-SECRET-GEMINI-KEY', (string) $rawBody);
        $this->assertStringNotContainsString('sk-SUPER-SECRET-OPENAI-KEY', (string) $rawBody);
        $this->assertStringNotContainsString('SUPER-SECRET-SMTP-PASS', (string) $rawBody);
    }

    /**
     * 3. bedcrm://hr/directory strips User PII (fcm_token, kyc_documents, provider_id) and gates Payroll by hr.salary.view.
     */
    public function test_hr_directory_redacts_user_pii_and_gates_payroll(): void
    {
        $this->configureMcpFlags(enabled: true);

        $employee = $this->createMcpUser([
            'name' => 'Nguyen Van PII',
            'fcm_token' => 'ExponentPushToken[pii-secret-device-token]',
            'provider_id' => 'google-oauth-secret-987654',
        ]);

        Payroll::create([
            'uuid' => (string) Str::uuid(),
            'payroll_number' => 'PR-MCP-'.Str::upper(Str::random(6)),
            'user_id' => $employee->id,
            'period_type' => 'monthly',
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'base_salary' => 20000000,
            'gross_salary' => 22000000,
            'net_salary' => 19500000,
            'status' => 'calculated',
        ]);

        // Actor 1: has hr.employee.view ONLY (no hr.salary.view)
        $hrViewer = $this->createMcpUser();
        $this->grantGlobalPermissions($hrViewer, [Permissions::HR_EMPLOYEE_VIEW]);
        $hrToken = $this->createMcpToken($hrViewer, ['mcp:read']);

        $resNoSalary = $this->mcpJsonRpc('resources/read', [
            'uri' => 'bedcrm://hr/directory',
        ], $hrToken->plainTextToken);

        $dataNoSalary = $this->decodeResourceJson($resNoSalary);
        $rawNoSalary = (string) $resNoSalary->getContent();

        $this->assertFalse($dataNoSalary['summary']['payroll_access_granted']);
        $this->assertNull($dataNoSalary['payroll_summary']);

        // Find the seeded employee in the directory and assert PII fields are 100% stripped
        $matched = collect($dataNoSalary['employees'])->firstWhere('id', $employee->id);
        $this->assertNotNull($matched);
        $this->assertArrayNotHasKey('password', $matched);
        $this->assertArrayNotHasKey('remember_token', $matched);
        $this->assertArrayNotHasKey('fcm_token', $matched);
        $this->assertArrayNotHasKey('kyc_documents', $matched);
        $this->assertArrayNotHasKey('provider_id', $matched);

        $this->assertStringNotContainsString('ExponentPushToken[pii-secret-device-token]', $rawNoSalary);
        $this->assertStringNotContainsString('google-oauth-secret-987654', $rawNoSalary);

        // Actor 2: has hr.employee.view AND hr.salary.view
        $salaryViewer = $this->createMcpUser();
        $this->grantGlobalPermissions($salaryViewer, [
            Permissions::HR_EMPLOYEE_VIEW,
            Permissions::HR_SALARY_VIEW,
        ]);
        $salaryToken = $this->createMcpToken($salaryViewer, ['mcp:read']);

        $resWithSalary = $this->mcpJsonRpc('resources/read', [
            'uri' => 'bedcrm://hr/directory',
        ], $salaryToken->plainTextToken);

        $dataWithSalary = $this->decodeResourceJson($resWithSalary);

        $this->assertTrue($dataWithSalary['summary']['payroll_access_granted']);
        $this->assertIsArray($dataWithSalary['payroll_summary']);
        $this->assertGreaterThanOrEqual(1, $dataWithSalary['payroll_summary']['total_records']);
        $this->assertGreaterThanOrEqual(22000000, $dataWithSalary['payroll_summary']['total_gross_salary']);
        $this->assertNotEmpty($dataWithSalary['payroll_summary']['recent_payrolls']);
    }

    /**
     * 4. supplier_contract_inspect and warehouse_inventory_inspect perform ZERO DB writes (INSERT/UPDATE/DELETE).
     */
    public function test_supplier_inspect_performs_zero_db_writes(): void
    {
        $this->configureMcpFlags(enabled: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);

        $supplier = Supplier::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Hoa Phat Steel ReadOnly Test',
            'code' => 'SUP-'.Str::upper(Str::random(6)),
            'category' => 'materials',
            'status' => 'active',
            'total_debt' => 50000000,
            'total_paid' => 20000000,
        ]);

        SupplierContract::create([
            'uuid' => (string) Str::uuid(),
            'supplier_id' => $supplier->id,
            'project_id' => $project->id,
            'contract_number' => 'SC-'.Str::upper(Str::random(6)),
            'contract_name' => 'Steel Supply Contract',
            'contract_date' => now()->toDateString(),
            'start_date' => now()->toDateString(),
            'contract_value' => 50000000,
            'advance_payment' => 10000000,
            'status' => 'active',
            'created_by' => $creator->id,
        ]);

        $actor = $this->createMcpUser();
        $this->grantGlobalPermissions($actor, [
            Permissions::SUPPLIER_VIEW,
            Permissions::MATERIAL_VIEW,
        ]);
        $this->assignProjectPersonnel($project, $actor, [
            Permissions::SUPPLIER_VIEW,
            Permissions::MATERIAL_VIEW,
        ], $creator);

        $token = $this->createMcpToken($actor, ['mcp:read']);

        // --- A. supplier_contract_inspect ---
        DB::enableQueryLog();
        DB::flushQueryLog();

        $supplierResponse = $this->mcpJsonRpc('tools/call', [
            'name' => 'supplier_contract_inspect',
            'arguments' => [
                'project_id' => $project->id,
                'per_page' => 20,
                'page' => 1,
            ],
        ], $token->plainTextToken);

        $supplierQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $supplierPayload = $this->decodeToolJson($supplierResponse);
        $this->assertGreaterThanOrEqual(1, $supplierPayload['meta']['total']);
        $this->assertSame($supplier->id, $supplierPayload['data'][0]['id']);

        $supplierWriteQueries = $this->extractDomainWriteQueries($supplierQueries);
        $this->assertSame(
            [],
            $supplierWriteQueries,
            'Expected ZERO DB write queries during supplier_contract_inspect, found: '.json_encode($supplierWriteQueries)
        );

        // --- B. warehouse_inventory_inspect (even with empty inventory — must NOT trigger syncAllInventory writes!) ---
        DB::enableQueryLog();
        DB::flushQueryLog();

        $warehouseResponse = $this->mcpJsonRpc('tools/call', [
            'name' => 'warehouse_inventory_inspect',
            'arguments' => [
                'project_id' => $project->id,
                'include_quotas' => true,
                'include_warnings' => true,
            ],
        ], $token->plainTextToken);

        $warehouseQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $warehousePayload = $this->decodeToolJson($warehouseResponse);
        $this->assertSame($project->id, $warehousePayload['project']['id']);
        $this->assertArrayHasKey('inventory', $warehousePayload);
        $this->assertArrayHasKey('quotas', $warehousePayload);
        $this->assertArrayHasKey('warnings', $warehousePayload);

        $warehouseWriteQueries = $this->extractDomainWriteQueries($warehouseQueries);
        $this->assertSame(
            [],
            $warehouseWriteQueries,
            'Expected ZERO DB write queries during warehouse_inventory_inspect, found: '.json_encode($warehouseWriteQueries)
        );
    }

    /**
     * 5. bedcrm://attachments/{id} returns metadata + url + glide_url only (zero binary/base64) and enforces RBAC.
     */
    public function test_attachment_resource_returns_metadata_and_url_only(): void
    {
        $this->configureMcpFlags(enabled: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);

        $attachment = Attachment::create([
            'original_name' => 'site-blueprint.png',
            'type' => 'image',
            'file_name' => 'site-blueprint-123.png',
            'file_path' => 'attachments/site-blueprint-123.png',
            'file_url' => null,
            'file_size' => 245760,
            'mime_type' => 'image/png',
            'attachable_type' => Project::class,
            'attachable_id' => $project->id,
            'uploaded_by' => $creator->id,
        ]);

        // Authorized user assigned to project with project.view
        $allowedUser = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $allowedUser, [Permissions::PROJECT_VIEW], $creator);
        $allowedToken = $this->createMcpToken($allowedUser, ['mcp:read']);

        $resAllowed = $this->mcpJsonRpc('resources/read', [
            'uri' => "bedcrm://attachments/{$attachment->id}",
        ], $allowedToken->plainTextToken);

        $data = $this->decodeResourceJson($resAllowed);
        $rawBody = (string) $resAllowed->getContent();

        $this->assertSame($attachment->id, $data['id']);
        $this->assertSame('site-blueprint.png', $data['original_name']);
        $this->assertSame('image/png', $data['mime_type']);
        $this->assertSame(245760, $data['file_size']);
        $this->assertNotEmpty($data['url']);
        $this->assertStringContainsString('/img/attachments/site-blueprint-123.png', (string) $data['glide_url']);
        $this->assertArrayNotHasKey('blob', $data);
        $this->assertArrayNotHasKey('base64', $data);
        $this->assertArrayNotHasKey('content', $data);
        $this->assertStringNotContainsString('data:image/', $rawBody);

        // Unauthorized user (not assigned to project, no global view permission) -> DENIED
        $deniedUser = $this->createMcpUser();
        $deniedToken = $this->createMcpToken($deniedUser, ['mcp:read']);

        $resDenied = $this->mcpJsonRpc('resources/read', [
            'uri' => "bedcrm://attachments/{$attachment->id}",
        ], $deniedToken->plainTextToken);

        $this->assertResourceDenied($resDenied);
    }

    /**
     * 6. All 4 MCP Prompts render valid messages with arguments.
     */
    public function test_all_four_prompts_render_valid_messages(): void
    {
        $this->configureMcpFlags(enabled: true);

        $user = $this->createMcpUser();
        $token = $this->createMcpToken($user, ['mcp:read']);

        $cases = [
            [
                'name' => 'project_financial_health_review',
                'arguments' => ['project_id' => '42'],
                'expect_contains' => 'bedcrm://projects/42/finance',
            ],
            [
                'name' => 'draft_material_bill_from_quota',
                'arguments' => ['project_id' => '42'],
                'expect_contains' => 'bedcrm://projects/42/procurement',
            ],
            [
                'name' => 'triage_pending_approvals',
                'arguments' => ['project_id' => '42'],
                'expect_contains' => 'bedcrm://approvals/pending',
            ],
            [
                'name' => 'monthly_site_progress_digest',
                'arguments' => ['project_id' => '42', 'month' => '2026-12'],
                'expect_contains' => '2026-12',
            ],
        ];

        foreach ($cases as $case) {
            $response = $this->mcpJsonRpc('prompts/get', [
                'name' => $case['name'],
                'arguments' => $case['arguments'],
            ], $token->plainTextToken);

            $response->assertStatus(200);
            $json = $response->json();

            $this->assertArrayNotHasKey('error', $json, "Prompt {$case['name']} returned error: ".json_encode($json));
            $messages = $json['result']['messages'] ?? [];
            $this->assertCount(2, $messages, "Prompt {$case['name']} should return 2 messages.");

            $combinedText = '';
            foreach ($messages as $message) {
                $this->assertContains($message['role'], ['assistant', 'user']);
                $this->assertSame('text', $message['content']['type']);
                $this->assertNotEmpty($message['content']['text']);
                $combinedText .= "\n".$message['content']['text'];
            }

            $this->assertStringContainsString($case['expect_contains'], $combinedText);
        }
    }

    /**
     * 7a. JSON-RPC listing endpoints return all 11 tools, 9 resources (4 static + 5 templates), and 4 prompts.
     */
    public function test_json_rpc_lists_all_tools_resources_templates_and_prompts(): void
    {
        $this->configureMcpFlags(enabled: true);

        $user = $this->createMcpUser();
        $token = $this->createMcpToken($user, ['mcp:read']);

        // tools/list -> includes all 11 Phase 1+2 tools (plus any later-phase write tools)
        $toolsRes = $this->mcpJsonRpc('tools/list', [], $token->plainTextToken);
        $toolsRes->assertStatus(200);
        $tools = $toolsRes->json('result.tools');
        $this->assertGreaterThanOrEqual(11, count($tools));

        $toolNames = array_column($tools, 'name');
        foreach ([
            'mcp_whoami',
            'projects_list',
            'projects_get',
            'finance_summary_get',
            'warehouse_inventory_inspect',
            'supplier_contract_inspect',
            'equipment_inspect',
            'approval_queue_list',
            'hr_attendance_inspect',
            'hr_kpi_inspect',
            'activity_log_query',
        ] as $expectedTool) {
            $this->assertContains($expectedTool, $toolNames);
        }

        // resources/list -> 4 static resources
        $resourcesRes = $this->mcpJsonRpc('resources/list', [], $token->plainTextToken);
        $resourcesRes->assertStatus(200);
        $staticResources = $resourcesRes->json('result.resources');
        $this->assertCount(4, $staticResources);

        $staticUris = array_column($staticResources, 'uri');
        foreach ([
            'bedcrm://projects',
            'bedcrm://approvals/pending',
            'bedcrm://hr/directory',
            'bedcrm://settings/public',
        ] as $expectedUri) {
            $this->assertContains($expectedUri, $staticUris);
        }

        // resources/templates/list -> 5 resource templates (4 + 5 = 9 total)
        $templatesRes = $this->mcpJsonRpc('resources/templates/list', [], $token->plainTextToken);
        $templatesRes->assertStatus(200);
        $templates = $templatesRes->json('result.resourceTemplates');
        $this->assertCount(5, $templates);

        $templateUris = array_column($templates, 'uriTemplate');
        foreach ([
            'bedcrm://projects/{id}/wbs',
            'bedcrm://projects/{id}/logs',
            'bedcrm://projects/{id}/finance',
            'bedcrm://projects/{id}/procurement',
            'bedcrm://attachments/{id}',
        ] as $expectedTemplate) {
            $this->assertContains($expectedTemplate, $templateUris);
        }

        // prompts/list -> 4 prompts
        $promptsRes = $this->mcpJsonRpc('prompts/list', [], $token->plainTextToken);
        $promptsRes->assertStatus(200);
        $prompts = $promptsRes->json('result.prompts');
        $this->assertCount(4, $prompts);

        $promptNames = array_column($prompts, 'name');
        foreach ([
            'project_financial_health_review',
            'draft_material_bill_from_quota',
            'triage_pending_approvals',
            'monthly_site_progress_digest',
        ] as $expectedPrompt) {
            $this->assertContains($expectedPrompt, $promptNames);
        }
    }

    /**
     * 7b. Read tools pagination (per_page/page) and activity_log_query with log_type=mcp_audit.
     */
    public function test_read_tools_pagination_and_activity_log_mcp_audit_filter(): void
    {
        $this->configureMcpFlags(enabled: true);

        $actor = $this->createMcpUser();
        $this->grantGlobalPermissions($actor, [
            Permissions::PROJECT_VIEW,
            Permissions::SETTINGS_VIEW,
        ]);

        $prefix = 'PAG-'.Str::upper(Str::random(5));
        $p1 = $this->createMcpProject($actor, ['name' => "{$prefix} Project 1"]);
        $this->createMcpProject($actor, ['name' => "{$prefix} Project 2"]);
        $this->createMcpProject($actor, ['name' => "{$prefix} Project 3"]);

        $token = $this->createMcpToken($actor, ['mcp:read']);

        // Paginate projects_list with per_page=2, page=1 and page=2
        $page1Res = $this->mcpJsonRpc('tools/call', [
            'name' => 'projects_list',
            'arguments' => [
                'search' => $prefix,
                'per_page' => 2,
                'page' => 1,
            ],
        ], $token->plainTextToken);

        $page1 = $this->decodeToolJson($page1Res);
        $this->assertCount(2, $page1['data']);
        $this->assertSame(1, $page1['meta']['current_page']);
        $this->assertSame(2, $page1['meta']['per_page']);
        $this->assertSame(3, $page1['meta']['total']);
        $this->assertSame(2, $page1['meta']['last_page']);

        $page2Res = $this->mcpJsonRpc('tools/call', [
            'name' => 'projects_list',
            'arguments' => [
                'search' => $prefix,
                'per_page' => 2,
                'page' => 2,
            ],
        ], $token->plainTextToken);

        $page2 = $this->decodeToolJson($page2Res);
        $this->assertCount(1, $page2['data']);
        $this->assertSame(2, $page2['meta']['current_page']);

        // Record an mcp_audit log and query it via activity_log_query with log_type=mcp_audit
        $ctx = new McpContext(
            user: $actor,
            transport: 'http',
            tokenId: (int) $token->accessToken->id,
            abilities: ['mcp:read'],
        );

        $auditLog = McpAuditLogger::record(
            ctx: $ctx,
            toolName: 'phase2_probe',
            subject: $p1,
            arguments: ['project_id' => $p1->id],
            description: "Audit probe {$prefix}",
            projectId: $p1->id,
        );

        $logRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'activity_log_query',
            'arguments' => [
                'log_type' => 'mcp_audit',
                'project_id' => $p1->id,
                'per_page' => 10,
                'page' => 1,
            ],
        ], $token->plainTextToken);

        $logData = $this->decodeToolJson($logRes);
        $this->assertGreaterThanOrEqual(1, $logData['meta']['total']);
        $logIds = array_column($logData['data'], 'id');
        $this->assertContains($auditLog->id, $logIds);
        $this->assertSame('mcp_audit', $logData['data'][0]['log_type']);
    }

    /**
     * 7c. Remaining resources (logs, finance, procurement, approvals/pending) return valid JSON and enforce RBAC.
     */
    public function test_remaining_resources_logs_finance_procurement_and_pending_approvals(): void
    {
        $this->configureMcpFlags(enabled: true);

        $creator = $this->createMcpUser();
        $project = $this->createMcpProject($creator);

        ConstructionLog::create([
            'project_id' => $project->id,
            'log_date' => now()->toDateString(),
            'weather' => 'sunny',
            'personnel_count' => 15,
            'completion_percentage' => 25,
            'notes' => 'Poured concrete slab level 1',
            'created_by' => $creator->id,
        ]);

        // Authorized user with project-scoped permissions
        $member = $this->createMcpUser();
        $this->assignProjectPersonnel($project, $member, [
            Permissions::PROJECT_VIEW,
            Permissions::FINANCE_VIEW,
            Permissions::MATERIAL_VIEW,
        ], $creator);
        $memberToken = $this->createMcpToken($member, ['mcp:read']);

        // bedcrm://projects/{id}/logs
        $logsData = $this->decodeResourceJson($this->mcpJsonRpc('resources/read', [
            'uri' => "bedcrm://projects/{$project->id}/logs",
        ], $memberToken->plainTextToken));
        $this->assertSame($project->id, $logsData['project']['id']);
        $this->assertGreaterThanOrEqual(1, $logsData['metadata']['totals']['construction_logs']);

        // bedcrm://projects/{id}/finance
        $financeData = $this->decodeResourceJson($this->mcpJsonRpc('resources/read', [
            'uri' => "bedcrm://projects/{$project->id}/finance",
        ], $memberToken->plainTextToken));
        $this->assertSame($project->id, $financeData['project']['id']);
        $this->assertArrayHasKey('calculation_summary', $financeData);
        $this->assertArrayHasKey('profit_loss', $financeData);
        $this->assertArrayHasKey('cash_flow', $financeData);

        // bedcrm://projects/{id}/procurement
        $procurementData = $this->decodeResourceJson($this->mcpJsonRpc('resources/read', [
            'uri' => "bedcrm://projects/{$project->id}/procurement",
        ], $memberToken->plainTextToken));
        $this->assertSame($project->id, $procurementData['project']['id']);
        $this->assertArrayHasKey('quotas', $procurementData);
        $this->assertArrayHasKey('inventory', $procurementData);
        $this->assertArrayHasKey('suppliers', $procurementData);

        // bedcrm://approvals/pending
        $approvalsData = $this->decodeResourceJson($this->mcpJsonRpc('resources/read', [
            'uri' => 'bedcrm://approvals/pending',
        ], $memberToken->plainTextToken));
        $this->assertArrayHasKey('summary', $approvalsData);
        $this->assertArrayHasKey('approvals', $approvalsData);
        $this->assertArrayHasKey('acceptances', $approvalsData);
        $this->assertArrayHasKey('change_requests', $approvalsData);

        // Unassigned user is denied on project-scoped resources
        $outsider = $this->createMcpUser();
        $outsiderToken = $this->createMcpToken($outsider, ['mcp:read']);

        $this->assertResourceDenied($this->mcpJsonRpc('resources/read', [
            'uri' => "bedcrm://projects/{$project->id}/logs",
        ], $outsiderToken->plainTextToken));
        $this->assertResourceDenied($this->mcpJsonRpc('resources/read', [
            'uri' => "bedcrm://projects/{$project->id}/finance",
        ], $outsiderToken->plainTextToken));
        $this->assertResourceDenied($this->mcpJsonRpc('resources/read', [
            'uri' => "bedcrm://projects/{$project->id}/procurement",
        ], $outsiderToken->plainTextToken));
    }

    /**
     * Extract any INSERT / UPDATE / DELETE SQL statements from the query log,
     * excluding Sanctum's automatic personal_access_tokens.last_used_at touch during HTTP auth.
     *
     * @param  array<int, array<string, mixed>>  $queries
     * @return array<int, string>
     */
    private function extractDomainWriteQueries(array $queries): array
    {
        $writes = [];

        foreach ($queries as $entry) {
            $sql = trim((string) ($entry['query'] ?? ''));
            if (! preg_match('/^(insert|update|delete|replace)\b/i', $sql)) {
                continue;
            }

            // Sanctum updates personal_access_tokens.last_used_at on Bearer authentication
            if (preg_match('/^update\s+[`"]?personal_access_tokens[`"]?\s+set\s+[`"]?last_used_at[`"]?/i', $sql)) {
                continue;
            }

            $writes[] = $sql;
        }

        return $writes;
    }
}
