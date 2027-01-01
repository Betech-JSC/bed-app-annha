<template>
  <Head title="Báo cáo tổng quan dòng tiền" />

  <PageHeader
    title="Báo Cáo Tổng Quan Dòng Tiền"
    subtitle="Dashboard dòng tiền theo ngày, dòng tiền dự án, chi phí vận hành, lương, nguồn vốn & tài sản công ty"
  >
    <template #actions>
      <div class="flex items-center gap-2.5 flex-wrap">
        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200/70">
          <span class="w-1.5 h-1.5 rounded-full bg-emerald-500" :class="isPolling ? 'animate-ping' : ''"></span>
          Cập nhật lúc {{ lastUpdatedText }}
        </span>
        <a-button size="middle" class="rounded-xl" :loading="isPolling" @click="refreshNow">
          <template #icon><ReloadOutlined /></template>
          Làm mới
        </a-button>
        <a-button
          v-if="can('shareholder.view')"
          type="primary"
          size="middle"
          class="rounded-xl"
          style="background: linear-gradient(135deg, #1B4F72, #2E86C1);"
          @click="router.visit('/operations/shareholders')"
        >
          <template #icon><TeamOutlined /></template>
          Cổ đông
        </a-button>
        <a-button v-if="can('company_asset.view')" size="middle" class="rounded-xl" @click="router.visit('/operations/assets')">
          <template #icon><ToolOutlined /></template>
          Tài sản
        </a-button>
      </div>
    </template>
  </PageHeader>

  <!-- ═══ Stats Row 1: Dòng tiền ròng, Lợi nhuận ước tính, Chi phí vận hành & Chi phí lương ═══ -->
  <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-4 text-xs font-medium">
    <StatCard
      :value="fmtCurrencyShort(liveStats.companyNetCashFlow)"
      label="Dòng tiền ròng công ty"
      :icon="(liveStats.companyNetCashFlow || 0) >= 0 ? RiseOutlined : FallOutlined"
      :variant="(liveStats.companyNetCashFlow || 0) >= 0 ? 'success' : 'danger'"
      format="text"
      :tooltip="`Thu KH (${fmtCurrency(liveStats.paidPayments)}) − Tổng chi công ty chống trùng (không tính góp vốn)`"
    />
    <StatCard
      :value="fmtCurrencyShort(expectedProfitVal)"
      label="Lợi nhuận ước tính"
      :icon="expectedProfitVal >= 0 ? RiseOutlined : FallOutlined"
      :variant="expectedProfitVal >= 0 ? 'success' : 'danger'"
      format="text"
      :subtext="expectedProfitSubtext"
      :tooltip="`Lợi nhuận ước tính: ${fmtCurrency(expectedProfitVal)} (Biên ${expectedProfitMarginVal}%) | HĐ: ${fmtCurrency(validContractTotalVal)} | Công nợ phải trả: ${fmtCurrency(totalPayablesVal)}`"
    />
    <StatCard
      :value="fmtCurrencyShort(liveStats.totalOperatingCosts)"
      label="Chi phí vận hành"
      :icon="ShopOutlined"
      variant="danger"
      format="text"
      :tooltip="`Chi phí vận hành đã duyệt (tách riêng Lương & Mua tài sản): ${fmtCurrency(liveStats.totalOperatingCosts)}`"
    />
    <StatCard
      :value="fmtCurrencyShort(liveStats.payrollCosts)"
      label="Chi phí lương"
      :icon="TeamOutlined"
      variant="accent"
      format="text"
      :tooltip="`Chi phí lương công ty đã duyệt (quản lý bên Nhân sự /hr/payrolls): ${fmtCurrency(liveStats.payrollCosts)}`"
    />
  </div>

  <!-- ═══ Stats Row 2: Chi phí dự án, Vốn góp & Tài sản ═══ -->
  <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-8 text-xs font-medium">
    <StatCard
      :value="fmtCurrencyShort(liveStats.totalProjectCosts)"
      label="Chi phí dự án"
      :icon="ProjectOutlined"
      variant="warning"
      format="text"
      :tooltip="`Tổng chi phí dự án đã duyệt: ${fmtCurrency(liveStats.totalProjectCosts)}`"
    />
    <StatCard
      :value="fmtCurrencyShort(liveStats.totalCapital)"
      label="Tổng vốn góp"
      :icon="BankOutlined"
      variant="primary"
      format="text"
      :tooltip="`Tổng vốn góp cổ đông (không cộng vào dòng tiền thu KH): ${fmtCurrency(liveStats.totalCapital)}`"
    />
    <StatCard
      :value="fmtCurrencyShort(liveStats.totalAssetValue)"
      label="Tài sản hiện có"
      :icon="ToolOutlined"
      variant="success"
      format="text"
      :tooltip="`Giá trị tài sản hiện tại: ${fmtCurrency(liveStats.totalAssetValue)} | Chi mua tài sản đã duyệt: ${fmtCurrency(liveStats.assetPurchaseCosts)}`"
    />
  </div>

  <!-- ═══ BIỂU ĐỒ 1: Chi phí vận hành theo tháng (có vạch cắt & toggle Lương) ═══ -->
  <div class="mb-8">
    <OperatingCostMonthlyChart
      title="1. Chi phí vận hành theo tháng"
      subtitle="Phân loại theo phiếu chi trên CRM mà kế toán đã xác nhận. Đơn vị: triệu đồng"
      :data="liveOperatingCostMonthly"
      :include-payroll="includePayroll"
      :loading="chartRefreshing"
      @update:include-payroll="onIncludePayrollChange"
    />
  </div>

  <!-- ═══ BIỂU ĐỒ 2: Dòng tiền ròng theo ngày ═══ -->
  <div class="mb-8">
    <DailyNetCashflowChart
      title="2. Dòng tiền ròng theo ngày"
      :data="liveDailyNetCashflow"
      :range="selectedRange"
      :loading="chartRefreshing"
      @update:range="onRangeChange"
    />
  </div>

  <!-- ═══ BIỂU ĐỒ 3: Dòng tiền dự án 2 tầng (SSOT) ═══ -->
  <div v-if="liveProjectCashflowDual?.labels?.length" class="mb-8">
    <ProjectCashflowDualChart
      title="3. Dòng tiền dự án 2 tầng (Toàn công ty)"
      :data="liveProjectCashflowDual"
    />
  </div>

  <!-- ═══ Charts Row: Monthly trend (Project vs Operating vs Payroll) + Capital pie ═══ -->
  <div class="grid grid-cols-1 xl:grid-cols-3 gap-6 mb-8">
    <div class="xl:col-span-2">
      <ChartCard title="So sánh chi phí 6 tháng gần nhất" subtitle="Chi phí dự án vs Vận hành vs Lương công ty (chỉ chứng từ đã duyệt)" :height="280">
        <Bar :data="monthlyChartData" :options="barOpts" />
      </ChartCard>
    </div>
    <ChartCard title="Cơ cấu vốn góp" :subtitle="`${liveStats.shareholderCount || 0} cổ đông`" :height="280">
      <Doughnut v-if="activeShareholders.length" :data="capitalChartData" :options="donutOpts" />
      <div v-else class="flex items-center justify-center h-full text-gray-400">Chưa có dữ liệu</div>
    </ChartCard>
  </div>

  <!-- ═══ Operating Cost Breakdown & Asset Summary ═══ -->
  <div class="grid grid-cols-1 xl:grid-cols-2 gap-6 mb-8 items-stretch">
    <ChartCard title="Cơ cấu chi phí vận hành đã duyệt" subtitle="Phân theo danh mục cấu hình trong Cài đặt" :height="300">
      <Doughnut v-if="expenseCategoryData.labels.length" :data="expenseCategoryData" :options="donutOpts" />
      <div v-else class="flex items-center justify-center h-full text-sm text-gray-400">Chưa có chi phí vận hành đã duyệt</div>
    </ChartCard>

    <div class="crm-content-card h-full flex flex-col">
      <div class="crm-content-card__header">
        <div>
          <h3 class="crm-content-card__title">Tài sản công ty</h3>
          <p class="crm-content-card__subtitle">{{ liveStats.assetCount || 0 }} tài sản</p>
        </div>
        <a-button v-if="can('company_asset.view')" type="link" @click="router.visit('/operations/assets')">Xem tất cả →</a-button>
      </div>
      <div class="p-6 space-y-4">
        <div class="grid grid-cols-3 gap-4 text-center">
          <div class="p-3 rounded-xl bg-blue-50 border border-blue-100/50">
            <div class="text-xl font-bold text-blue-700 tracking-tight">{{ fmtCurrencyShort(liveStats.totalAssetValue) }}</div>
            <div class="text-[10px] uppercase font-bold text-blue-500 mt-1">Giá trị hiện tại</div>
          </div>
          <div class="p-3 rounded-xl bg-orange-50 border border-orange-100/50">
            <div class="text-xl font-bold text-orange-600 tracking-tight">{{ fmtCurrencyShort(liveStats.totalDepreciation) }}</div>
            <div class="text-[10px] uppercase font-bold text-orange-500 mt-1">Khấu hao lũy kế</div>
          </div>
          <div class="p-3 rounded-xl bg-green-50 border border-green-100/50">
            <div class="text-xl font-bold text-green-700 tracking-tight">{{ liveStats.assetCount || 0 }}</div>
            <div class="text-[10px] uppercase font-bold text-green-500 mt-1">Tổng tài sản</div>
          </div>
        </div>
        <div class="flex flex-wrap gap-2">
          <a-tag v-for="(cnt, st) in assetsByStatus" :key="st" :color="assetStatusColor[st]" class="rounded-lg px-3 py-1 text-sm">
            {{ assetStatusLabel[st] || st }}: {{ cnt }}
          </a-tag>
        </div>
        <div v-if="(assetsByCategory || []).length" class="space-y-2">
          <div v-for="cat in assetsByCategory" :key="cat.category" class="flex items-center justify-between py-2 border-b border-gray-50 last:border-0">
            <div class="flex items-center gap-2">
              <a-tag class="rounded-lg" color="blue">{{ categoryLabels[cat.category] || cat.category }}</a-tag>
              <span class="text-sm text-gray-600">{{ cat.cnt }} tài sản</span>
            </div>
            <span class="font-semibold text-sm" style="color: var(--crm-primary);">{{ fmtCurrency(cat.total_value) }}</span>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- ═══ Shareholders Quick Table ═══ -->
  <div class="crm-content-card mb-8">
    <div class="crm-content-card__header">
      <div>
        <h3 class="crm-content-card__title">Danh sách cổ đông</h3>
        <p class="crm-content-card__subtitle">Tổng vốn: {{ fmtCurrency(liveStats.totalCapital) }}</p>
      </div>
      <a-button v-if="can('shareholder.view')" type="link" @click="router.visit('/operations/shareholders')">Quản lý →</a-button>
    </div>
    <a-table :columns="shareholderCols" :data-source="shareholders || []" :pagination="false" row-key="id" class="crm-table" size="small">
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'name'">
          <div class="font-semibold text-gray-800">{{ record.name }}</div>
          <div class="text-xs text-gray-400">{{ record.phone || record.email || '' }}</div>
        </template>
        <template v-if="column.key === 'amount'">
          <span class="font-bold" style="color: var(--crm-primary);">{{ fmtCurrency(record.contributed_amount) }}</span>
        </template>
        <template v-if="column.key === 'share'">
          <a-progress :percent="parseFloat(record.share_percentage || 0)" :stroke-color="{ '0%': '#1B4F72', '100%': '#2E86C1' }" :show-info="true" size="small" />
        </template>
        <template v-if="column.key === 'status'">
          <a-tag :color="record.status === 'active' ? 'green' : 'default'" class="rounded-lg">{{ record.status === 'active' ? 'Hoạt động' : 'Ngừng' }}</a-tag>
        </template>
      </template>
    </a-table>
  </div>
