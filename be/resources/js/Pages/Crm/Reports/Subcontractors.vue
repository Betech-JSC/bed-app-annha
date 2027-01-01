<template>
  <Head title="Báo cáo tổng quan nhà thầu phụ" />

  <PageHeader
    title="Báo Cáo Tổng Quan Nhà Thầu Phụ"
    subtitle="Tổng hợp giá trị hợp đồng, tiến độ thi công, tỷ lệ thanh toán & công nợ phải trả nhà thầu phụ"
  >
    <template #actions>
      <a-button
        v-if="can('subcontractor.view')"
        type="primary"
        size="middle"
        class="rounded-xl"
        style="background: linear-gradient(135deg, #1B4F72, #2E86C1);"
        @click="router.visit('/subcontractors')"
      >
        <template #icon><TeamOutlined /></template>
        Quản lý nhà thầu phụ
      </a-button>
    </template>
  </PageHeader>

  <!-- 5 Executive KPI Cards -->
  <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4 mb-8">
    <StatCard
      :value="stats.totalSubs || 0"
      label="Tổng nhà thầu phụ"
      :icon="TeamOutlined"
      variant="primary"
      :subtext="`Đang TC: ${stats.inProgress || 0}`"
    />
    <StatCard
      :value="fmtShort(stats.totalQuote)"
      label="Tổng giá trị HĐ"
      :icon="DollarOutlined"
      variant="primary"
      format="text"
      :tooltip="`Tổng giá trị hợp đồng NTP: ${fmtVnd(stats.totalQuote)}`"
    />
    <StatCard
      :value="fmtShort(stats.totalPaid)"
      label="Đã thanh toán"
      :icon="CheckCircleOutlined"
      variant="success"
      format="text"
      :subtext="`${stats.paymentRate ?? 0}%`"
      :tooltip="`Tổng đã thanh toán NTP: ${fmtVnd(stats.totalPaid)} (${stats.paymentRate ?? 0}%)`"
    />
    <StatCard
      :value="fmtShort(stats.totalRemainingDebt)"
      label="Còn nợ phải trả NTP"
      :icon="ExclamationCircleOutlined"
      :variant="(stats.totalRemainingDebt || 0) > 0 ? 'danger' : 'success'"
      format="text"
      :tooltip="`Tổng công nợ còn phải trả nhà thầu phụ: ${fmtVnd(stats.totalRemainingDebt)}`"
    />
    <StatCard
      :value="stats.delayed || 0"
      label="Chậm tiến độ"
      :icon="WarningOutlined"
      :variant="(stats.delayed || 0) > 0 ? 'warning' : 'success'"
      :subtext="`Hoàn thành: ${stats.completed || 0}`"
    />
  </div>

  <!-- 4 Executive Charts (2x2 Grid) -->
  <div class="grid grid-cols-1 xl:grid-cols-2 gap-6 mb-8">
    <ChartCard
      title="1. Phân bổ tiến độ thi công NTP"
      :subtitle="`Tổng ${totalProgressItems} hợp đồng/hạng mục NTP`"
      :height="280"
    >
      <Doughnut v-if="hasProgress" :data="progressChartData" :options="donutOpts" />
      <a-empty v-else description="Chưa có dữ liệu tiến độ" class="pt-16" />
    </ChartCard>

    <ChartCard
      title="2. Giá trị & Đã thanh toán NTP theo dự án"
      subtitle="Nhấn vào cột dự án để lọc nhanh theo công trình"
      :height="280"
    >
      <Bar v-if="hasByProject" :data="byProjectData" :options="projectBarOpts" />
      <a-empty v-else description="Chưa có dữ liệu theo dự án" class="pt-16" />
    </ChartCard>

    <ChartCard
      title="3. Top nhà thầu phụ theo giá trị hợp đồng"
      subtitle="Đối chiếu Đã thanh toán vs Còn lại (nhấn để lọc)"
      :height="300"
    >
      <Bar v-if="hasTopByValue" :data="topByValueData" :options="topValueBarOpts" />
      <a-empty v-else description="Chưa có dữ liệu hợp đồng NTP" class="pt-16" />
    </ChartCard>

    <ChartCard
      title="4. Top nhà thầu phụ công nợ cao nhất"
      :subtitle="canViewSubDetail ? 'Các nhà thầu phụ còn nợ phải trả lớn nhất (nhấn để xem chi tiết)' : 'Các nhà thầu phụ còn nợ phải trả lớn nhất'"
      :height="300"
    >
      <Bar v-if="hasTopByDebt" :data="topByDebtData" :options="topDebtBarOpts" />
      <a-empty v-else description="Không có công nợ tồn đọng NTP" class="pt-16" />
    </ChartCard>
  </div>

  <!-- Filterable Debt Summary Table -->
  <div class="crm-content-card mb-8">
    <div class="crm-content-card__header flex-wrap gap-3">
      <div>
        <h3 class="crm-content-card__title">Bảng tổng hợp công nợ & thanh toán nhà thầu phụ</h3>
        <p class="crm-content-card__subtitle">
          {{ canViewSubDetail ? 'Nhấn vào từng nhà thầu để xem chi tiết từng công trình & lịch sử thanh toán' : 'Tổng hợp giá trị hợp đồng, thanh toán và công nợ còn lại theo nhà thầu phụ' }}
        </p>
      </div>
      <div class="flex flex-wrap items-center gap-2.5">
        <a-input-search
          v-model:value="localFilters.search"
          placeholder="Tìm tên nhà thầu phụ..."
          style="width: 210px;"
          allow-clear
          @search="applyFilters"
          @pressEnter="applyFilters"
        />
        <a-select
          v-model:value="localFilters.project_id"
          placeholder="Dự án"
          style="width: 200px;"
          allow-clear
          show-search
          option-filter-prop="label"
          @change="applyFilters"
        >
          <a-select-option value="">Tất cả dự án</a-select-option>
          <a-select-option
            v-for="p in projects"
            :key="p.id"
            :value="String(p.id)"
            :label="`${p.code} - ${p.name}`"
          >
            {{ p.code }} - {{ p.name }}
          </a-select-option>
        </a-select>
        <a-select
          v-model:value="localFilters.progress_status"
          placeholder="Tiến độ"
          style="width: 150px;"
          allow-clear
          @change="applyFilters"
        >
          <a-select-option value="">Mọi tiến độ</a-select-option>
          <a-select-option value="not_started">Chưa bắt đầu</a-select-option>
          <a-select-option value="in_progress">Đang thi công</a-select-option>
          <a-select-option value="completed">Hoàn thành</a-select-option>
          <a-select-option value="delayed">Chậm tiến độ</a-select-option>
        </a-select>
        <a-select
          v-model:value="localFilters.payment_status"
          placeholder="Thanh toán"
          style="width: 145px;"
          allow-clear
          @change="applyFilters"
        >
          <a-select-option value="">Mọi trạng thái</a-select-option>
          <a-select-option value="pending">Chưa TT</a-select-option>
          <a-select-option value="partial">TT một phần</a-select-option>
          <a-select-option value="completed">Đã TT đủ</a-select-option>
        </a-select>
      </div>
    </div>

    <a-table
      :columns="columns"
      :data-source="subcontractors || []"
      :pagination="{ pageSize: 15, showSizeChanger: true, showTotal: (t) => `Tổng ${t} nhà thầu phụ` }"
      row-key="group_key"
      class="crm-table"
      :scroll="{ x: 960 }"
      size="middle"
      :custom-row="(record) => (canViewSubDetail ? { onClick: () => openSubDetail(record), class: 'cursor-pointer hover:bg-blue-50/40 transition-colors' } : {})"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'name'">
          <div class="flex flex-col gap-0.5">
            <div class="font-semibold text-slate-800 text-sm flex items-center gap-2 flex-wrap">
              <span>{{ record.name }}</span>
              <a-tag v-if="(record.delayed_count || 0) > 0" color="red" class="rounded-full text-[10px] m-0">
                {{ record.delayed_count }} chậm
              </a-tag>
            </div>
            <div class="text-xs text-slate-400 flex items-center gap-1.5 flex-wrap">
              <span v-if="record.category">{{ record.category }}</span>
              <span v-if="record.category">•</span>
              <span class="text-[#1B4F72] font-medium">{{ record.projects_count }} công trình</span>
            </div>
          </div>
        </template>

        <template v-else-if="column.key === 'total_quote'">
          <span class="font-semibold text-slate-800 text-sm">{{ fmtVnd(record.total_quote) }}</span>
        </template>

        <template v-else-if="column.key === 'payment'">
          <div style="min-width: 165px;">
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
            <div class="text-xs text-slate-500">
              Đã TT: <span class="font-semibold text-emerald-700">{{ fmtShort(record.total_paid) }}</span>
              <span v-if="(record.advance_payment || 0) > 0" class="text-slate-400"> · Tạm ứng: {{ fmtShort(record.advance_payment) }}</span>
            </div>
          </div>
        </template>

        <template v-else-if="column.key === 'remaining_amount'">
          <span
            class="font-bold text-sm"
            :class="(record.remaining_amount || 0) > 0 ? 'text-rose-600' : 'text-emerald-700'"
          >
            {{ fmtVnd(record.remaining_amount) }}
          </span>
        </template>

        <template v-else-if="column.key === 'payment_status'">
          <span class="crm-tag" :class="paymentStatusTag(record.payment_status)">
            {{ paymentStatusLabel(record.payment_status) }}
          </span>
        </template>
      </template>
    </a-table>
  </div>

  <!-- Read-only Detail Drawer -->
  <SubcontractorDetailDrawer
    v-model:open="showDetailDrawer"
    :loading="detailLoading"
    :error="detailError"
    :data="detailData"
    :can-update="false"
    @retry="activeSubName && loadSubDetail(activeSubName)"
    @edit="goToManageSubcontractor"
    @delete="goToManageSubcontractor"
  />
