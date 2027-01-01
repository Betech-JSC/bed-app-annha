<template>
  <Head title="Báo cáo tổng quan nhà cung cấp" />

  <PageHeader
    title="Báo Cáo Tổng Quan Nhà Cung Cấp"
    subtitle="Phân tích giá trị nhập hàng, cơ cấu theo lĩnh vực, tiến độ thanh toán & công nợ phải trả nhà cung cấp"
  >
    <template #actions>
      <div class="flex items-center gap-2.5 flex-wrap">
        <a-select v-model:value="localFilters.months" style="width: 145px;" @change="applyFilters">
          <a-select-option :value="6">6 tháng gần nhất</a-select-option>
          <a-select-option :value="12">12 tháng gần nhất</a-select-option>
          <a-select-option :value="24">24 tháng gần nhất</a-select-option>
        </a-select>
        <a-button
          v-if="can('suppliers.view')"
          type="primary"
          size="middle"
          class="rounded-xl"
          style="background: linear-gradient(135deg, #1B4F72, #2E86C1);"
          @click="router.visit('/suppliers')"
        >
          <template #icon><ShopOutlined /></template>
          Quản lý nhà cung cấp
        </a-button>
      </div>
    </template>
  </PageHeader>

  <!-- 5 Executive KPI Cards -->
  <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4 mb-8">
    <StatCard
      :value="stats.activeSuppliers || 0"
      label="NCC đang hoạt động"
      :icon="ShopOutlined"
      variant="primary"
      :subtext="`Tổng: ${stats.totalSuppliers || 0} NCC`"
    />
    <StatCard
      :value="fmtShort(stats.totalPayable)"
      label="Tổng giá trị nhập"
      :icon="DollarOutlined"
      variant="primary"
      format="text"
      :tooltip="`Tổng giá trị mua hàng từ NCC: ${fmtVnd(stats.totalPayable)}`"
    />
    <StatCard
      :value="fmtShort(stats.totalPaid)"
      label="Đã thanh toán NCC"
      :icon="CheckCircleOutlined"
      variant="success"
      format="text"
      :tooltip="`Tổng đã thanh toán NCC: ${fmtVnd(stats.totalPaid)}`"
    />
    <StatCard
      :value="fmtShort(stats.remainingDebt)"
      label="Công nợ phải trả NCC"
      :icon="ExclamationCircleOutlined"
      :variant="(stats.remainingDebt || 0) > 0 ? 'danger' : 'success'"
      format="text"
      :subtext="`${stats.suppliersWithDebt || 0} NCC còn nợ`"
      :tooltip="`Tổng công nợ phải trả NCC: ${fmtVnd(stats.remainingDebt)}`"
    />
    <StatCard
      :value="stats.paymentRate ?? 0"
      label="Tỷ lệ thanh toán"
      :icon="RiseOutlined"
      variant="accent"
      format="percent"
    />
  </div>

  <!-- 4 Executive Charts (2x2 Grid) -->
  <div class="grid grid-cols-1 xl:grid-cols-2 gap-6 mb-8">
    <ChartCard
      title="1. Top 10 NCC theo giá trị nhập vs Đã thanh toán"
      subtitle="Đối chiếu phần đã thanh toán và công nợ còn lại (nhấn để lọc)"
      :height="300"
    >
      <Bar v-if="hasTopByVolume" :data="topByVolumeData" :options="topByVolumeOpts" />
      <a-empty v-else description="Chưa có dữ liệu nhập hàng NCC" class="pt-16" />
    </ChartCard>

    <ChartCard
      title="2. Top 10 NCC công nợ phải trả cao nhất"
      subtitle="Ưu tiên theo dõi đối chiếu và kế hoạch thanh toán"
      :height="300"
    >
      <Bar v-if="hasTopByDebt" :data="topByDebtData" :options="topByDebtOpts" />
      <a-empty v-else description="Không có công nợ NCC tồn đọng" class="pt-16" />
    </ChartCard>

    <ChartCard
      title="3. Cơ cấu mua hàng theo lĩnh vực"
      subtitle="Phân bổ tổng giá trị nhập theo nhóm ngành cung ứng"
      :height="280"
    >
      <Doughnut v-if="hasByCategory" :data="byCategoryData" :options="byCategoryOpts" />
      <a-empty v-else description="Chưa có dữ liệu phân loại lĩnh vực" class="pt-16" />
    </ChartCard>

    <ChartCard
      title="4. Xu hướng nhập hàng NCC theo tháng"
      subtitle="Tổng phát sinh nhập hàng vs Giá trị phiếu đã duyệt theo tháng"
      :height="280"
    >
      <Bar v-if="hasMonthlyPurchases" :data="monthlyPurchasesData" :options="monthlyPurchasesOpts" />
      <a-empty v-else description="Chưa có dữ liệu nhập hàng theo tháng" class="pt-16" />
    </ChartCard>
  </div>

  <!-- Filterable Read-Only Debt Summary Table -->
  <div class="crm-content-card mb-8">
    <div class="crm-content-card__header flex-wrap gap-3">
      <div>
        <h3 class="crm-content-card__title">Bảng tổng hợp công nợ nhà cung cấp (Chỉ đọc)</h3>
        <p class="crm-content-card__subtitle">
          Hiển thị {{ (suppliers || []).length }} nhà cung cấp theo bộ lọc hiện tại
        </p>
      </div>
      <div class="flex flex-wrap items-center gap-2.5">
        <a-input-search
          v-model:value="localFilters.search"
          placeholder="Tìm tên, mã, SĐT NCC..."
          style="width: 220px;"
          allow-clear
          @search="applyFilters"
          @pressEnter="applyFilters"
        />
        <a-select
          v-model:value="localFilters.category"
          placeholder="Lĩnh vực"
          style="width: 170px;"
          allow-clear
          @change="applyFilters"
        >
          <a-select-option value="">Tất cả lĩnh vực</a-select-option>
          <a-select-option v-for="cat in categories" :key="cat" :value="cat">{{ cat }}</a-select-option>
        </a-select>
        <a-select
          v-model:value="localFilters.status"
          placeholder="Trạng thái"
          style="width: 145px;"
          allow-clear
          @change="applyFilters"
        >
          <a-select-option value="">Mọi trạng thái</a-select-option>
          <a-select-option value="active">Hoạt động</a-select-option>
          <a-select-option value="inactive">Tạm ngưng</a-select-option>
        </a-select>
        <label class="inline-flex items-center gap-2 text-xs font-medium text-slate-700 px-2.5 py-1.5 rounded-lg bg-slate-50 border border-slate-200 cursor-pointer select-none">
          <a-switch v-model:checked="localFilters.debt_only" size="small" @change="applyFilters" />
          <span>Chỉ hiện còn nợ</span>
        </label>
      </div>
    </div>

    <a-table
      :columns="columns"
      :data-source="suppliers || []"
      :pagination="{ pageSize: 15, showSizeChanger: true, showTotal: (t) => `Tổng ${t} nhà cung cấp` }"
      row-key="id"
      class="crm-table"
      :scroll="{ x: 1080 }"
      size="middle"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'name'">
          <div>
            <div class="font-semibold text-slate-800 text-sm">
              <span v-if="record.code" class="text-xs font-mono text-slate-400 mr-1">[{{ record.code }}]</span>
              {{ record.name }}
            </div>
            <div v-if="record.category" class="text-xs text-slate-400 mt-0.5">{{ record.category }}</div>
          </div>
        </template>

        <template v-else-if="column.key === 'contact'">
          <div class="text-xs">
            <div class="font-medium text-slate-700">{{ record.contact_person || '—' }}</div>
            <div class="text-slate-400 mt-0.5">{{ record.phone || '—' }}</div>
          </div>
        </template>

        <template v-else-if="column.key === 'total_payable'">
          <span class="font-semibold text-slate-800 text-sm">{{ fmtVnd(record.total_payable) }}</span>
        </template>

        <template v-else-if="column.key === 'paid'">
          <div style="min-width: 155px;">
            <div class="flex items-center gap-2 mb-1">
              <a-progress
                :percent="Math.min(100, Math.round(record.payment_pct || 0))"
                :size="5"
                :show-info="false"
                :stroke-color="paymentColor(record.payment_pct)"
                style="flex: 1;"
              />
              <span class="text-xs font-bold" :style="{ color: paymentColor(record.payment_pct) }">
                {{ Math.round(record.payment_pct || 0) }}%
              </span>
            </div>
            <div class="text-xs text-emerald-700 font-medium">{{ fmtVnd(record.total_paid) }}</div>
          </div>
        </template>

        <template v-else-if="column.key === 'remaining_debt'">
          <span
            class="font-bold text-sm"
            :class="(record.remaining_debt || 0) > 0 ? 'text-rose-600' : 'text-emerald-700'"
          >
            {{ (record.remaining_debt || 0) > 0 ? fmtVnd(record.remaining_debt) : '0₫ (Đã tất toán)' }}
          </span>
        </template>

        <template v-else-if="column.key === 'status'">
          <div class="flex flex-col items-center gap-1">
            <span class="crm-tag" :class="record.status === 'active' ? 'crm-tag--active' : 'crm-tag--cancelled'">
              {{ record.status === 'active' ? 'Hoạt động' : 'Tạm ngưng' }}
            </span>
          </div>
        </template>
      </template>
    </a-table>
  </div>
