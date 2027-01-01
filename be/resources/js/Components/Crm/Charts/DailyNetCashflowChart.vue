<template>
  <div class="crm-chart-card">
    <div class="crm-chart-card__header flex-wrap gap-3">
      <div>
        <h3 class="crm-chart-card__title">{{ title }}</h3>
        <p class="crm-chart-card__subtitle">{{ subtitle }}</p>
      </div>
      <div class="flex items-center gap-2">
        <a-radio-group
          :value="range"
          size="small"
          button-style="solid"
          :disabled="loading"
          @change="(e) => $emit('update:range', e.target.value)"
        >
          <a-radio-button value="1m">1 tháng</a-radio-button>
          <a-radio-button value="3m">3 tháng</a-radio-button>
          <a-radio-button value="all">Tất cả</a-radio-button>
        </a-radio-group>
      </div>
    </div>

    <div class="p-4 sm:p-5">
      <!-- KPI Hero + Negative Days Alert -->
      <div class="flex flex-wrap items-center justify-between gap-4 mb-4 pb-4 border-b border-slate-100">
        <div>
          <div class="text-xs font-semibold uppercase tracking-wider text-slate-400">
            Dòng tiền ròng lũy kế hiện tại
          </div>
          <div
            class="text-2xl sm:text-3xl font-extrabold tracking-tight mt-0.5"
            :class="currentNet >= 0 ? 'text-emerald-600' : 'text-rose-600'"
          >
            {{ fmtVnd(currentNet) }}
          </div>
        </div>

        <div class="flex flex-col sm:items-end gap-1.5">
          <div
            v-if="negativeDaysCount > 0"
            class="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-rose-50 border border-rose-200/80 text-xs font-semibold text-rose-700"
          >
            <span class="w-2 h-2 rounded-full bg-rose-500 flex-shrink-0"></span>
            <span>
              Có <strong>{{ negativeDaysCount }}</strong> ngày âm, sâu nhất
              <strong>–{{ fmtMillions(Math.abs(deepestNegativeValue || 0)) }}</strong>
              ngày <strong>{{ deepestNegativeDateLabel }}</strong>
            </span>
          </div>
          <div
            v-else-if="hasData"
            class="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-emerald-50 border border-emerald-200/80 text-xs font-semibold text-emerald-700"
          >
            <span class="w-2 h-2 rounded-full bg-emerald-500 flex-shrink-0"></span>
            <span>Không có ngày âm dòng tiền trong kỳ đã chọn</span>
          </div>

          <div v-if="hasData" class="flex items-center gap-3 text-[11px] text-slate-500">
            <span>Thu kỳ lọc: <strong class="text-emerald-700">{{ fmtShort(data?.total_in || 0) }}</strong></span>
            <span>•</span>
            <span>Chi kỳ lọc: <strong class="text-rose-700">{{ fmtShort(data?.total_out || 0) }}</strong></span>
          </div>
        </div>
      </div>

      <div v-if="!hasData" class="py-12 text-center text-sm text-gray-400">
        Chưa có phát sinh dòng tiền theo ngày
      </div>

      <div v-else class="relative w-full" :style="{ height: height + 'px' }">
        <canvas ref="chartCanvas"></canvas>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount, nextTick } from 'vue'
import {
  Chart,
  CategoryScale,
  LinearScale,
  LineElement,
  PointElement,
  LineController,
  Tooltip,
  Legend,
  Filler,
} from 'chart.js'

Chart.register(
  CategoryScale,
  LinearScale,
  LineElement,
  PointElement,
  LineController,
  Tooltip,
  Legend,
  Filler
)

const props = defineProps({
  data: {
    type: Object,
    default: () => ({
      range: 'all',
      current_net: 0,
      total_in: 0,
      total_out: 0,
      negative_days_count: 0,
      deepest_negative_value: null,
      deepest_negative_date: null,
      deepest_negative_date_label: null,
      points: [],
    }),
  },
  range: {
    type: String,
    default: 'all',
  },
  loading: {
    type: Boolean,
    default: false,
  },
  title: {
    type: String,
    default: '2. Dòng tiền ròng theo ngày',
  },
  subtitle: {
    type: String,
    default: 'Thu KH (không góp vốn) − Thực chi toàn công ty (chống cộng trùng vật tư kho & tài sản)',
  },
  height: {
    type: Number,
    default: 310,
  },
})

defineEmits(['update:range'])

const chartCanvas = ref(null)
let chartInstance = null

const points = computed(() => props.data?.points || [])
const hasData = computed(() => points.value.length > 0)
const currentNet = computed(() => Number(props.data?.current_net || 0))
const negativeDaysCount = computed(() => Number(props.data?.negative_days_count || 0))
const deepestNegativeValue = computed(() => props.data?.deepest_negative_value)
const deepestNegativeDateLabel = computed(() => {
  if (props.data?.deepest_negative_date_label) return props.data.deepest_negative_date_label
  if (!props.data?.deepest_negative_date) return '—'
  const parts = String(props.data.deepest_negative_date).split('-')
  return parts.length === 3 ? `${parts[2]}/${parts[1]}` : props.data.deepest_negative_date
})

const fmtVnd = (v) =>
  new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND', maximumFractionDigits: 0 }).format(Number(v || 0))

const fmtShort = (v) => {
  const num = Number(v || 0)
  const abs = Math.abs(num)
  const sign = num < 0 ? '-' : ''
  if (abs >= 1e9) return `${sign}${(abs / 1e9).toFixed(2)} tỷ`
  if (abs >= 1e6) return `${sign}${(abs / 1e6).toFixed(1)} tr`
  if (abs >= 1e3) return `${sign}${(abs / 1e3).toFixed(0)}k`
  return `${num}đ`
}