</template>

<script setup>
import { reactive, ref, computed, watch } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import { Bar, Doughnut } from 'vue-chartjs'
import {
  Chart as ChartJS, CategoryScale, LinearScale, BarElement, ArcElement, Title, Tooltip, Legend,
} from 'chart.js'
import CrmLayout from '@/Layouts/CrmLayout.vue'
import PageHeader from '@/Components/Crm/PageHeader.vue'
import StatCard from '@/Components/Crm/StatCard.vue'
import ChartCard from '@/Components/Crm/ChartCard.vue'
import SubcontractorDetailDrawer from '@/Pages/Crm/Subcontractors/SubcontractorDetailDrawer.vue'
import { useChart } from '@/Composables/useChart'
import {
  TeamOutlined, DollarOutlined, CheckCircleOutlined, ExclamationCircleOutlined, WarningOutlined,
} from '@ant-design/icons-vue'

ChartJS.register(CategoryScale, LinearScale, BarElement, ArcElement, Title, Tooltip, Legend)
defineOptions({ layout: CrmLayout })

const props = defineProps({
  stats: { type: Object, default: () => ({}) },
  charts: { type: Object, default: () => ({}) },
  subcontractors: { type: Array, default: () => [] },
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

const canViewSubDetail = computed(() => can('subcontractor.view'))
const totalProgressItems = computed(() =>
  Number(props.stats?.inProgress || 0)
  + Number(props.stats?.completed || 0)
  + Number(props.stats?.delayed || 0)
  + Number(props.stats?.notStarted || 0)
)

const { defaultOptions, doughnutOptions, barOptions } = useChart()

const localFilters = reactive({
  project_id: props.filters?.project_id ? String(props.filters.project_id) : '',
  progress_status: props.filters?.progress_status || '',
  payment_status: props.filters?.payment_status || '',
  search: props.filters?.search || '',
})

watch(() => props.filters, (f) => {
  if (!f) return
  localFilters.project_id = f.project_id ? String(f.project_id) : ''
  localFilters.progress_status = f.progress_status || ''
  localFilters.payment_status = f.payment_status || ''
  localFilters.search = f.search || ''
}, { deep: true })

const applyFilters = () => {
  const params = {}
  if (localFilters.project_id) params.project_id = localFilters.project_id
  if (localFilters.progress_status) params.progress_status = localFilters.progress_status
  if (localFilters.payment_status) params.payment_status = localFilters.payment_status
  if (localFilters.search) params.search = localFilters.search
  router.get('/reports/subcontractors', params, { preserveState: true, preserveScroll: true })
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

const paymentStatusLabel = (s) => ({
  completed: 'Đã TT đủ',
  partial: 'TT một phần',
  pending: 'Chưa TT',
})[s] || s || '—'

const paymentStatusTag = (s) => ({
  completed: 'crm-tag--completed',
  partial: 'crm-tag--pending',
  pending: 'crm-tag--overdue',
})[s] || ''

// ── Chart 1: Progress Donut ──
const hasProgress = computed(() => (props.charts?.byProgress?.data || []).some((n) => Number(n) > 0))
const progressChartData = computed(() => ({
  labels: props.charts?.byProgress?.labels || [],
  datasets: [{
    data: props.charts?.byProgress?.data || [],
    backgroundColor: props.charts?.byProgress?.colors || ['#94A3B8', '#2E86C1', '#10B981', '#EF4444'],
    hoverOffset: 6,
  }],
}))
const donutOpts = computed(() => ({
  ...doughnutOptions,
  cutout: '62%',
  plugins: {
    ...doughnutOptions.plugins,
    legend: { ...doughnutOptions.plugins.legend, position: 'bottom' },
  },
}))

// ── Helper for Horizontal Stacked Bar ──
const buildStackedOpts = (onPick) => ({
  ...barOptions,
  onHover: (e, els) => { if (e?.native?.target) e.native.target.style.cursor = els?.length ? 'pointer' : 'default' },
  onClick: (_e, els) => { if (els?.length) onPick(els[0].index) },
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
      },
    },
  },
  scales: {
    x: { ...barOptions.scales.x, stacked: true, ticks: { ...barOptions.scales.x.ticks, callback: fmtAxis, font: { size: 10 } } },
    y: { ...barOptions.scales.y, stacked: true, ticks: { ...barOptions.scales.y.ticks, callback: shortAxisLabel, font: { size: 11 } } },
  },
})

