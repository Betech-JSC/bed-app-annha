<template>
  <div class="crm-chart-card">
    <div class="crm-chart-card__header flex-wrap gap-3">
      <div>
        <h3 class="crm-chart-card__title">{{ title }}</h3>
        <p class="crm-chart-card__subtitle">{{ subtitle }}</p>
      </div>
      <div v-if="hasData" class="flex flex-wrap items-center gap-2 text-xs">
        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-emerald-50 text-emerald-700 font-semibold border border-emerald-200/70">
          <span class="w-2 h-2 rounded-full bg-emerald-500"></span>
          Đã thu: {{ fmtShort(summary.collected) }}
        </span>
        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-sky-50 text-sky-700 font-semibold border border-sky-200/70">
          <span class="w-2 h-2 rounded-full bg-sky-400"></span>
          Phải thu: {{ fmtShort(summary.receivable) }}
        </span>
        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-blue-50 text-[#1B4F72] font-semibold border border-blue-200/70">
          <span class="w-2 h-2 rounded-full bg-[#1B4F72]"></span>
          Đã thanh toán: {{ fmtShort(summary.paid) }}
        </span>
        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-rose-50 text-rose-700 font-semibold border border-rose-200/70">
          <span class="w-2 h-2 rounded-full bg-rose-500"></span>
          Phải trả: {{ fmtShort((summary.subcontractor_payable || 0) + (summary.supplier_payable || 0)) }}
        </span>
      </div>
    </div>

    <div class="p-4 sm:p-5">
      <div v-if="!hasData" class="py-12 text-center text-sm text-gray-400">
        Chưa có dữ liệu dòng tiền dự án trong kỳ
      </div>

      <div v-else class="space-y-4">
        <!-- Tầng 1: Dòng tiền ròng tháng & Lũy kế -->
        <div>
          <div class="flex items-center justify-between mb-1.5 px-1">
            <span class="text-xs font-semibold text-slate-600">
              Dòng tiền ròng theo tháng & Lũy kế
            </span>
            <span
              class="text-xs font-bold px-2 py-0.5 rounded-md"
              :class="(summary.cumulative_net || 0) >= 0 ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'"
            >
              Lũy kế hiện tại: {{ fmtVnd(summary.cumulative_net || 0) }}
            </span>
          </div>
          <div class="relative w-full" style="height: 210px;">
            <canvas ref="topCanvas"></canvas>
          </div>
        </div>

        <div class="border-t border-slate-100"></div>

        <!-- Tầng 2: Đối chiếu Quyền thu (Cột trái) vs Nghĩa vụ chi (Cột phải) -->
        <div>
          <div class="flex items-center justify-between mb-1.5 px-1">
            <span class="text-xs font-semibold text-slate-600">
              Cơ cấu lũy kế: Thu KH & Phải thu (trái) vs Đã thanh toán & Phải trả NTP/NCC (phải)
            </span>
          </div>
          <div class="relative w-full" style="height: 245px;">
            <canvas ref="bottomCanvas"></canvas>
          </div>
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
  LineElement,
  PointElement,
  BarController,
  LineController,
  Tooltip,
  Legend,
  Filler,
} from 'chart.js'

Chart.register(
  CategoryScale,
  LinearScale,
  BarElement,
  LineElement,
  PointElement,
  BarController,
  LineController,
  Tooltip,
  Legend,
  Filler
)

const props = defineProps({
  data: {
    type: Object,
    default: () => ({}),
  },
  title: {
    type: String,
    default: 'Dòng tiền dự án 2 tầng',
  },
  subtitle: {
    type: String,
    default: 'Biến động ròng & lũy kế Thu KH / Phải thu vs Thực chi / Công nợ phải trả (không tính góp vốn)',
  },
})

const topCanvas = ref(null)
const bottomCanvas = ref(null)
let topChart = null
let bottomChart = null

const hasData = computed(() => Array.isArray(props.data?.labels) && props.data.labels.length > 0)
const summary = computed(() => props.data?.summary || {})

const fmtVnd = (v) => {
  const num = Number(v || 0)
  return new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND', maximumFractionDigits: 0 }).format(num)
}

