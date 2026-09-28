<template>
  <div class="crm-stat-card" :class="[`crm-stat-card--${variant}`, { 'crm-stat-card--has-subtext': subtext }]">
    <div class="crm-stat-card__icon">
      <component :is="resolvedIcon" style="font-size: 20px;" />
    </div>
    <div class="flex-1 min-w-0">
      <a-tooltip :title="displayTooltip" :mouse-enter-delay="0.3">
        <div class="crm-stat-card__value-box">
          <span class="crm-stat-card__value" :class="valueSizeClass">
            {{ parsedValue.number }}<span v-if="parsedValue.unit" class="crm-stat-card__unit">{{ parsedValue.unit }}</span>
          </span>
        </div>
      </a-tooltip>
      <div class="crm-stat-card__footer">
        <span class="crm-stat-card__label truncate" :title="label">{{ label }}</span>
        <span v-if="subtext" class="crm-stat-card__subtext" :class="`crm-stat-card__subtext--${variant}`">
          {{ subtext }}
        </span>
      </div>
    </div>
    <div v-if="trend !== null && trend !== undefined" class="crm-stat-card__trend" :class="trend >= 0 ? 'positive' : 'negative'">
      <ArrowUpOutlined v-if="trend >= 0" style="font-size: 10px;" />
      <ArrowDownOutlined v-else style="font-size: 10px;" />
      {{ Math.abs(trend) }}%
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue'
import {
  ArrowUpOutlined,
  ArrowDownOutlined,
  AimOutlined,
  AlertOutlined,
  AppstoreOutlined,
  BankOutlined,
  BellOutlined,
  BuildOutlined,
  CalendarOutlined,
  CheckCircleOutlined,
  ClockCircleOutlined,
  CloseCircleOutlined,
  CloudOutlined,
  DollarOutlined,
  ExclamationCircleOutlined,
  FallOutlined,
  FileTextOutlined,
  FolderOutlined,
  InboxOutlined,
  InfoCircleOutlined,
  KeyOutlined,
  PictureOutlined,
  ProjectOutlined,
  RiseOutlined,
  SafetyOutlined,
  SettingOutlined,
  StopOutlined,
  TeamOutlined,
  ThunderboltOutlined,
  ToolOutlined,
  UserOutlined,
  WarningOutlined,
} from '@ant-design/icons-vue'

// Map string icon names → component references
const iconMap = {
  AimOutlined,
  AlertOutlined,
  AppstoreOutlined,
  BankOutlined,
  BellOutlined,
  BuildOutlined,
  CalendarOutlined,
  CheckCircleOutlined,
  ClockCircleOutlined,
  CloseCircleOutlined,
  CloudOutlined,
  DollarOutlined,
  ExclamationCircleOutlined,
  FallOutlined,
  FileTextOutlined,
  FolderOutlined,
  InboxOutlined,
  InfoCircleOutlined,
  KeyOutlined,
  PictureOutlined,
  ProjectOutlined,
  RiseOutlined,
  SafetyOutlined,
  SettingOutlined,
  StopOutlined,
  TeamOutlined,
  ThunderboltOutlined,
  ToolOutlined,
  UserOutlined,
  WarningOutlined,
}

const props = defineProps({
  value: { type: [Number, String], required: true },
  label: { type: String, required: true },
  icon: { type: [Object, Function, String], required: true },
  variant: { type: String, default: 'primary' }, // primary, success, warning, danger, accent
  trend: { type: Number, default: null },
  format: { type: String, default: 'number' }, // number, currency, percent, text
  prefix: { type: String, default: '' },
  suffix: { type: String, default: '' },
  subtext: { type: String, default: '' },
  tooltip: { type: String, default: '' },
})

// Resolve icon: if string → look up in iconMap, otherwise use directly
const resolvedIcon = computed(() => {
  if (typeof props.icon === 'string') {
    return iconMap[props.icon] || props.icon
  }
  return props.icon
})

const formattedValue = computed(() => {
  let val = props.value
  if (props.format === 'text') {
    return `${props.prefix}${val}${props.suffix}`
  }
  if (props.format === 'currency') {
    val = new Intl.NumberFormat('vi-VN', { notation: 'compact', compactDisplay: 'short' }).format(val)
    return `${props.prefix}${val}đ`
  }
  if (props.format === 'percent') {
    return `${val}%`
  }
  if (typeof val === 'number') {
    val = new Intl.NumberFormat('vi-VN').format(val)
  }
  return `${props.prefix}${val}${props.suffix}`
})

const parsedValue = computed(() => {
  const raw = String(formattedValue.value || '').trim()
  
  // Match number portion + trailing unit (đ, ₫, %, MB, GB, KB, tỷ, tr, k)
  const match = raw.match(/^(.*?)\s*([đ₫%]|MB|GB|KB|tỷ|tr|k)$/i)
  if (match) {
    const rawUnit = match[2]
    const unit = rawUnit.toLowerCase() === 'đ' ? '₫' : rawUnit
    return {
      number: match[1],
      unit: unit,
    }
  }
  
  return {
    number: raw,
    unit: '',
  }
})

const valueSizeClass = computed(() => {
  const len = parsedValue.value.number.length
  if (len <= 7) return 'crm-stat-card__value--2xl'   // e.g. 16, 99%, 1.250
  if (len <= 11) return 'crm-stat-card__value--xl'   // e.g. 10.500.000
  if (len <= 14) return 'crm-stat-card__value--lg'   // e.g. 11.162.357.864
  return 'crm-stat-card__value--md'                  // e.g. > 14 chars
})

const displayTooltip = computed(() => {
  if (props.tooltip) return props.tooltip
  if (parsedValue.value.number.length > 7 || props.subtext) {
    return `${props.label}: ${formattedValue.value}${props.subtext ? ' (' + props.subtext + ')' : ''}`
  }
  return null
})
</script>