</template>

<script setup>
import { reactive, computed, watch } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import { Bar, Doughnut } from 'vue-chartjs'
import {
  Chart as ChartJS, CategoryScale, LinearScale, BarElement, ArcElement, Title, Tooltip, Legend,
} from 'chart.js'
import CrmLayout from '@/Layouts/CrmLayout.vue'
import PageHeader from '@/Components/Crm/PageHeader.vue'
import StatCard from '@/Components/Crm/StatCard.vue'
import ChartCard from '@/Components/Crm/ChartCard.vue'
import { useChart, CHART_COLORS } from '@/Composables/useChart'
import {
  ShopOutlined, DollarOutlined, CheckCircleOutlined, ExclamationCircleOutlined, RiseOutlined,
} from '@ant-design/icons-vue'

ChartJS.register(CategoryScale, LinearScale, BarElement, ArcElement, Title, Tooltip, Legend)
defineOptions({ layout: CrmLayout })

const props = defineProps({
  stats: { type: Object, default: () => ({}) },
  charts: { type: Object, default: () => ({}) },
  suppliers: { type: Array, default: () => [] },
  categories: { type: Array, default: () => [] },
  filters: { type: Object, default: () => ({}) },
})

const page = usePage()
const can = (perm) => {
  const user = page.props.auth?.user
  if (!user) return false
  if (user.super_admin) return true
  return user.permissions?.includes(perm) || false
}

