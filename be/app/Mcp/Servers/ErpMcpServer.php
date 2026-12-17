<?php

declare(strict_types=1);

namespace App\Mcp\Servers;

use App\Mcp\Prompts\DraftMaterialBillPrompt;
use App\Mcp\Prompts\MonthlySiteProgressPrompt;
use App\Mcp\Prompts\ProjectFinancialHealthPrompt;
use App\Mcp\Prompts\TriagePendingApprovalsPrompt;
use App\Mcp\Resources\AttachmentResource;
use App\Mcp\Resources\HrDirectoryResource;
use App\Mcp\Resources\PendingApprovalsResource;
use App\Mcp\Resources\ProjectFinanceResource;
use App\Mcp\Resources\ProjectLogsResource;
use App\Mcp\Resources\ProjectProcurementResource;
use App\Mcp\Resources\ProjectsResource;
use App\Mcp\Resources\ProjectWbsResource;
use App\Mcp\Resources\PublicSettingsResource;
use App\Mcp\Tools\Approvals\AcceptanceActionTool;
use App\Mcp\Tools\Approvals\ApprovalSubmitTool;
use App\Mcp\Tools\Approvals\ApprovalTransitionTool;
use App\Mcp\Tools\Approvals\ChangeRequestTransitionTool;
use App\Mcp\Tools\Approvals\ChangeRequestUpsertTool;
use App\Mcp\Tools\Attachments\AttachmentLinkExistingTool;
use App\Mcp\Tools\Finance\AdditionalCostDraftUpsertTool;
use App\Mcp\Tools\Finance\BudgetDraftUpsertTool;
use App\Mcp\Tools\Finance\CostDraftDeleteTool;
use App\Mcp\Tools\Finance\CostDraftUpsertTool;
use App\Mcp\Tools\Finance\ProjectPaymentDraftUpsertTool;
use App\Mcp\Tools\Procurement\EquipmentDraftTool;
use App\Mcp\Tools\Procurement\MaterialBillDraftUpsertTool;
use App\Mcp\Tools\Procurement\MaterialTransactionDraftTool;
use App\Mcp\Tools\Procurement\SubcontractorPaymentDraftTool;
use App\Mcp\Tools\Procurement\SupplierUpsertTool;
use App\Mcp\Tools\Projects\ConstructionLogCreateTool;
use App\Mcp\Tools\Projects\DefectUpsertTool;
use App\Mcp\Tools\Projects\MonthlyPlanUpsertTool;
use App\Mcp\Tools\Projects\ProjectDraftCreateTool;
use App\Mcp\Tools\Projects\ProjectRiskUpsertTool;
use App\Mcp\Tools\Projects\ProjectUpdateTool;
use App\Mcp\Tools\Projects\WbsTaskDeleteTool;
use App\Mcp\Tools\Projects\WbsTaskUpsertTool;
use App\Mcp\Tools\Read\ActivityLogQueryTool;
use App\Mcp\Tools\Read\ApprovalQueueListTool;
use App\Mcp\Tools\Read\CompanyOverviewReportTool;
use App\Mcp\Tools\Read\EquipmentInspectTool;
use App\Mcp\Tools\Read\FinanceAllProjectsSummaryTool;
use App\Mcp\Tools\Read\FinanceLedgerInspectTool;
use App\Mcp\Tools\Read\FinanceSummaryGetTool;
use App\Mcp\Tools\Read\HrAttendanceInspectTool;
use App\Mcp\Tools\Read\HrDirectoryPayrollInspectTool;
use App\Mcp\Tools\Read\HrKpiInspectTool;
use App\Mcp\Tools\Read\MaterialCatalogSearchTool;
use App\Mcp\Tools\Read\OperationsCashflowInspectTool;
use App\Mcp\Tools\Read\ProjectExecutionInspectTool;
use App\Mcp\Tools\Read\ProjectGetTool;
use App\Mcp\Tools\Read\ProjectsListTool;
use App\Mcp\Tools\Read\SubcontractorInspectTool;
use App\Mcp\Tools\Read\SupplierContractInspectTool;
use App\Mcp\Tools\Read\WarehouseInventoryInspectTool;
use App\Mcp\Tools\System\WhoAmITool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Transport\StdioTransport;