// ── Chart 2: By Project ──
const hasByProject = computed(() => (props.charts?.byProject?.labels || []).length > 0)
const byProjectData = computed(() => ({
  labels: props.charts?.byProject?.labels || [],
  datasets: [
    {
      label: 'Đã thanh toán',
      data: props.charts?.byProject?.paid || [],
      backgroundColor: '#1B4F72',
      borderRadius: 4,
      barThickness: 16,
    },
    {
      label: 'Còn nợ phải trả',
      data: props.charts?.byProject?.debt || (props.charts?.byProject?.quotes || []).map((q, i) => Math.max(0, q - (props.charts?.byProject?.paid?.[i] || 0))),
      backgroundColor: '#8B5CF6',
      borderRadius: 4,
      barThickness: 16,
    },
  ],
}))
const projectBarOpts = computed(() => buildStackedOpts((idx) => {
  const pid = props.charts?.byProject?.project_ids?.[idx]
  if (!pid) return
  localFilters.project_id = localFilters.project_id === String(pid) ? '' : String(pid)
  applyFilters()
}))

// ── Chart 3: Top by Contract Value ──
const hasTopByValue = computed(() => (props.charts?.topByValue?.labels || []).length > 0)
const topByValueData = computed(() => ({
  labels: props.charts?.topByValue?.labels || [],
  datasets: [
    {
      label: 'Đã thanh toán',
      data: props.charts?.topByValue?.paid || [],
      backgroundColor: '#10B981',
      borderRadius: 4,
      barThickness: 16,
    },
    {
      label: 'Còn lại',
      data: (props.charts?.topByValue?.quotes || []).map((q, i) => Math.max(0, q - (props.charts?.topByValue?.paid?.[i] || 0))),
      backgroundColor: '#7DD3FC',
      borderRadius: 4,
      barThickness: 16,
    },
  ],
}))
const topValueBarOpts = computed(() => buildStackedOpts((idx) => {
  const name = props.charts?.topByValue?.labels?.[idx]
  if (!name) return
  localFilters.search = localFilters.search === name ? '' : name
  applyFilters()
}))