</template>

<script setup>
import { ref, computed, watch } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import { Bar, Doughnut } from 'vue-chartjs'
import {
  Chart as ChartJS, CategoryScale, LinearScale, BarElement, ArcElement, Title, Tooltip, Legend,
} from 'chart.js'
import CrmLayout from '@/Layouts/CrmLayout.vue'
import PageHeader from '@/Components/Crm/PageHeader.vue'
import StatCard from '@/Components/Crm/StatCard.vue'
import ChartCard from '@/Components/Crm/ChartCard.vue'
import OperatingCostMonthlyChart from '@/Components/Crm/Charts/OperatingCostMonthlyChart.vue'
import DailyNetCashflowChart from '@/Components/Crm/Charts/DailyNetCashflowChart.vue'
import ProjectCashflowDualChart from '@/Components/Crm/Charts/ProjectCashflowDualChart.vue'
import { useChart } from '@/Composables/useChart'
import { useAutoPolling } from '@/Composables/useAutoPolling'
import {
  BankOutlined, ProjectOutlined, ShopOutlined,
  ToolOutlined, TeamOutlined, ReloadOutlined,
  RiseOutlined, FallOutlined,
} from '@ant-design/icons-vue'

ChartJS.register(CategoryScale, LinearScale, BarElement, ArcElement, Title, Tooltip, Legend)
defineOptions({ layout: CrmLayout })

