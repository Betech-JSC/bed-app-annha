<template>
  <Head title="Nhà thầu phụ" />

  <PageHeader title="Quản Lý Nhà Thầu Phụ" subtitle="Theo dõi tiến độ, thanh toán và đánh giá nhà thầu phụ toàn hệ thống">
    <template #actions>
      <a-button type="primary" size="large" class="rounded-xl" style="background: linear-gradient(135deg, #1B4F72, #2E86C1);" @click="showCreateModal">
        <template #icon><PlusOutlined /></template>
        Thêm nhà thầu phụ
      </a-button>
    </template>
  </PageHeader>

  <!-- ═══ Stats ═══ -->
  <div class="crm-stats-grid">
    <StatCard :value="stats.totalSubs" label="Tổng NTP" :icon="TeamOutlined" variant="primary" />
    <StatCard :value="formatMoney(stats.totalQuote)" label="Tổng giá trị HĐ" :icon="DollarOutlined" variant="success" format="text" />
    <StatCard :value="formatMoney(stats.totalPaid)" label="Đã thanh toán" :icon="CheckCircleOutlined" variant="accent" format="text" />
    <StatCard :value="stats.delayed" label="Chậm tiến độ" :icon="WarningOutlined" variant="warning" />
  </div>

  <!-- ═══ Charts ═══ -->
  <div class="grid grid-cols-1 xl:grid-cols-3 gap-6 mb-8">
    <ChartCard title="Tiến độ thi công" :subtitle="`${stats.totalSubs} nhà thầu`" :height="260">
      <Doughnut :data="progressChartData" :options="donutOpts" />
    </ChartCard>
    <ChartCard title="Giá trị theo dự án" subtitle="Tổng giá trị NTP / Đã thanh toán (click để lọc)" :height="260">
      <Bar :data="byProjectData" :options="projectBarOpts" />
    </ChartCard>
    <ChartCard title="Top nhà thầu" subtitle="Tổng giá trị NTP / Đã thanh toán (click để lọc)" :height="260">
      <Bar :data="topByValueData" :options="subBarOpts" />
    </ChartCard>
  </div>

  <!-- ═══ Filters ═══ -->
  <div class="crm-content-card mb-6">
    <div class="crm-content-card__header" style="border-bottom: none; padding-bottom: 0;">
      <div class="flex flex-wrap items-center gap-3 w-full">
        <a-input-search
          v-model:value="localFilters.search" placeholder="Tìm nhà thầu..." style="width: 220px;"
          size="large" allow-clear @search="applyFilters" @pressEnter="applyFilters"
        />
        <a-select v-model:value="localFilters.progress_status" style="width: 160px;" size="large" @change="applyFilters" placeholder="Tiến độ">
          <a-select-option value="">Tất cả</a-select-option>
          <a-select-option value="not_started">Chưa bắt đầu</a-select-option>
          <a-select-option value="in_progress">Đang thi công</a-select-option>
          <a-select-option value="completed">Hoàn thành</a-select-option>
          <a-select-option value="delayed">Chậm tiến độ</a-select-option>
        </a-select>
        <a-select v-model:value="localFilters.payment_status" style="width: 160px;" size="large" @change="applyFilters" placeholder="Thanh toán">
          <a-select-option value="">Tất cả</a-select-option>
          <a-select-option value="pending">Chưa TT</a-select-option>
          <a-select-option value="partial">TT 1 phần</a-select-option>
          <a-select-option value="completed">Đã TT đủ</a-select-option>
        </a-select>
        <a-select
          v-model:value="localFilters.project_id" style="width: 220px;" size="large"
          @change="applyFilters" placeholder="Dự án" allow-clear show-search
          :filter-option="filterOption" option-label-prop="label"
        >
          <a-select-option value="">Tất cả dự án</a-select-option>
          <a-select-option v-for="p in projects" :key="p.id" :value="String(p.id)" :label="`${p.code} - ${p.name}`">
            {{ p.code }} - {{ p.name }}
          </a-select-option>
        </a-select>
      </div>
    </div>
  </div>

  <!-- ═══ Table ═══ -->
  <div class="crm-content-card">
    <a-table
      :columns="columns" :data-source="subcontractors.data" :pagination="false"
      row-key="group_key" class="crm-table" :scroll="{ x: 820 }"
      :custom-row="(record) => ({ onClick: () => openSubDetail(record), class: 'cursor-pointer hover:bg-blue-50/40 transition-colors' })"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.dataIndex === 'name'">
          <div class="flex flex-col gap-0.5">
            <div class="font-semibold text-gray-800 text-sm hover:text-blue-600">{{ record.name }}</div>
            <div class="flex items-center gap-1.5 flex-wrap text-xs text-gray-400">
              <span v-if="record.category">{{ record.category }}</span>
              <span v-if="record.category">•</span>
              <span class="text-blue-600 font-medium">{{ record.projects_count }} công trình</span>
            </div>
          </div>
        </template>

        <template v-if="column.dataIndex === 'total_quote'">
          <div class="text-right font-semibold text-gray-800 text-sm">{{ formatMoney(record.total_quote) }}</div>
        </template>

        <template v-if="column.dataIndex === 'payment'">
          <div style="min-width: 150px;">
            <div class="flex items-center gap-2 mb-1">
              <a-progress :percent="paymentPct(record)" :size="5" :show-info="false" :stroke-color="paymentColor(record)" style="flex: 1;" />
              <span class="text-xs font-bold" :style="{ color: paymentColor(record) }">{{ paymentPct(record) }}%</span>
            </div>
            <div class="text-xs text-gray-400">{{ formatMoney(record.total_paid) }} / {{ formatMoney(record.total_quote) }}</div>
          </div>
        </template>

        <template v-if="column.dataIndex === 'remaining_amount'">
          <div
            class="text-right font-semibold text-sm"
            :class="Number(record.remaining_amount || 0) < 0 ? 'text-red-600' : (Number(record.remaining_amount || 0) > 0 ? 'text-red-500' : 'text-emerald-600')"
          >
            {{ Number(record.remaining_amount || 0) === 0 ? '0đ' : formatMoney(record.remaining_amount) }}
          </div>
        </template>

        <template v-if="column.dataIndex === 'payment_status'">
          <div class="text-center">
            <span class="crm-tag" :class="paymentStatusTag(record.payment_status)">{{ paymentStatusLabel(record.payment_status) }}</span>
          </div>
        </template>
      </template>
    </a-table>

    <div v-if="subcontractors.last_page > 1" class="flex justify-center py-4 border-t border-gray-100">
      <a-pagination
        :current="subcontractors.current_page" :total="subcontractors.total" :page-size="subcontractors.per_page"
        @change="(page) => router.visit(`/subcontractors?page=${page}&${buildQuery()}`)"
      />
    </div>
  </div>

  <!-- Empty -->
  <div v-if="!subcontractors.data?.length" class="text-center py-16">
    <TeamOutlined style="font-size: 56px; color: #D1D5DB;" />
    <p class="mt-4 text-gray-400 text-base">Chưa có nhà thầu phụ nào</p>
    <a-button type="primary" class="mt-3 rounded-xl" @click="showCreateModal">Thêm nhà thầu phụ đầu tiên</a-button>
  </div>

  <!-- ═══ Create/Edit Modal ═══ -->
  <a-modal
    v-model:open="formModalVisible"
    :title="editingSub ? 'Sửa nhà thầu phụ' : 'Thêm nhà thầu phụ'"
    :width="640"
    @ok="saveForm"
    ok-text="Lưu"
    cancel-text="Hủy"
    :confirm-loading="saving"
    centered
  >
    <div class="space-y-4 mt-4">
      <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Chọn từ danh sách hệ thống (không bắt buộc)</label>
        <a-select v-model:value="form.global_subcontractor_id" style="width: 100%;" size="large" allow-clear placeholder="Tìm nhà thầu đã có..." @change="onGlobalSubChange" show-search option-filter-prop="label">
          <a-select-option v-for="gs in globalSubcontractors" :key="gs.id" :value="gs.id" :label="gs.name">{{ gs.name }}</a-select-option>
        </a-select>
      </div>

      <div class="grid grid-cols-2 gap-4">
        <div class="col-span-2">
          <label class="block text-sm font-medium text-gray-700 mb-1">Tên nhà thầu phụ <span class="text-red-500">*</span></label>
          <a-input v-model:value="form.name" :disabled="!!form.global_subcontractor_id" placeholder="VD: Cty TNHH Xây Dựng ABC" size="large" />
          <div v-if="form.errors.name" class="text-red-500 text-xs mt-1">{{ form.errors.name }}</div>
        </div>
      </div>

      <div class="grid grid-cols-2 gap-4">
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Dự án <span class="text-red-500">*</span></label>
          <a-select v-model:value="form.project_id" style="width: 100%;" size="large" placeholder="Chọn dự án" show-search :filter-option="filterOption" option-label-prop="label">
            <a-select-option v-for="p in (editingSub ? projects : activeProjects)" :key="p.id" :value="p.id" :label="`${p.code} - ${p.name}`">{{ p.code }} - {{ p.name }}</a-select-option>
          </a-select>
          <div v-if="form.errors.project_id" class="text-red-500 text-xs mt-1">{{ form.errors.project_id }}</div>
        </div>
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Hạng mục</label>
          <a-input v-model:value="form.category" placeholder="VD: Điện, Nước, PCCC..." size="large" />
        </div>
      </div>

      <div class="grid grid-cols-2 gap-4">
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Giá trị hợp đồng (VNĐ) <span class="text-red-500">*</span></label>
          <a-input-number v-model:value="form.total_quote" style="width: 100%;" size="large" :min="0" :formatter="v => `${v}`.replace(/\B(?=(\d{3})+(?!\d))/g, ',')" :parser="v => v.replace(/,/g, '')" />
          <div v-if="form.errors.total_quote" class="text-red-500 text-xs mt-1">{{ form.errors.total_quote }}</div>
        </div>
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Trạng thái tiến độ</label>
          <a-select v-model:value="form.progress_status" style="width: 100%;" size="large" placeholder="Chọn trạng thái">
            <a-select-option value="not_started">Chưa bắt đầu</a-select-option>
            <a-select-option value="in_progress">Đang thi công</a-select-option>
            <a-select-option value="completed">Hoàn thành</a-select-option>
            <a-select-option value="delayed">Chậm tiến độ</a-select-option>
          </a-select>
        </div>
      </div>

      <div class="grid grid-cols-2 gap-4">
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Ngày bắt đầu</label>
          <a-date-picker v-model:value="formStartDate" style="width: 100%;" size="large" format="DD/MM/YYYY" />
        </div>
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Ngày kết thúc</label>
          <a-date-picker v-model:value="formEndDate" style="width: 100%;" size="large" format="DD/MM/YYYY" />
        </div>
      </div>

      <!-- Bank Info Collapsible -->
      <a-collapse ghost>
        <a-collapse-panel key="bank" header="Thông tin ngân hàng">
          <div class="space-y-3">
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">Ngân hàng</label>
              <a-input v-model:value="form.bank_name" placeholder="VD: Vietcombank" size="large" />
            </div>
            <div class="grid grid-cols-2 gap-4">
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Số tài khoản</label>
                <a-input v-model:value="form.bank_account_number" placeholder="Nhập STK" size="large" />
              </div>
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Chủ tài khoản</label>
                <a-input v-model:value="form.bank_account_name" placeholder="Tên chủ TK" size="large" />
              </div>
            </div>
          </div>
        </a-collapse-panel>
      </a-collapse>

      <div class="border-t pt-4 mt-4">
        <a-checkbox v-model:checked="form.create_cost" class="mb-2 text-sm font-medium">Tự động tạo chi phí dự án cho NTP này</a-checkbox>
        <div v-if="form.create_cost" class="mt-2">
          <label class="block text-sm font-medium text-gray-700 mb-1">Nhóm chi phí</label>
          <a-select v-model:value="form.cost_group_id" style="width: 100%;" size="large" allow-clear placeholder="Tự động tìm nhóm 'Nhà thầu phụ'">
            <a-select-option v-for="g in costGroups" :key="g.id" :value="g.id">{{ g.name }}</a-select-option>
          </a-select>
        </div>
      </div>

      <div class="border-t pt-4 mt-4">
        <div class="text-xs font-semibold text-gray-500 mb-2 flex items-center gap-1">
          <FileOutlined /> Báo giá / Hồ sơ đính kèm
        </div>
        <div class="border-2 border-dashed border-gray-200 rounded-xl p-4 transition-colors hover:border-blue-400 bg-gray-50/30">
          <!-- Existing files when editing -->
          <div v-if="editingSub && editingSub.attachments?.length" class="mb-3">
            <div class="text-[10px] font-bold text-gray-400 uppercase tracking-wider mb-2">Tài liệu hiện tại:</div>
            <div class="flex flex-wrap gap-2">
              <div v-for="att in editingSub.attachments" :key="att.id" 
                   class="flex items-center gap-1.5 px-3 py-1.5 bg-white border border-gray-100 rounded-xl text-xs text-gray-700 shadow-sm relative group">
                <a :href="att.file_url || att.file_path" target="_blank" class="flex items-center gap-1.5 text-gray-700 hover:text-blue-500">
                  <FileOutlined class="text-gray-400" />
                  <span class="truncate max-w-[120px]" :class="deletedAttachmentIds.includes(att.id) ? 'line-through text-red-400' : ''">{{ att.original_name || att.file_name }}</span>
                </a>
                <span class="text-[10px] text-gray-400">({{ formatFileSize(att.file_size) }})</span>
                <button type="button" @click="toggleSubAttachmentDeletion(att.id)" class="ml-1 text-gray-400 hover:text-red-500 transition-colors">
                  <UndoOutlined v-if="deletedAttachmentIds.includes(att.id)" class="text-blue-500" />
                  <DeleteOutlined v-else />
                </button>
              </div>
            </div>
          </div>
          <!-- Upload new files -->
          <div class="flex justify-between items-center mb-1">
            <label class="text-[10px] font-bold text-gray-500 uppercase block">Chọn tệp mới để tải lên ({{ subFiles.length }}) - Click để xem trước</label>
          </div>
          <div class="flex flex-wrap gap-2">
            <div v-for="(file, idx) in subFiles" :key="idx" class="relative group cursor-pointer" @click="openLocalFilePreview(file)">
              <div class="w-16 h-16 rounded-lg bg-white border border-blue-200 flex flex-col items-center justify-center overflow-hidden hover:border-blue-400 transition">
                <FileOutlined class="text-blue-400 text-lg" />
                <span class="text-[8px] text-gray-400 px-1 truncate w-full text-center">{{ file.name }}</span>
              </div>
              <button type="button" @click.stop="subFiles.splice(idx, 1)" class="absolute -top-1 -right-1 w-4 h-4 bg-red-500 text-white rounded-full flex items-center justify-center text-[10px] opacity-100 transition-opacity">×</button>
            </div>
            <label class="w-16 h-16 rounded-lg border border-dashed border-blue-300 bg-white/50 flex flex-col items-center justify-center cursor-pointer hover:bg-blue-50 transition-colors">
              <PlusOutlined class="text-blue-400" />
              <span class="text-[8px] text-blue-400 mt-1 uppercase font-bold">Thêm file</span>
              <input type="file" multiple class="hidden" @change="e => subFiles = [...subFiles, ...Array.from(e.target.files)]" />
            </label>
          </div>
        </div>
      </div>
    </div>
  </a-modal>

  <!-- ==================== SUBCONTRACTOR DETAIL DRAWER ==================== -->
  <SubcontractorDetailDrawer
    :open="showSubDetailDrawer"
    :loading="subDetailLoading"
    :error="subDetailError"
    :data="subDetail"
    :can-update="can('subcontractor.update')"
    @update:open="val => { showSubDetailDrawer = val; if (!val) subDetail = null }"
    @retry="activeSubName && loadSubDetail(activeSubName)"
    @edit="showEditModal"
    @attach="item => openAttachModal('subcontractor', item)"
    @delete="deleteSub"
    @delete-file="deleteUploadedFileDirectly"
  />

  <!-- Shared File Upload Modal -->
  <a-modal v-model:open="showAttachModal" :title="attachModalTitle" :width="540" @ok="submitAttachFiles" ok-text="Upload" cancel-text="Đóng" centered destroy-on-close class="crm-modal" :ok-button-props="{ disabled: !attachFiles.length }">
    <div class="mt-4">
      <a-form-item label="Chọn file mới" required>
        <input type="file" @change="onAttachFileChange" multiple class="block w-full text-sm py-2 px-3 border border-gray-300 rounded-lg" />
      </a-form-item>
      <div v-if="attachFiles.length" class="text-xs text-green-600">{{ attachFiles.length }} file sẵn sàng upload</div>
    </div>
  </a-modal>
