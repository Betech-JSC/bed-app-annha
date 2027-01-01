<template>
  <Head title="Báo cáo tổng quan dự án" />

  <PageHeader
    title="Báo Cáo Tổng Quan Dự Án"
    subtitle="Tổng hợp tiến độ, giá trị hợp đồng, dòng tiền, công nợ & hiệu quả tài chính toàn danh mục dự án"
  >
    <template #actions>
      <div class="flex items-center gap-2.5 flex-wrap">
        <a-select
          v-model:value="localFilters.months"
          style="width: 145px;"
          size="middle"
          @change="applyFilters"
        >
          <a-select-option :value="6">6 tháng gần nhất</a-select-option>
          <a-select-option :value="12">12 tháng gần nhất</a-select-option>
          <a-select-option :value="24">24 tháng gần nhất</a-select-option>
        </a-select>
        <a-button
          v-if="can('project.view')"
          type="primary"
          size="middle"
          class="rounded-xl"
          style="background: linear-gradient(135deg, #1B4F72, #2E86C1);"
          @click="router.visit('/projects')"
        >
          <template #icon><ProjectOutlined /></template>
          Quản lý dự án
        </a-button>
      </div>
    </template>
  </PageHeader>

  <!-- KPI Row 1: Portfolio Financials -->
  <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 mb-4">
    <StatCard
      :value="fmtShort(stats.validContractTotal)"
      label="Tổng giá trị hợp đồng"
      :icon="DollarOutlined"
      variant="primary"
      format="text"
      :subtext="`${stats.totalProjects || 0} dự án`"
      :tooltip="`Tổng giá trị hợp đồng hiệu lực: ${fmtVnd(stats.validContractTotal)}`"
    />
    <StatCard
      :value="fmtShort(stats.paidPayments)"
      label="Thực thu khách hàng"
      :icon="CheckCircleOutlined"
      variant="success"
      format="text"
      :subtext="`Phải thu: ${fmtShort(stats.totalReceivables)}`"
      :tooltip="`Đã thu KH: ${fmtVnd(stats.paidPayments)} | Nợ phải thu KH: ${fmtVnd(stats.totalReceivables)}`"
    />
    <StatCard
      :value="fmtShort(stats.totalCosts)"
      label="Thực chi dự án"
      :icon="BankOutlined"
      variant="warning"
      format="text"
      :subtext="`Phải trả: ${fmtShort(stats.totalPayables)}`"
      :tooltip="`Chi phí dự án đã duyệt: ${fmtVnd(stats.totalCosts)} | Công nợ phải trả NTP+NCC: ${fmtVnd(stats.totalPayables)}`"
    />
    <StatCard
      :value="fmtShort(stats.expectedProfit)"
      label="Lợi nhuận ước tính DA"
      :icon="(stats.expectedProfit || 0) >= 0 ? RiseOutlined : FallOutlined"
      :variant="(stats.expectedProfit || 0) >= 0 ? 'success' : 'danger'"
      format="text"
      :subtext="`Biên ${stats.expectedProfitMargin ?? 0}%`"
      :tooltip="`Lợi nhuận ước tính toàn danh mục: ${fmtVnd(stats.expectedProfit)}`"
    />
  </div>

  <!-- KPI Row 2: Status & Cashflow -->
  <div class="grid grid-cols-2 xl:grid-cols-4 gap-4 mb-8">
    <StatCard
      :value="stats.activeProjects || 0"
      label="Đang thi công"
      :icon="ThunderboltOutlined"
      variant="primary"
      :subtext="`Tiến độ TB: ${stats.averageProgress ?? 0}%`"
    />
    <StatCard
      :value="stats.completedProjects || 0"
      label="Đã hoàn thành"
      :icon="CheckCircleOutlined"
      variant="success"
    />
    <StatCard
      :value="stats.planningProjects || 0"
      label="Lên kế hoạch"
      :icon="ClockCircleOutlined"
      variant="accent"
    />
    <StatCard
      :value="fmtShort(stats.netCashFlow)"
      label="Dòng tiền ròng DA"
      :icon="(stats.netCashFlow || 0) >= 0 ? RiseOutlined : FallOutlined"
      :variant="(stats.netCashFlow || 0) >= 0 ? 'success' : 'danger'"
      format="text"
      :tooltip="`Dòng tiền ròng dự án: ${fmtVnd(stats.netCashFlow)} | Toàn công ty: ${fmtVnd(stats.companyNetCashFlow)}`"
    />
  </div>

  <!-- Charts -->
  <div class="space-y-6 mb-8">
    <ProjectCashflowDualChart
      :data="projectCashflowDual || {}"
      title="1. Dòng tiền dự án 2 tầng (Toàn danh mục)"
    />

    <ProjectOverviewComparisonChart
      :data="perProjectOverview || {}"
      title="2. So sánh Thu — Chi — Công nợ theo từng công trình"
    />

    <ProjectOverviewCharts
      :charts="overviewCharts || {}"
      @filter-status="toggleStatusFilter"
      @open-project="goToProject"
    />
  </div>

  <!-- Executive Financial Summary Table -->
  <div class="crm-content-card mb-8">
    <div class="crm-content-card__header flex-wrap gap-3">
      <div>
        <h3 class="crm-content-card__title">Bảng tổng hợp tài chính & tiến độ theo dự án</h3>
        <p class="crm-content-card__subtitle">
          Hiển thị {{ filteredProjects.length }} / {{ (projects || []).length }} dự án — Nhấn vào tên dự án để xem chi tiết
        </p>
      </div>
      <div class="flex flex-wrap items-center gap-2.5">
        <a-input-search
          v-model:value="localFilters.search"
          placeholder="Tìm mã hoặc tên dự án..."
          style="width: 230px;"
          allow-clear
          @search="applyFilters"
          @pressEnter="applyFilters"
        />
        <a-select
          v-model:value="localFilters.status"
          placeholder="Trạng thái"
          style="width: 160px;"
          allow-clear
          @change="applyFilters"
        >
          <a-select-option value="">Tất cả trạng thái</a-select-option>
          <a-select-option value="planning">Lên kế hoạch</a-select-option>
          <a-select-option value="in_progress">Đang thi công</a-select-option>
          <a-select-option value="completed">Hoàn thành</a-select-option>
          <a-select-option value="cancelled">Đã hủy</a-select-option>
        </a-select>
        <a-select
          v-model:value="healthFilter"
          placeholder="Sức khỏe tài chính"
          style="width: 165px;"
          allow-clear
        >
          <a-select-option value="">Mọi mức sức khỏe</a-select-option>
          <a-select-option value="danger">Vượt ngân sách</a-select-option>
          <a-select-option value="warning">Cận biên</a-select-option>
          <a-select-option value="healthy">An toàn</a-select-option>
        </a-select>
      </div>
    </div>

    <a-table
      :columns="columns"
      :data-source="filteredProjects"
      :pagination="{ pageSize: 15, showSizeChanger: true, showTotal: (t) => `Tổng ${t} dự án` }"
      row-key="id"
      class="crm-table"
      :scroll="{ x: 1200 }"
      size="middle"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'name'">
          <div class="cursor-pointer group" @click="goToProject(record)">
            <div class="font-semibold text-slate-800 text-sm group-hover:text-[#1B4F72] transition-colors">
              {{ record.name }}
            </div>
            <div class="flex items-center gap-1.5 text-xs text-slate-400 mt-0.5 flex-wrap">
              <span class="font-mono font-medium text-slate-500">{{ record.code }}</span>
              <span v-if="record.customer_name">• KH: {{ record.customer_name }}</span>
              <span v-if="record.manager_name">• QL: {{ record.manager_name }}</span>
            </div>
          </div>
        </template>

        <template v-else-if="column.key === 'status'">
          <a-tag :color="statusColor(record.status)" class="rounded-full px-2.5 text-xs font-medium">
            {{ statusLabel(record.status) }}
          </a-tag>
        </template>

        <template v-else-if="column.key === 'progress'">
          <div style="min-width: 110px;">
            <div class="flex justify-between text-xs mb-1">
              <span class="text-slate-500">Tiến độ</span>
              <span class="font-bold text-slate-700">{{ Math.round(record.progress || 0) }}%</span>
            </div>
            <a-progress
              :percent="Math.min(100, Math.round(record.progress || 0))"
              :size="5"
              :show-info="false"
              :stroke-color="(record.progress || 0) >= 80 ? '#10B981' : '#1B4F72'"
            />
          </div>
        </template>

        <template v-else-if="column.key === 'contract_value'">
          <div class="text-right font-semibold text-slate-800 text-sm">
            {{ fmtVnd(record.contract_value) }}
          </div>
        </template>

        <template v-else-if="column.key === 'collected'">
          <div class="text-right">
            <div class="font-semibold text-emerald-700 text-sm">{{ fmtVnd(record.collected) }}</div>
            <div v-if="(record.receivable || 0) > 0" class="text-[11px] text-sky-700">
              Phải thu: {{ fmtShort(record.receivable) }}
            </div>
          </div>
        </template>

        <template v-else-if="column.key === 'paid_costs'">
          <a-tooltip
            :title="`Đã chi: ${fmtVnd(record.paid_costs)} | Phải trả NTP: ${fmtVnd(record.subcontractor_payable)} | Phải trả NCC: ${fmtVnd(record.supplier_payable)}`"
          >
            <div class="text-right">
              <div class="font-semibold text-[#1B4F72] text-sm">{{ fmtVnd(record.paid_costs) }}</div>
              <div v-if="(record.payable || 0) > 0" class="text-[11px] text-rose-600 font-medium">
                Phải trả: {{ fmtShort(record.payable) }}
              </div>
            </div>
          </a-tooltip>
        </template>

        <template v-else-if="column.key === 'budget'">
          <div style="min-width: 115px;">
            <div class="flex justify-between text-xs mb-1">
              <span class="text-slate-500">{{ record.budget_total > 0 ? fmtShort(record.budget_total) : 'Chưa lập' }}</span>
              <span
                class="font-bold"
                :class="(record.budget_usage_pct || 0) > 100 ? 'text-rose-600' : (record.budget_usage_pct || 0) >= 85 ? 'text-amber-600' : 'text-slate-700'"
              >
                {{ record.budget_total > 0 ? `${record.budget_usage_pct ?? 0}%` : '—' }}
              </span>
            </div>
            <a-progress
              v-if="record.budget_total > 0"
              :percent="Math.min(100, Math.round(record.budget_usage_pct || 0))"
              :size="5"
              :show-info="false"
              :stroke-color="(record.budget_usage_pct || 0) > 100 ? '#EF4444' : (record.budget_usage_pct || 0) >= 85 ? '#F59E0B' : '#10B981'"
            />
          </div>
        </template>

        <template v-else-if="column.key === 'expected_profit'">
          <div class="text-right">
            <div
              class="font-bold text-sm"
              :class="(record.expected_profit || 0) >= 0 ? 'text-emerald-700' : 'text-rose-600'"
            >
              {{ fmtVnd(record.expected_profit) }}
            </div>
            <div class="flex items-center justify-end gap-1.5 mt-0.5">
              <span class="text-[11px] text-slate-500">{{ record.expected_margin ?? 0 }}%</span>
              <a-tag :color="healthColor(record.financial_health)" class="rounded-md text-[10px] m-0">
                {{ healthLabel(record.financial_health) }}
              </a-tag>
            </div>
          </div>
        </template>
      </template>
    </a-table>
  </div>
