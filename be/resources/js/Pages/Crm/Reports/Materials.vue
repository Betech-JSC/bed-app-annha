<template>
  <Head title="Báo cáo tổng quan vật tư" />

  <PageHeader
    title="Báo Cáo Tổng Quan Vật Tư"
    subtitle="Phân tích chi phí mua vật tư (dự án & kho công ty), giá trị tồn kho, nhập/xuất kho & cảnh báo định mức"
  >
    <template #actions>
      <div class="flex items-center gap-2.5 flex-wrap">
        <a-select
          v-model:value="localFilters.project_id"
          placeholder="Tất cả dự án"
          style="width: 220px;"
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
        <a-select v-model:value="localFilters.months" style="width: 145px;" @change="applyFilters">
          <a-select-option :value="6">6 tháng gần nhất</a-select-option>
          <a-select-option :value="12">12 tháng gần nhất</a-select-option>
          <a-select-option :value="24">24 tháng gần nhất</a-select-option>
        </a-select>
        <a-button
          v-if="can('material.view')"
          type="primary"
          size="middle"
          class="rounded-xl"
          style="background: linear-gradient(135deg, #1B4F72, #2E86C1);"
          @click="router.visit('/warehouse-inventory')"
        >
          <template #icon><InboxOutlined /></template>
          Kho vật tư
        </a-button>
      </div>
    </template>
  </PageHeader>

  <!-- 4 Executive KPI Cards -->
  <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 mb-8">
    <StatCard
      :value="fmtShort(stats.totalMaterialSpend)"
      label="Tổng chi mua vật tư"
      :icon="DollarOutlined"
      variant="primary"
      format="text"
      :subtext="`DA: ${fmtShort(stats.projectMaterialSpend)} · Kho: ${fmtShort(stats.warehouseBillsApproved)}`"
      :tooltip="`Tổng chi mua VT chống trùng xuất kho: ${fmtVnd(stats.totalMaterialSpend)} | Mua trực tiếp DA: ${fmtVnd(stats.projectMaterialSpend)} | Nhập kho công ty: ${fmtVnd(stats.warehouseBillsApproved)}`"
    />
    <StatCard
      :value="fmtShort(stats.warehouseInventoryValue)"
      label="Giá trị tồn kho công ty"
      :icon="InboxOutlined"
      variant="success"
      format="text"
      :subtext="`${stats.totalMaterialTypes || 0} danh mục VT`"
      :tooltip="`Giá trị tồn kho công ty chưa xuất: ${fmtVnd(stats.warehouseInventoryValue)} | Chi phí kho tồn (SSOT): ${fmtVnd(stats.warehouseInventoryCosts)}`"
    />
    <StatCard
      :value="stats.approvedBillsCount || 0"
      label="Phiếu vật tư đã duyệt"
      :icon="FileTextOutlined"
      variant="accent"
      :subtext="`${stats.pendingBillsCount || 0} phiếu chờ duyệt`"
      :tooltip="`Đã duyệt: ${stats.approvedBillsCount || 0} phiếu | Đang chờ duyệt: ${stats.pendingBillsCount || 0} phiếu`"
    />
    <StatCard
      :value="stats.exceededQuotasCount || 0"
      label="Hạng mục vượt định mức"
      :icon="WarningOutlined"
      :variant="(stats.exceededQuotasCount || 0) > 0 ? 'danger' : 'success'"
      :subtext="`Cận biên: ${stats.warningQuotasCount || 0}`"
      :tooltip="`Vượt định mức (>100%): ${stats.exceededQuotasCount || 0} | Cảnh báo cận biên (>=80%): ${stats.warningQuotasCount || 0}`"
    />
  </div>

  <!-- 4 Chart.js Analytics Charts (2x2 Grid) -->
  <div class="grid grid-cols-1 xl:grid-cols-2 gap-6 mb-8">
    <ChartCard
      title="1. Xu hướng mua vật tư theo tháng"
      subtitle="Chi mua trực tiếp dự án vs Nhập kho công ty (chứng từ đã duyệt)"
      :height="300"
    >
      <Bar v-if="hasMonthlySpend" :data="monthlySpendData" :options="monthlySpendOpts" />
      <a-empty v-else description="Chưa có dữ liệu mua vật tư trong kỳ" class="pt-16" />
    </ChartCard>

    <ChartCard
      title="2. Top 10 vật tư theo giá trị mua"
      subtitle="Xếp hạng theo tổng chi phí mua cao nhất"
      :height="300"
    >
      <Bar v-if="hasTopMaterials" :data="topMaterialsData" :options="topMaterialsOpts" />
      <a-empty v-else description="Chưa có dữ liệu thống kê vật tư" class="pt-16" />
    </ChartCard>

    <ChartCard
      title="3. Phân bổ chi phí vật tư theo dự án"
      subtitle="Nhấn vào cột dự án để lọc nhanh báo cáo theo dự án đó"
      :height="300"
    >
      <Bar v-if="hasByProject" :data="byProjectData" :options="byProjectOpts" />
      <a-empty v-else description="Chưa có chi phí vật tư theo dự án" class="pt-16" />
    </ChartCard>

    <ChartCard
      title="4. Nhập kho vs Xuất kho công ty theo tháng"
      subtitle="Đối chiếu lưu chuyển giá trị vật tư kho tổng theo tháng"
      :height="300"
    >
      <Bar v-if="hasWarehouseFlow" :data="warehouseFlowData" :options="warehouseFlowOpts" />
      <a-empty v-else description="Chưa có giao dịch nhập/xuất kho trong kỳ" class="pt-16" />
    </ChartCard>
  </div>

  <!-- Quota Alerts Card -->
  <div class="crm-content-card mb-8">
    <div class="crm-content-card__header flex-wrap gap-3">
      <div class="flex items-center gap-2.5">
        <div>
          <h3 class="crm-content-card__title flex items-center gap-2">
            <span>Cảnh báo định mức vật tư</span>
            <a-tag v-if="(stats.exceededQuotasCount || 0) > 0" color="red" class="rounded-full m-0 font-semibold">
              {{ stats.exceededQuotasCount }} vượt định mức
            </a-tag>
            <a-tag v-else color="green" class="rounded-full m-0 font-semibold">
              Ổn định
            </a-tag>
          </h3>
          <p class="crm-content-card__subtitle">Theo dõi các hạng mục vật tư đã dùng thực tế tiệm cận hoặc vượt định mức dự toán</p>
        </div>
      </div>
    </div>

    <a-table
      :columns="quotaCols"
      :data-source="quotaAlerts || []"
      :pagination="{ pageSize: 10, showTotal: (t) => `Tổng ${t} cảnh báo` }"
      row-key="id"
      class="crm-table"
      :scroll="{ x: 960 }"
      size="small"
    >
      <template #emptyText>
        <div class="py-8 text-center text-sm text-emerald-700 font-medium">
          Không có hạng mục vật tư nào vượt hoặc tiệm cận định mức
        </div>
      </template>
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'project'">
          <a
            class="font-semibold text-slate-800 hover:text-[#1B4F72] cursor-pointer"
            @click="router.visit(`/projects/${record.project_id}`)"
          >
            {{ record.project_name }}
          </a>
          <div class="text-[11px] font-mono text-slate-400">{{ record.project_code }}</div>
        </template>
        <template v-else-if="column.key === 'material'">
          <div class="font-semibold text-slate-800">{{ record.material_name }}</div>
          <div class="text-[11px] text-slate-400">{{ record.material_code }} · ĐVT: {{ record.unit || '—' }}</div>
        </template>
        <template v-else-if="column.key === 'planned'">
          <span class="font-medium text-slate-700">{{ fmtQty(record.planned_quantity) }} {{ record.unit }}</span>
        </template>
        <template v-else-if="column.key === 'actual'">
          <span class="font-bold" :class="record.is_exceeded ? 'text-rose-600' : 'text-amber-600'">
            {{ fmtQty(record.actual_quantity) }} {{ record.unit }}
          </span>
        </template>
        <template v-else-if="column.key === 'usage'">
          <div style="min-width: 120px;">
            <div class="flex justify-between text-xs mb-1">
              <span class="font-bold" :class="record.is_exceeded ? 'text-rose-600' : 'text-amber-600'">
                {{ record.usage_percentage }}%
              </span>
              <span class="text-[11px] text-slate-500">
                {{ record.variance_percentage > 0 ? `+${record.variance_percentage}%` : `${record.variance_percentage}%` }}
              </span>
            </div>
            <a-progress
              :percent="Math.min(100, Math.round(record.usage_percentage || 0))"
              :size="5"
              :show-info="false"
              :stroke-color="record.is_exceeded ? '#EF4444' : '#F59E0B'"
            />
          </div>
        </template>
        <template v-else-if="column.key === 'status'">
          <a-tag :color="record.is_exceeded ? 'red' : 'orange'" class="rounded-full text-xs font-semibold">
            {{ record.is_exceeded ? 'Vượt định mức' : 'Cận biên' }}
          </a-tag>
        </template>
      </template>
    </a-table>
  </div>

  <!-- Materials Summary Table -->
  <div class="crm-content-card mb-8">
    <div class="crm-content-card__header flex-wrap gap-3">
      <div>
        <h3 class="crm-content-card__title">Bảng tổng hợp chi phí & tồn kho theo vật tư</h3>
        <p class="crm-content-card__subtitle">Tổng hợp số lượng, chi phí mua đã duyệt và tồn kho hiện tại</p>
      </div>
      <a-input-search
        v-model:value="localFilters.search"
        placeholder="Tìm tên hoặc mã vật tư..."
        style="width: 240px;"
        allow-clear
        @search="applyFilters"
        @pressEnter="applyFilters"
      />
    </div>

    <a-table
      :columns="summaryCols"
      :data-source="materialsSummary || []"
      :pagination="{ pageSize: 15, showSizeChanger: true, showTotal: (t) => `Tổng ${t} vật tư` }"
      row-key="material_id"
      class="crm-table"
      :scroll="{ x: 1020 }"
      size="middle"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'name'">
          <div class="font-semibold text-slate-800 text-sm">{{ record.name }}</div>
          <div class="text-xs font-mono text-slate-400">{{ record.code }}</div>
        </template>
        <template v-else-if="column.key === 'unit_price'">
          <span class="text-slate-700">{{ fmtVnd(record.unit_price) }}</span>
        </template>
        <template v-else-if="column.key === 'total_quantity'">
          <span class="font-semibold text-slate-800">{{ fmtQty(record.total_quantity) }}</span>
          <span class="text-xs text-slate-400 ml-1">{{ record.unit }}</span>
        </template>
        <template v-else-if="column.key === 'total_spend'">
          <span class="font-bold text-[#1B4F72]">{{ fmtVnd(record.total_spend) }}</span>
        </template>
        <template v-else-if="column.key === 'warehouse_stock'">
          <span class="font-semibold" :class="(record.warehouse_stock || 0) > 0 ? 'text-emerald-700' : 'text-slate-400'">
            {{ fmtQty(record.warehouse_stock) }}
          </span>
          <span class="text-xs text-slate-400 ml-1">{{ record.unit }}</span>
        </template>
        <template v-else-if="column.key === 'warehouse_value'">
          <span class="font-semibold text-emerald-700">{{ fmtVnd(record.warehouse_value) }}</span>
        </template>
      </template>
    </a-table>
  </div>