// ── Chart 4: Top by Remaining Debt ──
const hasTopByDebt = computed(() => (props.charts?.topByDebt?.labels || []).length > 0)
const topByDebtData = computed(() => ({
  labels: props.charts?.topByDebt?.labels || [],
  datasets: [{
    label: 'Còn nợ phải trả',
    data: props.charts?.topByDebt?.debt || [],
    backgroundColor: '#8B5CF6',
    borderRadius: 6,
    barThickness: 18,
  }],
}))
const topDebtBarOpts = computed(() => ({
  ...barOptions,
  onHover: (e, els) => { if (e?.native?.target) e.native.target.style.cursor = (canViewSubDetail.value && els?.length) ? 'pointer' : 'default' },
  onClick: (_e, els) => {
    if (!canViewSubDetail.value || !els?.length) return
    const name = props.charts?.topByDebt?.labels?.[els[0].index]
    if (name) openSubDetail({ name })
  },
  plugins: {
    ...barOptions.plugins,
    legend: { display: false },
    tooltip: {
      ...barOptions.plugins.tooltip,
      callbacks: {
        label: (ctx) => `Còn nợ: ${fmtVnd(ctx.raw)}`,
        afterLabel: (ctx) => {
          const i = ctx.dataIndex
          const q = props.charts?.topByDebt?.quotes?.[i]
          const p = props.charts?.topByDebt?.paid?.[i]
          return q !== undefined ? `Tổng HĐ: ${fmtVnd(q)} | Đã TT: ${fmtVnd(p || 0)}` : ''
        },
      },
    },
  },
  scales: {
    x: { ...barOptions.scales.x, ticks: { ...barOptions.scales.x.ticks, callback: fmtAxis } },
    y: { ...barOptions.scales.y, ticks: { ...barOptions.scales.y.ticks, callback: shortAxisLabel, font: { size: 11 } } },
  },
}))