const { defaultOptions, doughnutOptions, barOptions } = useChart()

const localFilters = reactive({
  category: props.filters?.category || '',
  search: props.filters?.search || '',
  debt_only: Boolean(Number(props.filters?.debt_only || 0)),
  status: props.filters?.status || '',
  months: Number(props.filters?.months || 12),
})

watch(() => props.filters, (f) => {
  if (!f) return
  localFilters.category = f.category || ''
  localFilters.search = f.search || ''
  localFilters.debt_only = Boolean(Number(f.debt_only || 0))
  localFilters.status = f.status || ''
  localFilters.months = Number(f.months || 12)
}, { deep: true })

const applyFilters = () => {
  const params = {}
  if (localFilters.category) params.category = localFilters.category
  if (localFilters.search) params.search = localFilters.search
  if (localFilters.debt_only) params.debt_only = 1
  if (localFilters.status) params.status = localFilters.status
  if (localFilters.months && localFilters.months !== 12) params.months = localFilters.months
  router.get('/reports/suppliers', params, { preserveState: true, preserveScroll: true })
}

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

const fmtAxis = (v) => {
  const num = Number(v || 0)
  if (Math.abs(num) >= 1e9) return `${(num / 1e9).toFixed(1)}T`
  if (Math.abs(num) >= 1e6) return `${(num / 1e6).toFixed(0)}Tr`
  if (Math.abs(num) >= 1e3) return `${(num / 1e3).toFixed(0)}K`
  return String(num)
}