</template>

<script setup>
import { reactive, ref, computed, watch } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import CrmLayout from '@/Layouts/CrmLayout.vue'
import PageHeader from '@/Components/Crm/PageHeader.vue'
import StatCard from '@/Components/Crm/StatCard.vue'
import ProjectCashflowDualChart from '@/Components/Crm/Charts/ProjectCashflowDualChart.vue'
import ProjectOverviewComparisonChart from '@/Components/Crm/Charts/ProjectOverviewComparisonChart.vue'
import ProjectOverviewCharts from '@/Pages/Crm/Projects/ProjectOverviewCharts.vue'
import {
  ProjectOutlined,
  DollarOutlined,
  CheckCircleOutlined,
  BankOutlined,
  RiseOutlined,
  FallOutlined,
  ThunderboltOutlined,
  ClockCircleOutlined,
} from '@ant-design/icons-vue'

defineOptions({ layout: CrmLayout })

const props = defineProps({
  stats: { type: Object, default: () => ({}) },
  projectCashflowDual: { type: Object, default: () => ({}) },
  perProjectOverview: { type: Object, default: () => ({}) },
  overviewCharts: { type: Object, default: () => ({}) },
  projects: { type: Array, default: () => [] },
  filters: { type: Object, default: () => ({}) },
})