const fmtMillions = (absVnd) => {
  const val = Number(absVnd || 0)
  if (val >= 1e9) {
    return `${(val / 1e9).toFixed(2)} tỷ`
  }
  const tr = val / 1e6
  return `${tr >= 100 ? Math.round(tr) : tr.toFixed(1)} triệu`
}

const fmtAxis = (v) => {
  const num = Number(v || 0)
  const abs = Math.abs(num)
  const sign = num < 0 ? '-' : ''
  if (abs >= 1e9) return `${sign}${(abs / 1e9).toFixed(1)}T`
  if (abs >= 1e6) return `${sign}${(abs / 1e6).toFixed(0)}Tr`
  if (abs >= 1e3) return `${sign}${(abs / 1e3).toFixed(0)}K`
  return '0'
}

const formatFullDate = (isoDate) => {
  if (!isoDate) return ''
  const parts = String(isoDate).split('-')
  return parts.length === 3 ? `${parts[2]}/${parts[1]}/${parts[0]}` : isoDate
}

const destroyChart = () => {
  if (chartInstance) {
    chartInstance.destroy()
    chartInstance = null
  }
}

const renderChart = () => {
  destroyChart()
  if (!hasData.value || !chartCanvas.value) return

  const pts = points.value
  const labels = pts.map((p) => p.label)
  const values = pts.map((p) => Number(p.cumulative_net || 0))

  chartInstance = new Chart(chartCanvas.value.getContext('2d'), {
    type: 'line',
    data: {
      labels,
      datasets: [
        {
          label: 'Dòng tiền ròng lũy kế',
          data: values,
          stepped: true,
          borderWidth: 2.2,
          borderColor: (ctx) => {
            const val = ctx?.chart?.data?.datasets?.[0]?.data?.at(-1) ?? 0
            return val >= 0 ? '#10B981' : '#EF4444'
          },
          segment: {
            borderColor: (ctx) => {
              const y0 = ctx.p0?.parsed?.y ?? 0
              const y1 = ctx.p1?.parsed?.y ?? 0
              if (y0 >= 0 && y1 >= 0) return '#10B981'
              if (y0 < 0 && y1 < 0) return '#EF4444'

              // Zero-crossing segment: split color cleanly at exact y = 0 pixel
              const chart = ctx.chart
              const yScale = chart?.scales?.y
              if (!yScale || !chart?.ctx) {
                return y0 >= 0 ? '#10B981' : '#EF4444'
              }
              const zeroY = yScale.getPixelForValue(0)
              const topY = Math.min(ctx.p0.y, ctx.p1.y)
              const bottomY = Math.max(ctx.p0.y, ctx.p1.y)
              if (bottomY - topY < 1) {
                return y0 >= 0 ? '#10B981' : '#EF4444'
              }
              const stop = Math.max(0, Math.min(1, (zeroY - topY) / (bottomY - topY)))
              const gradient = chart.ctx.createLinearGradient(0, topY, 0, bottomY)
              gradient.addColorStop(0, '#10B981')
              gradient.addColorStop(stop, '#10B981')
              gradient.addColorStop(stop, '#EF4444')
              gradient.addColorStop(1, '#EF4444')
              return gradient
            },
          },
          fill: {
            target: 'origin',
            above: 'rgba(16, 185, 129, 0.20)',
            below: 'rgba(239, 68, 68, 0.22)',
          },
          pointRadius: pts.length <= 35 ? 2.5 : 0,
          pointHoverRadius: 5,
          pointBackgroundColor: values.map((v) => (v >= 0 ? '#10B981' : '#EF4444')),
          pointBorderColor: '#FFFFFF',
          pointBorderWidth: 1.5,
        },
      ],
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      interaction: { mode: 'index', intersect: false },
      plugins: {
        legend: { display: false },
        tooltip: {
          backgroundColor: '#0F172A',
          padding: 12,
          cornerRadius: 10,
          callbacks: {
            title: (items) => {
              const idx = items?.[0]?.dataIndex
              const pt = pts[idx]
              return pt ? `Ngày ${formatFullDate(pt.date)}` : ''
            },
            label: (ctx) => ` Số dư lũy kế: ${fmtVnd(ctx.raw)}`,
            afterBody: (items) => {
              const idx = items?.[0]?.dataIndex
              const pt = pts[idx]
              if (!pt) return ''
              return [
                ` • Thu KH trong ngày: ${fmtVnd(pt.daily_in || 0)}`,
                ` • Chi toàn công ty: ${fmtVnd(pt.daily_out || 0)}`,
              ]
            },
          },
        },
      },
      scales: {
        x: {
          grid: { display: false },
          ticks: {
            color: '#64748B',
            font: { size: 11 },
            maxTicksLimit: 12,
            autoSkip: true,
          },
          border: { display: false },
        },
        y: {
          grid: {
            color: (ctx) => (ctx.tick?.value === 0 ? '#64748B' : '#F1F5F9'),
            lineWidth: (ctx) => (ctx.tick?.value === 0 ? 1.5 : 1),
          },
          ticks: {
            color: '#64748B',
            font: { size: 11 },
            callback: (v) => fmtAxis(v),
          },
          border: { display: false },
        },
      },
    },
  })
}

onMounted(() => {
  nextTick(renderChart)
})

watch(
  () => props.data,
  () => {
    nextTick(renderChart)
  },
  { deep: true }
)

onBeforeUnmount(() => {
  destroyChart()
})
</script>
