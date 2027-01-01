<?php

namespace App\Services;

use App\Models\AdditionalCost;
use App\Models\Contract;
use App\Models\Cost;
use App\Models\MaterialBill;
use App\Models\MaterialTransaction;
use App\Models\Project;
use App\Models\ProjectPayment;
use App\Models\Subcontractor;
use App\Models\SubcontractorPayment;
use App\Models\Supplier;
use App\Models\SupplierAcceptance;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Single Source of Truth cho toàn bộ công thức Dòng tiền, Chi phí & 4 Biểu đồ phân tích.
 *
 * Quy tắc nghiệp vụ cốt lõi:
 * 1. Chỉ tính chứng từ Kế toán đã xác nhận:
 *    - costs.status = 'approved'
 *    - material_bills.status = 'approved'
 *    - project_payments.status IN ('paid', 'confirmed')
 *    - additional_costs.status = 'confirmed' (thực thu phát sinh)
 * 2. Ngày hạch toán = Ngày chứng từ / phát sinh (paid_date, cost_date, bill_date; fallback confirmed_at / accountant_approved_at / created_at).
 * 3. Thu từ khách hàng KHÔNG tính góp vốn cổ đông (shareholders).
 * 4. Chống cộng trùng vật tư kho:
 *    - Ở tầng 1 dự án: tính đủ costs (đã bao gồm vật tư xuất kho & lương công trình).
 *    - Ở tầng Dòng tiền thực chi toàn công ty: costs approved (LOẠI TRỪ id IN exportedWarehouseCostIds) + material_bills kho (project_id IS NULL, approved).
 * 5. Chống cộng trùng mua tài sản: lấy duy nhất từ costs (approved), KHÔNG cộng thêm equipment_purchases.total_amount.
 * 6. Tách Lương công ty (project_id IS NULL, payroll_id IS NOT NULL OR expense_category = 'payroll') khỏi Chi phí vận hành.
 */
class CashflowAnalyticsService
{
    protected ?OperatingCostCategoryService $categoryService = null;

    public function __construct(?OperatingCostCategoryService $categoryService = null)
    {
        if ($categoryService) {
            $this->categoryService = $categoryService;
        } elseif (class_exists(OperatingCostCategoryService::class)) {
            $this->categoryService = app(OperatingCostCategoryService::class);
        }
    }