</template>

<script setup>
import { ref, reactive, computed } from 'vue'
import { Head, router, useForm, usePage } from '@inertiajs/vue3'
import { Bar, Doughnut } from 'vue-chartjs'
import {
  Chart as ChartJS, CategoryScale, LinearScale, BarElement, ArcElement, Title, Tooltip, Legend,
} from 'chart.js'
import dayjs from 'dayjs'
import CrmLayout from '@/Layouts/CrmLayout.vue'
import PageHeader from '@/Components/Crm/PageHeader.vue'
import StatCard from '@/Components/Crm/StatCard.vue'
import ChartCard from '@/Components/Crm/ChartCard.vue'
import SubcontractorDetailDrawer from './SubcontractorDetailDrawer.vue'
import { useChart, CHART_COLORS } from '@/Composables/useChart'
import { useStatusFormat } from '@/Composables/useStatusFormat'
import { message } from 'ant-design-vue'
import {
  PlusOutlined, TeamOutlined, DollarOutlined, CheckCircleOutlined,
  WarningOutlined, DeleteOutlined, FileOutlined, UndoOutlined,
} from '@ant-design/icons-vue'

ChartJS.register(CategoryScale, LinearScale, BarElement, ArcElement, Title, Tooltip, Legend)

defineOptions({ layout: CrmLayout })