const props = defineProps({
  stats: { type: Object, default: () => ({}) },
  monthlyTrend: { type: Array, default: () => [] },
  operatingCostMonthly: { type: Object, default: () => ({}) },
  dailyNetCashflow: { type: Object, default: () => ({}) },
  projectCashflowDual: { type: Object, default: () => ({}) },
  operatingCategoryMeta: { type: Object, default: () => ({}) },
  filters: { type: Object, default: () => ({}) },
  shareholders: { type: Array, default: () => [] },
  assetsByCategory: { type: Array, default: () => [] },
  assetsByStatus: { type: Object, default: () => ({}) },
  realtimeUrl: { type: String, default: '/reports/cashflow/realtime-data' },
})

const page = usePage()
const can = (perm) => {
  const user = page.props.auth?.user
  if (!user) return false
  if (user.super_admin) return true
  return user.permissions?.includes(perm) || false
}

const { defaultOptions, doughnutOptions } = useChart()

// ── Live state synced with props + 30s auto-polling ──
const liveStats = ref({ ...(props.stats || {}) })
const liveMonthlyTrend = ref([...(props.monthlyTrend || [])])
const liveOperatingCostMonthly = ref({ ...(props.operatingCostMonthly || {}) })
const liveDailyNetCashflow = ref({ ...(props.dailyNetCashflow || {}) })
const liveProjectCashflowDual = ref({ ...(props.projectCashflowDual || {}) })
const liveCategoryMeta = ref({ ...(props.operatingCategoryMeta || {}) })

