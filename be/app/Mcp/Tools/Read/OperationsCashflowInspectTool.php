<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Read;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Models\CashFlow;
use App\Models\Contract;
use App\Models\Cost;
use App\Models\Equipment;
use App\Models\PettyCashTransaction;
use App\Models\Shareholder;
use App\Models\ShareIssuance;
use App\Services\AuthorizationService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class OperationsCashflowInspectTool extends Tool
{
    public const SECTIONS = [
        'overview',
        'petty_cash',
        'shareholders',
        'cashflow',
    ];

    protected string $name = 'operations_cashflow_inspect';

    protected string $title = 'Tra cứu tài chính vận hành, quỹ tiền mặt & cổ đông (Read-Only)';

    protected string $description = 'Tra cứu tài chính vận hành cấp công ty theo phân hệ: overview (tổng quan dòng tiền vận hành, số dư quỹ tiền mặt, vốn cổ đông, giá trị tài sản), petty_cash (sổ quỹ tiền mặt & số dư), shareholders (cổ đông & lịch sử phát hành cổ phần), cashflow (bản ghi dòng tiền & tổng hợp theo tháng).';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'section' => $schema->string()
                ->enum(self::SECTIONS)
                ->description('Phân hệ cần tra cứu: overview (mặc định), petty_cash, shareholders, cashflow.'),
            'from_date' => $schema->string()->description('Ngày bắt đầu lọc (YYYY-MM-DD, tùy chọn).'),
            'to_date' => $schema->string()->description('Ngày kết thúc lọc (YYYY-MM-DD, tùy chọn).'),
            'search' => $schema->string()->description('Từ khóa tìm kiếm (tùy chọn).'),
            'type' => $schema->string()->description('Lọc loại giao dịch (inflow / outflow) cho petty_cash hoặc cashflow (tùy chọn).'),
            'status' => $schema->string()->description('Lọc trạng thái cho petty_cash hoặc shareholders (tùy chọn).'),
            'include_cancelled' => $schema->boolean()->description('Có bao gồm giao dịch quỹ / cổ đông đã hủy (cancelled) hoặc bị từ chối (rejected) hay không (mặc định false; bỏ qua nếu đã truyền status cụ thể).'),
            'page' => $schema->integer()->description('Số trang (>= 1, mặc định 1).')->min(1),
            'per_page' => $schema->integer()->description('Số bản ghi mỗi trang (1..100, mặc định 20).')->min(1)->max(100),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        AuthorizationService $authz
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $rawSection = $request->get('section', 'overview');
        $section = is_string($rawSection) && trim($rawSection) !== '' ? trim($rawSection) : 'overview';
        if (! in_array($section, self::SECTIONS, true)) {
            return Response::error(
                'Tham số section không hợp lệ. Các giá trị hợp lệ: ' . implode(', ', self::SECTIONS)
            );
        }

        $fromDate = $this->normalizeString($request->get('from_date'));
        $toDate = $this->normalizeString($request->get('to_date'));

        $parsedFrom = null;
        if ($fromDate !== null) {
            $parsedFrom = self::parseStrictDate($fromDate);
            if ($parsedFrom === null) {
                return Response::error('Định dạng ngày from_date không hợp lệ (cần YYYY-MM-DD).');
            }
        }

        $parsedTo = null;
        if ($toDate !== null) {
            $parsedTo = self::parseStrictDate($toDate);
            if ($parsedTo === null) {
                return Response::error('Định dạng ngày to_date không hợp lệ (cần YYYY-MM-DD).');
            }
        }

        if ($parsedFrom !== null && $parsedTo !== null && $parsedFrom->gt($parsedTo)) {
            return Response::error('from_date không được lớn hơn to_date.');
        }

        $search = $this->normalizeString($request->get('search'));
        $type = $this->normalizeString($request->get('type'));
        $status = $this->normalizeString($request->get('status'));
        $includeCancelled = filter_var($request->get('include_cancelled', false), FILTER_VALIDATE_BOOLEAN);
        $page = max(1, (int) $request->get('page', 1));
        $perPage = max(1, min(100, (int) $request->get('per_page', 20)));

        $filters = [
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'search' => $search,
            'type' => $type,
            'status' => $status,
            'include_cancelled' => $includeCancelled,
            'page' => $page,
            'per_page' => $perPage,
        ];

        try {
            return match ($section) {
                'overview' => $this->inspectOverview($ctx, $authorizer, $authz, $filters),
                'petty_cash' => $this->inspectPettyCash($ctx, $authorizer, $filters),
                'shareholders' => $this->inspectShareholders($ctx, $authorizer, $filters),
                'cashflow' => $this->inspectCashflow($ctx, $authz, $filters),
            };
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function inspectOverview(
        McpContext $ctx,
        McpAuthorizer $authorizer,
        AuthorizationService $authz,
        array $filters
    ): Response {
        // Matches CrmOperationsController::index()
        $authorizer->authorize($ctx, 'mcp:read', Permissions::OPERATIONS_DASHBOARD_VIEW);

        $canViewShareholders = $authz->can($ctx->user, Permissions::SHAREHOLDER_VIEW);
        $canViewAssets = $authz->can($ctx->user, Permissions::COMPANY_ASSET_VIEW);
        $canViewOperatingCosts = $authz->can($ctx->user, Permissions::COMPANY_COST_VIEW)
            || $authz->can($ctx->user, Permissions::COMPANY_FINANCIAL_VIEW);

        // 1. Capital / Shareholders summary (gated by SHAREHOLDER_VIEW)
        $shareholdersBlock = null;
        if ($canViewShareholders) {
            $shareholdersBlock = [
                'total_capital' => round((float) Shareholder::active()->sum('contributed_amount'), 2),
                'active_count' => (int) Shareholder::active()->count(),
                'total_issued_shares' => (int) ShareIssuance::sum('shares_count'),
            ];
        }

        // 2. Contract & Operating Costs summary
        $totalContractValue = round((float) Contract::whereHas('project')->sum('contract_value'), 2);
        $completedProjectsValue = round((float) Contract::whereHas('project', fn (Builder $q) => $q->where('status', 'completed'))->sum('contract_value'), 2);

        $projectCostsQuery = Cost::projectCosts()->whereHas('project')->where('status', 'approved');
        if ($filters['from_date'] !== null) {
            $projectCostsQuery->whereDate('cost_date', '>=', $filters['from_date']);
        }
        if ($filters['to_date'] !== null) {
            $projectCostsQuery->whereDate('cost_date', '<=', $filters['to_date']);
        }
        $totalProjectCosts = round((float) (clone $projectCostsQuery)->sum('amount'), 2);

        $totalOperatingCosts = null;
        $pendingOperatingCosts = null;
        $pendingOperatingCostsCount = null;
        $costsByCategory = null;

        if ($canViewOperatingCosts) {
            $operatingCostsQuery = Cost::companyCosts()->where('status', 'approved');
            $pendingOperatingCostsQuery = Cost::companyCosts()->whereIn('status', [
                'draft',
                'pending_management_approval',
                'pending_accountant_approval',
                'pending_management_revert',
            ]);

            if ($filters['from_date'] !== null) {
                $operatingCostsQuery->whereDate('cost_date', '>=', $filters['from_date']);
                $pendingOperatingCostsQuery->whereDate('cost_date', '>=', $filters['from_date']);
            }
            if ($filters['to_date'] !== null) {
                $operatingCostsQuery->whereDate('cost_date', '<=', $filters['to_date']);
                $pendingOperatingCostsQuery->whereDate('cost_date', '<=', $filters['to_date']);
            }

            $totalOperatingCosts = round((float) (clone $operatingCostsQuery)->sum('amount'), 2);
            $pendingOperatingCosts = round((float) (clone $pendingOperatingCostsQuery)->sum('amount'), 2);
            $pendingOperatingCostsCount = (int) (clone $pendingOperatingCostsQuery)->count();

            $costsByCategory = (clone $operatingCostsQuery)
                ->selectRaw("COALESCE(expense_category, 'uncategorized') as cat, SUM(amount) as total")
                ->groupBy('cat')
                ->pluck('total', 'cat')
                ->map(static fn ($val): float => round((float) $val, 2))
                ->toArray();
        }

        // 3. Petty cash summary (matches CrmPettyCashController::index())
        $activePettyScope = static fn (Builder $q) => $q->whereNull('project_id')->orWhereHas('project');
        $pettyInflow = round((float) PettyCashTransaction::where($activePettyScope)->where('type', 'inflow')->where('status', 'completed')->sum('amount'), 2);
        $pettyOutflow = round((float) PettyCashTransaction::where($activePettyScope)->where('type', 'outflow')->where('status', 'completed')->sum('amount'), 2);
        $pettyBalance = round($pettyInflow - $pettyOutflow, 2);
        $pettyPendingCount = (int) PettyCashTransaction::where($activePettyScope)->whereIn('status', ['draft', 'pending_approval'])->count();

        // 4. CashFlow summary
        $cfQuery = CashFlow::query()->whereHas('project');
        $this->applyCashflowDateFilter($cfQuery, $filters['from_date'], $filters['to_date']);
        $cfInflows = round((float) (clone $cfQuery)->where('type', 'inflow')->sum('amount'), 2);
        $cfOutflows = round((float) (clone $cfQuery)->where('type', 'outflow')->sum('amount'), 2);

        // 5. Company Assets summary (gated by COMPANY_ASSET_VIEW)
        $assetsBlock = null;
        if ($canViewAssets) {
            $totalAssetValue = round((float) Equipment::active()->sum('current_value'), 2);
            $activeAssetCount = (int) Equipment::active()->count();
            $totalDepreciation = round((float) Equipment::sum('accumulated_depreciation'), 2);

            $assetsByCategory = Equipment::active()
                ->selectRaw('category, COUNT(*) as cnt, SUM(current_value) as total_value')
                ->groupBy('category')
                ->get()
                ->map(static fn ($row): array => [
                    'category' => $row->category,
                    'count' => (int) $row->cnt,
                    'total_value' => round((float) $row->total_value, 2),
                ])
                ->values()
                ->all();

            $assetsByStatus = Equipment::query()
                ->selectRaw('status, COUNT(*) as cnt')
                ->groupBy('status')
                ->pluck('cnt', 'status')
                ->map(static fn ($cnt): int => (int) $cnt)
                ->toArray();

            $assetsBlock = [
                'total_asset_value' => $totalAssetValue,
                'active_asset_count' => $activeAssetCount,
                'total_depreciation' => $totalDepreciation,
                'by_category' => $assetsByCategory,
                'by_status' => $assetsByStatus,
            ];
        }

        // 6. Monthly cost trend (last 6 months)
        $monthlyTrend = [];
        $anchor = $filters['to_date'] !== null
            ? (self::parseStrictDate($filters['to_date']) ?? Carbon::now())
            : Carbon::now();

        for ($i = 5; $i >= 0; $i--) {
            $month = $anchor->copy()->subMonthsNoOverflow($i);
            $start = $month->copy()->startOfMonth()->toDateString();
            $end = $month->copy()->endOfMonth()->toDateString();

            $monthlyTrend[] = [
                'month' => $month->format('Y-m'),
                'label' => $month->format('m/Y'),
                'project_costs' => round((float) Cost::projectCosts()
                    ->whereHas('project')
                    ->where('status', 'approved')
                    ->whereDate('cost_date', '>=', $start)
                    ->whereDate('cost_date', '<=', $end)
                    ->sum('amount'), 2),
                'operating_costs' => $canViewOperatingCosts
                    ? round((float) Cost::companyCosts()
                        ->where('status', 'approved')
                        ->whereDate('cost_date', '>=', $start)
                        ->whereDate('cost_date', '<=', $end)
                        ->sum('amount'), 2)
                    : null,
            ];
        }

        return Response::json([
            'section' => 'overview',
            'period' => [
                'from_date' => $filters['from_date'],
                'to_date' => $filters['to_date'],
            ],
            'operating_cashflow' => [
                'total_contract_value' => $totalContractValue,
                'completed_projects_value' => $completedProjectsValue,
                'total_project_costs' => $totalProjectCosts,
                'total_operating_costs' => $totalOperatingCosts,
                'pending_operating_costs' => $pendingOperatingCosts,
                'pending_operating_costs_count' => $pendingOperatingCostsCount,
                'operating_costs_by_category' => $costsByCategory,
                'cashflow_inflows' => $cfInflows,
                'cashflow_outflows' => $cfOutflows,
                'cashflow_net' => round($cfInflows - $cfOutflows, 2),
                'monthly_trend' => $monthlyTrend,
            ],
            'petty_cash' => [
                'current_balance' => $pettyBalance,
                'total_inflow' => $pettyInflow,
                'total_outflow' => $pettyOutflow,
                'pending_count' => $pettyPendingCount,
            ],
            'shareholders' => $shareholdersBlock,
            'assets' => $assetsBlock,
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function inspectPettyCash(McpContext $ctx, McpAuthorizer $authorizer, array $filters): Response
    {
        // Matches CrmPettyCashController::index()
        $authorizer->authorize($ctx, 'mcp:read', Permissions::OPERATIONS_DASHBOARD_VIEW);

        $activePettyScope = static fn (Builder $q) => $q->whereNull('project_id')->orWhereHas('project');

        $query = PettyCashTransaction::query()
            ->where($activePettyScope)
            ->with([
                'project:id,code,name',
                'user:id,name',
                'creator:id,name',
                'approver:id,name',
            ]);

        if ($filters['type'] !== null) {
            $query->where('type', $filters['type']);
        }

        if ($filters['status'] !== null) {
            $query->where('status', $filters['status']);
        } elseif (! $filters['include_cancelled']) {
            $query->where(fn (Builder $sq) => $sq->whereNull('status')->orWhereNotIn('status', ['cancelled', 'rejected']));
        }

        if ($filters['from_date'] !== null) {
            $query->whereDate('transaction_date', '>=', $filters['from_date']);
        }

        if ($filters['to_date'] !== null) {
            $query->whereDate('transaction_date', '<=', $filters['to_date']);
        }

        if ($filters['search'] !== null) {
            $keyword = $filters['search'];
            $query->where(function (Builder $q) use ($keyword) {
                $q->where('code', 'like', "%{$keyword}%")
                    ->orWhere('payer_receiver_name', 'like', "%{$keyword}%")
                    ->orWhere('description', 'like', "%{$keyword}%")
                    ->orWhere('category', 'like', "%{$keyword}%")
                    ->orWhereHas('user', fn (Builder $uq) => $uq->where('name', 'like', "%{$keyword}%"))
                    ->orWhereHas('project', fn (Builder $pq) => $pq->where('name', 'like', "%{$keyword}%")->orWhere('code', 'like', "%{$keyword}%"));
            });
        }

        $filteredCount = (int) (clone $query)->count();
        $filteredInflow = round((float) (clone $query)->where('type', 'inflow')->sum('amount'), 2);
        $filteredOutflow = round((float) (clone $query)->where('type', 'outflow')->sum('amount'), 2);

        // Global petty cash balance (completed transactions, matching CrmPettyCashController)
        $completedInflow = round((float) PettyCashTransaction::where($activePettyScope)->where('type', 'inflow')->where('status', 'completed')->sum('amount'), 2);
        $completedOutflow = round((float) PettyCashTransaction::where($activePettyScope)->where('type', 'outflow')->where('status', 'completed')->sum('amount'), 2);
        $currentBalance = round($completedInflow - $completedOutflow, 2);
        $pendingCount = (int) PettyCashTransaction::where($activePettyScope)->whereIn('status', ['draft', 'pending_approval'])->count();

        $paginator = $query
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        $items = $paginator->getCollection()->map(static function (PettyCashTransaction $tx): array {
            return [
                'id' => $tx->id,
                'code' => $tx->code,
                'type' => $tx->type,
                'category' => $tx->category,
                'amount' => (float) $tx->amount,
                'transaction_date' => $tx->transaction_date?->toDateString(),
                'status' => $tx->status,
                'payer_receiver_name' => $tx->payer_receiver_name,
                'description' => $tx->description,
                'project_id' => $tx->project_id,
                'project_code' => $tx->project?->code,
                'project_name' => $tx->project?->name,
                'user_id' => $tx->user_id,
                'user_name' => $tx->user?->name,
                'creator_name' => $tx->creator?->name,
                'approver_name' => $tx->approver?->name,
                'approved_at' => $tx->approved_at?->toIso8601String(),
                'rejection_reason' => $tx->rejection_reason,
            ];
        })->values()->all();

        return Response::json([
            'section' => 'petty_cash',
            'data' => $items,
            'summary' => [
                'current_balance' => $currentBalance,
                'total_inflow' => $completedInflow,
                'total_outflow' => $completedOutflow,
                'pending_count' => $pendingCount,
                'filtered_count' => $filteredCount,
                'filtered_inflow' => $filteredInflow,
                'filtered_outflow' => $filteredOutflow,
                'filtered_net' => round($filteredInflow - $filteredOutflow, 2),
            ],
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function inspectShareholders(McpContext $ctx, McpAuthorizer $authorizer, array $filters): Response
    {
        // Matches CrmOperationsController::shareholders()
        $authorizer->authorize($ctx, 'mcp:read', Permissions::SHAREHOLDER_VIEW);

        $query = Shareholder::query()
            ->with(['creator:id,name', 'user:id,name']);

        if ($filters['status'] !== null) {
            $query->where('status', $filters['status']);
        } elseif (! $filters['include_cancelled']) {
            $query->where(fn (Builder $sq) => $sq->whereNull('status')->orWhereNotIn('status', ['cancelled', 'rejected']));
        }

        if ($filters['from_date'] !== null) {
            $query->whereDate('contribution_date', '>=', $filters['from_date']);
        }

        if ($filters['to_date'] !== null) {
            $query->whereDate('contribution_date', '<=', $filters['to_date']);
        }

        if ($filters['search'] !== null) {
            $keyword = $filters['search'];
            $query->where(function (Builder $q) use ($keyword) {
                $q->where('name', 'like', "%{$keyword}%")
                    ->orWhere('email', 'like', "%{$keyword}%")
                    ->orWhere('phone', 'like', "%{$keyword}%")
                    ->orWhere('notes', 'like', "%{$keyword}%");
            });
        }

        $paginator = $query
            ->orderByDesc('contributed_amount')
            ->orderByDesc('id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        $items = $paginator->getCollection()->map(static function (Shareholder $sh): array {
            return [
                'id' => $sh->id,
                'uuid' => $sh->uuid,
                'name' => $sh->name,
                'user_id' => $sh->user_id,
                'user_name' => $sh->user?->name,
                'shares_count' => (int) $sh->shares_count,
                'contributed_amount' => (float) $sh->contributed_amount,
                'share_percentage' => (float) $sh->share_percentage,
                'contribution_date' => $sh->contribution_date?->toDateString(),
                'status' => $sh->status,
                'notes' => $sh->notes,
                'creator_name' => $sh->creator?->name,
            ];
        })->values()->all();

        $issuanceQuery = ShareIssuance::query()->with('creator:id,name');
        if ($filters['from_date'] !== null) {
            $issuanceQuery->whereDate('issue_date', '>=', $filters['from_date']);
        }
        if ($filters['to_date'] !== null) {
            $issuanceQuery->whereDate('issue_date', '<=', $filters['to_date']);
        }

        $issuances = $issuanceQuery
            ->orderByDesc('issue_date')
            ->orderByDesc('id')
            ->get()
            ->map(static function (ShareIssuance $si): array {
                $shares = (int) $si->shares_count;
                $price = (float) $si->share_price;

                return [
                    'id' => $si->id,
                    'issue_date' => $si->issue_date?->toDateString(),
                    'shares_count' => $shares,
                    'share_price' => $price,
                    'total_value' => round($shares * $price, 2),
                    'description' => $si->description,
                    'creator_name' => $si->creator?->name,
                ];
            })
            ->values()
            ->all();

        $totalCapital = round((float) Shareholder::active()->sum('contributed_amount'), 2);
        $activeShareholderCount = (int) Shareholder::active()->count();
        $totalShareholderCount = (int) Shareholder::count();
        $totalIssuedShares = (int) ShareIssuance::sum('shares_count');
        $allocatedShares = (int) Shareholder::active()->sum('shares_count');
        $latestIssuance = ShareIssuance::query()->orderByDesc('issue_date')->orderByDesc('id')->first();
        $latestSharePrice = $latestIssuance !== null ? (float) $latestIssuance->share_price : 10000.0;

        return Response::json([
            'section' => 'shareholders',
            'data' => $items,
            'share_issuances' => $issuances,
            'summary' => [
                'total_capital' => $totalCapital,
                'active_shareholder_count' => $activeShareholderCount,
                'total_shareholder_count' => $totalShareholderCount,
                'total_issued_shares' => $totalIssuedShares,
                'allocated_shares' => $allocatedShares,
                'unallocated_shares' => max(0, $totalIssuedShares - $allocatedShares),
                'latest_share_price' => $latestSharePrice,
            ],
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function inspectCashflow(McpContext $ctx, AuthorizationService $authz, array $filters): Response
    {
        $canView = $authz->can($ctx->user, Permissions::OPERATIONS_DASHBOARD_VIEW)
            || $authz->can($ctx->user, Permissions::FINANCE_VIEW)
            || $authz->can($ctx->user, Permissions::COMPANY_FINANCIAL_VIEW);

        if (! $canView) {
            return Response::error("Người dùng không có quyền 'operations.dashboard.view', 'finance.view' hoặc 'company_financial.view'.");
        }

        $query = CashFlow::query()
            ->whereHas('project')
            ->with([
                'project:id,code,name',
                'creator:id,name',
            ]);

        if ($filters['type'] !== null) {
            $query->where('type', $filters['type']);
        }

        $this->applyCashflowDateFilter($query, $filters['from_date'], $filters['to_date']);

        if ($filters['search'] !== null) {
            $keyword = $filters['search'];
            $query->where(function (Builder $q) use ($keyword) {
                $q->where('category', 'like', "%{$keyword}%")
                    ->orWhere('notes', 'like', "%{$keyword}%")
                    ->orWhereHas('project', fn (Builder $pq) => $pq->where('name', 'like', "%{$keyword}%")->orWhere('code', 'like', "%{$keyword}%"));
            });
        }

        // Compute summary & monthly breakdown in a DB-agnostic way (MySQL + SQLite compatible)
        $aggRows = (clone $query)->get(['type', 'amount', 'actual_date', 'planned_date']);
        $totalCount = $aggRows->count();
        $totalInflow = 0.0;
        $totalOutflow = 0.0;
        $byMonth = [];

        foreach ($aggRows as $row) {
            $amt = (float) $row->amount;
            $effectiveDate = $row->actual_date ?? $row->planned_date;
            $monthKey = $effectiveDate !== null ? $effectiveDate->format('Y-m') : 'unscheduled';

            if (! isset($byMonth[$monthKey])) {
                $byMonth[$monthKey] = [
                    'month' => $monthKey,
                    'inflow' => 0.0,
                    'outflow' => 0.0,
                    'net' => 0.0,
                    'count' => 0,
                ];
            }

            if ($row->type === 'inflow') {
                $totalInflow += $amt;
                $byMonth[$monthKey]['inflow'] += $amt;
            } else {
                $totalOutflow += $amt;
                $byMonth[$monthKey]['outflow'] += $amt;
            }
            $byMonth[$monthKey]['count']++;
        }

        krsort($byMonth);
        $monthlySummary = array_values(array_map(static function (array $m): array {
            $m['inflow'] = round($m['inflow'], 2);
            $m['outflow'] = round($m['outflow'], 2);
            $m['net'] = round($m['inflow'] - $m['outflow'], 2);

            return $m;
        }, $byMonth));

        $paginator = $query
            ->orderByRaw('COALESCE(actual_date, planned_date) DESC')
            ->orderByDesc('id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        $items = $paginator->getCollection()->map(static function (CashFlow $cf): array {
            return [
                'id' => $cf->id,
                'uuid' => $cf->uuid,
                'project_id' => $cf->project_id,
                'project_code' => $cf->project?->code,
                'project_name' => $cf->project?->name,
                'type' => $cf->type,
                'category' => $cf->category,
                'category_label' => $cf->category_label,
                'amount' => (float) $cf->amount,
                'planned_date' => $cf->planned_date?->toDateString(),
                'actual_date' => $cf->actual_date?->toDateString(),
                'reference_type' => $cf->reference_type,
                'reference_id' => $cf->reference_id,
                'notes' => $cf->notes,
                'creator_name' => $cf->creator?->name,
            ];
        })->values()->all();

        return Response::json([
            'section' => 'cashflow',
            'data' => $items,
            'monthly_summary' => $monthlySummary,
            'summary' => [
                'total_count' => $totalCount,
                'total_inflow' => round($totalInflow, 2),
                'total_outflow' => round($totalOutflow, 2),
                'net_cashflow' => round($totalInflow - $totalOutflow, 2),
            ],
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    protected function applyCashflowDateFilter(Builder $query, ?string $fromDate, ?string $toDate): void
    {
        if ($fromDate !== null) {
            $query->where(function (Builder $q) use ($fromDate) {
                $q->whereDate('actual_date', '>=', $fromDate)
                    ->orWhere(function (Builder $sq) use ($fromDate) {
                        $sq->whereNull('actual_date')->whereDate('planned_date', '>=', $fromDate);
                    });
            });
        }

        if ($toDate !== null) {
            $query->where(function (Builder $q) use ($toDate) {
                $q->whereDate('actual_date', '<=', $toDate)
                    ->orWhere(function (Builder $sq) use ($toDate) {
                        $sq->whereNull('actual_date')->whereDate('planned_date', '<=', $toDate);
                    });
            });
        }
    }

    protected function normalizeString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    public static function parseStrictDate(string $value): ?Carbon
    {
        try {
            $parsed = Carbon::createFromFormat('!Y-m-d', $value);
        } catch (\Throwable) {
            return null;
        }

        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            return null;
        }

        return $parsed;
    }
}