    /**
     * Danh sách cost_id được sinh từ phiếu xuất kho công ty sang dự án (đã duyệt).
     * Dùng để loại trừ khi tổng hợp dòng tiền thực chi toàn công ty nhằm tránh cộng trùng với MaterialBill kho.
     *
     * @return int[]
     */
    public function getExportedWarehouseCostIds(): array
    {
        return MaterialTransaction::query()
            ->where('type', 'export')
            ->whereNull('project_id')
            ->where('status', 'approved')
            ->whereNotNull('cost_id')
            ->pluck('cost_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Danh sách project_id hợp lệ (không bị hủy) hoặc 1 project cụ thể.
     *
     * @return int[]
     */
    public function resolveProjectIds(?int $projectId = null): array
    {
        if ($projectId !== null) {
            return [$projectId];
        }

        return Project::query()
            ->where('status', '!=', 'cancelled')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Tổng hợp toàn bộ KPI tài chính chuẩn cho Dashboard / Operations.
     */
    public function getFinancialSummary(?int $projectId = null): array
    {
        $isGlobal = $projectId === null;
        $projectIds = $this->resolveProjectIds($projectId);

        // 1. Thực thu khách hàng (KHÔNG tính góp vốn cổ đông)
        $projectPaymentsCollected = empty($projectIds) ? 0.0 : (float) (ProjectPayment::query()
            ->whereIn('project_id', $projectIds)
            ->whereIn('status', ['paid', 'confirmed'])
            ->sum(DB::raw('COALESCE(NULLIF(actual_amount, 0), amount)')) ?: 0);

        $additionalCostsCollected = empty($projectIds) ? 0.0 : (float) (AdditionalCost::query()
            ->whereIn('project_id', $projectIds)
            ->where('status', 'confirmed')
            ->sum(DB::raw('COALESCE(NULLIF(actual_amount, 0), amount)')) ?: 0);

        $paidPayments = round($projectPaymentsCollected + $additionalCostsCollected, 2);

        // 2. Giá trị hợp đồng hợp lệ (+ Phát sinh đã duyệt/xác nhận/KH đã trả) & Phải thu KH
        $validContractTotal = empty($projectIds) ? 0.0 : (
            (float) (Contract::query()
                ->whereIn('project_id', $projectIds)
                ->whereNotIn('status', ['rejected', 'cancelled'])
                ->sum('contract_value') ?: 0)
            + (float) (AdditionalCost::query()
                ->whereIn('project_id', $projectIds)
                ->whereIn('status', ['approved', 'confirmed', 'customer_paid'])
                ->sum('amount') ?: 0)
        );
        $validContractTotal = round($validContractTotal, 2);
        $totalReceivables = round(max(0.0, $validContractTotal - $paidPayments), 2);

        // 3. Chi phí dự án đã duyệt (đã gồm xuất kho sang dự án & lương công trình)
        $projectCosts = empty($projectIds) ? 0.0 : (float) (Cost::query()
            ->whereIn('project_id', $projectIds)
            ->where('status', 'approved')
            ->sum('amount') ?: 0);
        $projectCosts = round($projectCosts, 2);

        // 4. Công nợ phải trả (NCC + Thầu phụ)
        $supplierPayablesData = $this->getSupplierPayablesSummary($projectId);
        $subcontractorPayablesData = $this->getSubcontractorPayablesSummary($projectId);
        $supplierPayables = round((float) $supplierPayablesData['total'], 2);
        $subcontractorPayables = round((float) $subcontractorPayablesData['total'], 2);
        $totalPayables = round($supplierPayables + $subcontractorPayables, 2);

        // 5. Lợi nhuận ước tính của các dự án
        $expectedRevenueBase = round($paidPayments + $totalReceivables, 2);
        $expectedProfit = round($expectedRevenueBase - $projectCosts - $totalPayables, 2);
        if ($expectedProfit == 0.0) {
            $expectedProfit = 0.0;
        }
        $expectedProfitMargin = $expectedRevenueBase > 0
            ? round(($expectedProfit / $expectedRevenueBase) * 100, 1)
            : 0.0;

        // 6. Tách chi phí công ty: Lương công ty, Chi phí vận hành, Mua tài sản, Vật tư kho
        $payrollCosts = 0.0;
        $operatingCosts = 0.0;
        $assetPurchaseCosts = 0.0;
        $warehouseBillsApproved = 0.0;
        $warehouseExportsApproved = 0.0;
        $warehouseInventoryCosts = 0.0;
        $totalCompanyActualOutflow = $projectCosts;

        if ($isGlobal) {
            // Chi phí lương công ty (project_id IS NULL, approved)
            $payrollCosts = round((float) (Cost::query()
                ->whereNull('project_id')
                ->where('status', 'approved')
                ->where(function ($q) {
                    $q->whereNotNull('payroll_id')
                        ->orWhere('expense_category', 'payroll');
                })
                ->sum('amount') ?: 0), 2);

            // Chi phí vận hành công ty (project_id IS NULL, approved, loại trừ Lương và Mua tài sản / CAPEX)
            $operatingCosts = round((float) (Cost::query()
                ->whereNull('project_id')
                ->where('status', 'approved')
                ->whereNull('payroll_id')
                ->where(function ($q) {
                    $q->whereNull('expense_category')
                        ->orWhereNotIn('expense_category', ['payroll', 'capex']);
                })
                ->whereNull('equipment_purchase_id')
                ->whereNull('equipment_id')
                ->sum('amount') ?: 0), 2);

            // Chi phí mua tài sản (lấy duy nhất từ costs approved, chống trùng equipment_purchases)
            $assetPurchaseCosts = round((float) (Cost::query()
                ->where('status', 'approved')
                ->where(function ($q) use ($projectIds) {
                    $q->whereNull('project_id');
                    if (!empty($projectIds)) {
                        $q->orWhereIn('project_id', $projectIds);
                    }
                })
                ->where(function ($q) {
                    $q->whereNotNull('equipment_purchase_id')
                        ->orWhereNotNull('equipment_id')
                        ->orWhere(function ($sq) {
                            $sq->whereNull('project_id')
                                ->where('expense_category', 'capex');
                        });
                })
                ->sum('amount') ?: 0), 2);

            // Vật tư kho công ty & chống cộng trùng xuất kho
            $warehouseBillsApproved = round((float) (MaterialBill::query()
                ->whereNull('project_id')
                ->where('status', 'approved')
                ->sum('total_amount') ?: 0), 2);

            $warehouseExportsApproved = round((float) (MaterialTransaction::query()
                ->where('type', 'export')
                ->whereNull('project_id')
                ->where('status', 'approved')
                ->sum('total_amount') ?: 0), 2);

            $warehouseInventoryCosts = round(max(0.0, $warehouseBillsApproved - $warehouseExportsApproved), 2);

            // Dòng tiền thực chi toàn công ty (CHỐNG CỘNG TRÙNG 100%)
            $exportedCostIds = $this->getExportedWarehouseCostIds();
            $allCostsNoWarehouseDupQuery = Cost::query()
                ->where('status', 'approved')
                ->where(function ($q) use ($projectIds) {
                    $q->whereNull('project_id');
                    if (!empty($projectIds)) {
                        $q->orWhereIn('project_id', $projectIds);
                    }
                });
            if (!empty($exportedCostIds)) {
                $allCostsNoWarehouseDupQuery->whereNotIn('id', $exportedCostIds);
            }
            $allCostsNoWarehouseDup = (float) ($allCostsNoWarehouseDupQuery->sum('amount') ?: 0);

            $totalCompanyActualOutflow = round($allCostsNoWarehouseDup + $warehouseBillsApproved, 2);
        } else {
            // Khi lọc 1 dự án: lấy chi phí mua tài sản thuộc riêng dự án đó
            $assetPurchaseCosts = round((float) (Cost::query()
                ->where('project_id', $projectId)
                ->where('status', 'approved')
                ->where(function ($q) {
                    $q->whereNotNull('equipment_purchase_id')
                        ->orWhereNotNull('equipment_id');
                })
                ->sum('amount') ?: 0), 2);
        }

        $projectNetCashFlow = round($paidPayments - $projectCosts, 2);
        $companyNetCashFlow = round($paidPayments - $totalCompanyActualOutflow, 2);

        return [
            'paidPayments' => $paidPayments,
            'projectPaymentsCollected' => round($projectPaymentsCollected, 2),
            'additionalCostsCollected' => round($additionalCostsCollected, 2),
            'validContractTotal' => $validContractTotal,
            'totalReceivables' => $totalReceivables,
            'projectCosts' => $projectCosts,
            'totalSupplierDebt' => $supplierPayables,
            'totalSubcontractorDebt' => $subcontractorPayables,
            'totalPayables' => $totalPayables,
            'supplierPayablesDetails' => $supplierPayablesData['details'],
            'subcontractorPayablesDetails' => $subcontractorPayablesData['details'],
            'expectedProfit' => $expectedProfit,
            'expectedProfitMargin' => $expectedProfitMargin,
            'operatingCosts' => $operatingCosts,
            'payrollCosts' => $payrollCosts,
            'assetPurchaseCosts' => $assetPurchaseCosts,
            'warehouseBillsApproved' => $warehouseBillsApproved,
            'warehouseExportsApproved' => $warehouseExportsApproved,
            'warehouseInventoryCosts' => $warehouseInventoryCosts,
            'totalCompanyActualOutflow' => $totalCompanyActualOutflow,
            'netCashFlow' => $projectNetCashFlow,
            'companyNetCashFlow' => $companyNetCashFlow,
        ];
    }

    /**
     * BIỂU ĐỒ 1 (Ảnh 2): Dòng tiền dự án 2 tầng theo tháng (MM/YY), KHÔNG tính góp vốn cổ đông.
     * - Tầng trên: monthly_net (bar xanh/đỏ) + cumulative_net (line lũy kế).
     * - Tầng dưới: 2 cột chồng cạnh nhau mỗi tháng:
     *   + Cột trái: collected_cum (Đã thu KH) + receivable_cum (Phải thu KH)
     *   + Cột phải: paid_cum (Đã thanh toán) + subcontractor_payable_cum (Phải trả NTP) + supplier_payable_cum (Phải trả NCC)
     */
    public function getProjectCashflowDualChart(?int $projectId = null, int $months = 12): array
    {
        $projectIds = $this->resolveProjectIds($projectId);
        $now = Carbon::now();

        if (empty($projectIds)) {
            return $this->emptyDualChart();
        }

        // Thu KH theo tháng (ProjectPayment paid/confirmed + AdditionalCost confirmed)
        $collectedByMonth = [];
        $payments = ProjectPayment::query()
            ->whereIn('project_id', $projectIds)
            ->whereIn('status', ['paid', 'confirmed'])
            ->select(['amount', 'actual_amount', 'paid_date', 'confirmed_at', 'created_at'])
            ->toBase()
            ->get();

        foreach ($payments as $p) {
            $ym = $this->extractYearMonth($p->paid_date ?? $p->confirmed_at ?? $p->created_at, $now);
            $amt = (float) ($p->actual_amount !== null && (float) $p->actual_amount > 0 ? $p->actual_amount : $p->amount);
            $collectedByMonth[$ym] = ($collectedByMonth[$ym] ?? 0.0) + $amt;
        }

        $confirmedAddCosts = AdditionalCost::query()
            ->whereIn('project_id', $projectIds)
            ->where('status', 'confirmed')
            ->select(['amount', 'actual_amount', 'paid_date', 'confirmed_at', 'created_at'])
            ->toBase()
            ->get();

        foreach ($confirmedAddCosts as $ac) {
            $ym = $this->extractYearMonth($ac->paid_date ?? $ac->confirmed_at ?? $ac->created_at, $now);
            $amt = (float) ($ac->actual_amount !== null && (float) $ac->actual_amount > 0 ? $ac->actual_amount : $ac->amount);
            $collectedByMonth[$ym] = ($collectedByMonth[$ym] ?? 0.0) + $amt;
        }

        // Giá trị hợp đồng hợp lệ tích lũy theo tháng (để tính receivable_cum cuối mỗi tháng)
        $contractByMonth = [];
        $contracts = Contract::query()
            ->whereIn('project_id', $projectIds)
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->select(['contract_value', 'signed_date', 'approved_at', 'created_at'])
            ->toBase()
            ->get();

        foreach ($contracts as $c) {
            $ym = $this->extractYearMonth($c->signed_date ?? $c->approved_at ?? $c->created_at, $now);
            $contractByMonth[$ym] = ($contractByMonth[$ym] ?? 0.0) + (float) $c->contract_value;
        }

        $validAddCosts = AdditionalCost::query()
            ->whereIn('project_id', $projectIds)
            ->whereIn('status', ['approved', 'confirmed', 'customer_paid'])
            ->select(['amount', 'approved_at', 'paid_date', 'created_at'])
            ->toBase()
            ->get();

        foreach ($validAddCosts as $ac) {
            $ym = $this->extractYearMonth($ac->approved_at ?? $ac->paid_date ?? $ac->created_at, $now);
            $contractByMonth[$ym] = ($contractByMonth[$ym] ?? 0.0) + (float) $ac->amount;
        }

        // Chi phí dự án đã duyệt theo tháng
        $paidByMonth = [];
        $costs = Cost::query()
            ->whereIn('project_id', $projectIds)
            ->where('status', 'approved')
            ->select(['amount', 'cost_date', 'accountant_approved_at', 'created_at'])
            ->toBase()
            ->get();

        foreach ($costs as $c) {
            $ym = $this->extractYearMonth($c->cost_date ?? $c->accountant_approved_at ?? $c->created_at, $now);
            $paidByMonth[$ym] = ($paidByMonth[$ym] ?? 0.0) + (float) $c->amount;
        }

        // Công nợ NTP theo mốc thời gian (quote vs paid theo từng subcontractor)
        $subcontractors = Subcontractor::query()
            ->whereIn('project_id', $projectIds)
            ->select(['id', 'total_quote', 'approved_at', 'created_at'])
            ->toBase()
            ->get();

        $subQuoteEvents = [];
        foreach ($subcontractors as $s) {
            $ym = $this->extractYearMonth($s->approved_at ?? $s->created_at, $now);
            $subQuoteEvents[] = [
                'sub_id' => (int) $s->id,
                'ym' => $ym,
                'amount' => (float) $s->total_quote,
            ];
        }

        $subPayments = SubcontractorPayment::query()
            ->whereIn('project_id', $projectIds)
            ->whereIn('status', ['paid', 'accountant_confirmed'])
            ->select(['subcontractor_id', 'amount', 'payment_date', 'paid_at', 'created_at'])
            ->toBase()
            ->get();

        $subPaidEvents = [];
        foreach ($subPayments as $sp) {
            $ym = $this->extractYearMonth($sp->payment_date ?? $sp->paid_at ?? $sp->created_at, $now);
            $subPaidEvents[] = [
                'sub_id' => (int) $sp->subcontractor_id,
                'ym' => $ym,
                'amount' => (float) $sp->amount,
            ];
        }

        // Công nợ NCC theo mốc thời gian
        $excluded = ['draft', 'rejected', 'cancelled'];
        $supCreatedEvents = [];
        $supPaidEvents = [];

        $matBills = MaterialBill::query()
            ->whereNotNull('supplier_id')
            ->whereNotIn('status', $excluded)
            ->when(
                $projectId !== null,
                fn ($q) => $q->where('project_id', $projectId),
                fn ($q) => $q->where(fn ($sq) => $sq->whereNull('project_id')->orWhereIn('project_id', $projectIds))
            )
            ->select(['supplier_id', 'total_amount', 'status', 'bill_date', 'accountant_approved_at', 'created_at'])
            ->toBase()
            ->get();

        foreach ($matBills as $b) {
            $ym = $this->extractYearMonth($b->bill_date ?? $b->accountant_approved_at ?? $b->created_at, $now);
            $supCreatedEvents[] = ['sup_id' => (int) $b->supplier_id, 'ym' => $ym, 'amount' => (float) $b->total_amount];
            if ($b->status === 'approved') {
                $supPaidEvents[] = ['sup_id' => (int) $b->supplier_id, 'ym' => $ym, 'amount' => (float) $b->total_amount];
            }
        }

        $supAccepts = SupplierAcceptance::query()
            ->whereNotNull('supplier_id')
            ->whereNotIn('status', $excluded)
            ->when(
                $projectId !== null,
                fn ($q) => $q->where('project_id', $projectId),
                fn ($q) => $q->where(fn ($sq) => $sq->whereNull('project_id')->orWhereIn('project_id', $projectIds))
            )
            ->select(['supplier_id', 'accepted_amount', 'acceptance_date', 'accepted_at', 'created_at'])
            ->toBase()
            ->get();

        foreach ($supAccepts as $a) {
            $ym = $this->extractYearMonth($a->acceptance_date ?? $a->accepted_at ?? $a->created_at, $now);
            $supCreatedEvents[] = ['sup_id' => (int) $a->supplier_id, 'ym' => $ym, 'amount' => (float) $a->accepted_amount];
        }

        $supCosts = Cost::query()
            ->whereNotNull('supplier_id')
            ->whereNull('material_bill_id')
            ->whereNotIn('status', $excluded)
            ->when(
                $projectId !== null,
                fn ($q) => $q->where('project_id', $projectId),
                fn ($q) => $q->where(fn ($sq) => $sq->whereNull('project_id')->orWhereIn('project_id', $projectIds))
            )
            ->select(['supplier_id', 'amount', 'status', 'cost_date', 'accountant_approved_at', 'created_at'])
            ->toBase()
            ->get();

        foreach ($supCosts as $sc) {
            $ym = $this->extractYearMonth($sc->cost_date ?? $sc->accountant_approved_at ?? $sc->created_at, $now);
            $supCreatedEvents[] = ['sup_id' => (int) $sc->supplier_id, 'ym' => $ym, 'amount' => (float) $sc->amount];
            if ($sc->status === 'approved') {
                $supPaidEvents[] = ['sup_id' => (int) $sc->supplier_id, 'ym' => $ym, 'amount' => (float) $sc->amount];
            }
        }

        // Xác định khung tháng hiển thị (tối đa $months tháng kết thúc ở tháng hiện tại hoặc tháng có giao dịch mới nhất)
        $allYms = array_unique(array_merge(
            array_keys($collectedByMonth),
            array_keys($paidByMonth),
            array_keys($contractByMonth),
            array_column($subQuoteEvents, 'ym'),
            array_column($supCreatedEvents, 'ym')
        ));
        sort($allYms);

        $endMonth = $now->copy()->startOfMonth();
        if (!empty($allYms)) {
            $latestDataMonth = Carbon::createFromFormat('Y-m', end($allYms))->startOfMonth();
            if ($latestDataMonth->gt($endMonth)) {
                $endMonth = $latestDataMonth;
            }
        }

        $windowStart = $endMonth->copy()->subMonths(max(1, $months) - 1)->startOfMonth();
        if (!empty($allYms)) {
            $earliestDataMonth = Carbon::createFromFormat('Y-m', reset($allYms))->startOfMonth();
            // Nếu dự án mới phát sinh ít hơn $months tháng, giữ ít nhất 6 tháng để biểu đồ đẹp
            $minDisplayStart = $endMonth->copy()->subMonths(min(5, max(1, $months) - 1))->startOfMonth();
            if ($earliestDataMonth->gt($windowStart)) {
                $windowStart = $earliestDataMonth->lt($minDisplayStart) ? $earliestDataMonth : $minDisplayStart;
            }
        }

        $displayMonths = [];
        $cursor = $windowStart->copy();
        while ($cursor->lte($endMonth)) {
            $displayMonths[] = $cursor->format('Y-m');
            $cursor->addMonth();
        }

        $firstYm = $displayMonths[0];

        // Tính lũy kế đầu kỳ trước $firstYm
        $cumCollected = 0.0;
        $cumPaid = 0.0;
        $cumContract = 0.0;

        foreach ($collectedByMonth as $ym => $val) {
            if ($ym < $firstYm) {
                $cumCollected += $val;
            }
        }
        foreach ($paidByMonth as $ym => $val) {
            if ($ym < $firstYm) {
                $cumPaid += $val;
            }
        }
        foreach ($contractByMonth as $ym => $val) {
            if ($ym < $firstYm) {
                $cumContract += $val;
            }
        }

        // Helper tính tổng công nợ phải trả tại cuối tháng $ym
        $calcSubPayableAt = function (string $ym) use ($subQuoteEvents, $subPaidEvents): float {
            $quotes = [];
            $paids = [];
            foreach ($subQuoteEvents as $ev) {
                if ($ev['ym'] <= $ym) {
                    $quotes[$ev['sub_id']] = ($quotes[$ev['sub_id']] ?? 0.0) + $ev['amount'];
                }
            }
            foreach ($subPaidEvents as $ev) {
                if ($ev['ym'] <= $ym) {
                    $paids[$ev['sub_id']] = ($paids[$ev['sub_id']] ?? 0.0) + $ev['amount'];
                }
            }
            $total = 0.0;
            foreach ($quotes as $sid => $q) {
                $total += max(0.0, $q - ($paids[$sid] ?? 0.0));
            }
            return round($total, 2);
        };

        $calcSupPayableAt = function (string $ym) use ($supCreatedEvents, $supPaidEvents): float {
            $created = [];
            $paids = [];
            foreach ($supCreatedEvents as $ev) {
                if ($ev['ym'] <= $ym) {
                    $created[$ev['sup_id']] = ($created[$ev['sup_id']] ?? 0.0) + $ev['amount'];
                }
            }
            foreach ($supPaidEvents as $ev) {
                if ($ev['ym'] <= $ym) {
                    $paids[$ev['sup_id']] = ($paids[$ev['sup_id']] ?? 0.0) + $ev['amount'];
                }
            }
            $supIds = array_unique(array_merge(array_keys($created), array_keys($paids)));
            $total = 0.0;
            foreach ($supIds as $sid) {
                $c = $created[$sid] ?? 0.0;
                $p = $paids[$sid] ?? 0.0;
                $total += max(0.0, max($c, $p) - $p);
            }
            return round($total, 2);
        };

        $labels = [];
        $monthlyCollected = [];
        $monthlyPaid = [];
        $monthlyNet = [];
        $cumulativeNet = [];
        $collectedCum = [];
        $receivableCum = [];
        $paidCum = [];
        $subcontractorPayableCum = [];
        $supplierPayableCum = [];

        foreach ($displayMonths as $ym) {
            $dt = Carbon::createFromFormat('Y-m', $ym);
            $labels[] = $dt->format('m/y');

            $mCol = round($collectedByMonth[$ym] ?? 0.0, 2);
            $mPaid = round($paidByMonth[$ym] ?? 0.0, 2);
            $mNet = round($mCol - $mPaid, 2);

            $cumCollected = round($cumCollected + $mCol, 2);
            $cumPaid = round($cumPaid + $mPaid, 2);
            $cumContract = round($cumContract + ($contractByMonth[$ym] ?? 0.0), 2);

            $monthlyCollected[] = $mCol;
            $monthlyPaid[] = $mPaid;
            $monthlyNet[] = $mNet;
            $cumulativeNet[] = round($cumCollected - $cumPaid, 2);
            $collectedCum[] = $cumCollected;
            $receivableCum[] = round(max(0.0, $cumContract - $cumCollected), 2);
            $paidCum[] = $cumPaid;
            $subcontractorPayableCum[] = $calcSubPayableAt($ym);
            $supplierPayableCum[] = $calcSupPayableAt($ym);
        }

        $lastIdx = count($displayMonths) - 1;

        return [
            'labels' => $labels,
            'months' => $displayMonths,
            'monthly_collected' => $monthlyCollected,
            'monthly_paid' => $monthlyPaid,
            'monthly_net' => $monthlyNet,
            'cumulative_net' => $cumulativeNet,
            'collected_cum' => $collectedCum,
            'receivable_cum' => $receivableCum,
            'paid_cum' => $paidCum,
            'subcontractor_payable_cum' => $subcontractorPayableCum,
            'supplier_payable_cum' => $supplierPayableCum,
            'summary' => [
                'collected' => $lastIdx >= 0 ? $collectedCum[$lastIdx] : 0.0,
                'receivable' => $lastIdx >= 0 ? $receivableCum[$lastIdx] : 0.0,
                'paid' => $lastIdx >= 0 ? $paidCum[$lastIdx] : 0.0,
                'subcontractor_payable' => $lastIdx >= 0 ? $subcontractorPayableCum[$lastIdx] : 0.0,
                'supplier_payable' => $lastIdx >= 0 ? $supplierPayableCum[$lastIdx] : 0.0,
                'cumulative_net' => $lastIdx >= 0 ? $cumulativeNet[$lastIdx] : 0.0,
            ],
        ];
    }

    /**
     * BIỂU ĐỒ 2 (Ảnh 3): Tổng quan thu - chi - công nợ theo từng công trình.
     * Mỗi công trình gồm: collected (Đã thu KH), paid (Đã thanh toán), payable (Công nợ phải trả NTP + NCC).
     */
    public function getPerProjectOverviewChart(int $limit = 15): array
    {
        $projects = Project::query()
            ->where('status', '!=', 'cancelled')
            ->select(['id', 'code', 'name', 'status'])
            ->get();

        if ($projects->isEmpty()) {
            return [
                'projects' => [],
                'totals' => [
                    'collected' => 0.0,
                    'paid' => 0.0,
                    'payable' => 0.0,
                    'subcontractor_payable' => 0.0,
                    'supplier_payable' => 0.0,
                ],
            ];
        }

        $ids = $projects->pluck('id')->all();
        $excluded = ['draft', 'rejected', 'cancelled'];

        // 1. Contract + AdditionalCost (valid)
        $contracts = Contract::query()
            ->whereIn('project_id', $ids)
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->groupBy('project_id')
            ->selectRaw('project_id, SUM(contract_value) as total')
            ->pluck('total', 'project_id');

        $addValid = AdditionalCost::query()
            ->whereIn('project_id', $ids)
            ->whereIn('status', ['approved', 'confirmed', 'customer_paid'])
            ->groupBy('project_id')
            ->selectRaw('project_id, SUM(amount) as total')
            ->pluck('total', 'project_id');

        // 2. Collected (ProjectPayment paid/confirmed + AdditionalCost confirmed)
        $payCollected = ProjectPayment::query()
            ->whereIn('project_id', $ids)
            ->whereIn('status', ['paid', 'confirmed'])
            ->groupBy('project_id')
            ->selectRaw('project_id, SUM(COALESCE(NULLIF(actual_amount, 0), amount)) as total')
            ->pluck('total', 'project_id');

        $addCollected = AdditionalCost::query()
            ->whereIn('project_id', $ids)
            ->where('status', 'confirmed')
            ->groupBy('project_id')
            ->selectRaw('project_id, SUM(COALESCE(NULLIF(actual_amount, 0), amount)) as total')
            ->pluck('total', 'project_id');

        // 3. Paid (Approved project costs)
        $costsPaid = Cost::query()
            ->whereIn('project_id', $ids)
            ->where('status', 'approved')
            ->groupBy('project_id')
            ->selectRaw('project_id, SUM(amount) as total')
            ->pluck('total', 'project_id');

        // 4. Subcontractor payables per project
        $subDebtByProject = [];
        $subs = Subcontractor::query()
            ->whereIn('project_id', $ids)
            ->select(['id', 'project_id', 'total_quote'])
            ->withSum(['payments as paid_sum' => fn ($q) => $q->whereIn('status', ['paid', 'accountant_confirmed'])], 'amount')
            ->get();

        foreach ($subs as $s) {
            $debt = max(0.0, (float) $s->total_quote - (float) ($s->paid_sum ?? 0));
            $subDebtByProject[$s->project_id] = ($subDebtByProject[$s->project_id] ?? 0.0) + $debt;
        }

        // 5. Supplier payables per project (grouped by project_id + supplier_id)
        $supCreated = [];
        $supPaid = [];

        $bills = MaterialBill::query()
            ->whereIn('project_id', $ids)
            ->whereNotNull('supplier_id')
            ->whereNotIn('status', $excluded)
            ->groupBy('project_id', 'supplier_id')
            ->selectRaw('project_id, supplier_id, SUM(total_amount) as total')
            ->get();
        foreach ($bills as $b) {
            $supCreated[$b->project_id][$b->supplier_id] = ($supCreated[$b->project_id][$b->supplier_id] ?? 0.0) + (float) $b->total;
        }

        $accepts = SupplierAcceptance::query()
            ->whereIn('project_id', $ids)
            ->whereNotNull('supplier_id')
            ->whereNotIn('status', $excluded)
            ->groupBy('project_id', 'supplier_id')
            ->selectRaw('project_id, supplier_id, SUM(accepted_amount) as total')
            ->get();
        foreach ($accepts as $a) {
            $supCreated[$a->project_id][$a->supplier_id] = ($supCreated[$a->project_id][$a->supplier_id] ?? 0.0) + (float) $a->total;
        }

        $supCosts = Cost::query()
            ->whereIn('project_id', $ids)
            ->whereNotNull('supplier_id')
            ->whereNull('material_bill_id')
            ->whereNotIn('status', $excluded)
            ->groupBy('project_id', 'supplier_id')
            ->selectRaw('project_id, supplier_id, SUM(amount) as total')
            ->get();
        foreach ($supCosts as $c) {
            $supCreated[$c->project_id][$c->supplier_id] = ($supCreated[$c->project_id][$c->supplier_id] ?? 0.0) + (float) $c->total;
        }

        $paidBills = MaterialBill::query()
            ->whereIn('project_id', $ids)
            ->whereNotNull('supplier_id')
            ->where('status', 'approved')
            ->groupBy('project_id', 'supplier_id')
            ->selectRaw('project_id, supplier_id, SUM(total_amount) as total')
            ->get();
        foreach ($paidBills as $b) {
            $supPaid[$b->project_id][$b->supplier_id] = ($supPaid[$b->project_id][$b->supplier_id] ?? 0.0) + (float) $b->total;
        }

        $paidSupCosts = Cost::query()
            ->whereIn('project_id', $ids)
            ->whereNotNull('supplier_id')
            ->whereNull('material_bill_id')
            ->where('status', 'approved')
            ->groupBy('project_id', 'supplier_id')
            ->selectRaw('project_id, supplier_id, SUM(amount) as total')
            ->get();
        foreach ($paidSupCosts as $c) {
            $supPaid[$c->project_id][$c->supplier_id] = ($supPaid[$c->project_id][$c->supplier_id] ?? 0.0) + (float) $c->total;
        }

        $supDebtByProject = [];
        foreach ($supCreated as $pid => $bySupplier) {
            $sum = 0.0;
            foreach ($bySupplier as $sid => $createdAmt) {
                $paidAmt = $supPaid[$pid][$sid] ?? 0.0;
                $sum += max(0.0, max($createdAmt, $paidAmt) - $paidAmt);
            }
            $supDebtByProject[$pid] = round($sum, 2);
        }

        $rows = $projects->map(function ($p) use (
            $contracts,
            $addValid,
            $payCollected,
            $addCollected,
            $costsPaid,
            $subDebtByProject,
            $supDebtByProject
        ) {
            $contractValue = round((float) ($contracts[$p->id] ?? 0) + (float) ($addValid[$p->id] ?? 0), 2);
            $collected = round((float) ($payCollected[$p->id] ?? 0) + (float) ($addCollected[$p->id] ?? 0), 2);
            $receivable = round(max(0.0, $contractValue - $collected), 2);
            $paid = round((float) ($costsPaid[$p->id] ?? 0), 2);
            $subPayable = round((float) ($subDebtByProject[$p->id] ?? 0), 2);
            $supPayable = round((float) ($supDebtByProject[$p->id] ?? 0), 2);
            $payable = round($subPayable + $supPayable, 2);
            $expectedProfit = round(($collected + $receivable) - $paid - $payable, 2);
            $fullName = $p->name ?: ($p->code ?: ('DA #' . $p->id));

            return [
                'project_id' => (int) $p->id,
                'code' => (string) ($p->code ?? ''),
                'name' => $fullName,
                'short_name' => mb_strlen($fullName) > 22 ? mb_substr($fullName, 0, 22) . '…' : $fullName,
                'status' => $p->status,
                'contract_value' => $contractValue,
                'collected' => $collected,
                'receivable' => $receivable,
                'paid' => $paid,
                'subcontractor_payable' => $subPayable,
                'supplier_payable' => $supPayable,
                'payable' => $payable,
                'expected_profit' => $expectedProfit,
                '_sort_weight' => max($collected, $paid + $payable, $contractValue),
            ];
        })
            ->filter(fn ($r) => $r['collected'] > 0 || $r['paid'] > 0 || $r['payable'] > 0 || $r['contract_value'] > 0)
            ->sortByDesc('_sort_weight')
            ->take(max(1, $limit))
            ->values()
            ->map(function ($r) {
                unset($r['_sort_weight']);
                return $r;
            });

        return [
            'projects' => $rows->all(),
            'totals' => [
                'collected' => round((float) $rows->sum('collected'), 2),
                'paid' => round((float) $rows->sum('paid'), 2),
                'payable' => round((float) $rows->sum('payable'), 2),
                'subcontractor_payable' => round((float) $rows->sum('subcontractor_payable'), 2),
                'supplier_payable' => round((float) $rows->sum('supplier_payable'), 2),
            ],
        ];
    }

    /**
     * BIỂU ĐỒ 3 (Ảnh 5): Chi phí vận hành công ty đã duyệt theo tháng (MM/YY).
     * - Phân nhóm theo danh mục động từ OperatingCostCategoryService (kèm màu & tổng từng loại + tổng toàn kỳ).
     * - Nếu $includePayroll = true: bổ sung chuỗi 'Lương thưởng' từ chi phí lương công ty (project_id IS NULL).
     * - Tính break_cap khi max tháng > 2.5x trung vị các tháng dương còn lại để vẽ vạch đứt (broken bar).
     */
    public function getMonthlyOperatingCostsChart(bool $includePayroll = false, int $months = 12): array
    {
        $now = Carbon::now();

        // Lấy danh sách chi phí công ty đã duyệt (loại trừ mua thiết bị liên kết equipment_purchase_id/equipment_id)
        $query = Cost::query()
            ->whereNull('project_id')
            ->where('status', 'approved')
            ->whereNull('equipment_purchase_id')
            ->whereNull('equipment_id')
            ->select(['amount', 'expense_category', 'payroll_id', 'cost_date', 'accountant_approved_at', 'created_at']);

        if (!$includePayroll) {
            $query->whereNull('payroll_id')
                ->where(function ($q) {
                    $q->whereNull('expense_category')
                        ->orWhere('expense_category', '!=', 'payroll');
                });
        }

        $rows = $query->toBase()->get();

        // Xác định khung tháng hiển thị
        $endMonth = $now->copy()->startOfMonth();
        $dataMonths = [];
        foreach ($rows as $row) {
            $ym = $this->extractYearMonth($row->cost_date ?? $row->accountant_approved_at ?? $row->created_at, $now);
            $dataMonths[$ym] = true;
        }
        if (!empty($dataMonths)) {
            $maxDataYm = max(array_keys($dataMonths));
            $latestDataMonth = Carbon::createFromFormat('Y-m', $maxDataYm)->startOfMonth();
            if ($latestDataMonth->gt($endMonth)) {
                $endMonth = $latestDataMonth;
            }
        }

        $displayMonths = [];
        $monthIndex = [];
        for ($i = max(1, $months) - 1; $i >= 0; $i--) {
            $m = $endMonth->copy()->subMonths($i);
            $ym = $m->format('Y-m');
            $monthIndex[$ym] = count($displayMonths);
            $displayMonths[] = $ym;
        }

        $labels = array_map(
            fn ($ym) => Carbon::createFromFormat('Y-m', $ym)->format('m/y'),
            $displayMonths
        );

        // Gom nhóm theo category key
        $buckets = [];
        foreach ($rows as $row) {
            $ym = $this->extractYearMonth($row->cost_date ?? $row->accountant_approved_at ?? $row->created_at, $now);
            if (!isset($monthIndex[$ym])) {
                continue;
            }
            $idx = $monthIndex[$ym];

            $isPayroll = !is_null($row->payroll_id) || $row->expense_category === 'payroll';
            $key = $isPayroll
                ? 'payroll'
                : (trim((string) ($row->expense_category ?? '')) !== '' ? (string) $row->expense_category : 'uncategorized');

            if (!isset($buckets[$key])) {
                $buckets[$key] = array_fill(0, count($displayMonths), 0.0);
            }
            $buckets[$key][$idx] = round($buckets[$key][$idx] + (float) $row->amount, 2);
        }

        // Thứ tự ưu tiên theo Settings động + payroll ở cuối nếu bật
        $orderedKeys = $this->resolveOrderedCategoryKeys(array_keys($buckets), $includePayroll);

        $series = [];
        $monthlyTotals = array_fill(0, count($displayMonths), 0.0);
        $grandTotal = 0.0;

        foreach ($orderedKeys as $key) {
            $data = $buckets[$key] ?? array_fill(0, count($displayMonths), 0.0);
            $catTotal = round(array_sum($data), 2);
            if ($catTotal <= 0 && !$this->isActiveDynamicCategory($key)) {
                continue;
            }

            foreach ($data as $i => $val) {
                $monthlyTotals[$i] = round($monthlyTotals[$i] + $val, 2);
            }
            $grandTotal = round($grandTotal + $catTotal, 2);

            $series[] = [
                'key' => $key,
                'label' => $key === 'payroll' ? 'Lương thưởng' : $this->categoryLabelFor($key),
                'color' => $key === 'payroll' ? '#8B5CF6' : $this->categoryColorFor($key),
                'data' => $data,
                'total' => $catTotal,
            ];
        }

        // Tính break_cap (vạch đứt khi max tháng > 2.5x trung vị các tháng dương còn lại)
        $breakCap = null;
        $outlierMonths = [];
        $positiveTotals = array_values(array_filter($monthlyTotals, fn ($v) => $v > 0));

        if (count($positiveTotals) >= 2) {
            sort($positiveTotals);
            $maxVal = end($positiveTotals);
            $remaining = array_slice($positiveTotals, 0, count($positiveTotals) - 1);
            $median = $this->median($remaining);

            if ($median > 0 && $maxVal > 2.5 * $median) {
                $rawCap = $median * 2.2;
                // Làm tròn đẹp lên bội số gần nhất (10 triệu / 1 triệu / 100k)
                $breakCap = $this->roundNiceCap($rawCap);
                // Đảm bảo breakCap vẫn nhỏ hơn maxVal để có tác dụng cắt cột
                if ($breakCap >= $maxVal * 0.92) {
                    $breakCap = round($median * 2.0, 2);
                }

                foreach ($monthlyTotals as $i => $val) {
                    if ($val > $breakCap) {
                        $outlierMonths[] = [
                            'index' => $i,
                            'month' => $displayMonths[$i],
                            'label' => $labels[$i],
                            'actual_total' => $val,
                        ];
                    }
                }
            }
        }

        return [
            'labels' => $labels,
            'months' => $displayMonths,
            'series' => $series,
            'monthly_totals' => $monthlyTotals,
            'grand_total' => $grandTotal,
            'include_payroll' => $includePayroll,
            'break_cap' => $breakCap,
            'outlier_months' => $outlierMonths,
        ];
    }

    /**
     * BIỂU ĐỒ 4 (Ảnh 6): Dòng tiền ròng lũy kế theo TỪNG NGÀY toàn công ty.
     * - Thu KH (KHÔNG tính góp vốn shareholders): ProjectPayment (paid/confirmed) + AdditionalCost (confirmed).
     * - Chi toàn công ty (CHỐNG CỘNG TRÙNG):
     *   + costs (approved, non-cancelled project hoặc project_id IS NULL, LOẠI TRỪ id IN exportedWarehouseCostIds)
     *   + material_bills (project_id IS NULL, approved)
     * - Lọc range: '1m' | '3m' | 'all' (giữ nguyên số dư lũy kế thực từ đầu lịch sử).
     */
    public function getDailyNetCashflowChart(string $range = 'all'): array
    {
        $normalizedRange = in_array($range, ['1m', '3m', 'all'], true) ? $range : 'all';
        $today = Carbon::today();
        $todayStr = $today->toDateString();
        $minSensibleDate = '2015-01-01';

        $projectIds = $this->resolveProjectIds(null);
        $exportedCostIds = $this->getExportedWarehouseCostIds();

        $dailyInMap = [];
        $dailyOutMap = [];
        $openingNetBeforeMinDate = 0.0;

        // 1. Thu KH: ProjectPayment (paid/confirmed)
        if (!empty($projectIds)) {
            $payments = ProjectPayment::query()
                ->whereIn('project_id', $projectIds)
                ->whereIn('status', ['paid', 'confirmed'])
                ->select(['amount', 'actual_amount', 'paid_date', 'confirmed_at', 'created_at'])
                ->toBase()
                ->get();

            foreach ($payments as $p) {
                $dateStr = $this->extractDateString($p->paid_date ?? $p->confirmed_at ?? $p->created_at, $today);
                $amt = (float) ($p->actual_amount !== null && (float) $p->actual_amount > 0 ? $p->actual_amount : $p->amount);
                if ($dateStr < $minSensibleDate) {
                    $openingNetBeforeMinDate += $amt;
                } else {
                    $dailyInMap[$dateStr] = ($dailyInMap[$dateStr] ?? 0.0) + $amt;
                }
            }

            // 2. Thu KH: AdditionalCost (confirmed)
            $addCosts = AdditionalCost::query()
                ->whereIn('project_id', $projectIds)
                ->where('status', 'confirmed')
                ->select(['amount', 'actual_amount', 'paid_date', 'confirmed_at', 'created_at'])
                ->toBase()
                ->get();

            foreach ($addCosts as $ac) {
                $dateStr = $this->extractDateString($ac->paid_date ?? $ac->confirmed_at ?? $ac->created_at, $today);
                $amt = (float) ($ac->actual_amount !== null && (float) $ac->actual_amount > 0 ? $ac->actual_amount : $ac->amount);
                if ($dateStr < $minSensibleDate) {
                    $openingNetBeforeMinDate += $amt;
                } else {
                    $dailyInMap[$dateStr] = ($dailyInMap[$dateStr] ?? 0.0) + $amt;
                }
            }
        }

        // 3. Chi toàn công ty: Costs (approved, loại trừ exportedWarehouseCostIds)
        $costsQuery = Cost::query()
            ->where('status', 'approved')
            ->where(function ($q) use ($projectIds) {
                $q->whereNull('project_id');
                if (!empty($projectIds)) {
                    $q->orWhereIn('project_id', $projectIds);
                }
            })
            ->select(['amount', 'cost_date', 'accountant_approved_at', 'created_at']);

        if (!empty($exportedCostIds)) {
            $costsQuery->whereNotIn('id', $exportedCostIds);
        }

        foreach ($costsQuery->toBase()->get() as $c) {
            $dateStr = $this->extractDateString($c->cost_date ?? $c->accountant_approved_at ?? $c->created_at, $today);
            $amt = (float) $c->amount;
            if ($dateStr < $minSensibleDate) {
                $openingNetBeforeMinDate -= $amt;
            } else {
                $dailyOutMap[$dateStr] = ($dailyOutMap[$dateStr] ?? 0.0) + $amt;
            }
        }

        // 4. Chi mua vật tư về kho công ty: MaterialBill (project_id IS NULL, approved)
        $warehouseBills = MaterialBill::query()
            ->whereNull('project_id')
            ->where('status', 'approved')
            ->select(['total_amount', 'bill_date', 'accountant_approved_at', 'created_at'])
            ->toBase()
            ->get();

        foreach ($warehouseBills as $b) {
            $dateStr = $this->extractDateString($b->bill_date ?? $b->accountant_approved_at ?? $b->created_at, $today);
            $amt = (float) $b->total_amount;
            if ($dateStr < $minSensibleDate) {
                $openingNetBeforeMinDate -= $amt;
            } else {
                $dailyOutMap[$dateStr] = ($dailyOutMap[$dateStr] ?? 0.0) + $amt;
            }
        }

        $eventDates = array_unique(array_merge(array_keys($dailyInMap), array_keys($dailyOutMap)));
        sort($eventDates);

        if (empty($eventDates)) {
            return [
                'range' => $normalizedRange,
                'current_net' => round($openingNetBeforeMinDate, 2),
                'total_in' => 0.0,
                'total_out' => 0.0,
                'negative_days_count' => 0,
                'deepest_negative_value' => null,
                'deepest_negative_date' => null,
                'deepest_negative_date_label' => null,
                'points' => [],
            ];
        }

        $startDate = Carbon::parse($eventDates[0])->startOfDay();
        $lastEventDate = Carbon::parse(end($eventDates))->startOfDay();
        $endDate = $lastEventDate->gt($today) ? $lastEventDate : $today->copy()->startOfDay();

        // Xác định ngưỡng ngày lọc theo range
        $filterStartStr = match ($normalizedRange) {
            '1m' => $endDate->copy()->subMonth()->toDateString(),
            '3m' => $endDate->copy()->subMonths(3)->toDateString(),
            default => $startDate->toDateString(),
        };

        $points = [];
        $runningNet = $openingNetBeforeMinDate;
        $totalIn = 0.0;
        $totalOut = 0.0;
        $negativeDaysCount = 0;
        $deepestNegativeValue = null;
        $deepestNegativeDate = null;
        $deepestNegativeDateLabel = null;

        $cursor = $startDate->copy();
        while ($cursor->lte($endDate)) {
            $dStr = $cursor->toDateString();
            $in = round($dailyInMap[$dStr] ?? 0.0, 2);
            $out = round($dailyOutMap[$dStr] ?? 0.0, 2);
            $dailyNet = round($in - $out, 2);
            $runningNet = round($runningNet + $dailyNet, 2);

            if ($dStr >= $filterStartStr) {
                $label = $cursor->format('d/m');
                $points[] = [
                    'date' => $dStr,
                    'label' => $label,
                    'daily_in' => $in,
                    'daily_out' => $out,
                    'daily_net' => $dailyNet,
                    'cumulative_net' => $runningNet,
                ];

                $totalIn = round($totalIn + $in, 2);
                $totalOut = round($totalOut + $out, 2);

                if ($runningNet < 0) {
                    $negativeDaysCount++;
                    if ($deepestNegativeValue === null || $runningNet < $deepestNegativeValue) {
                        $deepestNegativeValue = $runningNet;
                        $deepestNegativeDate = $dStr;
                        $deepestNegativeDateLabel = $label;
                    }
                }
            }

            $cursor->addDay();
        }

        $currentNet = !empty($points) ? $points[count($points) - 1]['cumulative_net'] : round($runningNet, 2);

        return [
            'range' => $normalizedRange,
            'current_net' => $currentNet,
            'total_in' => $totalIn,
            'total_out' => $totalOut,
            'negative_days_count' => $negativeDaysCount,
            'deepest_negative_value' => $deepestNegativeValue,
            'deepest_negative_date' => $deepestNegativeDate,
            'deepest_negative_date_label' => $deepestNegativeDateLabel,
            'points' => $points,
        ];
    }

    /**
     * Tổng hợp công nợ phải trả Nhà cung cấp (dùng chung cho Dashboard & Cashflow).
     */
    public function getSupplierPayablesSummary(?int $projectId = null): array
    {
        $excluded = ['draft', 'rejected', 'cancelled'];
        $scopeProject = fn ($q) => $projectId !== null
            ? $q->where('project_id', $projectId)
            : $q->where(fn ($sq) => $sq->whereNull('project_id')->orWhereHas('project', fn ($pq) => $pq->where('status', '!=', 'cancelled')));

        $bills = $scopeProject(MaterialBill::whereNotNull('supplier_id')->whereNotIn('status', $excluded))
            ->selectRaw('supplier_id, SUM(total_amount) as total')->groupBy('supplier_id')->pluck('total', 'supplier_id');
        $accepts = $scopeProject(SupplierAcceptance::whereNotNull('supplier_id')->whereNotIn('status', $excluded))
            ->selectRaw('supplier_id, SUM(accepted_amount) as total')->groupBy('supplier_id')->pluck('total', 'supplier_id');
        $costs = $scopeProject(Cost::whereNotNull('supplier_id')->whereNull('material_bill_id')->whereNotIn('status', $excluded))
            ->selectRaw('supplier_id, SUM(amount) as total')->groupBy('supplier_id')->pluck('total', 'supplier_id');

        $supplierIds = $bills->keys()->merge($accepts->keys())->merge($costs->keys())->unique();
        if ($supplierIds->isEmpty()) {
            return ['total' => 0.0, 'details' => []];
        }

        $paidBills = $scopeProject(MaterialBill::whereIn('supplier_id', $supplierIds)->where('status', 'approved'))
            ->selectRaw('supplier_id, SUM(total_amount) as total')->groupBy('supplier_id')->pluck('total', 'supplier_id');
        $paidCosts = $scopeProject(Cost::whereIn('supplier_id', $supplierIds)->whereNull('material_bill_id')->where('status', 'approved'))
            ->selectRaw('supplier_id, SUM(amount) as total')->groupBy('supplier_id')->pluck('total', 'supplier_id');
        $names = Supplier::whereIn('id', $supplierIds)->pluck('name', 'id');

        $details = $supplierIds->map(function ($id) use ($bills, $accepts, $costs, $paidBills, $paidCosts, $names) {
            $created = (float) ($bills[$id] ?? 0) + (float) ($accepts[$id] ?? 0) + (float) ($costs[$id] ?? 0);
            $paid = (float) ($paidBills[$id] ?? 0) + (float) ($paidCosts[$id] ?? 0);
            $totalQuote = max($created, $paid);
            $debt = max(0.0, $totalQuote - $paid);
            $name = $names[$id] ?? ('NCC #' . $id);
            return [
                'id' => 'ncc-' . $id,
                'name' => mb_strlen($name) > 25 ? mb_substr($name, 0, 25) . '...' : $name,
                'type' => 'NCC',
                'debt' => round($debt, 2),
                'paid' => round($paid, 2),
                'total_quote' => round($totalQuote, 2),
            ];
        })->filter(fn ($item) => $item['debt'] > 0)->sortByDesc('debt')->values();

        return ['total' => round((float) $details->sum('debt'), 2), 'details' => $details->toArray()];
    }

    /**
     * Tổng hợp công nợ phải trả Nhà thầu phụ (dùng chung cho Dashboard & Cashflow).
     */
    public function getSubcontractorPayablesSummary(?int $projectId = null): array
    {
        $query = Subcontractor::select('id', 'name', 'project_id', 'total_quote', 'total_paid')
            ->withSum(['payments as paid_sum' => fn ($q) => $q->whereIn('status', ['paid', 'accountant_confirmed'])], 'amount');

        if ($projectId !== null) {
            $query->where('project_id', $projectId);
        } else {
            $query->whereHas('project', fn ($q) => $q->where('status', '!=', 'cancelled'));
        }

        $details = $query->get()->map(function ($s) {
            $quote = (float) $s->total_quote;
            $paid = (float) ($s->paid_sum ?? 0);
            $debt = max(0.0, $quote - $paid);
            return [
                'id' => 'ntp-' . $s->id,
                'name' => mb_strlen($s->name) > 25 ? mb_substr($s->name, 0, 25) . '...' : $s->name,
                'type' => 'NTP',
                'debt' => round($debt, 2),
                'paid' => round($paid, 2),
                'total_quote' => round($quote, 2),
            ];
        })->filter(fn ($item) => $item['debt'] > 0)->sortByDesc('debt')->values();

        return ['total' => round((float) $details->sum('debt'), 2), 'details' => $details->toArray()];
    }

    /**
     * Phân bổ chi phí vận hành đã duyệt theo danh mục động (dùng cho Operations donut/breakdown).
     */
    public function getOperatingCostsByCategory(): array
    {
        $rows = Cost::query()
            ->whereNull('project_id')
            ->where('status', 'approved')
            ->whereNull('payroll_id')
            ->where(function ($q) {
                $q->whereNull('expense_category')
                    ->orWhere('expense_category', '!=', 'payroll');
            })
            ->whereNull('equipment_purchase_id')
            ->whereNull('equipment_id')
            ->selectRaw("COALESCE(NULLIF(expense_category, ''), 'uncategorized') as cat, SUM(amount) as total")
            ->groupBy('cat')
            ->pluck('total', 'cat')
            ->map(fn ($v) => round((float) $v, 2))
            ->toArray();

        return $rows;
    }

    /**
     * Trả map nhãn & màu danh mục chi phí vận hành động (từ OperatingCostCategoryService).
     */
    public function getOperatingCategoryMeta(): array
    {
        if ($this->categoryService) {
            return [
                'labels' => $this->categoryService->labelMap(),
                'colors' => $this->categoryService->colorMap(),
                'categories' => $this->categoryService->all(),
            ];
        }

        return [
            'labels' => [
                'opex' => 'Vận hành',
                'capex' => 'Mua tài sản / Thiết bị',
                'payroll' => 'Lương (lịch sử)',
                'uncategorized' => 'Chưa phân loại',
            ],
            'colors' => [
                'opex' => '#3B82F6',
                'capex' => '#1B4F72',
                'payroll' => '#8B5CF6',
                'uncategorized' => '#94A3B8',
            ],
            'categories' => [
                ['key' => 'opex', 'label' => 'Vận hành', 'color' => '#3B82F6', 'active' => true, 'sort_order' => 1],
                ['key' => 'capex', 'label' => 'Mua tài sản / Thiết bị', 'color' => '#1B4F72', 'active' => true, 'sort_order' => 2],
            ],
        ];
    }

    // ══════════════════════════════════════════════════════════════
    // INTERNAL HELPERS
    // ══════════════════════════════════════════════════════════════

    private function emptyDualChart(): array
    {
        return [
            'labels' => [],
            'months' => [],
            'monthly_collected' => [],
            'monthly_paid' => [],
            'monthly_net' => [],
            'cumulative_net' => [],
            'collected_cum' => [],
            'receivable_cum' => [],
            'paid_cum' => [],
            'subcontractor_payable_cum' => [],
            'supplier_payable_cum' => [],
            'summary' => [
                'collected' => 0.0,
                'receivable' => 0.0,
                'paid' => 0.0,
                'subcontractor_payable' => 0.0,
                'supplier_payable' => 0.0,
                'cumulative_net' => 0.0,
            ],
        ];
    }

    private function extractYearMonth($rawDate, Carbon $fallback): string
    {
        return substr($this->extractDateString($rawDate, $fallback), 0, 7);
    }

    private function extractDateString($rawDate, Carbon $fallback): string
    {
        if (empty($rawDate)) {
            return $fallback->toDateString();
        }
        if ($rawDate instanceof Carbon) {
            return $rawDate->toDateString();
        }
        $str = trim((string) $rawDate);
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $str, $m)) {
            return $m[0];
        }
        try {
            return Carbon::parse($str)->toDateString();
        } catch (\Throwable $e) {
            return $fallback->toDateString();
        }
    }

    private function resolveOrderedCategoryKeys(array $presentKeys, bool $includePayroll): array
    {
        $ordered = [];
        if ($this->categoryService) {
            foreach ($this->categoryService->all() as $cat) {
                $k = (string) ($cat['key'] ?? '');
                if ($k !== '' && $k !== 'payroll' && !in_array($k, $ordered, true)) {
                    $ordered[] = $k;
                }
            }
        } else {
            $ordered = ['opex', 'capex'];
        }

        foreach ($presentKeys as $k) {
            if ($k !== 'payroll' && !in_array($k, $ordered, true)) {
                $ordered[] = $k;
            }
        }

        if ($includePayroll && in_array('payroll', $presentKeys, true)) {
            $ordered[] = 'payroll';
        }

        return $ordered;
    }

    private function isActiveDynamicCategory(string $key): bool
    {
        if ($key === 'payroll' || $key === 'uncategorized') {
            return false;
        }
        if ($this->categoryService) {
            return in_array($key, $this->categoryService->activeKeys(), true);
        }
        return in_array($key, ['opex', 'capex'], true);
    }

    private function categoryLabelFor(?string $key): string
    {
        if (!$key || $key === 'uncategorized') {
            return 'Chưa phân loại';
        }
        if ($this->categoryService) {
            return $this->categoryService->labelFor($key);
        }
        return match ($key) {
            'opex' => 'Vận hành',
            'capex' => 'Mua tài sản / Thiết bị',
            'payroll' => 'Lương (lịch sử)',
            default => ucfirst(str_replace('_', ' ', $key)),
        };
    }

    private function categoryColorFor(?string $key): string
    {
        if (!$key || $key === 'uncategorized') {
            return '#94A3B8';
        }
        if ($this->categoryService) {
            return $this->categoryService->colorFor($key);
        }
        return match ($key) {
            'opex' => '#3B82F6',
            'capex' => '#1B4F72',
            'payroll' => '#8B5CF6',
            default => '#0EA5E9',
        };
    }

    private function median(array $sortedNumbers): float
    {
        $n = count($sortedNumbers);
        if ($n === 0) {
            return 0.0;
        }
        $mid = intdiv($n, 2);
        if ($n % 2 === 1) {
            return (float) $sortedNumbers[$mid];
        }
        return ((float) $sortedNumbers[$mid - 1] + (float) $sortedNumbers[$mid]) / 2.0;
    }

    private function roundNiceCap(float $val): float
    {
        if ($val <= 0) {
            return 0.0;
        }
        $magnitude = pow(10, floor(log10($val)));
        $step = $magnitude >= 10000000 ? 10000000 : ($magnitude >= 1000000 ? 1000000 : max(100000, $magnitude / 2));
        return (float) (ceil($val / $step) * $step);
    }
}