const selectedRange = ref(props.filters?.range || 'all')
const includePayroll = ref(Boolean(props.filters?.include_payroll))
const chartRefreshing = ref(false)

watch(() => props.stats, (v) => { if (v) liveStats.value = { ...v } }, { deep: true })
watch(() => props.monthlyTrend, (v) => { liveMonthlyTrend.value = [...(v || [])] }, { deep: true })
watch(() => props.operatingCostMonthly, (v) => { if (v) liveOperatingCostMonthly.value = { ...v } }, { deep: true })
watch(() => props.dailyNetCashflow, (v) => { if (v) liveDailyNetCashflow.value = { ...v } }, { deep: true })
watch(() => props.projectCashflowDual, (v) => { if (v) liveProjectCashflowDual.value = { ...v } }, { deep: true })
watch(() => props.operatingCategoryMeta, (v) => { if (v) liveCategoryMeta.value = { ...v } }, { deep: true })

const fetchRealtimeCashflow = async () => {
  const endpoint = props.realtimeUrl || '/reports/cashflow/realtime-data'
  const { data } = await axios.get(endpoint, {
    params: {
      range: selectedRange.value,
      include_payroll: includePayroll.value ? 1 : 0,
    },
  })
  if (data?.stats) liveStats.value = { ...liveStats.value, ...data.stats }
  if (data?.monthlyTrend) liveMonthlyTrend.value = data.monthlyTrend
  if (data?.operatingCostMonthly) liveOperatingCostMonthly.value = data.operatingCostMonthly
  if (data?.dailyNetCashflow) liveDailyNetCashflow.value = data.dailyNetCashflow
  if (data?.projectCashflowDual) liveProjectCashflowDual.value = data.projectCashflowDual
  if (data?.operatingCategoryMeta) liveCategoryMeta.value = data.operatingCategoryMeta
}

