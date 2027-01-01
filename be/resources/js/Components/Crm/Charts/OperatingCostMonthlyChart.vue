<template>
  <div class="crm-chart-card">
    <div class="crm-chart-card__header flex-wrap gap-3">
      <div>
        <h3 class="crm-chart-card__title">{{ title }}</h3>
        <p class="crm-chart-card__subtitle">{{ subtitle }}</p>
      </div>
      <div class="flex items-center gap-3 flex-wrap">
        <label class="inline-flex items-center gap-2 text-xs font-medium text-slate-600 cursor-pointer select-none">
          <a-switch
            :checked="includePayroll"
            size="small"
            :loading="loading"
            @change="(val) => $emit('update:includePayroll', val)"
          />
          <span>Hiện lương thưởng</span>
        </label>
        <span class="px-3 py-1 rounded-lg bg-slate-900 text-white text-xs font-bold">
          Tổng: {{ fmtShort(data?.grand_total || 0) }}
        </span>
      </div>
    </div>

    <div class="p-4 sm:p-5">
      <!-- Dynamic Legend with Totals -->
      <div v-if="series.length" class="flex flex-wrap items-center gap-2 mb-4">
        <div
          v-for="s in series"
          :key="s.key"
          class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-slate-50 border border-slate-200/80 text-xs"
        >
          <span class="w-2.5 h-2.5 rounded-sm flex-shrink-0" :style="{ backgroundColor: s.color }"></span>
          <span class="font-medium text-slate-700">{{ s.label }}:</span>
          <span class="font-bold text-slate-900">{{ fmtShort(s.total) }}</span>
        </div>
      </div>

      <div v-if="!hasData" class="py-12 text-center text-sm text-gray-400">
        Chưa có chi phí vận hành đã duyệt trong 12 tháng gần nhất
      </div>

      <div v-else>
        <div class="relative w-full" :style="{ height: height + 'px' }">
          <canvas ref="chartCanvas"></canvas>
        </div>

        <!-- Broken bar footnote -->
        <div
          v-if="outlierMonths.length && data?.break_cap"
          class="mt-3 px-3 py-2 rounded-lg bg-amber-50/80 border border-amber-200/70 text-xs text-amber-800 flex items-center gap-2 flex-wrap"
        >
          <span class="font-bold">⚡ Vạch cắt trục:</span>
          <span>
            {{ outlierFootnote }} (ngưỡng cắt {{ fmtShort(data.break_cap) }} để giữ rõ tỉ lệ các tháng thường).
          </span>
        </div>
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
  BarElement,
  BarController,
  Tooltip,
  Legend,
} from 'chart.js'

Chart.register(CategoryScale, LinearScale, BarElement, BarController, Tooltip, Legend)

const props = defineProps({
  data: {
    type: Object,
    default: () => ({ labels: [], series: [], monthly_totals: [], grand_total: 0, break_cap: null, outlier_months: [] }),
  },
  includePayroll: {
    type: Boolean,
    default: false,
  },
  loading: {
    type: Boolean,
    default: false,
  },
  title: {
    type: String,
    default: '1. Chi phí vận hành theo tháng',
  },
  subtitle: {
    type: String,
    default: 'Phân loại theo phiếu chi trên CRM mà kế toán đã xác nhận. Đơn vị: triệu đồng',
  },
  height: {
    type: Number,
    default: 320,
  },
})

defineEmits(['update:includePayroll'])

const chartCanvas = ref(null)
let chartInstance = null

const series = computed(() => props.data?.series || [])
const outlierMonths = computed(() => props.data?.outlier_months || [])
const hasData = computed(() => Array.isArray(props.data?.labels) && props.data.labels.length > 0 && series.value.length > 0)

const fmtVnd = (v) =>
  new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND', maximumFractionDigits: 0 }).format(Number(v || 0))

