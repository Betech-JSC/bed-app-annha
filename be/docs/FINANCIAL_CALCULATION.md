# Tài liệu Logic Tính Toán Tài Chính & Dòng Tiền (SSOT)

## 1. Single Source of Truth (SSOT)

**`App\Services\CashflowAnalyticsService`** là Single Source of Truth (SSOT) cho toàn bộ công thức Dòng tiền, KPI Tài chính, Lợi nhuận ước tính, Công nợ phải thu/phải trả và 4 Biểu đồ phân tích trên Web CRM, Mobile App và Zalo Bot.

Các service tài chính kế thừa (`FinancialCalculationService`, `FinanceService`, `CompanyFinancialReportService`, `ProjectReportingService`, `OperationQueryService`) đã được đồng bộ theo cùng quy tắc lọc chứng từ Kế toán xác nhận và chống cộng trùng vật tư kho của `CashflowAnalyticsService`.

---

## 2. Quy Tắc Hạch Toán Cốt Lõi

### 2.1 Chỉ tính chứng từ Kế toán đã xác nhận
- **Chi phí (`costs`)**: `status = 'approved'`.
- **Hóa đơn vật tư kho (`material_bills`)**: `status = 'approved'`.
- **Thu khách hàng theo đợt (`project_payments`)**: `status IN ('paid', 'confirmed')`, giá trị thực thu lấy `COALESCE(NULLIF(actual_amount, 0), amount)`. **Không** tính `customer_paid` (chưa Kế toán xác nhận).
- **Thu phát sinh hợp đồng (`additional_costs`)**: `status = 'confirmed'`, giá trị thực thu lấy `COALESCE(NULLIF(actual_amount, 0), amount)`.
- **Giá trị hợp đồng hợp lệ (`validContractTotal`)**: `Contract::whereNotIn('status', ['rejected', 'cancelled'])` + `AdditionalCost::whereIn('status', ['approved', 'confirmed', 'customer_paid'])`.
- **Thanh toán nhà thầu phụ (`subcontractor_payments`)**: `status IN ('paid', 'accountant_confirmed')`. **Không** tính `approved` chưa chi.
- **Góp vốn cổ đông (`shareholders`)**: Tuyệt đối **không** cộng vào Thực thu khách hàng hay Dòng tiền ròng (`netCashFlow`, `companyNetCashFlow`, `dailyNetCashflow`).

### 2.2 Lợi nhuận ước tính Realtime (`expectedProfit`)
```text
paidPayments     = ProjectPayment(paid, confirmed) + AdditionalCost(confirmed)
totalReceivables = max(0, validContractTotal - paidPayments)
totalPayables    = totalSupplierDebt + totalSubcontractorDebt
expectedProfit   = (paidPayments + totalReceivables) - projectCosts - totalPayables
expectedMargin   = expectedProfit / (paidPayments + totalReceivables) * 100
```

### 2.3 Chống cộng trùng vật tư kho công ty (Warehouse Dedup)
- Khi mua vật tư về kho công ty (`material_bills.project_id IS NULL, status = 'approved'`), không tạo trùng `Cost` công ty.
- Khi xuất vật tư từ kho sang dự án (`material_transactions.type = 'export', project_id IS NULL, status = 'approved'`), hệ thống sinh `Cost` gắn với dự án (`project_id = target_project_id`) và lưu `material_transactions.cost_id = $cost->id`.
- **Ở tầng 1 dự án**: tính đủ `projectCosts` (bao gồm chi phí vật tư xuất kho sang dự án).
- **Ở tầng thực chi toàn công ty**:
  - `exportedWarehouseCostIds = CashflowAnalyticsService::getExportedWarehouseCostIds()`
  - `totalCompanyActualOutflow = SUM(approved costs WHERE id NOT IN exportedWarehouseCostIds) + SUM(approved warehouse material_bills)`
  - `warehouseInventoryCosts = max(0, warehouseBillsApproved - warehouseExportsApproved)`