// ── Detail Drawer (read-only drill-down) ──
const showDetailDrawer = ref(false)
const detailData = ref(null)
const activeSubName = ref('')
const detailLoading = ref(false)
const detailError = ref('')

const loadSubDetail = async (name) => {
  detailLoading.value = true
  detailError.value = ''
  try {
    const res = await fetch(`/subcontractors/detail?name=${encodeURIComponent(name)}`, {
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin',
    })
    if (!res.ok) throw new Error(`HTTP ${res.status}`)
    const json = await res.json()
    if (activeSubName.value !== name) return
    detailData.value = json
  } catch {
    if (activeSubName.value === name) detailError.value = 'Không thể tải dữ liệu chi tiết nhà thầu phụ. Vui lòng thử lại.'
  } finally {
    if (activeSubName.value === name) detailLoading.value = false
  }
}

const openSubDetail = (record) => {
  if (!canViewSubDetail.value || !record?.name) return
  activeSubName.value = record.name
  detailData.value = null
  showDetailDrawer.value = true
  loadSubDetail(record.name)
}

const goToManageSubcontractor = () => {
  showDetailDrawer.value = false
  const q = activeSubName.value ? `?search=${encodeURIComponent(activeSubName.value)}` : ''
  router.visit(`/subcontractors${q}`)
}

const columns = [
  { title: 'Nhà thầu phụ', key: 'name', width: 260 },
  { title: 'Tổng giá trị HĐ', key: 'total_quote', align: 'right', width: 165, sorter: (a, b) => (a.total_quote || 0) - (b.total_quote || 0) },
  { title: 'Tiến độ thanh toán', key: 'payment', width: 220 },
  { title: 'Còn nợ phải trả', key: 'remaining_amount', align: 'right', width: 165, sorter: (a, b) => (a.remaining_amount || 0) - (b.remaining_amount || 0) },
  { title: 'Trạng thái', key: 'payment_status', align: 'center', width: 140 },
]
</script>