const fmtShort = (v) => {
  const num = Number(v || 0)
  const abs = Math.abs(num)
  const sign = num < 0 ? '-' : ''
  if (abs >= 1e9) return `${sign}${(abs / 1e9).toFixed(2)} tỷ`
  if (abs >= 1e6) return `${sign}${(abs / 1e6).toFixed(0)} tr`
  if (abs >= 1e3) return `${sign}${(abs / 1e3).toFixed(0)}k`
  return `${num}đ`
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

const fmtMillionsLabel = (v, signed = false) => {
  const num = Number(v || 0)
  const tr = num / 1e6
  if (Math.abs(tr) < 0.05) return '0'
  const absTr = Math.abs(tr)
  const formatted = absTr >= 10
    ? Math.round(absTr).toLocaleString('vi-VN')
    : absTr.toFixed(1).replace('.', ',').replace(/,0$/, '')
  if (tr < 0) return `-${formatted}`
  return signed ? `+${formatted}` : formatted
}

// Plugin vẽ nhãn giá trị trực tiếp trên đường Dòng tiền thuần lũy kế (tầng trên)
const cumulativeLineLabelsPlugin = {
  id: 'projectCashflowCumulativeLabels',
  afterDatasetsDraw(chart) {
    const { ctx, chartArea } = chart
    if (!chartArea) return

    const lineIdx = chart.data.datasets.findIndex((ds) => ds.type === 'line')
    if (lineIdx === -1) return

    const meta = chart.getDatasetMeta(lineIdx)
    if (!meta || meta.hidden || !meta.data?.length) return

    const dataset = chart.data.datasets[lineIdx]
    ctx.save()
    ctx.font = 'bold 10.5px Inter, system-ui, sans-serif'
    ctx.textAlign = 'center'
    ctx.lineJoin = 'round'
    ctx.lineWidth = 3
    ctx.strokeStyle = 'rgba(255, 255, 255, 0.92)'

    meta.data.forEach((pt, idx) => {
      const raw = dataset.data?.[idx]
      if (raw === null || raw === undefined || !pt) return
      const val = Number(raw)
      const text = fmtMillionsLabel(val, true)
      const isPositive = val >= 0
      const yPos = isPositive
        ? Math.max(chartArea.top + 10, pt.y - 8)
        : Math.min(chartArea.bottom - 4, pt.y + 16)

      ctx.textBaseline = 'bottom'
      ctx.fillStyle = isPositive ? '#1B4F72' : '#DC2626'
      ctx.strokeText(text, pt.x, yPos)
      ctx.fillText(text, pt.x, yPos)
    })

    ctx.restore()
  },
}

// Plugin vẽ tổng giá trị trên đầu cả cột trái (Đã thu + Phải thu) & cột phải (Đã thanh toán + Phải trả NTP + NCC)
const stackedBarTotalsPlugin = {
  id: 'projectCashflowStackedTotals',
  afterDatasetsDraw(chart) {
    const { ctx, chartArea } = chart
    if (!chartArea) return

    const stacks = ['inflow', 'outflow']
    const labelCount = chart.data.labels?.length || 0

    ctx.save()
    ctx.font = 'bold 10px Inter, system-ui, sans-serif'
    ctx.textAlign = 'center'
    ctx.textBaseline = 'bottom'
    ctx.lineJoin = 'round'
    ctx.lineWidth = 3
    ctx.strokeStyle = 'rgba(255, 255, 255, 0.92)'

    stacks.forEach((stackKey) => {
      for (let i = 0; i < labelCount; i++) {
        let total = 0
        let barX = null
        let minY = Infinity

        chart.data.datasets.forEach((ds, dsIdx) => {
          if (ds.stack !== stackKey) return
          const meta = chart.getDatasetMeta(dsIdx)
          if (!meta || meta.hidden) return
          const val = Number(ds.data?.[i] || 0)
          total += val
          const el = meta.data?.[i]
          if (el && val > 0) {
            barX = el.x
            if (el.y < minY) minY = el.y
          }
        })

        if (total <= 0 || barX === null || !Number.isFinite(minY)) continue
        const text = fmtMillionsLabel(total, false)
        const yPos = Math.max(chartArea.top + 10, minY - 4)
        ctx.fillStyle = stackKey === 'inflow' ? '#047857' : '#1B4F72'
        ctx.strokeText(text, barX, yPos)
        ctx.fillText(text, barX, yPos)
      }
    })

    ctx.restore()
  },
}

const destroyCharts = () => {
  if (topChart) {
    topChart.destroy()
    topChart = null
  }
  if (bottomChart) {
    bottomChart.destroy()
    bottomChart = null
  }
}

const renderCharts = () => {
  destroyCharts()
  if (!hasData.value || !topCanvas.value || !bottomCanvas.value) return

  const d = props.data
  const labels = d.labels || []
  const monthlyNet = d.monthly_net || []
  const cumulativeNet = d.cumulative_net || []

  // Tầng trên: Bar dòng tiền ròng tháng + Line dòng tiền ròng lũy kế
  topChart = new Chart(topCanvas.value.getContext('2d'), {
    type: 'bar',
    plugins: [cumulativeLineLabelsPlugin],
    data: {
      labels,
      datasets: [
        {
          type: 'line',
          label: 'Dòng tiền ròng lũy kế',
          data: cumulativeNet,
          borderColor: '#1B4F72',
          backgroundColor: 'rgba(27, 79, 114, 0.10)',
          borderWidth: 2.5,
          tension: 0.25,
          pointRadius: 3,
          pointHoverRadius: 6,
          pointBackgroundColor: '#1B4F72',
          pointBorderColor: '#ffffff',
          pointBorderWidth: 1.5,
          fill: false,
          order: 1,
        },
        {
          type: 'bar',
          label: 'Ròng phát sinh tháng',
          data: monthlyNet,
          backgroundColor: monthlyNet.map((v) => (Number(v) >= 0 ? 'rgba(16, 185, 129, 0.80)' : 'rgba(239, 68, 68, 0.80)')),
          borderColor: monthlyNet.map((v) => (Number(v) >= 0 ? '#059669' : '#DC2626')),
          borderWidth: 1,
          borderRadius: 5,
          maxBarThickness: 28,
          order: 2,
        },
      ],
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      layout: { padding: { top: 22, bottom: 10 } },
      interaction: { mode: 'index', intersect: false },
      plugins: {
        legend: {
          position: 'top',
          align: 'end',
          labels: {
            usePointStyle: true,
            pointStyle: 'circle',
            boxWidth: 8,
            padding: 14,
            font: { size: 12, weight: '500' },
            color: '#475569',
          },
        },
        tooltip: {
          backgroundColor: '#0F172A',
          padding: 12,
          cornerRadius: 10,
          callbacks: {
            label: (ctx) => ` ${ctx.dataset.label}: ${fmtVnd(ctx.raw)}`,
            afterBody: (items) => {
              const idx = items?.[0]?.dataIndex
              if (idx === undefined) return ''
              const col = d.monthly_collected?.[idx] ?? 0
              const paid = d.monthly_paid?.[idx] ?? 0
              return [`   • Thu KH trong tháng: ${fmtVnd(col)}`, `   • Chi DA trong tháng: ${fmtVnd(paid)}`]
            },
          },
        },
      },
      scales: {
        x: {
          grid: { display: false },
          ticks: { color: '#64748B', font: { size: 11, weight: '500' } },
          border: { display: false },
        },
        y: {
          afterFit(scale) {
            scale.width = 66
          },
          grid: {
            color: (ctx) => (ctx.tick?.value === 0 ? '#94A3B8' : '#F1F5F9'),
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

  // Tầng dưới: 2 cột chồng song song (Cột trái: Thu KH + Phải thu; Cột phải: Đã chi + Phải trả NTP + Phải trả NCC)
  bottomChart = new Chart(bottomCanvas.value.getContext('2d'), {
    type: 'bar',
    plugins: [stackedBarTotalsPlugin],
    data: {
      labels,
      datasets: [
        {
          label: 'Đã thu KH',
          data: d.collected_cum || [],
          backgroundColor: '#10B981',
          stack: 'inflow',
          borderRadius: { bottomLeft: 4, bottomRight: 4 },
          maxBarThickness: 22,
        },
        {
          label: 'Phải thu KH',
          data: d.receivable_cum || [],
          backgroundColor: '#7DD3FC',
          stack: 'inflow',
          borderRadius: { topLeft: 4, topRight: 4 },
          maxBarThickness: 22,
        },
        {
          label: 'Đã thanh toán',
          data: d.paid_cum || [],
          backgroundColor: '#1B4F72',
          stack: 'outflow',
          borderRadius: { bottomLeft: 4, bottomRight: 4 },
          maxBarThickness: 22,
        },
        {
          label: 'Phải trả NTP',
          data: d.subcontractor_payable_cum || [],
          backgroundColor: '#8B5CF6',
          stack: 'outflow',
          maxBarThickness: 22,
        },
        {
          label: 'Phải trả NCC',
          data: d.supplier_payable_cum || [],
          backgroundColor: '#EF4444',
          stack: 'outflow',
          borderRadius: { topLeft: 4, topRight: 4 },
          maxBarThickness: 22,
        },
      ],
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      layout: { padding: { top: 22, bottom: 10 } },
      interaction: { mode: 'index', intersect: false },
      plugins: {
        legend: {
          position: 'bottom',
          labels: {
            usePointStyle: true,
            pointStyle: 'rectRounded',
            boxWidth: 10,
            padding: 14,
            font: { size: 12, weight: '500' },
            color: '#475569',
          },
        },
        tooltip: {
          backgroundColor: '#0F172A',
          padding: 12,
          cornerRadius: 10,
          callbacks: {
            label: (ctx) => ` ${ctx.dataset.label}: ${fmtVnd(ctx.raw)}`,
            footer: (items) => {
              const idx = items?.[0]?.dataIndex
              if (idx === undefined) return ''
              const totalRight = (d.collected_cum?.[idx] || 0) + (d.receivable_cum?.[idx] || 0)
              const totalCostObl =
                (d.paid_cum?.[idx] || 0) +
                (d.subcontractor_payable_cum?.[idx] || 0) +
                (d.supplier_payable_cum?.[idx] || 0)
              return `Tổng HĐ + PS: ${fmtVnd(totalRight)}\nTổng Chi + Công nợ: ${fmtVnd(totalCostObl)}`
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
          afterFit(scale) {
            scale.width = 66
          },
          grid: { color: '#F1F5F9' },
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
  nextTick(renderCharts)
})

watch(
  () => props.data,
  () => {
    nextTick(renderCharts)
  },
  { deep: true }
)

onBeforeUnmount(() => {
  destroyCharts()
})
</script>