const props = defineProps({
  subcontractors: Object,
  stats: Object,
  charts: Object,
  projects: Array,
  activeProjects: Array,
  filters: Object,
  globalSubcontractors: Array,
  costGroups: Array,
})

const { defaultOptions, doughnutOptions, barOptions } = useChart()
const { paymentStatusLabel, paymentStatusTag } = useStatusFormat()

const filterOption = (input, option) => option.label?.toLowerCase().includes(input.toLowerCase())

// ============================================================
// FORMAT HELPERS
// ============================================================

const formatMoney = (v) => {
  if (!v && v !== 0) return '0đ'
  const num = parseFloat(v)
  if (Math.abs(num) >= 1e9) return `${(num / 1e9).toFixed(1)} tỷ`
  if (Math.abs(num) >= 1e6) return `${(num / 1e6).toFixed(1)} tr`
  return new Intl.NumberFormat('vi-VN').format(num) + 'đ'
}

const paymentPct = (sub) => {
  if (!sub?.total_quote || sub.total_quote <= 0) return 0
  return Math.min(Math.round((sub.total_paid / sub.total_quote) * 100), 100)
}

const paymentColor = (sub) => {
  const pct = paymentPct(sub)
  if (pct >= 100) return '#10B981'
  if (pct >= 50) return '#3B82F6'
  if (pct > 0) return '#F59E0B'
  return '#9CA3AF'
}

