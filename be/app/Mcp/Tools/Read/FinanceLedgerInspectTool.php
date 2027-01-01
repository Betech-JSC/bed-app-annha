<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Read;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Models\AdditionalCost;
use App\Models\BudgetItem;
use App\Models\Cost;
use App\Models\InputInvoice;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectPayment;
use App\Models\User;
use App\Services\AuthorizationService;
use App\Services\OperatingCostCategoryService;
use App\Services\ZaloBot\Reports\BiFormattingHelper;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class FinanceLedgerInspectTool extends Tool
{
    public const SECTIONS = [
        'costs',
        'company_costs',
        'payments',
        'additional_costs',
        'budgets',
        'invoices',
    ];

    protected string $name = 'finance_ledger_inspect';

    protected string $title = 'Tra cứu chi tiết sổ cái tài chính (Read-Only)';

    protected string $description = 'Tra cứu chi tiết từng dòng dữ liệu tài chính theo phân hệ: costs (chi phí dự án, project_id IS NOT NULL), company_costs (chi phí vận hành / chi phí công ty: OPEX, CAPEX, văn phòng, project_id IS NULL), payments (đợt thanh toán khách hàng), additional_costs (chi phí phát sinh hợp đồng), budgets (ngân sách), invoices (hóa đơn). Có lọc dự án, nhóm chi phí, loại chi phí vận hành (expense_category), trạng thái, khoảng ngày, từ khóa và phân trang theo RBAC.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'section' => $schema->string()
                ->enum(self::SECTIONS)
                ->description('Phân hệ tài chính cần tra cứu: costs (chi phí dự án, mặc định), company_costs (chi phí vận hành / chi phí công ty: OPEX, CAPEX, văn phòng, project_id IS NULL), payments (đợt thanh toán khách hàng), additional_costs (chi phí phát sinh hợp đồng), budgets (ngân sách & hạng mục ngân sách), invoices (hóa đơn đầu ra & đầu vào).'),
            'project_id' => $schema->integer()->description('ID dự án cần lọc (tùy chọn; tự động lọc theo phạm vi dự án user có quyền xem; không áp dụng cho company_costs).'),
            'cost_group_id' => $schema->integer()->description('ID nhóm chi phí cần lọc (tùy chọn; áp dụng cho costs, company_costs, budgets, invoices đầu ra).'),
            'expense_category' => $schema->string()->description('Lọc theo loại chi phí vận hành / chi phí công ty (VD: opex, capex hoặc mã danh mục động trong Settings; áp dụng cho company_costs).'),
            'include_payroll' => $schema->boolean()->description('Có bao gồm chi phí lương (payroll) khi tra cứu company_costs hay không (mặc định false; bắt buộc có quyền hr.salary.view).'),
            'status' => $schema->string()->description('Lọc theo trạng thái bản ghi (tùy chọn).'),
            'include_cancelled' => $schema->boolean()->description('Có bao gồm bản ghi đã hủy (cancelled) hoặc bị từ chối (rejected) hay không (mặc định false; bỏ qua nếu đã truyền status cụ thể).'),
            'search' => $schema->string()->description('Từ khóa tìm kiếm theo tên, mô tả, mã phiếu, số hóa đơn, ghi chú (tùy chọn).'),
            'from_date' => $schema->string()->description('Ngày bắt đầu lọc (YYYY-MM-DD, tùy chọn).'),
            'to_date' => $schema->string()->description('Ngày kết thúc lọc (YYYY-MM-DD, tùy chọn).'),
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

        $rawSection = $request->get('section', 'costs');
        $section = is_string($rawSection) && trim($rawSection) !== '' ? trim($rawSection) : 'costs';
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

        $rawProjectId = $request->get('project_id');
        $projectId = $rawProjectId !== null && $rawProjectId !== '' ? (int) $rawProjectId : null;
        if ($projectId !== null && $projectId <= 0) {
            return Response::error('Tham số project_id phải lớn hơn 0.');
        }

        $rawCostGroupId = $request->get('cost_group_id');
        $costGroupId = $rawCostGroupId !== null && $rawCostGroupId !== '' ? (int) $rawCostGroupId : null;
        if ($costGroupId !== null && $costGroupId <= 0) {
            return Response::error('Tham số cost_group_id phải lớn hơn 0.');
        }

        $expenseCategory = $this->normalizeString($request->get('expense_category'));
        $includePayroll = filter_var($request->get('include_payroll', false), FILTER_VALIDATE_BOOLEAN);
        $status = $this->normalizeString($request->get('status'));
        $includeCancelled = filter_var($request->get('include_cancelled', false), FILTER_VALIDATE_BOOLEAN);
        $search = $this->normalizeString($request->get('search'));
        $page = max(1, (int) $request->get('page', 1));
        $perPage = max(1, min(100, (int) $request->get('per_page', 20)));

        $filters = [
            'project_id' => $projectId,
            'cost_group_id' => $costGroupId,
            'expense_category' => $expenseCategory,
            'include_payroll' => $includePayroll,
            'status' => $status,
            'include_cancelled' => $includeCancelled,
            'search' => $search,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'page' => $page,
            'per_page' => $perPage,
        ];

        return match ($section) {
            'costs' => $this->inspectProjectCosts($ctx->user, $authz, $filters),
            'company_costs' => $this->inspectCompanyCosts($ctx->user, $authz, $filters),
            'payments' => $this->inspectPayments($ctx->user, $authz, $filters),
            'additional_costs' => $this->inspectAdditionalCosts($ctx->user, $authz, $filters),
            'budgets' => $this->inspectBudgets($ctx->user, $authz, $filters),
            'invoices' => $this->inspectInvoices($ctx->user, $authz, $filters),
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function inspectProjectCosts(User $user, AuthorizationService $authz, array $filters): Response
    {
        $scope = $this->resolveProjectScope(
            $user,
            $authz,
            $filters['project_id'],
            [Permissions::COST_VIEW, Permissions::FINANCE_VIEW],
            [Permissions::COST_VIEW, Permissions::FINANCE_VIEW]
        );

        if ($scope['error'] !== null) {
            return Response::error($scope['error']);
        }

        $query = Cost::projectCosts()
            ->with([
                'project:id,code,name',
                'costGroup:id,name,code',
                'supplier:id,name',
                'subcontractor:id,name',
                'creator:id,name',
                'managementApprover:id,name',
                'accountantApprover:id,name',
            ]);

        $this->applyProjectScopeFilter($query, $scope);

        if ($filters['cost_group_id'] !== null) {
            $query->where('cost_group_id', $filters['cost_group_id']);
        }

        if ($filters['status'] !== null) {
            $query->where('status', $filters['status']);
        } elseif (! $filters['include_cancelled']) {
            $query->where(fn (Builder $sq) => $sq->whereNull('status')->orWhereNotIn('status', ['cancelled', 'rejected']));
        }

        if ($filters['from_date'] !== null) {
            $query->whereDate('cost_date', '>=', $filters['from_date']);
        }

        if ($filters['to_date'] !== null) {
            $query->whereDate('cost_date', '<=', $filters['to_date']);
        }

        if ($filters['search'] !== null) {
            $keyword = $filters['search'];
            $query->where(function (Builder $q) use ($keyword) {
                $q->where('name', 'like', "%{$keyword}%")
                    ->orWhere('description', 'like', "%{$keyword}%")
                    ->orWhere('category', 'like', "%{$keyword}%")
                    ->orWhereHas('costGroup', fn (Builder $cg) => $cg->where('name', 'like', "%{$keyword}%"))
                    ->orWhereHas('supplier', fn (Builder $sq) => $sq->where('name', 'like', "%{$keyword}%"))
                    ->orWhereHas('project', fn (Builder $pq) => $pq->where('name', 'like', "%{$keyword}%")->orWhere('code', 'like', "%{$keyword}%"));
            });
        }

        $totalCount = (int) (clone $query)->count();
        $totalAmount = round((float) (clone $query)->sum('amount'), 2);

        $paginator = $query
            ->orderByDesc('cost_date')
            ->orderByDesc('id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        $items = $paginator->getCollection()->map(static function (Cost $cost): array {
            return [
                'id' => $cost->id,
                'uuid' => $cost->uuid,
                'project_id' => $cost->project_id,
                'project_code' => $cost->project?->code,
                'project_name' => $cost->project?->name,
                'name' => $cost->name,
                'category' => $cost->category,
                'expense_category' => $cost->expense_category,
                'cost_group_id' => $cost->cost_group_id,
                'cost_group_name' => $cost->costGroup?->name,
                'supplier_id' => $cost->supplier_id,
                'supplier_name' => $cost->supplier?->name,
                'subcontractor_id' => $cost->subcontractor_id,
                'subcontractor_name' => $cost->subcontractor?->name,
                'quantity' => $cost->quantity !== null ? (float) $cost->quantity : null,
                'unit' => $cost->unit,
                'amount' => (float) $cost->amount,
                'cost_date' => $cost->cost_date?->toDateString(),
                'status' => $cost->status,
                'description' => $cost->description,
                'rejected_reason' => $cost->rejected_reason,
                'creator_name' => $cost->creator?->name,
                'management_approver_name' => $cost->managementApprover?->name,
                'management_approved_at' => $cost->management_approved_at?->toIso8601String(),
                'accountant_approver_name' => $cost->accountantApprover?->name,
                'accountant_approved_at' => $cost->accountant_approved_at?->toIso8601String(),
            ];
        })->values()->all();

        return Response::json([
            'section' => 'costs',
            'data' => $items,
            'summary' => [
                'total_count' => $totalCount,
                'total_amount' => $totalAmount,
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
    protected function inspectCompanyCosts(User $user, AuthorizationService $authz, array $filters): Response
    {
        // Strict CRM 1:1 parity with /bc vanhanh: company_costs requires COMPANY_COST_VIEW, COMPANY_FINANCIAL_VIEW, or OPERATIONS_DASHBOARD_VIEW.
        $canView = $authz->can($user, Permissions::COMPANY_COST_VIEW)
            || $authz->can($user, Permissions::COMPANY_FINANCIAL_VIEW)
            || $authz->can($user, Permissions::OPERATIONS_DASHBOARD_VIEW);

        if (! $canView) {
            return Response::error("Người dùng không có quyền 'company_cost.view', 'company_financial.view' hoặc 'operations.dashboard.view'.");
        }

        $requestedPayrollCategory = $filters['expense_category'] !== null
            && strtolower(trim((string) $filters['expense_category'])) === 'payroll';
        $includePayroll = (bool) ($filters['include_payroll'] ?? false);
        $canViewSalary = $authz->can($user, Permissions::HR_SALARY_VIEW);

        if (($requestedPayrollCategory || $includePayroll) && ! $canViewSalary) {
            return Response::error("Người dùng không có quyền 'hr.salary.view' để tra cứu chi phí lương (payroll).");
        }

        $query = Cost::companyCosts()
            ->with([
                'costGroup:id,name,code',
                'supplier:id,name',
                'creator:id,name',
                'managementApprover:id,name',
                'accountantApprover:id,name',
            ]);

        // Exclude payroll records by default for parity with /bc vanhanh and to prevent HR salary leakage.
        if (! $requestedPayrollCategory && ! $includePayroll) {
            $query->whereNull('payroll_id')
                ->where(function (Builder $sq): void {
                    $sq->whereNull('expense_category')
                        ->orWhereRaw('LOWER(expense_category) != ?', ['payroll']);
                });
        }

        if ($filters['cost_group_id'] !== null) {
            $query->where('cost_group_id', $filters['cost_group_id']);
        }

        if ($filters['expense_category'] !== null) {
            $query->where('expense_category', $filters['expense_category']);
        }

        if ($filters['status'] !== null) {
            $query->where('status', $filters['status']);
        } elseif (! $filters['include_cancelled']) {
            $query->where(fn (Builder $sq) => $sq->whereNull('status')->orWhereNotIn('status', ['cancelled', 'rejected']));
        }

        if ($filters['from_date'] !== null) {
            $query->whereDate('cost_date', '>=', $filters['from_date']);
        }

        if ($filters['to_date'] !== null) {
            $query->whereDate('cost_date', '<=', $filters['to_date']);
        }

        if ($filters['search'] !== null) {
            $keyword = $filters['search'];
            $query->where(function (Builder $q) use ($keyword) {
                $q->where('name', 'like', "%{$keyword}%")
                    ->orWhere('description', 'like', "%{$keyword}%")
                    ->orWhere('expense_category', 'like', "%{$keyword}%")
                    ->orWhereHas('costGroup', fn (Builder $cg) => $cg->where('name', 'like', "%{$keyword}%"))
                    ->orWhereHas('supplier', fn (Builder $sq) => $sq->where('name', 'like', "%{$keyword}%"));
            });
        }

        // Compute structured breakdowns (by_expense_category, by_month, by_status) in a DB-agnostic way
        $aggRows = (clone $query)->get(['expense_category', 'amount', 'cost_date', 'status']);
        $totalCount = $aggRows->count();
        $totalAmount = 0.0;
        $approvedAmount = 0.0;
        $approvedCount = 0;
        $pendingAmount = 0.0;
        $pendingCount = 0;
        $otherStatusAmount = 0.0;
        $otherStatusCount = 0;
        $byExpenseCategory = [];
        $byMonth = [];
        $pendingStatuses = ['draft', 'pending_management_approval', 'pending_accountant_approval', 'pending_management_revert'];

        foreach ($aggRows as $row) {
            $amt = (float) $row->amount;
            $st = (string) ($row->status ?? '');
            $isApproved = $st === 'approved';
            $isPending = in_array($st, $pendingStatuses, true);

            $totalAmount += $amt;
            if ($isApproved) {
                $approvedAmount += $amt;
                $approvedCount++;
            } elseif ($isPending) {
                $pendingAmount += $amt;
                $pendingCount++;
            } else {
                $otherStatusAmount += $amt;
                $otherStatusCount++;
            }

            $meta = BiFormattingHelper::resolveOperatingCostCategoryMeta($row->expense_category);
            $catKey = $meta['key'];
            if (! isset($byExpenseCategory[$catKey])) {
                $byExpenseCategory[$catKey] = [
                    'key' => $catKey,
                    'label' => $meta['label'],
                    'color' => $meta['color'],
                    'count' => 0,
                    'total_amount' => 0.0,
                    'approved_amount' => 0.0,
                    'pending_amount' => 0.0,
                ];
            }
            $byExpenseCategory[$catKey]['count']++;
            $byExpenseCategory[$catKey]['total_amount'] += $amt;
            if ($isApproved) {
                $byExpenseCategory[$catKey]['approved_amount'] += $amt;
            } elseif ($isPending) {
                $byExpenseCategory[$catKey]['pending_amount'] += $amt;
            }

            $monthKey = $row->cost_date !== null ? $row->cost_date->format('Y-m') : 'undated';
            if (! isset($byMonth[$monthKey])) {
                $byMonth[$monthKey] = [
                    'month' => $monthKey,
                    'count' => 0,
                    'total_amount' => 0.0,
                    'approved_amount' => 0.0,
                    'pending_amount' => 0.0,
                ];
            }
            $byMonth[$monthKey]['count']++;
            $byMonth[$monthKey]['total_amount'] += $amt;
            if ($isApproved) {
                $byMonth[$monthKey]['approved_amount'] += $amt;
            } elseif ($isPending) {
                $byMonth[$monthKey]['pending_amount'] += $amt;
            }
        }

        usort($byExpenseCategory, static fn (array $a, array $b): int => $b['approved_amount'] <=> $a['approved_amount'] ?: ($b['total_amount'] <=> $a['total_amount']));
        $byExpenseCategory = array_values(array_map(static function (array $row): array {
            $row['total_amount'] = round($row['total_amount'], 2);
            $row['approved_amount'] = round($row['approved_amount'], 2);
            $row['pending_amount'] = round($row['pending_amount'], 2);

            return $row;
        }, $byExpenseCategory));

        krsort($byMonth);
        $byMonth = array_values(array_map(static function (array $row): array {
            $row['total_amount'] = round($row['total_amount'], 2);
            $row['approved_amount'] = round($row['approved_amount'], 2);
            $row['pending_amount'] = round($row['pending_amount'], 2);

            return $row;
        }, $byMonth));

        $byStatus = [
            'approved' => [
                'count' => $approvedCount,
                'amount' => round($approvedAmount, 2),
            ],
            'pending' => [
                'count' => $pendingCount,
                'amount' => round($pendingAmount, 2),
            ],
        ];
        if ($otherStatusCount > 0) {
            $byStatus['other'] = [
                'count' => $otherStatusCount,
                'amount' => round($otherStatusAmount, 2),
            ];
        }

        $paginator = $query
            ->orderByDesc('cost_date')
            ->orderByDesc('id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        $items = $paginator->getCollection()->map(static function (Cost $cost): array {
            $meta = BiFormattingHelper::resolveOperatingCostCategoryMeta($cost->expense_category);

            return [
                'id' => $cost->id,
                'uuid' => $cost->uuid,
                'name' => $cost->name,
                'expense_category' => $cost->expense_category,
                'expense_category_label' => $meta['label'],
                'cost_group_id' => $cost->cost_group_id,
                'cost_group_name' => $cost->costGroup?->name,
                'supplier_id' => $cost->supplier_id,
                'supplier_name' => $cost->supplier?->name,
                'quantity' => $cost->quantity !== null ? (float) $cost->quantity : null,
                'unit' => $cost->unit,
                'amount' => (float) $cost->amount,
                'cost_date' => $cost->cost_date?->toDateString(),
                'status' => $cost->status,
                'description' => $cost->description,
                'rejected_reason' => $cost->rejected_reason,
                'creator_name' => $cost->creator?->name,
                'management_approver_name' => $cost->managementApprover?->name,
                'management_approved_at' => $cost->management_approved_at?->toIso8601String(),
                'accountant_approver_name' => $cost->accountantApprover?->name,
                'accountant_approved_at' => $cost->accountant_approved_at?->toIso8601String(),
            ];
        })->values()->all();

        return Response::json([
            'section' => 'company_costs',
            'data' => $items,
            'summary' => [
                'total_count' => $totalCount,
                'total_amount' => round($totalAmount, 2),
                'approved_amount' => round($approvedAmount, 2),
                'pending_amount' => round($pendingAmount, 2),
                'by_expense_category' => $byExpenseCategory,
                'by_month' => $byMonth,
                'by_status' => $byStatus,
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
    protected function inspectPayments(User $user, AuthorizationService $authz, array $filters): Response
    {
        $scope = $this->resolveProjectScope(
            $user,
            $authz,
            $filters['project_id'],
            [Permissions::PAYMENT_VIEW, Permissions::FINANCE_VIEW],
            [Permissions::PAYMENT_VIEW, Permissions::FINANCE_VIEW]
        );

        if ($scope['error'] !== null) {
            return Response::error($scope['error']);
        }

        $query = ProjectPayment::query()
            ->with([
                'project:id,code,name',
                'contract:id,contract_value',
                'confirmer:id,name',
                'customerApprover:id,name',
            ]);

        $this->applyProjectScopeFilter($query, $scope);

        if ($filters['status'] !== null) {
            $query->where('status', $filters['status']);
        } elseif (! $filters['include_cancelled']) {
            $query->where(fn (Builder $sq) => $sq->whereNull('status')->orWhereNotIn('status', ['cancelled', 'rejected']));
        }

        if ($filters['from_date'] !== null) {
            $fromDate = $filters['from_date'];
            $query->where(function (Builder $q) use ($fromDate) {
                $q->whereDate('paid_date', '>=', $fromDate)
                    ->orWhere(function (Builder $sq) use ($fromDate) {
                        $sq->whereNull('paid_date')->whereDate('due_date', '>=', $fromDate);
                    });
            });
        }

        if ($filters['to_date'] !== null) {
            $toDate = $filters['to_date'];
            $query->where(function (Builder $q) use ($toDate) {
                $q->whereDate('paid_date', '<=', $toDate)
                    ->orWhere(function (Builder $sq) use ($toDate) {
                        $sq->whereNull('paid_date')->whereDate('due_date', '<=', $toDate);
                    });
            });
        }

        if ($filters['search'] !== null) {
            $keyword = $filters['search'];
            $query->where(function (Builder $q) use ($keyword) {
                $q->where('payment_number', 'like', "%{$keyword}%")
                    ->orWhere('notes', 'like', "%{$keyword}%")
                    ->orWhereHas('project', fn (Builder $pq) => $pq->where('name', 'like', "%{$keyword}%")->orWhere('code', 'like', "%{$keyword}%"));
            });
        }

        $totalCount = (int) (clone $query)->count();
        $totalAmount = round((float) (clone $query)->sum('amount'), 2);
        $totalActualAmount = round((float) (clone $query)->sum('actual_amount'), 2);

        $paginator = $query
            ->orderByDesc('due_date')
            ->orderByDesc('id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        $items = $paginator->getCollection()->map(static function (ProjectPayment $payment): array {
            return [
                'id' => $payment->id,
                'uuid' => $payment->uuid,
                'project_id' => $payment->project_id,
                'project_code' => $payment->project?->code,
                'project_name' => $payment->project?->name,
                'contract_id' => $payment->contract_id,
                'payment_number' => $payment->payment_number,
                'amount' => (float) $payment->amount,
                'actual_amount' => $payment->actual_amount !== null ? (float) $payment->actual_amount : null,
                'due_date' => $payment->due_date?->toDateString(),
                'paid_date' => $payment->paid_date?->toDateString(),
                'status' => $payment->status,
                'is_overdue' => $payment->is_overdue,
                'is_paid' => $payment->is_paid,
                'notes' => $payment->notes,
                'rejected_reason' => $payment->rejected_reason,
                'confirmer_name' => $payment->confirmer?->name,
                'confirmed_at' => $payment->confirmed_at?->toIso8601String(),
                'customer_approver_name' => $payment->customerApprover?->name,
                'customer_approved_at' => $payment->customer_approved_at?->toIso8601String(),
                'reminder_count' => (int) $payment->reminder_count,
            ];
        })->values()->all();

        return Response::json([
            'section' => 'payments',
            'data' => $items,
            'summary' => [
                'total_count' => $totalCount,
                'total_amount' => $totalAmount,
                'total_actual_amount' => $totalActualAmount,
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
    protected function inspectAdditionalCosts(User $user, AuthorizationService $authz, array $filters): Response
    {
        $scope = $this->resolveProjectScope(
            $user,
            $authz,
            $filters['project_id'],
            [Permissions::ADDITIONAL_COST_VIEW, Permissions::FINANCE_VIEW],
            [Permissions::FINANCE_VIEW]
        );

        if ($scope['error'] !== null) {
            return Response::error($scope['error']);
        }

        $query = AdditionalCost::query()
            ->with([
                'project:id,code,name',
                'proposer:id,name',
                'approver:id,name',
                'confirmer:id,name',
                'customerPaidBy:id,name',
            ]);

        $this->applyProjectScopeFilter($query, $scope);

        if ($filters['status'] !== null) {
            $query->where('status', $filters['status']);
        } elseif (! $filters['include_cancelled']) {
            $query->where(fn (Builder $sq) => $sq->whereNull('status')->orWhereNotIn('status', ['cancelled', 'rejected']));
        }

        if ($filters['from_date'] !== null) {
            $fromDate = $filters['from_date'];
            $query->where(function (Builder $q) use ($fromDate) {
                $q->whereDate('paid_date', '>=', $fromDate)
                    ->orWhere(function (Builder $sq) use ($fromDate) {
                        $sq->whereNull('paid_date')->whereDate('created_at', '>=', $fromDate);
                    });
            });
        }

        if ($filters['to_date'] !== null) {
            $toDate = $filters['to_date'];
            $query->where(function (Builder $q) use ($toDate) {
                $q->whereDate('paid_date', '<=', $toDate)
                    ->orWhere(function (Builder $sq) use ($toDate) {
                        $sq->whereNull('paid_date')->whereDate('created_at', '<=', $toDate);
                    });
            });
        }

        if ($filters['search'] !== null) {
            $keyword = $filters['search'];
            $query->where(function (Builder $q) use ($keyword) {
                $q->where('description', 'like', "%{$keyword}%")
                    ->orWhere('rejected_reason', 'like', "%{$keyword}%")
                    ->orWhereHas('project', fn (Builder $pq) => $pq->where('name', 'like', "%{$keyword}%")->orWhere('code', 'like', "%{$keyword}%"));
            });
        }

        $totalCount = (int) (clone $query)->count();
        $totalAmount = round((float) (clone $query)->sum('amount'), 2);
        $totalActualAmount = round((float) (clone $query)->sum('actual_amount'), 2);

        $paginator = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        $items = $paginator->getCollection()->map(static function (AdditionalCost $item): array {
            return [
                'id' => $item->id,
                'uuid' => $item->uuid,
                'project_id' => $item->project_id,
                'project_code' => $item->project?->code,
                'project_name' => $item->project?->name,
                'defect_id' => $item->defect_id,
                'task_id' => $item->task_id,
                'amount' => (float) $item->amount,
                'actual_amount' => $item->actual_amount !== null ? (float) $item->actual_amount : null,
                'description' => $item->description,
                'status' => $item->status,
                'paid_date' => $item->paid_date?->toDateString(),
                'proposer_name' => $item->proposer?->name,
                'approver_name' => $item->approver?->name,
                'approved_at' => $item->approved_at?->toIso8601String(),
                'confirmer_name' => $item->confirmer?->name,
                'confirmed_at' => $item->confirmed_at?->toIso8601String(),
                'customer_paid_by_name' => $item->customerPaidBy?->name,
                'customer_paid_at' => $item->customer_paid_at?->toIso8601String(),
                'rejected_reason' => $item->rejected_reason,
                'created_at' => $item->created_at?->toIso8601String(),
            ];
        })->values()->all();

        return Response::json([
            'section' => 'additional_costs',
            'data' => $items,
            'summary' => [
                'total_count' => $totalCount,
                'total_amount' => $totalAmount,
                'total_actual_amount' => $totalActualAmount,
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
    protected function inspectBudgets(User $user, AuthorizationService $authz, array $filters): Response
    {
        $scope = $this->resolveProjectScope(
            $user,
            $authz,
            $filters['project_id'],
            [Permissions::BUDGET_VIEW, Permissions::FINANCE_VIEW],
            [Permissions::BUDGET_VIEW, Permissions::FINANCE_VIEW]
        );

        if ($scope['error'] !== null) {
            return Response::error($scope['error']);
        }

        $costGroupId = $filters['cost_group_id'];

        $query = ProjectBudget::query()
            ->with([
                'project:id,code,name',
                'creator:id,name',
                'approver:id,name',
                'items' => function ($iq) use ($costGroupId) {
                    if ($costGroupId !== null) {
                        $iq->where('cost_group_id', $costGroupId);
                    }
                    $iq->with('costGroup:id,name,code')->orderBy('order')->orderBy('id');
                },
            ]);

        $this->applyProjectScopeFilter($query, $scope);

        if ($costGroupId !== null) {
            $query->whereHas('items', fn (Builder $iq) => $iq->where('cost_group_id', $costGroupId));
        }

        if ($filters['status'] !== null) {
            $query->where('status', $filters['status']);
        } elseif (! $filters['include_cancelled']) {
            $query->where(fn (Builder $sq) => $sq->whereNull('status')->orWhereNotIn('status', ['cancelled', 'rejected']));
        }

        if ($filters['from_date'] !== null) {
            $fromDate = $filters['from_date'];
            $query->where(function (Builder $q) use ($fromDate) {
                $q->whereDate('budget_date', '>=', $fromDate)
                    ->orWhere(function (Builder $sq) use ($fromDate) {
                        $sq->whereNull('budget_date')->whereDate('created_at', '>=', $fromDate);
                    });
            });
        }

        if ($filters['to_date'] !== null) {
            $toDate = $filters['to_date'];
            $query->where(function (Builder $q) use ($toDate) {
                $q->whereDate('budget_date', '<=', $toDate)
                    ->orWhere(function (Builder $sq) use ($toDate) {
                        $sq->whereNull('budget_date')->whereDate('created_at', '<=', $toDate);
                    });
            });
        }

        if ($filters['search'] !== null) {
            $keyword = $filters['search'];
            $query->where(function (Builder $q) use ($keyword) {
                $q->where('code', 'like', "%{$keyword}%")
                    ->orWhere('name', 'like', "%{$keyword}%")
                    ->orWhere('notes', 'like', "%{$keyword}%")
                    ->orWhereHas('project', fn (Builder $pq) => $pq->where('name', 'like', "%{$keyword}%")->orWhere('code', 'like', "%{$keyword}%"));
            });
        }

        $totalCount = (int) (clone $query)->count();
        $totalAmount = round((float) (clone $query)->sum('total_budget'), 2);
        $totalEstimatedCost = round((float) (clone $query)->sum('estimated_cost'), 2);
        $totalActualCost = round((float) (clone $query)->sum('actual_cost'), 2);
        $totalRemainingBudget = round((float) (clone $query)->sum('remaining_budget'), 2);

        $paginator = $query
            ->orderByDesc('budget_date')
            ->orderByDesc('id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        $items = $paginator->getCollection()->map(static function (ProjectBudget $budget): array {
            return [
                'id' => $budget->id,
                'uuid' => $budget->uuid,
                'project_id' => $budget->project_id,
                'project_code' => $budget->project?->code,
                'project_name' => $budget->project?->name,
                'code' => $budget->code,
                'name' => $budget->name,
                'version' => $budget->version,
                'total_budget' => (float) $budget->total_budget,
                'estimated_cost' => (float) $budget->estimated_cost,
                'actual_cost' => (float) $budget->actual_cost,
                'remaining_budget' => (float) $budget->remaining_budget,
                'contract_value' => $budget->contract_value !== null ? (float) $budget->contract_value : null,
                'profit_percentage' => $budget->profit_percentage !== null ? (float) $budget->profit_percentage : null,
                'profit_amount' => $budget->profit_amount !== null ? (float) $budget->profit_amount : null,
                'budget_date' => $budget->budget_date?->toDateString(),
                'status' => $budget->status,
                'notes' => $budget->notes,
                'creator_name' => $budget->creator?->name,
                'approver_name' => $budget->approver?->name,
                'approved_at' => $budget->approved_at?->toIso8601String(),
                'items' => $budget->items->map(static fn (BudgetItem $bi): array => [
                    'id' => $bi->id,
                    'cost_group_id' => $bi->cost_group_id,
                    'cost_group_name' => $bi->costGroup?->name,
                    'name' => $bi->name,
                    'description' => $bi->description,
                    'percentage' => $bi->percentage !== null ? (float) $bi->percentage : null,
                    'estimated_amount' => (float) $bi->estimated_amount,
                    'actual_amount' => (float) $bi->actual_amount,
                    'remaining_amount' => (float) $bi->remaining_amount,
                    'quantity' => $bi->quantity !== null ? (int) $bi->quantity : null,
                    'unit_price' => $bi->unit_price !== null ? (float) $bi->unit_price : null,
                    'order' => (int) $bi->order,
                ])->values()->all(),
            ];
        })->values()->all();

        return Response::json([
            'section' => 'budgets',
            'data' => $items,
            'summary' => [
                'total_count' => $totalCount,
                'total_amount' => $totalAmount,
                'total_estimated_cost' => $totalEstimatedCost,
                'total_actual_cost' => $totalActualCost,
                'total_remaining_budget' => $totalRemainingBudget,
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
    protected function inspectInvoices(User $user, AuthorizationService $authz, array $filters): Response
    {
        $outputScope = $this->resolveProjectScope(
            $user,
            $authz,
            $filters['project_id'],
            [Permissions::INVOICE_VIEW, Permissions::FINANCE_VIEW],
            [Permissions::INVOICE_VIEW, Permissions::FINANCE_VIEW]
        );

        $inputScope = $this->resolveProjectScope(
            $user,
            $authz,
            $filters['project_id'],
            [Permissions::INPUT_INVOICE_VIEW, Permissions::FINANCE_VIEW],
            [Permissions::INPUT_INVOICE_VIEW, Permissions::FINANCE_VIEW]
        );

        $canOutput = $outputScope['error'] === null;
        $canInput = $inputScope['error'] === null;

        if (! $canOutput && ! $canInput) {
            return Response::error($outputScope['error'] ?? "Người dùng không có quyền 'invoice.view', 'input_invoice.view' hoặc 'finance.view'.");
        }

        $combined = collect();
        $outputCount = 0;
        $outputTotalAmount = 0.0;
        $inputCount = 0;
        $inputTotalAmount = 0.0;

        // Output invoices (Invoice)
        if ($canOutput && ($filters['status'] === null || $filters['status'] === 'output')) {
            $outQuery = Invoice::query()->with([
                'project:id,code,name',
                'costGroup:id,name,code',
                'customer:id,name',
                'creator:id,name',
            ]);

            $this->applyProjectScopeFilter($outQuery, $outputScope);

            if ($filters['cost_group_id'] !== null) {
                $outQuery->where('cost_group_id', $filters['cost_group_id']);
            }

            if ($filters['from_date'] !== null) {
                $outQuery->whereDate('invoice_date', '>=', $filters['from_date']);
            }

            if ($filters['to_date'] !== null) {
                $outQuery->whereDate('invoice_date', '<=', $filters['to_date']);
            }

            if ($filters['search'] !== null) {
                $keyword = $filters['search'];
                $outQuery->where(function (Builder $q) use ($keyword) {
                    $q->where('invoice_number', 'like', "%{$keyword}%")
                        ->orWhere('description', 'like', "%{$keyword}%")
                        ->orWhere('notes', 'like', "%{$keyword}%")
                        ->orWhereHas('customer', fn (Builder $cq) => $cq->where('name', 'like', "%{$keyword}%"))
                        ->orWhereHas('project', fn (Builder $pq) => $pq->where('name', 'like', "%{$keyword}%")->orWhere('code', 'like', "%{$keyword}%"));
                });
            }

            $outputRows = $outQuery->orderByDesc('invoice_date')->orderByDesc('id')->get();
            $outputCount = $outputRows->count();
            $outputTotalAmount = round((float) $outputRows->sum('total_amount'), 2);

            foreach ($outputRows as $inv) {
                $dateKey = $inv->invoice_date?->toDateString() ?? '';
                $combined->push([
                    '_sort_date' => $dateKey,
                    '_sort_id' => $inv->id,
                    'invoice_direction' => 'output',
                    'id' => $inv->id,
                    'uuid' => $inv->uuid,
                    'project_id' => $inv->project_id,
                    'project_code' => $inv->project?->code,
                    'project_name' => $inv->project?->name,
                    'invoice_number' => $inv->invoice_number,
                    'invoice_date' => $dateKey !== '' ? $dateKey : null,
                    'cost_group_id' => $inv->cost_group_id,
                    'cost_group_name' => $inv->costGroup?->name,
                    'customer_name' => $inv->customer?->name,
                    'subtotal' => (float) $inv->subtotal,
                    'tax_amount' => (float) $inv->tax_amount,
                    'discount_amount' => (float) $inv->discount_amount,
                    'total_amount' => (float) $inv->total_amount,
                    'description' => $inv->description,
                    'notes' => $inv->notes,
                    'creator_name' => $inv->creator?->name,
                ]);
            }
        }

        // Input invoices (InputInvoice) — skipped if cost_group_id is specified (InputInvoice has no cost_group_id)
        if ($canInput && $filters['cost_group_id'] === null && $filters['status'] !== 'output') {
            $inQuery = InputInvoice::query()->with([
                'project:id,code,name',
                'creator:id,name',
            ]);

            if ($filters['project_id'] !== null) {
                $inQuery->where('project_id', $filters['project_id']);
            } elseif (! $inputScope['all']) {
                $hasGlobalInput = $authz->can($user, Permissions::INPUT_INVOICE_VIEW)
                    || $authz->can($user, Permissions::FINANCE_VIEW);
                $allowedIds = $inputScope['project_ids'];
                $inQuery->where(function (Builder $q) use ($allowedIds, $hasGlobalInput) {
                    if ($allowedIds !== []) {
                        $q->whereIn('project_id', $allowedIds);
                    } else {
                        $q->whereRaw('1 = 0');
                    }
                    if ($hasGlobalInput) {
                        $q->orWhereNull('project_id');
                    }
                });
            } else {
                $inQuery->where(fn (Builder $q) => $q->whereNull('project_id')->orWhereHas('project'));
            }

            if ($filters['status'] !== null && $filters['status'] !== 'input') {
                $inQuery->where('invoice_type', $filters['status']);
            }

            if ($filters['from_date'] !== null) {
                $inQuery->whereDate('issue_date', '>=', $filters['from_date']);
            }

            if ($filters['to_date'] !== null) {
                $inQuery->whereDate('issue_date', '<=', $filters['to_date']);
            }

            if ($filters['search'] !== null) {
                $keyword = $filters['search'];
                $inQuery->where(function (Builder $q) use ($keyword) {
                    $q->where('invoice_number', 'like', "%{$keyword}%")
                        ->orWhere('supplier_name', 'like', "%{$keyword}%")
                        ->orWhere('invoice_type', 'like', "%{$keyword}%")
                        ->orWhere('description', 'like', "%{$keyword}%")
                        ->orWhere('notes', 'like', "%{$keyword}%")
                        ->orWhereHas('project', fn (Builder $pq) => $pq->where('name', 'like', "%{$keyword}%")->orWhere('code', 'like', "%{$keyword}%"));
                });
            }

            $inputRows = $inQuery->orderByDesc('issue_date')->orderByDesc('id')->get();
            $inputCount = $inputRows->count();
            $inputTotalAmount = round((float) $inputRows->sum('total_amount'), 2);

            foreach ($inputRows as $inv) {
                $dateKey = $inv->issue_date?->toDateString() ?? '';
                $combined->push([
                    '_sort_date' => $dateKey,
                    '_sort_id' => $inv->id,
                    'invoice_direction' => 'input',
                    'id' => $inv->id,
                    'uuid' => $inv->uuid,
                    'project_id' => $inv->project_id,
                    'project_code' => $inv->project?->code,
                    'project_name' => $inv->project?->name,
                    'invoice_type' => $inv->invoice_type,
                    'invoice_number' => $inv->invoice_number,
                    'invoice_date' => $dateKey !== '' ? $dateKey : null,
                    'supplier_name' => $inv->supplier_name,
                    'amount_before_vat' => (float) $inv->amount_before_vat,
                    'vat_percentage' => (float) $inv->vat_percentage,
                    'vat_amount' => (float) $inv->vat_amount,
                    'total_amount' => (float) $inv->total_amount,
                    'description' => $inv->description,
                    'notes' => $inv->notes,
                    'creator_name' => $inv->creator?->name,
                ]);
            }
        }

        $sorted = $combined
            ->sort(static function (array $a, array $b): int {
                $dateCmp = strcmp($b['_sort_date'], $a['_sort_date']);

                return $dateCmp !== 0 ? $dateCmp : ($b['_sort_id'] <=> $a['_sort_id']);
            })
            ->values();

        $total = $sorted->count();
        $perPage = $filters['per_page'];
        $page = $filters['page'];
        $lastPage = max(1, (int) ceil($total / $perPage));

        $slice = $sorted->forPage($page, $perPage)->map(static function (array $row): array {
            unset($row['_sort_date'], $row['_sort_id']);

            return $row;
        })->values()->all();

        return Response::json([
            'section' => 'invoices',
            'data' => $slice,
            'summary' => [
                'total_count' => $outputCount + $inputCount,
                'total_amount' => round($outputTotalAmount + $inputTotalAmount, 2),
                'output_count' => $outputCount,
                'output_total_amount' => $outputTotalAmount,
                'input_count' => $inputCount,
                'input_total_amount' => $inputTotalAmount,
            ],
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
            ],
        ]);
    }

    /**
     * Resolve project-level RBAC scope without ever leaking inaccessible projects.
     *
     * @param  array<int, string>  $acceptedPermissions
     * @param  array<int, string>  $globalPermissions
     * @return array{all: bool, project_ids: array<int, int>, error: string|null}
     */
    protected function resolveProjectScope(
        User $user,
        AuthorizationService $authz,
        ?int $projectId,
        array $acceptedPermissions,
        array $globalPermissions
    ): array {
        if ($projectId !== null) {
            $project = Project::find($projectId);
            if (! $project instanceof Project) {
                return [
                    'all' => false,
                    'project_ids' => [],
                    'error' => "Không tìm thấy dự án #{$projectId}.",
                ];
            }

            foreach ($acceptedPermissions as $permission) {
                if ($authz->can($user, $permission, $project)) {
                    return [
                        'all' => false,
                        'project_ids' => [$project->id],
                        'error' => null,
                    ];
                }
            }

            return [
                'all' => false,
                'project_ids' => [],
                'error' => 'Người dùng không có quyền (' . implode(' hoặc ', $acceptedPermissions) . ") cho dự án #{$project->id}.",
            ];
        }

        $isGlobalBypass = $user->isSuperAdmin()
            || (bool) $user->owner
            || $user->hasPermission(Permissions::PROJECT_MANAGE)
            || $user->hasPermission(Permissions::SETTINGS_MANAGE);

        if ($isGlobalBypass) {
            return [
                'all' => true,
                'project_ids' => [],
                'error' => null,
            ];
        }

        foreach ($globalPermissions as $permission) {
            if ($user->hasPermission($permission)) {
                return [
                    'all' => true,
                    'project_ids' => [],
                    'error' => null,
                ];
            }
        }

        $userId = $user->id;
        $candidateProjects = Project::query()
            ->where(function (Builder $q) use ($userId) {
                $q->where('customer_id', $userId)
                    ->orWhere('project_manager_id', $userId)
                    ->orWhere('supervisor_id', $userId)
                    ->orWhereHas('personnel', fn (Builder $pq) => $pq->where('user_id', $userId));
            })
            ->get();

        $allowedIds = [];
        foreach ($candidateProjects as $project) {
            foreach ($acceptedPermissions as $permission) {
                if ($authz->can($user, $permission, $project)) {
                    $allowedIds[] = (int) $project->id;
                    break;
                }
            }
        }

        if ($allowedIds === []) {
            return [
                'all' => false,
                'project_ids' => [],
                'error' => 'Người dùng không có quyền (' . implode(' hoặc ', $acceptedPermissions) . ') trên bất kỳ dự án nào.',
            ];
        }

        return [
            'all' => false,
            'project_ids' => $allowedIds,
            'error' => null,
        ];
    }

    /**
     * @param  array{all: bool, project_ids: array<int, int>, error: string|null}  $scope
     */
    protected function applyProjectScopeFilter(Builder $query, array $scope, bool $allowNullProject = false): void
    {
        if ($scope['all']) {
            if ($allowNullProject) {
                $query->where(fn (Builder $q) => $q->whereNull('project_id')->orWhereHas('project'));
            } else {
                $query->whereHas('project');
            }

            return;
        }

        $query->whereIn('project_id', $scope['project_ids']);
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