const { lastUpdatedText, isPolling, refreshNow } = useAutoPolling(fetchRealtimeCashflow, { intervalMs: 30000 })

const onRangeChange = async (newRange) => {
  selectedRange.value = newRange
  chartRefreshing.value = true
  try {
    await refreshNow()
  } finally {
    chartRefreshing.value = false
  }
}

const onIncludePayrollChange = async (checked) => {
  includePayroll.value = Boolean(checked)
  chartRefreshing.value = true
  try {
    await refreshNow()
  } finally {
    chartRefreshing.value = false
  }
}

const fmtCurrency = (v) => {
  if (!v && v !== 0) return '0₫'
  return new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND', maximumFractionDigits: 0 }).format(v)
}
const fmtCurrencyShort = (v) => {
  if (!v) return '0₫'
  const num = Number(v)
  const abs = Math.abs(num)
  const sign = num < 0 ? '-' : ''
  if (abs >= 1e9) return `${sign}${(abs / 1e9).toFixed(1)} tỷ`
  if (abs >= 1e6) return `${sign}${(abs / 1e6).toFixed(0)} tr`
  return fmtCurrency(num)
}

const expectedProfitVal = computed(() => Number(liveStats.value?.expectedProfit ?? props.stats?.expectedProfit ?? 0))
const expectedProfitMarginVal = computed(() => Number(liveStats.value?.expectedProfitMargin ?? props.stats?.expectedProfitMargin ?? 0))
const validContractTotalVal = computed(() => Number(liveStats.value?.validContractTotal ?? props.stats?.validContractTotal ?? liveStats.value?.totalContractValue ?? props.stats?.totalContractValue ?? 0))
const totalPayablesVal = computed(() => Number(liveStats.value?.totalPayables ?? props.stats?.totalPayables ?? 0))
const expectedProfitSubtext = computed(() => {
  const marginPrefix = expectedProfitMarginVal.value ? `${expectedProfitMarginVal.value}% · ` : ''
  return `${marginPrefix}HĐ: ${fmtCurrencyShort(validContractTotalVal.value)} | Công nợ: ${fmtCurrencyShort(totalPayablesVal.value)}`
})

const activeShareholders = computed(() => (props.shareholders || []).filter((s) => s.status === 'active'))

const categoryLabels = { computer: 'Máy tính / CNTT', machinery: 'Máy móc thi công', vehicle: 'Xe công ty', furniture: 'Nội thất VP', other: 'Khác' }
const assetStatusLabel = {
  draft: 'Nháp',
  pending_management: 'Chờ BĐH duyệt',
  pending_accountant: 'Chờ Kế toán',
  available: 'Sẵn sàng (Trong kho)',
  in_use: 'Đang sử dụng',
  maintenance: 'Bảo trì',
  retired: 'Thanh lý',
  rejected: 'Từ chối',
}
const assetStatusColor = {
  draft: 'default',
  pending_management: 'warning',
  pending_accountant: 'processing',
  available: 'success',
  in_use: 'cyan',
  maintenance: 'orange',
  retired: 'error',
  rejected: 'error',
}