// ============================================================
// FILTERS
// ============================================================
const localFilters = reactive({ ...props.filters })

const buildQuery = () => {
  const params = new URLSearchParams()
  if (localFilters.search) params.set('search', localFilters.search)
  if (localFilters.progress_status) params.set('progress_status', localFilters.progress_status)
  if (localFilters.payment_status) params.set('payment_status', localFilters.payment_status)
  if (localFilters.project_id) params.set('project_id', localFilters.project_id)
  return params.toString()
}

const applyFilters = () => {
  router.visit(`/subcontractors?${buildQuery()}`, { preserveState: true })
}

// ============================================================
// CHARTS
// ============================================================
const donutOpts = computed(() => ({
  ...doughnutOptions,
  cutout: '60%',
  plugins: { ...doughnutOptions.plugins, legend: { ...doughnutOptions.plugins.legend, position: 'bottom' } }
}))

const progressChartData = computed(() => ({
  labels: props.charts?.byProgress?.labels || [],
  datasets: [{
    data: props.charts?.byProgress?.data || [],
    backgroundColor: props.charts?.byProgress?.colors || [],
    hoverOffset: 6,
  }]
}))

const byProjectData = computed(() => ({
  labels: props.charts?.byProject?.labels || [],
  datasets: [
    { label: 'Đã thanh toán', data: props.charts?.byProject?.paid || [], backgroundColor: 'rgba(16, 185, 129, 0.65)', borderRadius: 4, barThickness: 16 },
    { label: 'Còn lại', data: (props.charts?.byProject?.quotes || []).map((q, i) => Math.max(0, q - (props.charts?.byProject?.paid?.[i] || 0))), backgroundColor: 'rgba(59, 130, 246, 0.35)', borderRadius: 4, barThickness: 16 },
  ]
}))

