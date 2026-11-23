<template>
  <div class="grid grid-cols-1 xl:grid-cols-3 gap-6 mb-8">
    <ChartCard title="Trạng thái dự án" :subtitle="`${totalProjects} dự án (click để lọc)`" :height="260">
      <Doughnut v-if="totalProjects" :data="statusData" :options="donutOpts" />
      <a-empty v-else description="Chưa có dự án" class="pt-16" />
    </ChartCard>
    <ChartCard title="Giá trị theo dự án" subtitle="Giá trị HĐ / Đã thu (click để mở dự án)" :height="260">
      <Bar v-if="byValue.length" :data="valueData" :options="valueOpts" />
      <a-empty v-else description="Chưa có hợp đồng được duyệt" class="pt-16" />
    </ChartCard>
    <ChartCard title="Tiến độ thi công" subtitle="% hoàn thành dự án đang thi công" :height="260">
      <Bar v-if="byProgress.length" :data="progressData" :options="progressOpts" />
      <a-empty v-else description="Không có dự án đang thi công" class="pt-16" />
    </ChartCard>
  </div>
</template>

<script setup>
import { computed } from 'vue'
import { Bar, Doughnut } from 'vue-chartjs'
import { Chart as ChartJS, CategoryScale, LinearScale, BarElement, ArcElement, Tooltip, Legend } from 'chart.js'
import ChartCard from '@/Components/Crm/ChartCard.vue'
import { useChart } from '@/Composables/useChart'

ChartJS.register(CategoryScale, LinearScale, BarElement, ArcElement, Tooltip, Legend)

const props = defineProps({ charts: { type: Object, default: () => ({}) } })
const emit = defineEmits(['filter-status', 'open-project'])
const { defaultOptions, doughnutOptions, barOptions } = useChart()

const byStatus = computed(() => props.charts?.byStatus || { keys: [], labels: [], data: [], colors: [] })
const byValue = computed(() => props.charts?.byValue || [])
const byProgress = computed(() => props.charts?.byProgress || [])
const totalProjects = computed(() => byStatus.value.data.reduce((s, n) => s + Number(n || 0), 0))

const formatMoney = (v) => {
  const num = Number(v || 0)
  if (num >= 1e9) return `${(num / 1e9).toFixed(1)} tỷ`
  if (num >= 1e6) return `${(num / 1e6).toFixed(1)} tr`
  return new Intl.NumberFormat('vi-VN').format(num) + 'đ'
}
// Rút gọn nhãn dài để không bị cắt chữ đầu; tooltip vẫn hiện tên gốc
function shortLabel(value) {
  const label = String(this.getLabelForValue(value) ?? '')
  return label.length > 22 ? `${label.slice(0, 22)}…` : label
}
const pointer = (e, els) => { if (e?.native?.target) e.native.target.style.cursor = els?.length ? 'pointer' : 'default' }

const statusData = computed(() => ({
  labels: byStatus.value.labels,
  datasets: [{ data: byStatus.value.data, backgroundColor: byStatus.value.colors, hoverOffset: 6 }],
}))
const donutOpts = computed(() => ({
  ...doughnutOptions, cutout: '60%', onHover: pointer,
  onClick: (_e, els) => { if (els?.length) emit('filter-status', byStatus.value.keys[els[0].index]) },
  plugins: { ...doughnutOptions.plugins, legend: { ...doughnutOptions.plugins.legend, position: 'bottom' } },
}))

const valueData = computed(() => ({
  labels: byValue.value.map(r => r.label),
  datasets: [
    { label: 'Đã thu', data: byValue.value.map(r => Math.min(r.paid, r.quote || r.paid)), backgroundColor: 'rgba(16, 185, 129, 0.65)', borderRadius: 4, barThickness: 16 },
    { label: 'Còn lại', data: byValue.value.map(r => Math.max(0, r.quote - r.paid)), backgroundColor: 'rgba(59, 130, 246, 0.35)', borderRadius: 4, barThickness: 16 },
  ],
}))
const hBarBase = (onPick) => ({
  ...barOptions, onHover: pointer,
  onClick: (_e, els) => { if (els?.length) onPick(els[0].index) },
})
const valueOpts = computed(() => ({
  ...hBarBase((i) => emit('open-project', byValue.value[i])),
  plugins: {
    ...defaultOptions.plugins,
    legend: { display: true, position: 'top', labels: { boxWidth: 12, padding: 8, font: { size: 11 } } },
    tooltip: {
      ...defaultOptions.plugins.tooltip, mode: 'index', axis: 'y', intersect: false,
      callbacks: {
        label: (ctx) => `${ctx.dataset.label}: ${formatMoney(ctx.raw)}`,
        footer: (items) => {
          const row = byValue.value[items?.[0]?.dataIndex]
          return row ? `Đã thu / Giá trị HĐ: ${formatMoney(row.paid)} / ${formatMoney(row.quote)}` : ''
        },
      },
    },
  },
  scales: {
    x: { ...barOptions.scales.x, stacked: true, grid: { color: 'rgba(0,0,0,0.04)' }, ticks: { ...barOptions.scales.x.ticks, callback: (v) => formatMoney(v), font: { size: 10 } } },
    y: { ...barOptions.scales.y, stacked: true, grid: { display: false }, ticks: { ...barOptions.scales.y.ticks, font: { size: 10 }, callback: shortLabel } },
  },
}))

const progressData = computed(() => ({
  labels: byProgress.value.map(r => r.label),
  datasets: [{
    label: 'Tiến độ',
    data: byProgress.value.map(r => r.percent),
    // Màu theo mức tiến độ: >= 80% xanh lá, >= 50% xanh dương, còn lại cam
    backgroundColor: byProgress.value.map(r => r.percent >= 80 ? 'rgba(16, 185, 129, 0.7)' : r.percent >= 50 ? 'rgba(59, 130, 246, 0.6)' : 'rgba(245, 158, 11, 0.65)'),
    borderRadius: 4, barThickness: 16,
  }],
}))
const progressOpts = computed(() => ({
  ...hBarBase((i) => emit('open-project', byProgress.value[i])),
  plugins: {
    ...defaultOptions.plugins,
    legend: { display: false },
    tooltip: { ...defaultOptions.plugins.tooltip, mode: 'index', axis: 'y', intersect: false, callbacks: { label: (ctx) => `Hoàn thành: ${ctx.raw}%` } },
  },
  scales: {
    x: { ...barOptions.scales.x, min: 0, max: 100, grid: { color: 'rgba(0,0,0,0.04)' }, ticks: { ...barOptions.scales.x.ticks, callback: (v) => `${v}%`, font: { size: 10 } } },
    y: { ...barOptions.scales.y, grid: { display: false }, ticks: { ...barOptions.scales.y.ticks, font: { size: 10 }, callback: shortLabel } },
  },
}))
</script>