function shortAxisLabel(value) {
  const label = String(this.getLabelForValue(value) ?? '')
  return label.length > 22 ? `${label.slice(0, 22)}…` : label
}

const paymentColor = (pct) => {
  const p = Number(pct || 0)
  if (p >= 100) return '#10B981'
  if (p >= 50) return '#1B4F72'
  if (p > 0) return '#F59E0B'
  return '#94A3B8'
}

// ── Chart 1: Top 10 Suppliers by Purchase Volume vs Paid ──
const hasTopByVolume = computed(() => (props.charts?.topByVolume?.labels || []).length > 0)
const topByVolumeData = computed(() => ({
  labels: props.charts?.topByVolume?.labels || [],
  datasets: [
    {
      label: 'Đã thanh toán',
      data: props.charts?.topByVolume?.paid || [],
      backgroundColor: '#1B4F72',
      borderRadius: 4,
      barThickness: 16,
    },
    {
      label: 'Còn nợ phải trả',
      data: props.charts?.topByVolume?.debt || [],
      backgroundColor: '#EF4444',
      borderRadius: 4,
      barThickness: 16,
    },
  ],
}))
const topByVolumeOpts = computed(() => ({
  ...barOptions,
  onHover: (e, els) => { if (e?.native?.target) e.native.target.style.cursor = els?.length ? 'pointer' : 'default' },
  onClick: (_e, els) => {
    if (!els?.length) return
    const name = props.charts?.topByVolume?.labels?.[els[0].index]
    if (!name) return
    localFilters.search = localFilters.search === name ? '' : name
    applyFilters()
  },
  plugins: {
    ...defaultOptions.plugins,
    legend: { display: true, position: 'top', labels: { boxWidth: 12, padding: 10, font: { size: 11 } } },
    tooltip: {
      ...defaultOptions.plugins.tooltip,
      mode: 'index',
      axis: 'y',
      intersect: false,
      callbacks: {
        label: (ctx) => `${ctx.dataset.label}: ${fmtVnd(ctx.raw)}`,
        footer: (items) => {
          const i = items?.[0]?.dataIndex
          const total = props.charts?.topByVolume?.payable?.[i]
          return total !== undefined ? `Tổng giá trị nhập: ${fmtVnd(total)}` : ''
        },
      },
    },
  },
  scales: {
    x: { ...barOptions.scales.x, stacked: true, ticks: { ...barOptions.scales.x.ticks, callback: fmtAxis, font: { size: 10 } } },
    y: { ...barOptions.scales.y, stacked: true, ticks: { ...barOptions.scales.y.ticks, callback: shortAxisLabel, font: { size: 11 } } },
  },
}))

// ── Chart 2: Top 10 Suppliers by Remaining Debt ──
const hasTopByDebt = computed(() => (props.charts?.topByDebt?.labels || []).length > 0)
const topByDebtData = computed(() => ({
  labels: props.charts?.topByDebt?.labels || [],
  datasets: [{
    label: 'Công nợ phải trả',
    data: props.charts?.topByDebt?.debt || [],
    backgroundColor: '#EF4444',
    borderRadius: 6,
    barThickness: 18,
  }],
}))
const topByDebtOpts = computed(() => ({
  ...barOptions,
  plugins: {
    ...barOptions.plugins,
    legend: { display: false },
    tooltip: {
      ...barOptions.plugins.tooltip,
      callbacks: {
        label: (ctx) => `Còn nợ: ${fmtVnd(ctx.raw)}`,
        afterLabel: (ctx) => {
          const i = ctx.dataIndex
          const payable = props.charts?.topByDebt?.payable?.[i]
          const paid = props.charts?.topByDebt?.paid?.[i]
          return payable !== undefined ? `Tổng nhập: ${fmtVnd(payable)} | Đã TT: ${fmtVnd(paid || 0)}` : ''
        },
      },
    },
  },
  scales: {
    x: { ...barOptions.scales.x, ticks: { ...barOptions.scales.x.ticks, callback: fmtAxis } },
    y: { ...barOptions.scales.y, ticks: { ...barOptions.scales.y.ticks, callback: shortAxisLabel, font: { size: 11 } } },
  },
}))