// Helper cục bộ cho biểu đồ thanh ngang xếp chồng (bám đúng trục Y và hỗ trợ click lọc)
const buildStackedBarOpts = (onBarClick) => ({
  ...barOptions,
  onHover: (e, els) => { if (e?.native?.target) e.native.target.style.cursor = els?.length ? 'pointer' : 'default' },
  onClick: (_e, els) => { if (els?.length) onBarClick(els[0].index) },
  plugins: {
    ...defaultOptions.plugins,
    legend: { display: true, position: 'top', labels: { boxWidth: 12, padding: 8, font: { size: 11 } } },
    tooltip: {
      ...defaultOptions.plugins.tooltip,
      mode: 'index',
      axis: 'y',
      intersect: false,
      callbacks: {
        label: (ctx) => `${ctx.dataset.label}: ${formatMoney(ctx.raw)}`,
        footer: (items) => {
          if (!items?.length) return ''
          const idx = items[0].dataIndex ?? 0
          const ds = items[0].chart?.data?.datasets || []
          const paid = Number(ds[0]?.data?.[idx] || 0)
          const total = paid + Number(ds[1]?.data?.[idx] || 0)
          return `Đã TT / Tổng GT: ${formatMoney(paid)} / ${formatMoney(total)}`
        },
      },
    },
  },
  scales: {
    x: { ...barOptions.scales.x, stacked: true, grid: { color: 'rgba(0,0,0,0.04)' }, ticks: { ...barOptions.scales.x.ticks, callback: (v) => formatMoney(v), font: { size: 10 } } },
    y: {
      ...barOptions.scales.y, stacked: true, grid: { display: false },
      ticks: {
        ...barOptions.scales.y.ticks, font: { size: 10 },
        // Rút gọn nhãn dài để không bị cắt chữ đầu; tooltip vẫn hiển thị tên gốc
        callback(value) {
          const label = String(this.getLabelForValue(value) ?? '')
          return label.length > 22 ? `${label.slice(0, 22)}…` : label
        },
      },
    },
  },
})

