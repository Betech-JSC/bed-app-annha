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
          Đã thu KH: {{ fmtShort(totals.collected) }}
        </span>
        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-blue-50 text-blue-700 font-semibold border border-blue-200/70">
          <span class="w-2 h-2 rounded-full bg-blue-600"></span>
          Đã thanh toán: {{ fmtShort(totals.paid) }}
        </span>
        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-rose-50 text-rose-700 font-semibold border border-rose-200/70">
          <span class="w-2 h-2 rounded-full bg-rose-500"></span>
          Công nợ phải trả: {{ fmtShort(totals.payable) }}
        </span>
      </div>
    </div>

    <div class="p-4 sm:p-5">
      <div v-if="!hasData" class="py-12 text-center text-sm text-gray-400">
        Chưa có dữ liệu so sánh giữa các công trình
      </div>

      <div v-else class="overflow-x-auto">
        <div :style="{ minWidth: containerMinWidth, height: height + 'px' }" class="relative">
          <canvas ref="chartCanvas"></canvas>
        </div>
        <p class="text-[11px] text-slate-400 mt-2 text-right">
          Nhấn vào cột công trình để mở trang chi tiết dự án
        </p>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount, nextTick } from 'vue'
import { router } from '@inertiajs/vue3'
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
    default: () => ({ projects: [], totals: {} }),
  },
  title: {
    type: String,
    default: 'Tổng quan Thu — Chi — Công nợ theo công trình',
  },
  subtitle: {
    type: String,
    default: 'So sánh Đã thu từ KH vs (Đã thanh toán + Công nợ phải trả NTP/NCC)',
  },
  height: {
    type: Number,
    default: 340,
  },
})

const chartCanvas = ref(null)
let chartInstance = null

const projects = computed(() => props.data?.projects || [])
const totals = computed(() => props.data?.totals || {})
const hasData = computed(() => projects.value.length > 0)
const containerMinWidth = computed(() => {
  const count = projects.value.length
  return count > 7 ? `${count * 96}px` : '100%'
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
  return `${num}đ`
}

const fmtAxis = (v) => {
  const num = Number(v || 0)
  const abs = Math.abs(num)
  if (abs >= 1e9) return `${(num / 1e9).toFixed(1)}T`
  if (abs >= 1e6) return `${(num / 1e6).toFixed(0)}Tr`
  if (abs >= 1e3) return `${(num / 1e3).toFixed(0)}K`
  return '0'
}

const fmtBarTotal = (v) => {
  const num = Number(v || 0)
  if (num <= 0) return ''
  const abs = Math.abs(num)
  if (abs >= 1e9) return `${(abs / 1e9).toFixed(1).replace('.', ',').replace(/,0$/, '')}tỷ`
  if (abs >= 1e6) return `${Math.round(abs / 1e6).toLocaleString('vi-VN')}tr`
  if (abs >= 1e3) return `${Math.round(abs / 1e3)}k`
  return `${num}`
}

// Plugin vẽ tổng giá trị trên đầu cột trái (Đã thu KH) & cột phải chồng (Đã thanh toán + Công nợ phải trả)
const barTotalsPlugin = {
  id: 'projectOverviewBarTotals',
  afterDatasetsDraw(chart) {
    const { ctx, chartArea } = chart
    if (!chartArea) return

    const stacks = ['collected', 'obligation']
    const count = chart.data.labels?.length || 0

    ctx.save()
    ctx.font = 'bold 10.5px Inter, system-ui, sans-serif'
    ctx.textAlign = 'center'
    ctx.textBaseline = 'bottom'
    ctx.lineJoin = 'round'
    ctx.lineWidth = 3
    ctx.strokeStyle = 'rgba(255, 255, 255, 0.92)'

    stacks.forEach((stackKey) => {
      for (let i = 0; i < count; i++) {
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
        const text = fmtBarTotal(total)
        const yPos = Math.max(chartArea.top + 10, minY - 4)
        ctx.fillStyle = stackKey === 'collected' ? '#047857' : '#1B4F72'
        ctx.strokeText(text, barX, yPos)
        ctx.fillText(text, barX, yPos)
      }
    })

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

  const list = projects.value

  chartInstance = new Chart(chartCanvas.value.getContext('2d'), {
    type: 'bar',
    plugins: [barTotalsPlugin],
    data: {
      labels: list.map((p) => p.short_name || p.name),
      datasets: [
        {
          label: 'Đã thu từ KH',
          data: list.map((p) => p.collected || 0),
          backgroundColor: '#10B981',
          borderColor: '#059669',
          borderWidth: 1,
          borderRadius: 6,
          stack: 'collected',
          maxBarThickness: 28,
        },
        {
          label: 'Đã thanh toán',
          data: list.map((p) => p.paid || 0),
          backgroundColor: '#1B4F72',
          borderRadius: { bottomLeft: 4, bottomRight: 4 },
          stack: 'obligation',
          maxBarThickness: 28,
        },
        {
          label: 'Công nợ phải trả (NTP + NCC)',
          data: list.map((p) => p.payable || 0),
          backgroundColor: '#EF4444',
          borderRadius: { topLeft: 6, topRight: 6 },
          stack: 'obligation',
          maxBarThickness: 28,
        },
      ],
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      layout: { padding: { top: 22 } },
      interaction: { mode: 'index', intersect: false },
      onClick: (_evt, elements) => {
        if (!elements?.length) return
        const idx = elements[0].index
        const item = list[idx]
        if (item?.project_id) {
          router.visit(`/projects/${item.project_id}`)
        }
      },
      onHover: (evt, elements) => {
        const target = evt?.native?.target
        if (target) {
          target.style.cursor = elements?.length ? 'pointer' : 'default'
        }
      },
      plugins: {
        legend: {
          position: 'bottom',
          labels: {
            usePointStyle: true,
            pointStyle: 'rectRounded',
            boxWidth: 10,
            padding: 16,
            font: { size: 12, weight: '500' },
            color: '#475569',
          },
        },
        tooltip: {
          backgroundColor: '#0F172A',
          padding: 12,
          cornerRadius: 10,
          callbacks: {
            title: (items) => {
              const idx = items?.[0]?.dataIndex
              const item = list[idx]
              return item ? `${item.code ? `[${item.code}] ` : ''}${item.name}` : ''
            },
            label: (ctx) => ` ${ctx.dataset.label}: ${fmtVnd(ctx.raw)}`,
            afterBody: (items) => {
              const idx = items?.[0]?.dataIndex
              const item = list[idx]
              if (!item) return ''
              const lines = []
              if (item.subcontractor_payable > 0 || item.supplier_payable > 0) {
                lines.push(`   • Phải trả NTP: ${fmtVnd(item.subcontractor_payable)}`)
                lines.push(`   • Phải trả NCC: ${fmtVnd(item.supplier_payable)}`)
              }
              lines.push(`   • Tổng chi + nợ: ${fmtVnd((item.paid || 0) + (item.payable || 0))}`)
              lines.push(`   • LN ước tính: ${fmtVnd(item.expected_profit)}`)
              return lines
            },
          },
        },
      },
      scales: {
        x: {
          stacked: true,
          grid: { display: false },
          ticks: {
            color: '#475569',
            font: { size: 11, weight: '500' },
            maxRotation: 25,
            minRotation: 0,
          },
          border: { display: false },
        },
        y: {
          stacked: true,
          beginAtZero: true,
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