const barOpts = computed(() => ({
  ...defaultOptions,
  plugins: {
    ...defaultOptions.plugins,
    legend: { ...defaultOptions.plugins.legend, position: 'bottom' },
    tooltip: { ...defaultOptions.plugins.tooltip, callbacks: { label: (ctx) => `${ctx.dataset.label}: ${fmtCurrency(ctx.raw)}` } },
  },
  scales: {
    ...defaultOptions.scales,
    y: {
      ...defaultOptions.scales.y,
      ticks: {
        ...defaultOptions.scales.y.ticks,
        callback: (v) => {
          if (Math.abs(v) >= 1e9) return (v / 1e9).toFixed(1) + 'T'
          if (Math.abs(v) >= 1e6) return (v / 1e6).toFixed(0) + 'Tr'
          return v
        },
      },
    },
  },
}))

const monthlyChartData = computed(() => ({
  labels: (liveMonthlyTrend.value || []).map((t) => t.label),
  datasets: [
    {
      label: 'Chi phí dự án',
      data: (liveMonthlyTrend.value || []).map((t) => t.project_costs),
      backgroundColor: 'rgba(27, 79, 114, 0.78)',
      borderColor: '#1B4F72',
      borderWidth: 1,
      borderRadius: 8,
      barThickness: 22,
    },
    {
      label: 'Chi phí vận hành',
      data: (liveMonthlyTrend.value || []).map((t) => t.operating_costs),
      backgroundColor: 'rgba(231, 76, 60, 0.70)',
      borderColor: '#E74C3C',
      borderWidth: 1,
      borderRadius: 8,
      barThickness: 22,
    },
    {
      label: 'Chi phí lương',
      data: (liveMonthlyTrend.value || []).map((t) => t.payroll_costs || 0),
      backgroundColor: 'rgba(139, 92, 246, 0.72)',
      borderColor: '#8B5CF6',
      borderWidth: 1,
      borderRadius: 8,
      barThickness: 22,
    },
  ],
}))

const donutOpts = computed(() => ({
  ...doughnutOptions,
  cutout: '60%',
  plugins: {
    ...doughnutOptions.plugins,
    legend: { ...doughnutOptions.plugins.legend, position: 'bottom' },
    tooltip: { ...doughnutOptions.plugins.tooltip, callbacks: { label: (ctx) => `${ctx.label}: ${fmtCurrency(ctx.raw)}` } },
  },
}))

const capitalChartData = computed(() => ({
  labels: activeShareholders.value.map((s) => s.name),
  datasets: [{
    data: activeShareholders.value.map((s) => parseFloat(s.contributed_amount || 0)),
    backgroundColor: ['#1B4F72', '#F39C12', '#1D8348', '#8E44AD', '#E74C3C', '#2E86C1', '#D68910', '#27AE60'],
    hoverOffset: 6,
  }],
}))

const expenseCategoryData = computed(() => {
  const cats = liveStats.value?.costsByCategory || {}
  const labelMap = liveCategoryMeta.value?.labels || { capex: 'Mua tài sản / Thiết bị', opex: 'Vận hành', uncategorized: 'Chưa phân loại' }
  const colorMap = liveCategoryMeta.value?.colors || { capex: '#1B4F72', opex: '#3B82F6', uncategorized: '#94A3B8' }
  const keys = Object.keys(cats).filter((k) => Number(cats[k] || 0) > 0)
  return {
    labels: keys.map((k) => labelMap[k] || k),
    datasets: [{
      data: keys.map((k) => parseFloat(cats[k])),
      backgroundColor: keys.map((k) => colorMap[k] || '#94A3B8'),
      hoverOffset: 6,
    }],
  }
})

const shareholderCols = [
  { title: 'Cổ đông', key: 'name', dataIndex: 'name', width: 220 },
  { title: 'Số tiền góp', key: 'amount', dataIndex: 'contributed_amount', width: 180, align: 'right' },
  { title: 'Tỷ lệ %', key: 'share', dataIndex: 'share_percentage', width: 200 },
  { title: 'Trạng thái', key: 'status', dataIndex: 'status', width: 100 },
]
</script>