const page = usePage()
const can = (perm) => {
  const user = page.props.auth?.user
  if (!user) return false
  if (user.super_admin) return true
  return user.permissions?.includes(perm) || false
}

const localFilters = reactive({
  status: props.filters?.status || '',
  search: props.filters?.search || '',
  months: Number(props.filters?.months || 12),
})

watch(() => props.filters, (f) => {
  if (!f) return
  localFilters.status = f.status || ''
  localFilters.search = f.search || ''
  localFilters.months = Number(f.months || 12)
}, { deep: true })

const healthFilter = ref('')

const applyFilters = () => {
  const params = {}
  if (localFilters.status) params.status = localFilters.status
  if (localFilters.search) params.search = localFilters.search
  if (localFilters.months && localFilters.months !== 12) params.months = localFilters.months
  router.get('/reports/projects', params, { preserveState: true, preserveScroll: true })
}

const toggleStatusFilter = (statusKey) => {
  localFilters.status = localFilters.status === statusKey ? '' : statusKey
  applyFilters()
}

const goToProject = (record) => {
  const id = record?.id || record?.project_id
  if (id) router.visit(`/projects/${id}`)
}

const filteredProjects = computed(() => {
  const list = props.projects || []
  if (!healthFilter.value) return list
  return list.filter((p) => {
    const h = p.financial_health || 'healthy'
    if (healthFilter.value === 'healthy') return h !== 'danger' && h !== 'warning'
    return h === healthFilter.value
  })
})