const projectBarOpts = computed(() => buildStackedBarOpts((idx) => {
  const label = props.charts?.byProject?.labels?.[idx]
  const proj = (props.projects || []).find(p => (p.name || p.code) === label)
  if (!proj) return
  localFilters.project_id = String(localFilters.project_id) === String(proj.id) ? '' : String(proj.id)
  applyFilters()
}))

const subBarOpts = computed(() => buildStackedBarOpts((idx) => {
  const name = props.charts?.topByValue?.labels?.[idx]
  if (!name) return
  localFilters.search = localFilters.search === name ? '' : name
  applyFilters()
}))

const topByValueData = computed(() => ({
  labels: props.charts?.topByValue?.labels || [],
  datasets: [
    { label: 'Đã thanh toán', data: props.charts?.topByValue?.paid || [], backgroundColor: 'rgba(16, 185, 129, 0.65)', borderRadius: 4, barThickness: 16 },
    { label: 'Còn lại', data: (props.charts?.topByValue?.quotes || []).map((q, i) => Math.max(0, q - (props.charts?.topByValue?.paid?.[i] || 0))), backgroundColor: 'rgba(59, 130, 246, 0.35)', borderRadius: 4, barThickness: 16 },
  ]
}))

// ============================================================
// TABLE
// ============================================================
const columns = [
  { title: 'Nhà thầu phụ', dataIndex: 'name', key: 'name', width: 260 },
  { title: 'Tổng hợp đồng', dataIndex: 'total_quote', key: 'total_quote', width: 160, align: 'right' },
  { title: 'Tổng đã thanh toán', dataIndex: 'payment', key: 'payment', width: 220 },
  { title: 'Còn lại', dataIndex: 'remaining_amount', key: 'remaining_amount', width: 160, align: 'right' },
  { title: 'Trạng thái', dataIndex: 'payment_status', key: 'payment_status', width: 160, align: 'center' },
]

