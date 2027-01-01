<?php

namespace App\Services;

use App\Models\AdditionalCost;
use App\Models\CashFlow;
use App\Models\Cost;
use App\Models\Project;
use App\Models\ProjectPayment;
use App\Models\WarrantyRetention;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FinanceService
{
    /**
     * Dòng tiền dự án (planned vs actual) theo tháng
     */
    public function getCashFlow(int $projectId, ?string $fromDate = null, ?string $toDate = null): array
    {
        $project = Project::findOrFail($projectId);

        // Tự động mở rộng phạm vi ngày để bao quát toàn bộ chi phí và thanh toán thực tế
        $latestCost = Cost::where('project_id', $projectId)->where('status', 'approved')->orderByRaw('COALESCE(cost_date, created_at) DESC')->first();
        $latestPayment = ProjectPayment::where('project_id', $projectId)->whereIn('status', ['paid', 'confirmed'])->orderByRaw('COALESCE(paid_date, confirmed_at, created_at) DESC')->first();
        $latestAdditional = AdditionalCost::where('project_id', $projectId)->where('status', 'confirmed')->orderByRaw('COALESCE(paid_date, confirmed_at, created_at) DESC')->first();
        $latestCostDate = $latestCost ? ($latestCost->cost_date ?: $latestCost->created_at) : null;
        $latestPaymentDate = $latestPayment ? ($latestPayment->paid_date ?: ($latestPayment->confirmed_at ?: $latestPayment->created_at)) : null;
        $latestAdditionalDate = $latestAdditional ? ($latestAdditional->paid_date ?: ($latestAdditional->confirmed_at ?: $latestAdditional->created_at)) : null;

        $candidateTos = array_filter([
            $project->end_date ? Carbon::parse($project->end_date)->endOfMonth() : null,
            $latestCostDate ? Carbon::parse($latestCostDate)->endOfMonth() : null,
            $latestPaymentDate ? Carbon::parse($latestPaymentDate)->endOfMonth() : null,
            $latestAdditionalDate ? Carbon::parse($latestAdditionalDate)->endOfMonth() : null,
            now()->endOfMonth(),
        ]);
        $defaultTo = max($candidateTos);
        $to = $toDate ? Carbon::parse($toDate)->endOfDay() : $defaultTo;

        $earliestCost = Cost::where('project_id', $projectId)->where('status', 'approved')->orderByRaw('COALESCE(cost_date, created_at) ASC')->first();
        $earliestPayment = ProjectPayment::where('project_id', $projectId)->whereIn('status', ['paid', 'confirmed'])->orderByRaw('COALESCE(paid_date, confirmed_at, created_at) ASC')->first();
        $earliestAdditional = AdditionalCost::where('project_id', $projectId)->where('status', 'confirmed')->orderByRaw('COALESCE(paid_date, confirmed_at, created_at) ASC')->first();
        $earliestCostDate = $earliestCost ? ($earliestCost->cost_date ?: $earliestCost->created_at) : null;
        $earliestPaymentDate = $earliestPayment ? ($earliestPayment->paid_date ?: ($earliestPayment->confirmed_at ?: $earliestPayment->created_at)) : null;
        $earliestAdditionalDate = $earliestAdditional ? ($earliestAdditional->paid_date ?: ($earliestAdditional->confirmed_at ?: $earliestAdditional->created_at)) : null;

        $candidateFroms = array_filter([
            $project->start_date ? Carbon::parse($project->start_date)->startOfMonth() : null,
            $earliestCostDate ? Carbon::parse($earliestCostDate)->startOfMonth() : null,
            $earliestPaymentDate ? Carbon::parse($earliestPaymentDate)->startOfMonth() : null,
            $earliestAdditionalDate ? Carbon::parse($earliestAdditionalDate)->startOfMonth() : null,
            now()->subMonths(6)->startOfMonth(),
        ]);
        $defaultFrom = min($candidateFroms);
        $from = $fromDate ? Carbon::parse($fromDate)->startOfDay() : $defaultFrom;

        // 1. Lấy tất cả cash flow records thủ công
        $flows = CashFlow::where('project_id', $projectId)
            ->where(function ($q) use ($from, $to) {
                $q->whereBetween('planned_date', [$from, $to])
                    ->orWhereBetween('actual_date', [$from, $to]);
            })
            ->orderBy('planned_date')
            ->get();

        // 2. Lấy các phiếu thanh toán thực tế của khách hàng (Inflow) + Phát sinh hợp đồng đã Kế toán xác nhận
        $actualPayments = ProjectPayment::where('project_id', $projectId)
            ->whereIn('status', ['paid', 'confirmed'])
            ->where(function ($q) use ($from, $to) {
                $q->whereBetween('paid_date', [$from, $to])
                  ->orWhere(function ($sub) use ($from, $to) {
                      $sub->whereNull('paid_date')
                          ->where(function ($sq) use ($from, $to) {
                              $sq->whereBetween('confirmed_at', [$from, $to])
                                  ->orWhere(function ($ssq) use ($from, $to) {
                                      $ssq->whereNull('confirmed_at')->whereBetween('created_at', [$from, $to]);
                                  });
                          });
                  });
            })
            ->get();

        $actualAdditionalCosts = AdditionalCost::where('project_id', $projectId)
            ->where('status', 'confirmed')
            ->where(function ($q) use ($from, $to) {
                $q->whereBetween('paid_date', [$from, $to])
                  ->orWhere(function ($sub) use ($from, $to) {
                      $sub->whereNull('paid_date')
                          ->where(function ($sq) use ($from, $to) {
                              $sq->whereBetween('confirmed_at', [$from, $to])
                                  ->orWhere(function ($ssq) use ($from, $to) {
                                      $ssq->whereNull('confirmed_at')->whereBetween('created_at', [$from, $to]);
                                  });
                          });
                  });
            })
            ->get();

        $effectiveAmount = static fn ($record): float => (float) (
            $record->actual_amount !== null && (float) $record->actual_amount > 0
                ? $record->actual_amount
                : $record->amount
        );

        // 3. Lấy các chi phí thực tế đã được duyệt (Outflow)
        $actualCosts = Cost::where('project_id', $projectId)
            ->where('status', 'approved')
            ->where(function ($q) use ($from, $to) {
                $q->whereBetween('cost_date', [$from, $to])
                  ->orWhere(function ($sub) use ($from, $to) {
                      $sub->whereNull('cost_date')->whereBetween('created_at', [$from, $to]);
                  });
            })
            ->get();

        // Aggregate theo tháng
        $months = [];
        $cursor = $from->copy()->startOfMonth();
        while ($cursor->lte($to)) {
            $monthKey = $cursor->format('Y-m');

            // Planned/Manual
            $plannedIn = $flows->where('type', 'inflow')->filter(fn($f) => $f->planned_date instanceof \DateTimeInterface && $f->planned_date->format('Y-m') === $monthKey)->sum('amount');
            $plannedOut = $flows->where('type', 'outflow')->filter(fn($f) => $f->planned_date instanceof \DateTimeInterface && $f->planned_date->format('Y-m') === $monthKey)->sum('amount');
            
            // Actual Inflow = manual actual inflow + actual project payments + confirmed additional costs
            $manualActualIn = $flows->where('type', 'inflow')->filter(fn($f) => $f->actual_date && Carbon::parse($f->actual_date)->format('Y-m') === $monthKey)->sum('amount');
            $paymentActualIn = $actualPayments
                ->filter(fn($p) => ($p->paid_date || $p->confirmed_at || $p->created_at) && Carbon::parse($p->paid_date ?: ($p->confirmed_at ?: $p->created_at))->format('Y-m') === $monthKey)
                ->sum($effectiveAmount);
            $additionalActualIn = $actualAdditionalCosts
                ->filter(fn($ac) => ($ac->paid_date || $ac->confirmed_at || $ac->created_at) && Carbon::parse($ac->paid_date ?: ($ac->confirmed_at ?: $ac->created_at))->format('Y-m') === $monthKey)
                ->sum($effectiveAmount);
            $actualIn = $manualActualIn + $paymentActualIn + $additionalActualIn;

            // Actual Outflow = manual actual outflow + approved costs
            $manualActualOut = $flows->where('type', 'outflow')->filter(fn($f) => $f->actual_date && Carbon::parse($f->actual_date)->format('Y-m') === $monthKey)->sum('amount');
            $costActualOut = $actualCosts->filter(fn($c) => ($c->cost_date || $c->created_at) && Carbon::parse($c->cost_date ?: $c->created_at)->format('Y-m') === $monthKey)->sum('amount');
            $actualOut = $manualActualOut + $costActualOut;

            $months[] = [
                'month'           => $monthKey,
                'label'           => $cursor->format('m/Y'),
                'planned_inflow'  => (float) $plannedIn,
                'planned_outflow' => (float) $plannedOut,
                'actual_inflow'   => (float) $actualIn,
                'actual_outflow'  => (float) $actualOut,
            ];
            $cursor->addMonth();
        }

        // Tính cumulative
        $cumPlannedIn = $cumPlannedOut = $cumActualIn = $cumActualOut = 0;
        foreach ($months as &$m) {
            $cumPlannedIn  += $m['planned_inflow'];
            $cumPlannedOut += $m['planned_outflow'];
            $cumActualIn   += $m['actual_inflow'];
            $cumActualOut  += $m['actual_outflow'];

            $m['cumulative_planned_net'] = $cumPlannedIn - $cumPlannedOut;
            $m['cumulative_actual_net']  = $cumActualIn - $cumActualOut;
        }

        $totalInflow = $flows->where('type', 'inflow')->sum('amount')
            + $actualPayments->sum($effectiveAmount)
            + $actualAdditionalCosts->sum($effectiveAmount);
        $totalOutflow = $flows->where('type', 'outflow')->sum('amount') + $actualCosts->sum('amount');

        $totals = [
            'total_inflow'  => (float) $totalInflow,
            'total_outflow' => (float) $totalOutflow,
            'net_cash_flow' => (float) ($totalInflow - $totalOutflow),
        ];

        return [
            'months' => $months,
            'totals' => $totals,
            'period' => ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')],
        ];
    }

    public function getProfitLoss(int $projectId): array
    {
        $project = Project::with(['contract', 'payments', 'costs', 'subcontractors', 'budgets.items.costGroup'])->findOrFail($projectId);

        // REVENUE (Thu nhập)
        $contractValue   = (float) ($project->contract?->contract_value ?? 0);
        $additionalValue = $project->additionalCosts()
            ->whereIn('status', ['approved', 'confirmed', 'customer_paid'])
            ->sum('amount');
        $totalRevenue = $contractValue + (float) $additionalValue;

        // Payments received (ProjectPayment paid/confirmed + AdditionalCost confirmed, using COALESCE(NULLIF(actual_amount, 0), amount))
        $paymentsReceived = (float) ($project->payments()
            ->whereIn('status', ['paid', 'confirmed'])
            ->sum(DB::raw('COALESCE(NULLIF(actual_amount, 0), amount)')) ?: 0)
            + (float) ($project->additionalCosts()
                ->where('status', 'confirmed')
                ->sum(DB::raw('COALESCE(NULLIF(actual_amount, 0), amount)')) ?: 0);

        // COSTS (Chi phí) — grouped by category
        $approvedCosts = Cost::where('project_id', $projectId)
            ->where('status', 'approved')
            ->get();

        // COSTS (Chi phí) — grouped by CostGroup directly from DB
        $costGroups = \App\Models\CostGroup::active()->get();
        $costByCategory = [];

        foreach ($costGroups as $group) {
            $costByCategory[$group->name] = (float) $approvedCosts->where('cost_group_id', $group->id)->sum('amount');
        }

        // Catch costs without a cost_group_id (legacy or unassigned)
        $noGroupSum = $approvedCosts->whereNull('cost_group_id')->sum('amount');
        if ($noGroupSum > 0) {
            $costByCategory['Khác'] = (float) ($costByCategory['Khác'] ?? 0) + $noGroupSum;
        }

        $totalCosts = array_sum($costByCategory);

        // BUDGETED COSTS (Dự toán chi phí) — grouped by CostGroup from project latest budget
        $latestBudget = $project->budgets->sortByDesc('created_at')->first();
        $budgetByCategory = [];
        
        foreach ($costGroups as $group) {
            $budgetByCategory[$group->name] = 0.0;
        }
        $budgetByCategory['Khác'] = 0.0;

        if ($latestBudget) {
            foreach ($latestBudget->items as $item) {
                $groupName = $item->costGroup?->name ?? 'Khác';
                $budgetByCategory[$groupName] = ($budgetByCategory[$groupName] ?? 0.0) + (float) $item->estimated_amount;
            }
        }
        $totalBudget = array_sum($budgetByCategory);

        // TAX
        $totalTax = $approvedCosts->sum('tax_amount');

        // WARRANTY
        $warrantyCosts = $approvedCosts->where('is_warranty_cost', true)->sum('amount');

        // SUBCONTRACTOR PAYMENTS (chỉ tính các phiếu thực chi: paid / accountant_confirmed)
        $subPayments = 0;
        foreach ($project->subcontractors as $sub) {
            $subPayments += $sub->payments()->whereIn('status', ['paid', 'accountant_confirmed'])->sum('amount');
        }

        // P/L Actual
        $grossProfit  = $totalRevenue - $totalCosts;
        $grossMargin  = $totalRevenue > 0 ? round(($grossProfit / $totalRevenue) * 100, 2) : 0;
        $netProfit    = $grossProfit - $totalTax;
        $netMargin    = $totalRevenue > 0 ? round(($netProfit / $totalRevenue) * 100, 2) : 0;

        // P/L Planned (Kế hoạch / Dự toán)
        $plannedGrossProfit = $totalRevenue - $totalBudget;
        $plannedGrossMargin = $totalRevenue > 0 ? round(($plannedGrossProfit / $totalRevenue) * 100, 2) : 0;

        return [
            'revenue' => [
                'contract_value'    => $contractValue,
                'additional_value'  => (float) $additionalValue,
                'total_revenue'     => $totalRevenue,
                'payments_received' => (float) $paymentsReceived,
                'receivable'        => $totalRevenue - (float) $paymentsReceived,
            ],
            'costs' => [
                'by_category'        => $costByCategory,
                'budget_by_category' => $budgetByCategory,
                'total_costs'        => $totalCosts,
                'total_budget'       => $totalBudget,
                'tax'                => (float) $totalTax,
                'warranty'           => (float) $warrantyCosts,
                'subcontractor_payments' => $subPayments,
            ],
            'profit_loss' => [
                'planned_gross_profit' => $plannedGrossProfit,
                'planned_gross_margin' => $plannedGrossMargin,
                'gross_profit'         => $grossProfit,
                'gross_margin'         => $grossMargin,
                'net_profit'           => $netProfit,
                'net_margin'           => $netMargin,
            ],
            'project_name' => $project->name,
            'project_code' => $project->code,
        ];
    }

    /**
     * So sánh Ngân sách vs Thực chi
     */
    public function getBudgetVsActual(int $projectId): array
    {
        $project = Project::with(['budgets.items.costGroup'])->findOrFail($projectId);
        $latestBudget = $project->budgets()->latest()->first();

        if (!$latestBudget) {
            return ['budget' => null, 'items' => [], 'summary' => ['total_budget' => 0, 'total_actual' => 0, 'variance' => 0]];
        }

        $items = [];
        foreach ($latestBudget->items as $item) {
            $budgetAmt = (float) $item->estimated_amount;
            $actualAmt = (float) $item->actual_amount;
            $variance  = $budgetAmt - $actualAmt;
            $variancePct = $budgetAmt > 0 ? round(($variance / $budgetAmt) * 100, 2) : 0;

            $items[] = [
                'id'                => $item->id,
                'name'              => $item->name,
                'cost_group'        => $item->costGroup?->name ?? 'Chi phí khác',
                'budget_amount'     => $budgetAmt,
                'actual_amount'     => $actualAmt,
                'variance'          => $variance,
                'variance_pct'      => $variancePct,
                'status'            => $variance >= 0 ? 'under_budget' : 'over_budget',
            ];
        }

        $totalBudget = collect($items)->sum('budget_amount');
        $totalActual = collect($items)->sum('actual_amount');

        return [
            'budget'  => [
                'id'      => $latestBudget->id,
                'name'    => $latestBudget->name ?? 'Ngân sách chính',
                'version' => $latestBudget->version ?? 1,
            ],
            'items'   => $items,
            'summary' => [
                'total_budget'  => $totalBudget,
                'total_actual'  => $totalActual,
                'variance'      => $totalBudget - $totalActual,
                'variance_pct'  => $totalBudget > 0 ? round((($totalBudget - $totalActual) / $totalBudget) * 100, 2) : 0,
            ],
        ];
    }

    /**
     * Công nợ nhà thầu phụ
     */
    public function getSubcontractorDebt(int $projectId): array
    {
        $project = Project::with(['subcontractors.payments'])->findOrFail($projectId);
        $debts = [];

        foreach ($project->subcontractors as $sub) {
            $totalQuote = (float) ($sub->total_quote ?? 0);
            $totalPaid  = (float) ($sub->total_paid ?? 0);
            $remaining  = $totalQuote - $totalPaid;

            $debts[] = [
                'id'             => $sub->id,
                'name'           => $sub->name,
                'scope'          => $sub->scope_of_work,
                'total_quote'    => $totalQuote,
                'total_paid'     => $totalPaid,
                'remaining'      => $remaining,
                'payment_status' => $sub->payment_status,
                'progress_status' => $sub->progress_status,
                'paid_pct'       => $totalQuote > 0 ? round(($totalPaid / $totalQuote) * 100, 2) : 0,
            ];
        }

        return [
            'subcontractors' => $debts,
            'summary' => [
                'total_contract' => collect($debts)->sum('total_quote'),
                'total_paid'     => collect($debts)->sum('total_paid'),
                'total_remaining' => collect($debts)->sum('remaining'),
            ],
        ];
    }

    /**
     * Công nợ nhà cung cấp (Vật tư)
     */
    public function getSupplierDebt(int $projectId): array
    {
        $project = Project::findOrFail($projectId);

        $billSupplierIds = \App\Models\MaterialBill::where('project_id', $projectId)->whereNotNull('supplier_id')->pluck('supplier_id');
        $costSupplierIds = Cost::where('project_id', $projectId)->whereNotNull('supplier_id')->pluck('supplier_id');
        $contractSupplierIds = \App\Models\SupplierContract::where('project_id', $projectId)->pluck('supplier_id');
        $supplierIds = $billSupplierIds->concat($costSupplierIds)->concat($contractSupplierIds)->unique()->filter()->values();

        $suppliers = \App\Models\Supplier::whereIn('id', $supplierIds)->get();
        $debts = [];

        foreach ($suppliers as $sup) {
            // Không tính phiếu nháp, bị từ chối hoặc đã hủy vào công nợ nhà cung cấp của dự án
            $billsTotal = (float) \App\Models\MaterialBill::where('project_id', $projectId)->where('supplier_id', $sup->id)->whereNotIn('status', ['draft', 'rejected', 'cancelled'])->sum('total_amount');
            $contractTotal = (float) \App\Models\SupplierContract::where('project_id', $projectId)->where('supplier_id', $sup->id)->sum('contract_value');
            $totalPaid = (float) Cost::where('project_id', $projectId)->where('supplier_id', $sup->id)->where('status', 'approved')->sum('amount');
            $totalOrder = max($contractTotal, $billsTotal);
            if ($totalOrder < $totalPaid) {
                $totalOrder = $totalPaid;
            }
            $remaining = max(0, $totalOrder - $totalPaid);
            $paidPct = $totalOrder > 0 ? round(($totalPaid / $totalOrder) * 100, 2) : ($totalPaid > 0 ? 100 : 0);

            $debts[] = [
                'id'             => $sup->id,
                'name'           => $sup->name,
                'category'       => $sup->category ?? 'Vật liệu xây dựng',
                'phone'          => $sup->phone,
                'total_order'    => $totalOrder,
                'total_paid'     => $totalPaid,
                'remaining'      => $remaining,
                'paid_pct'       => $paidPct,
                'payment_status' => $remaining <= 0 ? 'completed' : ($totalPaid > 0 ? 'partial' : 'pending'),
            ];
        }

        $debts = collect($debts)->sortByDesc('remaining')->values()->toArray();

        return [
            'suppliers' => $debts,
            'summary' => [
                'total_order'     => collect($debts)->sum('total_order'),
                'total_paid'      => collect($debts)->sum('total_paid'),
                'total_remaining' => collect($debts)->sum('remaining'),
            ],
        ];
    }

    /**
     * Tổng hợp thuế
     */
    public function getTaxSummary(int $projectId): array
    {
        $costs = Cost::where('project_id', $projectId)
            ->where('status', 'approved')
            ->where('tax_amount', '>', 0)
            ->get();

        $byType = $costs->groupBy('tax_type')->map(function ($group, $type) {
            return [
                'type'        => $type,
                'total_tax'   => $group->sum('tax_amount'),
                'total_base'  => $group->sum('amount'),
                'count'       => $group->count(),
            ];
        })->values()->toArray();

        return [
            'by_type'   => $byType,
            'total_tax' => $costs->sum('tax_amount'),
        ];
    }

    /**
     * Warranty retentions
     */
    public function getWarrantyRetentions(int $projectId): array
    {
        $retentions = WarrantyRetention::where('project_id', $projectId)
            ->with(['subcontractor', 'releasedByUser'])
            ->get();

        return [
            'retentions' => $retentions,
            'summary' => [
                'total_retention' => $retentions->sum('retention_amount'),
                'total_released'  => $retentions->sum('released_amount'),
                'total_holding'   => $retentions->where('release_status', 'holding')->sum('retention_amount'),
                'expired_count'   => $retentions->filter(fn($r) => $r->is_expired)->count(),
            ],
        ];
    }
}
