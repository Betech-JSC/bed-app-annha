<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Constants\Permissions;
use App\Models\AdditionalCost;
use App\Models\Approval;
use App\Models\Contract;
use App\Models\Cost;
use App\Models\CostGroup;
use App\Models\Defect;
use App\Models\Project;
use App\Models\ProjectPayment;
use App\Models\ProjectRisk;
use App\Models\User;
use App\Services\AggregateProjectReportService;
use App\Services\FinancialCalculationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AggregateOverviewToolsTest extends McpTestCase
{
    /**
     * Seed a full set of financial and operational records for a project.
     *
     * @return array{
     *     project: Project,
     *     contract_value: float,
     *     additional_amount: float,
     *     paid_amount: float,
     *     cost_amount: float
     * }
     */
    private function seedRichProject(User $creator, CostGroup $costGroup, int $index): array
    {
        $statuses = ['in_progress', 'planning', 'completed'];
        $status = $statuses[$index % count($statuses)];

        $project = $this->createMcpProject($creator, [
            'name' => "Dự án Tổng Hợp {$index}",
            'code' => sprintf('AGG-%02d-%s', $index, Str::upper(Str::random(4))),
            'status' => $status,
        ]);

        $contractValue = 1_000_000_000.0 + ($index * 150_000_000.0);
        $additionalAmount = 50_000_000.0 + ($index * 10_000_000.0);
        $paidAmount = 400_000_000.0 + ($index * 50_000_000.0);
        $costAmount = 300_000_000.0 + ($index * 40_000_000.0);

        $contract = Contract::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'contract_value' => $contractValue,
            'signed_date' => now()->subDays(30)->toDateString(),
            'status' => 'approved',
            'approved_by' => $creator->id,
            'approved_at' => now()->subDays(29),
        ]);

        AdditionalCost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'amount' => $additionalAmount,
            'description' => "Phát sinh hợp đồng #{$index}",
            'status' => 'approved',
            'proposed_by' => $creator->id,
            'approved_by' => $creator->id,
            'approved_at' => now()->subDays(10),
        ]);

        ProjectPayment::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'contract_id' => $contract->id,
            'payment_number' => 1,
            'amount' => $paidAmount,
            'due_date' => now()->subDays(15)->toDateString(),
            'paid_date' => now()->subDays(12)->toDateString(),
            'status' => 'paid',
            'confirmed_by' => $creator->id,
            'confirmed_at' => now()->subDays(12),
        ]);

        $cost = Cost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'cost_group_id' => $costGroup->id,
            'name' => "Chi phí vật tư dự án {$index}",
            'amount' => $costAmount,
            'cost_date' => now()->subDays(5)->toDateString(),
            'status' => 'approved',
            'created_by' => $creator->id,
        ]);

        // Unapproved cost should be excluded from approved total_costs
        Cost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'cost_group_id' => $costGroup->id,
            'name' => "Chi phí nháp dự án {$index}",
            'amount' => 99_000_000.0,
            'cost_date' => now()->subDays(2)->toDateString(),
            'status' => 'draft',
            'created_by' => $creator->id,
        ]);

        Defect::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'description' => "Lỗi thi công mở #{$index}",
            'severity' => 'medium',
            'status' => 'open',
            'reported_by' => $creator->id,
            'reported_at' => now()->subDays(3),
        ]);

        ProjectRisk::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'title' => "Rủi ro tiến độ #{$index}",
            'description' => 'Nguy cơ chậm vật tư',
            'category' => 'schedule',
            'probability' => 'medium',
            'impact' => 'high',
            'status' => 'identified',
            'owner_id' => $creator->id,
            'identified_by' => $creator->id,
            'identified_date' => now()->subDays(4)->toDateString(),
        ]);

        Approval::create([
            'approvable_type' => Cost::class,
            'approvable_id' => $cost->id,
            'project_id' => $project->id,
            'user_id' => $creator->id,
            'status' => 'pending',
            'current_level' => 1,
            'summary' => "Chờ duyệt chi phí #{$index}",
        ]);

        return [
            'project' => $project,
            'contract_value' => $contractValue,
            'additional_amount' => $additionalAmount,
            'paid_amount' => $paidAmount,
            'cost_amount' => $costAmount,
        ];
    }

    public function test_aggregate_tools_execute_in_o1_sql_queries_and_match_financial_calculation_service(): void
    {
        $this->configureMcpFlags(enabled: true);

        $owner = $this->createMcpUser([], owner: true);
        $costGroup = CostGroup::create([
            'name' => 'Vật tư tổng hợp '.Str::upper(Str::random(4)),
            'code' => 'AGG-CG-'.Str::upper(Str::random(4)),
            'is_active' => true,
        ]);

        // Seed 12 projects (>= 10 required) with full financial + operational data
        $seeded = [];
        for ($i = 1; $i <= 12; $i++) {
            $seeded[] = $this->seedRichProject($owner, $costGroup, $i);
        }

        // Seed company-level overhead cost (project_id = null)
        Cost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => null,
            'cost_group_id' => $costGroup->id,
            'name' => 'Chi phí vận hành văn phòng công ty',
            'amount' => 125_000_000.0,
            'cost_date' => now()->subDays(3)->toDateString(),
            'status' => 'approved',
            'created_by' => $owner->id,
        ]);

        /** @var AggregateProjectReportService $reportService */
        $reportService = app(AggregateProjectReportService::class);
        /** @var FinancialCalculationService $finCalc */
        $finCalc = app(FinancialCalculationService::class);

        // 1) Measure SQL query count for buildCompanyOverview with >= 12 projects
        $overviewQueryCount = 0;
        DB::listen(function () use (&$overviewQueryCount): void {
            $overviewQueryCount++;
        });
        // Reset counter immediately before the service call
        $overviewQueryCount = 0;
        $overview = $reportService->buildCompanyOverview($owner, ['limit' => 50]);
        $overviewQueriesExecuted = $overviewQueryCount;

        $this->assertLessThanOrEqual(
            12,
            $overviewQueriesExecuted,
            "Expected company_overview_report to run in <= 12 SQL queries (O(1)), got {$overviewQueriesExecuted}."
        );

        // 2) Measure SQL query count for buildFinanceAllProjectsSummary with >= 12 projects
        $financeQueryCount = 0;
        DB::enableQueryLog();
        DB::flushQueryLog();
        $financeSummary = $reportService->buildFinanceAllProjectsSummary($owner, [
            'sort_by' => 'revenue_desc',
            'include_company_costs' => true,
            'limit' => 50,
        ]);
        $financeQueriesExecuted = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(
            12,
            $financeQueriesExecuted,
            "Expected finance_all_projects_summary to run in <= 12 SQL queries (O(1)), got {$financeQueriesExecuted}."
        );

        // 3) Verify financial accuracy against FinancialCalculationService for every seeded project
        $overviewById = collect($overview['projects'])->keyBy('id');
        $summaryById = collect($financeSummary['projects'])->keyBy('id');

        $this->assertGreaterThanOrEqual(12, $overview['portfolio']['total_projects']);
        $this->assertGreaterThanOrEqual(12, $overview['portfolio']['open_defects_count']);
        $this->assertGreaterThanOrEqual(12, $overview['portfolio']['active_risks_count']);
        $this->assertGreaterThanOrEqual(12, $overview['portfolio']['pending_approvals_count']);

        foreach ($seeded as $item) {
            /** @var Project $project */
            $project = $item['project'];
            $expectedRevenue = $finCalc->calculateRevenue($project);
            $expectedCosts = $finCalc->calculateTotalCosts($project);
            $expectedProfit = round($expectedRevenue['total_revenue'] - $expectedCosts['total_costs'], 2);
            $expectedReceivable = round($expectedRevenue['total_revenue'] - $expectedRevenue['paid_payments'], 2);

            $ovRow = $overviewById->get($project->id);
            $this->assertNotNull($ovRow, "Seeded project #{$project->id} missing from company_overview_report");
            $this->assertFalse($ovRow['finance_redacted']);
            $this->assertSame(round($expectedRevenue['total_revenue'], 2), $ovRow['finance']['total_revenue']);
            $this->assertSame(round($expectedCosts['total_costs'], 2), $ovRow['finance']['total_costs']);
            $this->assertSame($expectedProfit, $ovRow['finance']['profit']);
            $this->assertSame($expectedReceivable, $ovRow['finance']['receivable']);
            $this->assertSame(1, $ovRow['open_defects']);
            $this->assertSame(1, $ovRow['active_risks']);
            $this->assertSame(1, $ovRow['pending_approvals']);

            $finRow = $summaryById->get($project->id);
            $this->assertNotNull($finRow, "Seeded project #{$project->id} missing from finance_all_projects_summary");
            $this->assertFalse($finRow['finance_redacted']);
            $this->assertSame(round($expectedRevenue['total_revenue'], 2), $finRow['total_revenue']);
            $this->assertSame(round($expectedCosts['total_costs'], 2), $finRow['total_costs']);
            $this->assertSame($expectedProfit, $finRow['profit']);
            $this->assertSame($expectedReceivable, $finRow['receivable']);
        }

        // Verify company overhead costs included for global admin
        $this->assertTrue($financeSummary['company_overhead_costs']['included']);
        $this->assertFalse($financeSummary['company_overhead_costs']['redacted']);
        $this->assertGreaterThanOrEqual(125_000_000.0, $financeSummary['company_overhead_costs']['total_amount']);

        // 4) Verify both MCP tools respond properly via JSON-RPC /mcp
        $token = $this->createMcpToken($owner, ['mcp:read']);

        $ovRpc = $this->mcpJsonRpc('tools/call', [
            'name' => 'company_overview_report',
            'arguments' => ['limit' => 20],
        ], $token->plainTextToken, 10);
        $ovRpc->assertStatus(200);
        $this->assertFalse((bool) $ovRpc->json('result.isError', false));
        $ovPayload = json_decode((string) $ovRpc->json('result.content.0.text'), true);
        $this->assertIsArray($ovPayload);
        $this->assertGreaterThanOrEqual(12, $ovPayload['portfolio']['total_projects']);

        $finRpc = $this->mcpJsonRpc('tools/call', [
            'name' => 'finance_all_projects_summary',
            'arguments' => ['sort_by' => 'profit_desc', 'limit' => 20],
        ], $token->plainTextToken, 11);
        $finRpc->assertStatus(200);
        $this->assertFalse((bool) $finRpc->json('result.isError', false));
        $finPayload = json_decode((string) $finRpc->json('result.content.0.text'), true);
        $this->assertIsArray($finPayload);
        $this->assertSame('profit_desc', $finPayload['filters']['sort_by']);
        $this->assertGreaterThanOrEqual(12, $finPayload['totals']['included_projects_count']);
    }

    public function test_rbac_leakage_restricted_user_cannot_see_unauthorized_project_or_any_financials(): void
    {
        $this->configureMcpFlags(enabled: true);

        $creator = $this->createMcpUser([], owner: true);
        $costGroup = CostGroup::create([
            'name' => 'Vật tư RBAC '.Str::upper(Str::random(4)),
            'code' => 'RBAC-CG-'.Str::upper(Str::random(4)),
            'is_active' => true,
        ]);

        // Project A: user IS assigned with PROJECT_VIEW ONLY (no FINANCE_VIEW, no COST_VIEW)
        $seededA = $this->seedRichProject($creator, $costGroup, 1);
        /** @var Project $projectA */
        $projectA = $seededA['project'];

        // Project B: user is NOT assigned at all
        $seededB = $this->seedRichProject($creator, $costGroup, 2);
        /** @var Project $projectB */
        $projectB = $seededB['project'];

        // Company overhead cost (project_id = null)
        Cost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => null,
            'cost_group_id' => $costGroup->id,
            'name' => 'Chi phí bí mật văn phòng',
            'amount' => 555_000_000.0,
            'cost_date' => now()->subDay()->toDateString(),
            'status' => 'approved',
            'created_by' => $creator->id,
        ]);

        $restrictedUser = $this->createMcpUser();
        $this->assignProjectPersonnel(
            $projectA,
            $restrictedUser,
            [Permissions::PROJECT_VIEW],
            $creator
        );

        $token = $this->createMcpToken($restrictedUser, ['mcp:read']);

        // 1) company_overview_report
        $ovRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'company_overview_report',
            'arguments' => ['limit' => 50],
        ], $token->plainTextToken, 20);

        $ovRes->assertStatus(200);
        $this->assertFalse((bool) $ovRes->json('result.isError', false));
        $ovData = json_decode((string) $ovRes->json('result.content.0.text'), true);
        $this->assertIsArray($ovData);

        $ovProjectIds = array_column($ovData['projects'], 'id');
        $this->assertContains($projectA->id, $ovProjectIds);
        $this->assertNotContains($projectB->id, $ovProjectIds);
        $this->assertSame(1, $ovData['portfolio']['total_projects']);

        // Project A must be redacted with zero monetary leakage
        $rowA = collect($ovData['projects'])->firstWhere('id', $projectA->id);
        $this->assertNotNull($rowA);
        $this->assertTrue($rowA['finance_redacted']);
        $this->assertArrayNotHasKey('finance', $rowA);
        $this->assertArrayNotHasKey('total_revenue', $rowA);
        $this->assertArrayNotHasKey('total_costs', $rowA);
        $this->assertArrayNotHasKey('profit', $rowA);
        $this->assertArrayNotHasKey('receivable', $rowA);

        // Excluded from finance_totals
        $this->assertSame(0, $ovData['finance_totals']['included_projects_count']);
        $this->assertSame(1, $ovData['finance_totals']['redacted_projects_count']);
        $this->assertEquals(0.0, $ovData['finance_totals']['total_revenue']);
        $this->assertEquals(0.0, $ovData['finance_totals']['total_costs']);
        $this->assertEquals(0.0, $ovData['finance_totals']['profit']);
        $this->assertEquals(0.0, $ovData['finance_totals']['receivable']);

        // 2) finance_all_projects_summary
        $finRes = $this->mcpJsonRpc('tools/call', [
            'name' => 'finance_all_projects_summary',
            'arguments' => ['include_company_costs' => true, 'limit' => 50],
        ], $token->plainTextToken, 21);

        $finRes->assertStatus(200);
        $this->assertFalse((bool) $finRes->json('result.isError', false));
        $finData = json_decode((string) $finRes->json('result.content.0.text'), true);
        $this->assertIsArray($finData);

        $finProjectIds = array_column($finData['projects'], 'id');
        $this->assertContains($projectA->id, $finProjectIds);
        $this->assertNotContains($projectB->id, $finProjectIds);

        $finRowA = collect($finData['projects'])->firstWhere('id', $projectA->id);
        $this->assertNotNull($finRowA);
        $this->assertTrue($finRowA['finance_redacted']);
        $this->assertArrayNotHasKey('contract_value', $finRowA);
        $this->assertArrayNotHasKey('total_revenue', $finRowA);
        $this->assertArrayNotHasKey('total_costs', $finRowA);
        $this->assertArrayNotHasKey('profit', $finRowA);
        $this->assertArrayNotHasKey('receivable', $finRowA);

        $this->assertSame(0, $finData['totals']['included_projects_count']);
        $this->assertSame(1, $finData['totals']['redacted_projects_count']);
        $this->assertEquals(0.0, $finData['totals']['total_revenue']);
        $this->assertEquals(0.0, $finData['totals']['total_costs']);

        // Company overhead costs MUST be redacted with no total_amount leaked
        $this->assertTrue($finData['company_overhead_costs']['redacted']);
        $this->assertFalse($finData['company_overhead_costs']['included']);
        $this->assertArrayNotHasKey('total_amount', $finData['company_overhead_costs']);

        // Raw JSON string must never contain Project B's code/name or company overhead secret amount
        $rawOvJson = (string) $ovRes->json('result.content.0.text');
        $rawFinJson = (string) $finRes->json('result.content.0.text');
        $this->assertStringNotContainsString($projectB->code, $rawOvJson);
        $this->assertStringNotContainsString($projectB->code, $rawFinJson);
        $this->assertStringNotContainsString('555000000', $rawFinJson);
    }

    public function test_date_range_filtering_on_date_columns_includes_records_on_from_date(): void
    {
        $this->configureMcpFlags(enabled: true);

        $owner = $this->createMcpUser([], owner: true);
        $costGroup = CostGroup::create([
            'name' => 'Vật tư DateRange '.Str::upper(Str::random(4)),
            'code' => 'DR-CG-'.Str::upper(Str::random(4)),
            'is_active' => true,
        ]);

        $project = $this->createMcpProject($owner, [
            'name' => 'Dự án Date Boundary',
            'code' => 'AGG-DATE-'.Str::upper(Str::random(4)),
            'status' => 'in_progress',
        ]);

        $targetDate = '2026-06-15';
        $beforeDate = '2026-06-14';
        $afterDate = '2026-06-16';

        $contract = Contract::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'contract_value' => 1_000_000_000.0,
            'signed_date' => $targetDate,
            'status' => 'approved',
            'approved_by' => $owner->id,
            'approved_at' => $targetDate.' 10:00:00',
        ]);

        // Payments: one ON targetDate (must be included), one before, one after (must be excluded)
        ProjectPayment::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'contract_id' => $contract->id,
            'payment_number' => 1,
            'amount' => 111_000_000.0,
            'due_date' => $beforeDate,
            'paid_date' => $beforeDate,
            'status' => 'paid',
            'confirmed_by' => $owner->id,
            'confirmed_at' => $beforeDate.' 09:00:00',
        ]);
        ProjectPayment::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'contract_id' => $contract->id,
            'payment_number' => 2,
            'amount' => 250_000_000.0,
            'due_date' => $targetDate,
            'paid_date' => $targetDate,
            'status' => 'paid',
            'confirmed_by' => $owner->id,
            'confirmed_at' => $targetDate.' 09:00:00',
        ]);
        ProjectPayment::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'contract_id' => $contract->id,
            'payment_number' => 3,
            'amount' => 333_000_000.0,
            'due_date' => $afterDate,
            'paid_date' => $afterDate,
            'status' => 'paid',
            'confirmed_by' => $owner->id,
            'confirmed_at' => $afterDate.' 09:00:00',
        ]);

        // Project costs: one ON targetDate (must be included), one before, one after (must be excluded)
        Cost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'cost_group_id' => $costGroup->id,
            'name' => 'Chi phí ngày trước',
            'amount' => 44_000_000.0,
            'cost_date' => $beforeDate,
            'status' => 'approved',
            'created_by' => $owner->id,
        ]);
        Cost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'cost_group_id' => $costGroup->id,
            'name' => 'Chi phí đúng ngày from_date',
            'amount' => 175_000_000.0,
            'cost_date' => $targetDate,
            'status' => 'approved',
            'created_by' => $owner->id,
        ]);
        Cost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'cost_group_id' => $costGroup->id,
            'name' => 'Chi phí ngày sau',
            'amount' => 66_000_000.0,
            'cost_date' => $afterDate,
            'status' => 'approved',
            'created_by' => $owner->id,
        ]);

        // Company overhead cost ON targetDate vs out of range
        Cost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => null,
            'cost_group_id' => $costGroup->id,
            'name' => 'Chi phí chung đúng ngày from_date',
            'amount' => 50_000_000.0,
            'cost_date' => $targetDate,
            'status' => 'approved',
            'created_by' => $owner->id,
        ]);
        Cost::create([
            'uuid' => (string) Str::uuid(),
            'project_id' => null,
            'cost_group_id' => $costGroup->id,
            'name' => 'Chi phí chung ngoài khoảng',
            'amount' => 88_000_000.0,
            'cost_date' => $beforeDate,
            'status' => 'approved',
            'created_by' => $owner->id,
        ]);

        /** @var AggregateProjectReportService $reportService */
        $reportService = app(AggregateProjectReportService::class);

        $overview = $reportService->buildCompanyOverview($owner, [
            'from_date' => $targetDate,
            'to_date' => $targetDate,
            'limit' => 50,
        ]);
        $ovRow = collect($overview['projects'])->firstWhere('id', $project->id);
        $this->assertNotNull($ovRow);
        $this->assertSame(250_000_000.0, $ovRow['finance']['total_paid']);
        $this->assertSame(175_000_000.0, $ovRow['finance']['total_costs']);

        $summary = $reportService->buildFinanceAllProjectsSummary($owner, [
            'from_date' => $targetDate,
            'to_date' => $targetDate,
            'include_company_costs' => true,
            'limit' => 50,
        ]);
        $finRow = collect($summary['projects'])->firstWhere('id', $project->id);
        $this->assertNotNull($finRow);
        $this->assertSame(250_000_000.0, $finRow['total_paid']);
        $this->assertSame(175_000_000.0, $finRow['total_costs']);
        $this->assertSame(50_000_000.0, $summary['company_overhead_costs']['total_amount']);
    }

    public function test_inverted_and_loose_date_ranges_return_error(): void
    {
        $this->configureMcpFlags(enabled: true);

        $owner = $this->createMcpUser([], owner: true);
        $token = $this->createMcpToken($owner, ['mcp:read']);

        $this->assertNull(AggregateProjectReportService::parseStrictDate('2026'));

        foreach (['company_overview_report', 'finance_all_projects_summary'] as $index => $toolName) {
            // Inverted range: from_date > to_date
            $invertedRes = $this->mcpJsonRpc('tools/call', [
                'name' => $toolName,
                'arguments' => [
                    'from_date' => '2026-06-20',
                    'to_date' => '2026-06-10',
                ],
            ], $token->plainTextToken, 100 + $index);

            $invertedRes->assertStatus(200);
            $this->assertTrue((bool) $invertedRes->json('result.isError', false));
            $this->assertStringContainsString(
                'from_date không được lớn hơn to_date',
                (string) $invertedRes->json('result.content.0.text')
            );

            // Loose date "2026" (not strict YYYY-MM-DD)
            $looseRes = $this->mcpJsonRpc('tools/call', [
                'name' => $toolName,
                'arguments' => [
                    'from_date' => '2026',
                ],
            ], $token->plainTextToken, 200 + $index);

            $looseRes->assertStatus(200);
            $this->assertTrue((bool) $looseRes->json('result.isError', false));
            $this->assertStringContainsString(
                'YYYY-MM-DD',
                (string) $looseRes->json('result.content.0.text')
            );
        }
    }
}