// ============================================================
// FORM
// ============================================================
const formModalVisible = ref(false)
const editingSub = ref(null)
const formStartDate = ref(null)
const formEndDate = ref(null)

const showSubDetailDrawer = ref(false)
const subDetail = ref(null)
const activeSubName = ref('')
const subDetailLoading = ref(false)
const subDetailError = ref('')

// Tải toàn bộ công trình, công nợ và lịch sử thanh toán của nhà thầu đang chọn
const loadSubDetail = async (name) => {
  subDetailLoading.value = true
  subDetailError.value = ''
  try {
    const res = await fetch(`/subcontractors/detail?name=${encodeURIComponent(name)}`, {
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin',
    })
    if (!res.ok) throw new Error(`HTTP ${res.status}`)
    const json = await res.json()
    if (activeSubName.value !== name) return
    if (!json.subcontractor) {
      showSubDetailDrawer.value = false
      subDetail.value = null
      return
    }
    subDetail.value = json
  } catch {
    if (activeSubName.value === name) subDetailError.value = 'Không thể tải dữ liệu chi tiết nhà thầu phụ. Vui lòng thử lại.'
  } finally {
    if (activeSubName.value === name) subDetailLoading.value = false
  }
}

const openSubDetail = (record) => {
  if (!record?.name) return
  activeSubName.value = record.name
  subDetail.value = null
  showSubDetailDrawer.value = true
  loadSubDetail(record.name)
}

const onGlobalSubChange = (id) => {
  if (!id) {
    form.name = '';
    return;
  }
  const gs = (props.globalSubcontractors || []).find(g => g.id === id)
  if (gs) { 
    form.name = gs.name; 
    form.bank_name = gs.bank_name || ''; 
    form.bank_account_number = gs.bank_account_number || ''; 
    form.bank_account_name = gs.bank_account_name || ''; 
    form.category = gs.category || '' 
  }
}

const form = useForm({
  project_id: null,
  name: '',
  category: '',
  total_quote: 0,
  bank_name: '',
  bank_account_number: '',
  bank_account_name: '',
  progress_start_date: '',
  progress_end_date: '',
  progress_status: 'not_started',
  global_subcontractor_id: null,
  create_cost: false,
  cost_group_id: null,
})

const subFiles = ref([])
const deletedAttachmentIds = ref([])
const showAttachModal = ref(false)
const attachTarget = ref(null)
const attachType = ref('subcontractor')
const attachModalTitle = computed(() => {
  return attachTarget.value ? `Đính kèm tài liệu: ${attachTarget.value.name}` : 'Đính kèm tài liệu'
})

const openAttachModal = (type, record) => {
  attachType.value = type
  attachTarget.value = record
  attachFiles.value = []
  showAttachModal.value = true
}

const attachFiles = ref([])
const onAttachFileChange = (e) => {
  attachFiles.value = Array.from(e.target.files)
}

const submitAttachFiles = () => {
  if (!attachFiles.value.length || !attachTarget.value) return
  const formData = new FormData()
  attachFiles.value.forEach((f) => formData.append('files[]', f))
  const url = `/projects/${attachTarget.value.project_id}/subcontractors/${attachTarget.value.id}/attach-files`
  router.post(url, formData, {
    forceFormData: true,
    preserveScroll: true,
    onSuccess: () => {
      showAttachModal.value = false
      attachFiles.value = []
      if (showSubDetailDrawer.value && activeSubName.value) {
        loadSubDetail(activeSubName.value)
      }
      message.success('Tải lên tài liệu thành công.')
    },
  })
}

const deleteUploadedFileDirectly = (fileId) => {
  router.delete(`/admin/files/${fileId}`, {
    preserveScroll: true,
    onSuccess: () => {
      message.success('Đã xóa tệp đính kèm thành công.')
      if (showSubDetailDrawer.value && activeSubName.value) {
        loadSubDetail(activeSubName.value)
      }
    }
  })
}

const openLocalFilePreview = (file) => {
  if (!file) return
  const url = URL.createObjectURL(file)
  window.open(url, '_blank')
}

const formatFileSize = (bytes) => {
  if (!bytes) return '0 B'
  const k = 1024
  const sizes = ['B', 'KB', 'MB', 'GB']
  const i = Math.floor(Math.log(bytes) / Math.log(k))
  return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i]
}