// ── Chart 3: Purchases by Category ──
const hasByCategory = computed(() => (props.charts?.byCategory?.labels || []).length > 0)
const byCategoryData = computed(() => ({
  labels: props.charts?.byCategory?.labels || [],
  datasets: [{
    data: props.charts?.byCategory?.data || [],
    backgroundColor: CHART_COLORS.primary,
    hoverOffset: 6,
  }],
}))
const byCategoryOpts = computed(() => ({
  ...doughnutOptions,
  cutout: '60%',
  plugins: {
    ...doughnutOptions.plugins,
    legend: { ...doughnutOptions.plugins.legend, position: 'bottom' },
    tooltip: {
      ...doughnutOptions.plugins.tooltip,
      callbacks: {
        label: (ctx) => {
          const cnt = props.charts?.byCategory?.counts?.[ctx.dataIndex]
          return `${ctx.label}: ${fmtVnd(ctx.raw)}${cnt ? ` (${cnt} NCC)` : ''}`
        },
      },
    },
  },
}))

// ── Chart 4: Monthly Supplier Purchases ──
const hasMonthlyPurchases = computed(() => (props.charts?.monthlyPurchases?.labels || []).length > 0)
const monthlyPurchasesData = computed(() => ({
  labels: props.charts?.monthlyPurchases?.labels || [],
  datasets: [
    {
      label: 'Phiếu đã duyệt',
      data: props.charts?.monthlyPurchases?.approved_amounts || [],
      backgroundColor: '#1B4F72',
      borderRadius: 6,
      maxBarThickness: 22,
    },
    {
      label: 'Tổng phát sinh',
      data: props.charts?.monthlyPurchases?.amounts || [],
      backgroundColor: 'rgba(125, 211, 252, 0.85)',
      borderRadius: 6,
      maxBarThickness: 22,
    },
  ],
}))
const monthlyPurchasesOpts = computed(() => ({
  ...defaultOptions,
  plugins: {
    ...defaultOptions.plugins,
    legend: { ...defaultOptions.plugins.legend, position: 'bottom' },
    tooltip: { ...defaultOptions.plugins.tooltip, callbacks: { label: (ctx) => `${ctx.dataset.label}: ${fmtVnd(ctx.raw)}` } },
  },
  scales: {
    ...defaultOptions.scales,
    y: { ...defaultOptions.scales.y, ticks: { ...defaultOptions.scales.y.ticks, callback: fmtAxis } },
  },
}))

// ── Table ──
const columns = [
  { title: 'Nhà cung cấp', key: 'name', width: 250 },
  { title: 'Liên hệ', key: 'contact', width: 165 },
  { title: 'Số phiếu', dataIndex: 'bills_count', align: 'center', width: 95, sorter: (a, b) => (a.bills_count || 0) - (b.bills_count || 0) },
  { title: 'Tổng giá trị nhập', key: 'total_payable', align: 'right', width: 160, sorter: (a, b) => (a.total_payable || 0) - (b.total_payable || 0) },
  { title: 'Đã thanh toán', key: 'paid', width: 195 },
  { title: 'Còn nợ phải trả', key: 'remaining_debt', align: 'right', width: 165, sorter: (a, b) => (a.remaining_debt || 0) - (b.remaining_debt || 0) },
  { title: 'Trạng thái', key: 'status', align: 'center', width: 120 },
]
</script>