class ErpMcpServer extends Server
{
    protected string $name = 'bed-crm';

    protected string $version = '1.0.0';

    public int $maxPaginationLength = 100;

    public int $defaultPaginationLength = 100;

    private const INSTRUCTIONS = <<<'MARKDOWN'
        BED CRM Construction ERP MCP Server.
        Always inspect state before mutating, run dry_run=true before high-impact financial/approval mutations,
        and respect project-scoped RBAC (AuthorizationService) and redaction policies.
    MARKDOWN;

    /**
     * @var array<int, class-string<\Laravel\Mcp\Server\Tool>>
     */
    private const TOOL_CLASSES = [
        WhoAmITool::class,
        ProjectsListTool::class,
        ProjectGetTool::class,
        CompanyOverviewReportTool::class,
        FinanceSummaryGetTool::class,
        FinanceAllProjectsSummaryTool::class,
        FinanceLedgerInspectTool::class,
        OperationsCashflowInspectTool::class,
        MaterialCatalogSearchTool::class,
        WarehouseInventoryInspectTool::class,
        SupplierContractInspectTool::class,
        SubcontractorInspectTool::class,
        EquipmentInspectTool::class,
        ProjectExecutionInspectTool::class,
        ApprovalQueueListTool::class,
        HrAttendanceInspectTool::class,
        HrKpiInspectTool::class,
        HrDirectoryPayrollInspectTool::class,
        ActivityLogQueryTool::class,
        ProjectDraftCreateTool::class,
        ProjectUpdateTool::class,
        WbsTaskUpsertTool::class,
        WbsTaskDeleteTool::class,
        ConstructionLogCreateTool::class,
        DefectUpsertTool::class,
        ProjectRiskUpsertTool::class,
        MonthlyPlanUpsertTool::class,
        CostDraftUpsertTool::class,
        CostDraftDeleteTool::class,
        BudgetDraftUpsertTool::class,
        AdditionalCostDraftUpsertTool::class,
        ProjectPaymentDraftUpsertTool::class,
        MaterialBillDraftUpsertTool::class,
        MaterialTransactionDraftTool::class,
        SupplierUpsertTool::class,
        SubcontractorPaymentDraftTool::class,
        EquipmentDraftTool::class,
        ApprovalSubmitTool::class,
        ApprovalTransitionTool::class,
        AcceptanceActionTool::class,
        ChangeRequestUpsertTool::class,
        ChangeRequestTransitionTool::class,
        AttachmentLinkExistingTool::class,
    ];

    protected string $instructions = self::INSTRUCTIONS;

    /**
     * @var array<int, class-string<\Laravel\Mcp\Server\Tool>>
     */
    protected array $tools = self::TOOL_CLASSES;

    /**
     * @return array<int, class-string<\Laravel\Mcp\Server\Tool>>
     */
    public static function toolClasses(): array
    {
        return self::TOOL_CLASSES;
    }

    public static function instructionsText(): string
    {
        return self::INSTRUCTIONS;
    }

    /**
     * @var array<int, class-string<\Laravel\Mcp\Server\Resource>>
     */
    protected array $resources = [
        ProjectsResource::class,
        ProjectWbsResource::class,
        ProjectLogsResource::class,
        ProjectFinanceResource::class,
        ProjectProcurementResource::class,
        PendingApprovalsResource::class,
        HrDirectoryResource::class,
        PublicSettingsResource::class,
        AttachmentResource::class,
    ];

    /**
     * @var array<int, class-string<\Laravel\Mcp\Server\Prompt>>
     */
    protected array $prompts = [
        ProjectFinancialHealthPrompt::class,
        DraftMaterialBillPrompt::class,
        TriagePendingApprovalsPrompt::class,
        MonthlySiteProgressPrompt::class,
    ];

    protected function boot(): void
    {
        $transportType = $this->transport instanceof StdioTransport ? 'stdio' : 'http';
        app()->instance('mcp.transport', $transportType);
    }
}