const toggleSubAttachmentDeletion = (id) => {
  if (deletedAttachmentIds.value.includes(id)) {
    deletedAttachmentIds.value = deletedAttachmentIds.value.filter(x => x !== id)
  } else {
    deletedAttachmentIds.value.push(id)
  }
}

const can = (perm) => {
  const auth = usePage().props.auth;
  const isSuperAdmin = auth?.user?.super_admin === true;
  const userPerms = auth?.user?.permissions || [];
  return isSuperAdmin || userPerms.includes(perm);
}

const showCreateModal = () => {
  editingSub.value = null
  form.reset()
  form.progress_status = 'not_started'
  form.create_cost = false
  form.cost_group_id = null
  form.global_subcontractor_id = null
  formStartDate.value = null
  formEndDate.value = null
  subFiles.value = []
  deletedAttachmentIds.value = []
  formModalVisible.value = true
}

const showEditModal = (record) => {
  editingSub.value = record
  form.project_id = record.project_id
  form.name = record.name
  form.category = record.category || ''
  form.total_quote = parseFloat(record.total_quote || 0)
  form.bank_name = record.bank_name || ''
  form.bank_account_number = record.bank_account_number || ''
  form.bank_account_name = record.bank_account_name || ''
  form.progress_status = record.progress_status || 'not_started'
  form.global_subcontractor_id = record.global_subcontractor_id || null
  form.create_cost = record.costs && record.costs.length > 0
  form.cost_group_id = record.costs?.[0]?.cost_group_id || null
  formStartDate.value = record.progress_start_date ? dayjs(record.progress_start_date) : null
  formEndDate.value = record.progress_end_date ? dayjs(record.progress_end_date) : null
  subFiles.value = []
  deletedAttachmentIds.value = []
  formModalVisible.value = true
}

// router.post với FormData không bật form.processing, nên tự giữ cờ để chặn bấm Lưu nhiều lần
const saving = ref(false)

const saveForm = () => {
  if (saving.value) return
  const startDateStr = formStartDate.value ? formStartDate.value.format('YYYY-MM-DD') : ''
  const endDateStr = formEndDate.value ? formEndDate.value.format('YYYY-MM-DD') : ''

  const fd = new FormData()
  if (editingSub.value) {
    fd.append('_method', 'PUT')
  }
  
  fd.append('project_id', form.project_id || '')
  if (form.global_subcontractor_id) {
    fd.append('global_subcontractor_id', form.global_subcontractor_id)
  }
  fd.append('name', form.name || '')
  fd.append('category', form.category || '')
  fd.append('total_quote', form.total_quote || 0)
  fd.append('bank_name', form.bank_name || '')
  fd.append('bank_account_number', form.bank_account_number || '')
  fd.append('bank_account_name', form.bank_account_name || '')
  fd.append('progress_start_date', startDateStr)
  fd.append('progress_end_date', endDateStr)
  fd.append('progress_status', form.progress_status || 'not_started')
  fd.append('create_cost', form.create_cost ? '1' : '0')
  if (form.create_cost && form.cost_group_id) {
    fd.append('cost_group_id', form.cost_group_id)
  }
  
  subFiles.value.forEach(f => fd.append('files[]', f))
  deletedAttachmentIds.value.forEach(id => fd.append('deleted_attachment_ids[]', id))

  const url = editingSub.value ? `/subcontractors/${editingSub.value.id}` : '/subcontractors'
  
  saving.value = true
  router.post(url, fd, {
    forceFormData: true,
    preserveScroll: true,
    // Luôn mở khóa nút Lưu khi request kết thúc (thành công, lỗi validate hay lỗi mạng)
    onFinish: () => { saving.value = false },
    onSuccess: () => {
      formModalVisible.value = false
      subFiles.value = []
      deletedAttachmentIds.value = []
      if (showSubDetailDrawer.value && activeSubName.value) {
        if (editingSub.value && form.name?.trim()) {
          activeSubName.value = form.name.trim()
        }
        loadSubDetail(activeSubName.value)
      }
    }
  })
}

const deleteSub = (id) => {
  router.delete(`/subcontractors/${id}`, {
    preserveScroll: true,
    onSuccess: () => {
      if (showSubDetailDrawer.value && activeSubName.value) {
        loadSubDetail(activeSubName.value)
      }
    }
  })
}
</script>
