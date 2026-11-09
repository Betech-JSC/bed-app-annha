<?php

namespace App\Services;

use App\Models\CashFlow;
use App\Models\Cost;
use App\Models\Project;
use App\Models\ProjectPayment;
use App\Models\WarrantyRetention;
use App\Models\Supplier;
use App\Models\MaterialBill;
use App\Models\SupplierAcceptance;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class FinanceService
{
    /**
     * Dòng tiền dự án (planned vs actual) theo tháng
     */
    public function getCashFlow(int $projectId, ?string $fromDate = null, ?string $toDate = null): array
    {
        $project = Project::findOrFail($projectId);

        $isFiltered = !empty($fromDate) || !empty($toDate);

        if ($isFiltered) {
            $from = $fromDate ? Carbon::parse($fromDate) : ($project->start_date ? Carbon::parse($project->start_date) : now()->subMonths(6));
            $to   = $toDate ? Carbon::parse($toDate) : ($project->end_date ? Carbon::parse($project->end_date) : now()->addMonths(6));

            $flows = CashFlow::where('project_id', $projectId)
                ->where(function ($q) use ($from, $to) {
                    $q->whereBetween('planned_date', [$from, $to])
                        ->orWhereBetween('actual_date', [$from, $to]);
                })
                ->orderBy('planned_date')
                ->get();

            $actualPayments = ProjectPayment::where('project_id', $projectId)
                ->whereIn('status', ['paid', 'confirmed'])
                ->whereBetween('paid_date', [$from, $to])
                ->get();

            $actualCosts = Cost::where('project_id', $projectId)
                ->where('status', 'approved')
                ->where(function ($q) use ($from, $to) {
                    $q->whereBetween('cost_date', [$from, $to])
                        ->orWhere(function ($sub) use ($from, $to) {
                            $sub->whereNull('cost_date')
                                ->whereBetween('created_at', [$from, $to]);
                        });
                })
                ->get();
        } else {
            // Unfiltered: query all transactions to ensure 100% match with Cost & P/L tabs
            $flows = CashFlow::where('project_id', $projectId)
                ->orderBy('planned_date')
                ->get();

            $actualPayments = ProjectPayment::where('project_id', $projectId)
                ->whereIn('status', ['paid', 'confirmed'])
                ->get();

            $actualCosts = Cost::where('project_id', $projectId)
                ->where('status', 'approved')
                ->get();

            // Determine dynamic date range covering all actual transactions
            $dates = collect();
            foreach ($flows as $f) {
                if ($f->planned_date) $dates->push(Carbon::parse($f->planned_date));
                if ($f->actual_date) $dates->push(Carbon::parse($f->actual_date));
            }
            foreach ($actualPayments as $p) {
                if ($p->paid_date) $dates->push(Carbon::parse($p->paid_date));
            }
            foreach ($actualCosts as $c) {
                if ($c->cost_date) {
                    $dates->push(Carbon::parse($c->cost_date));
                } elseif ($c->created_at) {
                    $dates->push(Carbon::parse($c->created_at));
                }
            }

            if ($dates->isNotEmpty()) {
                $minDate = $dates->min();
                $maxDate = $dates->max();

                if ($project->start_date) {
                    $pStart = Carbon::parse($project->start_date);
                    if ($pStart->lt($minDate)) {
                        $minDate = $pStart;
                    }
                }
                if ($project->end_date) {
                    $pEnd = Carbon::parse($project->end_date);
                    // Include project end_date if within 12 months of maxDate or now
                    if ($pEnd->gt($maxDate) && $pEnd->diffInMonths(now()) <= 12) {
                        $maxDate = $pEnd;
                    }
                }

                $from = $minDate->copy()->startOfMonth();
                $to   = $maxDate->copy()->endOfMonth();
            } else {
                $from = $project->start_date ? Carbon::parse($project->start_date)->startOfMonth() : now()->subMonths(3)->startOfMonth();
                $to   = $project->end_date ? Carbon::parse($project->end_date)->endOfMonth() : now()->addMonths(3)->endOfMonth();
            }
        }

        // Helper to format date as Y-m
        $formatYm = function ($val) {
            if (!$val) return null;
            if ($val instanceof \DateTimeInterface) return $val->format('Y-m');
            try {
                return Carbon::parse($val)->format('Y-m');
            } catch (\Exception $e) {
                return null;
            }
        };

        // Aggregate theo tháng
        $months = [];
        $cursor = $from->copy()->startOfMonth();
        while ($cursor->lte($to)) {
            $monthKey = $cursor->format('Y-m');

            // Planned/Manual
            $plannedIn = $flows->where('type', 'inflow')->filter(fn($f) => $formatYm($f->planned_date) === $monthKey)->sum('amount');
            $plannedOut = $flows->where('type', 'outflow')->filter(fn($f) => $formatYm($f->planned_date) === $monthKey)->sum('amount');
            
            // Actual Inflow = manual actual inflow + actual project payments
            $manualActualIn = $flows->where('type', 'inflow')->filter(fn($f) => $formatYm($f->actual_date) === $monthKey)->sum('amount');
            $paymentActualIn = $actualPayments->filter(fn($p) => $formatYm($p->paid_date) === $monthKey)->sum('amount');
            $actualIn = $manualActualIn + $paymentActualIn;

            // Actual Outflow = manual actual outflow + approved costs
            $manualActualOut = $flows->where('type', 'outflow')->filter(fn($f) => $formatYm($f->actual_date) === $monthKey)->sum('amount');
            $costActualOut = $actualCosts->filter(fn($c) => $formatYm($c->cost_date ?: $c->created_at) === $monthKey)->sum('amount');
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

        $totalInflow = $flows->where('type', 'inflow')->sum('amount') + $actualPayments->sum('amount');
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
            ->where('status', 'approved')
            ->sum('amount');
        $totalRevenue = $contractValue + (float) $additionalValue;

        // Payments received
        $paymentsReceived = $project->payments()
            ->whereIn('status', ['paid', 'confirmed'])
            ->sum('amount');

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

        // SUBCONTRACTOR PAYMENTS
        $subPayments = 0;
        foreach ($project->subcontractors as $sub) {
            $subPayments += $sub->payments()->whereIn('status', ['approved', 'paid'])->sum('amount');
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
     * Công nợ nhà cung cấp theo dự án
     */
    public function getSupplierDebt(int $projectId): array
    {
        $project = Project::findOrFail($projectId);

        // 1. Material bills of this project
        $bills = MaterialBill::with('supplier')
            ->where('project_id', $projectId)
            ->where('status', '!=', 'rejected')
            ->get();

        // 2. Direct costs associated with suppliers for this project
        $costs = Cost::with('supplier')
            ->where('project_id', $projectId)
            ->whereNotNull('supplier_id')
            ->where('status', '!=', 'rejected')
            ->get();

        // 3. Supplier acceptances (if any)
        $acceptances = SupplierAcceptance::where('project_id', $projectId)
            ->where('status', '!=', 'rejected')
            ->get();

        // Find all unique supplier IDs
        $supplierIds = $bills->pluck('supplier_id')
            ->merge($costs->pluck('supplier_id'))
            ->merge($acceptances->pluck('supplier_id'))
            ->filter()
            ->unique();

        if ($supplierIds->isEmpty()) {
            return [
                'suppliers' => [],
                'summary' => [
                    'total_ordered'   => 0.0,
                    'total_paid'      => 0.0,
                    'total_remaining' => 0.0,
                ],
            ];
        }

        $suppliers = Supplier::whereIn('id', $supplierIds)->get()->keyBy('id');

        $debtList = [];

        foreach ($supplierIds as $supId) {
            $supplier = $suppliers->get($supId);
            if (!$supplier) continue;

            $supBills = $bills->where('supplier_id', $supId);
            $supCosts = $costs->where('supplier_id', $supId);
            $supAcceptances = $acceptances->where('supplier_id', $supId);

            // Total bills
            $billTotal = (float) $supBills->sum('total_amount');
            // Direct costs (not linked to material bill to avoid double counting)
            $directCostTotal = (float) $supCosts->whereNull('material_bill_id')->sum('amount');
            // Acceptances total
            $acceptanceTotal = (float) $supAcceptances->sum('accepted_amount');

            // Total paid is approved costs
            $paidTotal = (float) $supCosts->where('status', 'approved')->sum('amount');

            // Total ordered/contracted: sum of bills, acceptances, and direct costs.
            $orderedTotal = max($billTotal + $acceptanceTotal + $directCostTotal, $paidTotal);

            $remaining = max(0, $orderedTotal - $paidTotal);
            $paidPct = $orderedTotal > 0 ? round(($paidTotal / $orderedTotal) * 100, 2) : ($paidTotal > 0 ? 100.0 : 0.0);

            $paymentStatus = 'pending';
            if ($remaining <= 0 && $orderedTotal > 0) {
                $paymentStatus = 'completed';
            } elseif ($paidTotal > 0) {
                $paymentStatus = 'partial';
            }

            $debtList[] = [
                'id'             => $supplier->id,
                'name'           => $supplier->name,
                'code'           => $supplier->code,
                'phone'          => $supplier->phone,
                'contact_person' => $supplier->contact_person,
                'total_ordered'  => (float) $orderedTotal,
                'total_paid'     => (float) $paidTotal,
                'remaining'      => (float) $remaining,
                'paid_pct'       => (float) $paidPct,
                'payment_status' => $paymentStatus,
            ];
        }

        // Sort by remaining desc
        usort($debtList, fn($a, $b) => $b['remaining'] <=> $a['remaining']);

        return [
            'suppliers' => $debtList,
            'summary'   => [
                'total_ordered'   => (float) collect($debtList)->sum('total_ordered'),
                'total_paid'      => (float) collect($debtList)->sum('total_paid'),
                'total_remaining' => (float) collect($debtList)->sum('remaining'),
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