### 2.4 Tách Lương Công Ty & Không Cộng Trùng CAPEX / Mua Tài Sản
- **Lương công ty (`payrollCosts`)**: `Cost::companyPayroll()` (`project_id IS NULL` và `payroll_id IS NOT NULL OR expense_category = 'payroll'`), quản lý riêng tại module HR Payroll (`/hr/payrolls`). Các endpoint `CompanyCost` (CRM & API) dùng `Cost::operatingCompanyCosts()` và chặn toàn bộ thao tác xem/sửa/duyệt/xóa phiếu lương (`404`).
- **Chi phí vận hành (`operatingCosts`)**: `project_id IS NULL`, `status = 'approved'`, `payroll_id IS NULL`, `equipment_purchase_id IS NULL`, `equipment_id IS NULL`, và `expense_category IS NULL OR expense_category NOT IN ('payroll', 'capex')`.
- **Chi phí mua tài sản (`assetPurchaseCosts`)**: đọc duy nhất từ `costs` (`status = 'approved'`) có `equipment_purchase_id IS NOT NULL`, `equipment_id IS NOT NULL`, hoặc (`project_id IS NULL AND expense_category = 'capex'`). Không cộng thêm `equipment_purchases.total_amount`.
- **Danh mục chi phí vận hành động**: cấu hình qua `OperatingCostCategoryService` (`settings.key = 'operating_cost_categories'`); chi phí công ty lưu `cost_group_id = null` và dùng `expense_category`.

---

## 3. Hệ Thống 4 Biểu Đồ Phân Tích (`CashflowAnalyticsService`)

1. **Biểu đồ 1 — Dòng tiền dự án 2 tầng (`getProjectCashflowDualChart`)**:
   - Tầng trên: `monthly_net` (bar xanh/đỏ) + `cumulative_net` (line lũy kế có nhãn giá trị).
   - Tầng dưới: 2 cột chồng cạnh nhau mỗi tháng — Trái (`collected_cum + receivable_cum`), Phải (`paid_cum + subcontractor_payable_cum + supplier_payable_cum`) có nhãn tổng trên đầu cột.
   - Hiển thị tại: `/dashboard`, `/projects`, `/projects/{id}` (tab Tài chính).
2. **Biểu đồ 2 — Tổng quan thu - chi - công nợ theo công trình (`getPerProjectOverviewChart`)**:
   - Cột trái: Đã thu KH (`collected`); Cột phải chồng: Đã thanh toán (`paid`) + Công nợ phải trả (`payable`).
   - Hiển thị tại: `/dashboard`, `/projects`.
3. **Biểu đồ 3 — `1. Chi phí vận hành theo tháng` (`getMonthlyOperatingCostsChart`)**:
   - Cột chồng theo danh mục động từ `OperatingCostCategoryService`, hỗ trợ bật/tắt gộp lương (`include_payroll`), đơn vị `triệu đồng`.
   - Hiển thị tại: `/operations`.
4. **Biểu đồ 4 — `2. Dòng tiền ròng theo ngày` (`getDailyNetCashflowChart`)**:
   - Step area chart theo ngày (`1m | 3m | all`), tô xanh phần dương / đỏ phần âm, tự động cảnh báo số ngày âm & mức âm sâu nhất.
   - Hiển thị tại: `/operations`.

---

## 4. Mobile App API Endpoints (Sanctum + RBAC)

| Endpoint | Permission | Mô tả |
|---|---|---|
| `GET /api/operations/dashboard` | `operations.dashboard.view` | Tổng hợp dòng tiền vận hành, `expected_profit`, `expected_profit_margin`, `valid_contract_total`, `total_receivables`, `total_payables`, Biểu đồ 3 & 4 |
| `GET /api/finance/dashboard` | `finance.view` | `{ summary, project_cashflow_dual, per_project_overview }` (params: `project_id?`, `months?=12`, `limit?=15`) |
| `GET /api/projects/{projectId}/cash-flow-dual` | `finance.view` (project) | `{ summary, chart }` cho Biểu đồ 1 của 1 dự án (params: `months?=12`) |
| `GET /api/company-costs/categories` | `company_cost.view` | `{ active, all, label_map, color_map }` từ `OperatingCostCategoryService` |
| `GET /api/projects/{projectId}/cash-flow` | `finance.view` (project) | Dòng tiền dự án kế thừa (đã đồng bộ `AdditionalCost` confirmed & `actual_amount`) |
| `GET /api/projects/{projectId}/profit-loss` | `finance.view` (project) | P/L dự án (đã đồng bộ `AdditionalCost` confirmed & `subcontractor_payments` chỉ tính `paid`/`accountant_confirmed`) |
| `GET /api/company-financial-reports/summary` | `company_financial.view` | Báo cáo tài chính toàn công ty (đã đồng bộ `paid`/`confirmed`, `AdditionalCost`, và chống cộng trùng xuất kho) |