</template>

<script setup>
import { reactive, computed, watch } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import { Bar } from 'vue-chartjs'
import {
  Chart as ChartJS, CategoryScale, LinearScale, BarElement, Title, Tooltip, Legend,
} from 'chart.js'
import CrmLayout from '@/Layouts/CrmLayout.vue'
import PageHeader from '@/Components/Crm/PageHeader.vue'
import StatCard from '@/Components/Crm/StatCard.vue'
import ChartCard from '@/Components/Crm/ChartCard.vue'
import { useChart } from '@/Composables/useChart'
import {
  DollarOutlined, InboxOutlined, FileTextOutlined, WarningOutlined,
} from '@ant-design/icons-vue'

ChartJS.register(CategoryScale, LinearScale, BarElement, Title, Tooltip, Legend)
defineOptions({ layout: CrmLayout })

const props = defineProps({
  stats: { type: Object, default: () => ({}) },
  charts: { type: Object, default: () => ({}) },
  materialsSummary: { type: Array, default: () => [] },
  quotaAlerts: { type: Array, default: () => [] },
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

const { defaultOptions, barOptions } = useChart()

const localFilters = reactive({
  project_id: props.filters?.project_id ? String(props.filters.project_id) : '',
  search: props.filters?.search || '',
  months: Number(props.filters?.months || 12),
})

watch(() => props.filters, (f) => {
  if (!f) return
  localFilters.project_id = f.project_id ? String(f.project_id) : ''
  localFilters.search = f.search || ''
  localFilters.months = Number(f.months || 12)
}, { deep: true })

const applyFilters = () => {
  const params = {}
  if (localFilters.project_id) params.project_id = localFilters.project_id
  if (localFilters.search) params.search = localFilters.search
  if (localFilters.months && localFilters.months !== 12) params.months = localFilters.months
  router.get('/reports/materials', params, { preserveState: true, preserveScroll: true })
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

const fmtQty = (v) => new Intl.NumberFormat('vi-VN', { maximumFractionDigits: 2 }).format(Number(v || 0))

const fmtAxis = (v) => {
  const num = Number(v || 0)
  if (Math.abs(num) >= 1e9) return `${(num / 1e9).toFixed(1)}T`
  if (Math.abs(num) >= 1e6) return `${(num / 1e6).toFixed(0)}Tr`
  if (Math.abs(num) >= 1e3) return `${(num / 1e3).toFixed(0)}K`
  return String(num)
}

function shortAxisLabel(value) {
  const label = String(this.getLabelForValue(value) ?? '')
  return label.length > 24 ? `${label.slice(0, 24)}…` : label
}

// ── Chart 1: Monthly Material Spend ──
const hasMonthlySpend = computed(() => (props.charts?.monthlySpend?.labels || []).length > 0)
const monthlySpendData = computed(() => ({
  labels: props.charts?.monthlySpend?.labels || [],
  datasets: [
    {
      label: 'Mua trực tiếp dự án',
      data: props.charts?.monthlySpend?.project_bills || [],
      backgroundColor: '#1B4F72',
      borderRadius: 6,
      stack: 'spend',
      maxBarThickness: 28,
    },
    {
      label: 'Nhập kho công ty',
      data: props.charts?.monthlySpend?.warehouse_bills || [],
      backgroundColor: '#10B981',
      borderRadius: 6,
      stack: 'spend',
      maxBarThickness: 28,
    },
  ],
}))
const monthlySpendOpts = computed(() => ({
  ...defaultOptions,
  plugins: {
    ...defaultOptions.plugins,
    legend: { ...defaultOptions.plugins.legend, position: 'bottom' },
    tooltip: {
      ...defaultOptions.plugins.tooltip,
      callbacks: {
        label: (ctx) => `${ctx.dataset.label}: ${fmtVnd(ctx.raw)}`,
        footer: (items) => {
          const idx = items?.[0]?.dataIndex
          const total = props.charts?.monthlySpend?.total?.[idx]
          return total !== undefined ? `Tổng tháng: ${fmtVnd(total)}` : ''
        },
      },
    },
  },
  scales: {
    x: { ...defaultOptions.scales.x, stacked: true },
    y: { ...defaultOptions.scales.y, stacked: true, ticks: { ...defaultOptions.scales.y.ticks, callback: fmtAxis } },
  },
}))

// ── Chart 2: Top 10 Materials ──
const hasTopMaterials = computed(() => (props.charts?.topMaterials?.labels || []).length > 0)
const topMaterialsData = computed(() => ({
  labels: props.charts?.topMaterials?.labels || [],
  datasets: [{
    label: 'Giá trị mua',
    data: props.charts?.topMaterials?.values || [],
    backgroundColor: '#2E86C1',
    borderRadius: 6,
    barThickness: 18,
  }],
}))
const topMaterialsOpts = computed(() => ({
  ...barOptions,
  plugins: {
    ...barOptions.plugins,
    legend: { display: false },
    tooltip: {
      ...barOptions.plugins.tooltip,
      callbacks: {
        label: (ctx) => `Giá trị: ${fmtVnd(ctx.raw)}`,
        afterLabel: (ctx) => {
          const qty = props.charts?.topMaterials?.quantities?.[ctx.dataIndex]
          const unit = props.charts?.topMaterials?.units?.[ctx.dataIndex] || ''
          return qty !== undefined ? `Số lượng: ${fmtQty(qty)} ${unit}` : ''
        },
      },
    },
  },
  scales: {
    x: { ...barOptions.scales.x, ticks: { ...barOptions.scales.x.ticks, callback: fmtAxis } },
    y: { ...barOptions.scales.y, ticks: { ...barOptions.scales.y.ticks, callback: shortAxisLabel, font: { size: 11 } } },
  },
}))

// ── Chart 3: Material Spend by Project ──
const hasByProject = computed(() => (props.charts?.byProject?.labels || []).length > 0)
const byProjectData = computed(() => ({
  labels: props.charts?.byProject?.labels || [],
  datasets: [{
    label: 'Chi phí vật tư',
    data: props.charts?.byProject?.values || [],
    backgroundColor: '#1B4F72',
    borderRadius: 6,
    barThickness: 18,
  }],
}))
const byProjectOpts = computed(() => ({
  ...barOptions,
  onHover: (e, els) => { if (e?.native?.target) e.native.target.style.cursor = els?.length ? 'pointer' : 'default' },
  onClick: (_e, els) => {
    if (!els?.length) return
    const pid = props.charts?.byProject?.project_ids?.[els[0].index]
    if (!pid) return
    localFilters.project_id = localFilters.project_id === String(pid) ? '' : String(pid)
    applyFilters()
  },
  plugins: {
    ...barOptions.plugins,
    legend: { display: false },
    tooltip: { ...barOptions.plugins.tooltip, callbacks: { label: (ctx) => `Chi phí VT: ${fmtVnd(ctx.raw)}` } },
  },
  scales: {
    x: { ...barOptions.scales.x, ticks: { ...barOptions.scales.x.ticks, callback: fmtAxis } },
    y: { ...barOptions.scales.y, ticks: { ...barOptions.scales.y.ticks, callback: shortAxisLabel, font: { size: 11 } } },
  },
}))

// ── Chart 4: Warehouse Import vs Export ──
const hasWarehouseFlow = computed(() => (props.charts?.warehouseFlow?.labels || []).length > 0)
const warehouseFlowData = computed(() => ({
  labels: props.charts?.warehouseFlow?.labels || [],
  datasets: [
    {
      label: 'Nhập kho công ty',
      data: props.charts?.warehouseFlow?.imports || [],
      backgroundColor: '#10B981',
      borderRadius: 6,
      maxBarThickness: 22,
    },
    {
      label: 'Xuất kho sang dự án',
      data: props.charts?.warehouseFlow?.exports || [],
      backgroundColor: '#F59E0B',
      borderRadius: 6,
      maxBarThickness: 22,
    },
  ],
}))
const warehouseFlowOpts = computed(() => ({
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

// ── Tables ──
const quotaCols = [
  { title: 'Dự án', key: 'project', width: 220 },
  { title: 'Vật tư', key: 'material', width: 220 },
  { title: 'Định mức', key: 'planned', align: 'right', width: 120 },
  { title: 'Thực tế', key: 'actual', align: 'right', width: 120 },
  { title: 'Mức sử dụng', key: 'usage', width: 170 },
  { title: 'Cảnh báo', key: 'status', align: 'center', width: 130 },
]

const summaryCols = [
  { title: 'Vật tư', key: 'name', width: 240 },
  { title: 'ĐVT', dataIndex: 'unit', width: 80, align: 'center' },
  { title: 'Đơn giá tham chiếu', key: 'unit_price', align: 'right', width: 145 },
  { title: 'Tổng SL mua', key: 'total_quantity', align: 'right', width: 135, sorter: (a, b) => (a.total_quantity || 0) - (b.total_quantity || 0) },
  { title: 'Tổng chi mua', key: 'total_spend', align: 'right', width: 155, sorter: (a, b) => (a.total_spend || 0) - (b.total_spend || 0) },
  { title: 'Tồn kho công ty', key: 'warehouse_stock', align: 'right', width: 135 },
  { title: 'Giá trị tồn kho', key: 'warehouse_value', align: 'right', width: 150, sorter: (a, b) => (a.warehouse_value || 0) - (b.warehouse_value || 0) },
  { title: 'Số phiếu', dataIndex: 'bills_count', align: 'center', width: 95 },
]
</script>