const fmtMillionsValue = (v) => {
  const num = Number(v || 0)
  const tr = num / 1e6
  if (Math.abs(tr) < 0.05) return '0'
  const absTr = Math.abs(tr)
  const formatted = absTr >= 100
    ? Math.round(absTr).toLocaleString('vi-VN')
    : absTr.toFixed(1).replace('.', ',').replace(/,0$/, '')
  return tr < 0 ? `-${formatted}` : formatted
}

const fmtShort = (v) => {
  const num = Number(v || 0)
  if (num === 0) return '0 tr'
  return `${fmtMillionsValue(num)} tr`
}

const fmtAxis = (v) => {
  const num = Number(v || 0)
  if (num === 0) return '0'
  return fmtMillionsValue(num)
}

const outlierFootnote = computed(() =>
  outlierMonths.value
    .map((m) => `Tháng ${m.label} thực chi ${fmtShort(m.actual_total)}`)
    .join('; ')
)

// Plugin vẽ vạch đứt (broken bar zig-zag) & nhãn giá trị (triệu đồng) trên đầu tất cả các cột
const brokenBarPlugin = {
  id: 'operatingCostBrokenBar',
  afterDatasetsDraw(chart, _args, pluginOptions) {
    const breakCap = pluginOptions?.breakCap
    const outliers = pluginOptions?.outliers || []
    const monthlyTotals = pluginOptions?.monthlyTotals || []

    const { ctx, scales, chartArea } = chart
    const yScale = scales.y
    const xScale = scales.x
    if (!yScale || !xScale || !chartArea) return

    // Tìm chiều rộng bar từ dataset cuối cùng có thanh hiển thị
    let barWidth = 28
    for (let dsIdx = chart.data.datasets.length - 1; dsIdx >= 0; dsIdx--) {
      const meta = chart.getDatasetMeta(dsIdx)
      if (!meta.hidden && meta.data?.length) {
        const sample = meta.data.find((el) => el && el.width > 0)
        if (sample) {
          barWidth = sample.width
          break
        }
      }
    }

    const outlierMap = new Map(outliers.map((o) => [o.index, o]))
    const visualTopValue = breakCap ? breakCap * 1.18 : null
    const breakY = breakCap ? yScale.getPixelForValue(breakCap * 0.96) : null
    const outlierTopY = visualTopValue ? yScale.getPixelForValue(visualTopValue) : null

    ctx.save()
    ctx.textAlign = 'center'
    ctx.textBaseline = 'bottom'
    ctx.lineJoin = 'round'
    ctx.lineWidth = 3
    ctx.strokeStyle = 'rgba(255, 255, 255, 0.92)'

    // 1. Vẽ nhãn giá trị trên đầu mọi cột không bằng 0 (đơn vị: triệu đồng)
    const count = chart.data.labels?.length || 0
    for (let i = 0; i < count; i++) {
      const actualTotal = Number(monthlyTotals[i] || 0)
      if (actualTotal <= 0) continue

      const outlier = outlierMap.get(i)
      const cx = xScale.getPixelForValue(i)

      if (outlier && breakCap) {
        const halfW = (barWidth / 2) + 3

        // Dải trắng cắt ngang thân cột (zig-zag slash)
        ctx.beginPath()
        ctx.moveTo(cx - halfW, breakY + 5)
        ctx.lineTo(cx + halfW, breakY - 3)
        ctx.lineTo(cx + halfW, breakY - 9)
        ctx.lineTo(cx - halfW, breakY - 1)
        ctx.closePath()
        ctx.fillStyle = '#FFFFFF'
        ctx.fill()

        // 2 đường gạch chéo biểu thị trục đứt
        ctx.strokeStyle = '#64748B'
        ctx.lineWidth = 1.5
        ctx.beginPath()
        ctx.moveTo(cx - halfW, breakY + 5)
        ctx.lineTo(cx + halfW, breakY - 3)
        ctx.moveTo(cx - halfW, breakY - 1)
        ctx.lineTo(cx + halfW, breakY - 9)
        ctx.stroke()

        // Ghi giá trị thực (triệu đồng) trên đầu cột đột biến
        ctx.lineWidth = 3
        ctx.strokeStyle = 'rgba(255, 255, 255, 0.92)'
        ctx.fillStyle = '#B45309'
        ctx.font = 'bold 11px Inter, system-ui, sans-serif'
        const labelText = fmtMillionsValue(outlier.actual_total)
        const labelY = Math.max(14, outlierTopY - 4)
        ctx.strokeText(labelText, cx, labelY)
        ctx.fillText(labelText, cx, labelY)
      } else {
        // Tìm đỉnh cột thực tế từ các dataset đang hiển thị
        let minY = Infinity
        chart.data.datasets.forEach((ds, dsIdx) => {
          const meta = chart.getDatasetMeta(dsIdx)
          if (!meta || meta.hidden) return
          const val = Number(ds.data?.[i] || 0)
          const el = meta.data?.[i]
          if (el && val > 0 && el.y < minY) {
            minY = el.y
          }
        })
        if (!Number.isFinite(minY)) continue
        ctx.lineWidth = 3
        ctx.strokeStyle = 'rgba(255, 255, 255, 0.92)'
        ctx.fillStyle = '#475569'
        ctx.font = 'bold 10.5px Inter, system-ui, sans-serif'
        const labelText = fmtMillionsValue(actualTotal)
        const labelY = Math.max(14, minY - 4)
        ctx.strokeText(labelText, cx, labelY)
        ctx.fillText(labelText, cx, labelY)
      }
    }

    ctx.restore()
  },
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

  const d = props.data
  const labels = d.labels || []
  const monthlyTotals = d.monthly_totals || []
  const breakCap = d.break_cap ? Number(d.break_cap) : null
  const visualCap = breakCap ? breakCap * 1.18 : null

  const datasets = series.value.map((s) => {
    const rawValues = s.data || []
    const displayValues = rawValues.map((val, idx) => {
      const mTotal = Number(monthlyTotals[idx] || 0)
      if (breakCap && mTotal > breakCap && mTotal > 0) {
        return (Number(val || 0) / mTotal) * visualCap
      }
      return Number(val || 0)
    })

    return {
      label: s.label,
      data: displayValues,
      rawValues,
      backgroundColor: s.color || '#3B82F6',
      borderRadius: 4,
      maxBarThickness: 36,
      stack: 'opex',
    }
  })

  chartInstance = new Chart(chartCanvas.value.getContext('2d'), {
    type: 'bar',
    data: { labels, datasets },
    plugins: [brokenBarPlugin],
    options: {
      responsive: true,
      maintainAspectRatio: false,
      interaction: { mode: 'index', intersect: false },
      layout: {
        padding: { top: 24 },
      },
      plugins: {
        legend: { display: false },
        operatingCostBrokenBar: {
          breakCap,
          outliers: outlierMonths.value,
          monthlyTotals,
        },
        tooltip: {
          backgroundColor: '#0F172A',
          padding: 12,
          cornerRadius: 10,
          callbacks: {
            label: (ctx) => {
              const raw = ctx.dataset.rawValues?.[ctx.dataIndex] ?? ctx.raw
              if (!raw) return null
              return ` ${ctx.dataset.label}: ${fmtVnd(raw)}`
            },
            footer: (items) => {
              const idx = items?.[0]?.dataIndex
              if (idx === undefined) return ''
              return `Tổng tháng: ${fmtVnd(monthlyTotals[idx] || 0)}`
            },
          },
        },
      },
      scales: {
        x: {
          stacked: true,
          grid: { display: false },
          ticks: { color: '#64748B', font: { size: 11, weight: '500' } },
          border: { display: false },
        },
        y: {
          stacked: true,
          beginAtZero: true,
          suggestedMax: breakCap ? visualCap * 1.05 : undefined,
          grid: { color: '#F1F5F9' },
          ticks: {
            color: '#64748B',
            font: { size: 11 },
            callback: (v) => {
              if (breakCap && v > breakCap * 1.05) return ''
              return fmtAxis(v)
            },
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