const fmtVnd = (v) =>
  new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND', maximumFractionDigits: 0 }).format(Number(v || 0))

const fmtShort = (v) => {
  const num = Number(v || 0)
  const abs = Math.abs(num)
  const sign = num < 0 ? '-' : ''
  if (abs >= 1e9) return `${sign}${(abs / 1e9).toFixed(2)} tỷ`
  if (abs >= 1e6) return `${sign}${(abs / 1e6).toFixed(0)} tr`
  if (abs >= 1e3) return `${sign}${(abs / 1e3).toFixed(0)}k`
  return `${num}₫`
}

const statusLabel = (s) => ({
  planning: 'Lên kế hoạch',
  in_progress: 'Đang thi công',
  completed: 'Hoàn thành',
  suspended: 'Tạm dừng',
  cancelled: 'Đã hủy',
})[s] || s || '—'

const statusColor = (s) => ({
  planning: 'blue',
  in_progress: 'processing',
  completed: 'success',
  suspended: 'warning',
  cancelled: 'error',
})[s] || 'default'

const healthLabel = (h) => ({
  danger: 'Vượt NS',
  warning: 'Cận biên',
  safe: 'An toàn',
  healthy: 'An toàn',
})[h] || 'An toàn'

const healthColor = (h) => ({
  danger: 'red',
  warning: 'orange',
  safe: 'green',
  healthy: 'green',
})[h] || 'green'

const columns = [
  { title: 'Dự án', key: 'name', width: 270, fixed: 'left' },
  { title: 'Trạng thái', key: 'status', width: 130 },
  { title: 'Tiến độ', key: 'progress', width: 140 },
  { title: 'Giá trị HĐ', key: 'contract_value', align: 'right', width: 145, sorter: (a, b) => (a.contract_value || 0) - (b.contract_value || 0) },
  { title: 'Thu KH / Phải thu', key: 'collected', align: 'right', width: 155, sorter: (a, b) => (a.collected || 0) - (b.collected || 0) },
  { title: 'Chi DA / Phải trả', key: 'paid_costs', align: 'right', width: 155, sorter: (a, b) => (a.paid_costs || 0) - (b.paid_costs || 0) },
  { title: 'Ngân sách', key: 'budget', width: 140 },
  { title: 'LN ước tính', key: 'expected_profit', align: 'right', width: 165, sorter: (a, b) => (a.expected_profit || 0) - (b.expected_profit || 0) },
]
</script>
