<template>
  <a-drawer
    :open="open" title="Chi tiết Nhà thầu phụ & Công trình" :width="760"
    destroy-on-close class="crm-drawer" @close="$emit('update:open', false)"
  >
    <div v-if="loading" class="flex flex-col items-center justify-center py-20">
      <a-spin size="large" tip="Đang tải dữ liệu công trình..." />
    </div>

    <div v-else-if="error" class="p-4">
      <a-alert type="error" :message="error" show-icon>
        <template #action>
          <a-button size="small" type="primary" @click="$emit('retry')">Thử lại</a-button>
        </template>
      </a-alert>
    </div>

    <div v-else-if="!data?.subcontractor" class="py-16">
      <a-empty description="Không tìm thấy dữ liệu nhà thầu phụ" />
    </div>

    <div v-else class="space-y-5 pb-10">
      <!-- Tổng hợp tài chính toàn nhà thầu -->
      <div class="bg-gradient-to-br from-blue-900 to-slate-800 text-white p-5 rounded-2xl shadow-md">
        <div class="flex justify-between items-start gap-3">
          <div>
            <div class="text-xs text-blue-200 uppercase font-semibold">{{ data.subcontractor.category || 'Nhà thầu phụ' }}</div>
            <h3 class="text-xl font-bold text-white m-0 mt-0.5">{{ data.subcontractor.name }}</h3>
          </div>
          <a-tag color="blue" class="rounded-full text-xs m-0">{{ data.subcontractor.projects_count }} công trình</a-tag>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 border-t border-white/15 pt-3 mt-3">
          <div><div class="text-[11px] text-blue-200">Tổng hợp đồng</div><div class="text-base font-bold text-white">{{ fmtVal(data.subcontractor.total_quote) }}</div></div>
          <div><div class="text-[11px] text-blue-200">Tổng đã thanh toán</div><div class="text-base font-bold text-emerald-400">{{ fmtVal(data.subcontractor.total_paid) }}</div></div>
          <div>
            <div class="text-[11px] text-blue-200">Tổng công nợ còn lại</div>
            <div class="text-base font-bold" :class="Number(data.subcontractor.remaining_amount || 0) < 0 ? 'text-rose-300' : 'text-amber-300'">{{ fmtVal(data.subcontractor.remaining_amount) }}</div>
          </div>
        </div>
      </div>

      <!-- Thông tin ngân hàng & liên hệ -->
      <div v-if="data.subcontractor.bank_account_number || data.subcontractor.phone || data.subcontractor.contact_person" class="p-3.5 bg-blue-50/60 rounded-xl border border-blue-100 flex flex-wrap items-center justify-between gap-2 text-xs">
        <div class="flex flex-wrap items-center gap-3 text-blue-900">
          <div v-if="data.subcontractor.bank_account_number" class="flex items-center gap-1.5">
            <BankOutlined />
            <span class="font-semibold">{{ data.subcontractor.bank_name || 'Ngân hàng' }}:</span>
            <span class="font-mono font-bold">{{ data.subcontractor.bank_account_number }}</span>
            <span v-if="data.subcontractor.bank_account_name" class="text-gray-600 uppercase">({{ data.subcontractor.bank_account_name }})</span>
          </div>
          <div v-if="data.subcontractor.contact_person || data.subcontractor.phone" class="text-gray-700">
            <span v-if="data.subcontractor.contact_person" class="font-medium">{{ data.subcontractor.contact_person }}</span>
            <span v-if="data.subcontractor.contact_person && data.subcontractor.phone"> • </span>
            <a v-if="data.subcontractor.phone" :href="`tel:${data.subcontractor.phone}`" class="text-blue-700 font-semibold hover:underline">{{ data.subcontractor.phone }}</a>
          </div>
        </div>
        <a-button v-if="data.subcontractor.bank_account_number" size="small" @click="copyText(data.subcontractor.bank_account_number)">
          <CopyOutlined /> Sao chép STK
        </a-button>
      </div>

      <!-- Chi tiết từng công trình -->
      <div class="space-y-4">
        <div class="text-sm font-bold text-gray-800">Danh sách công trình ({{ data.projects.length }})</div>
        <div v-for="item in data.projects" :key="item.id" class="p-4 bg-white rounded-2xl border border-gray-200 shadow-sm space-y-3">
          <div class="flex flex-wrap justify-between items-start gap-2">
            <div>
              <div class="flex items-center gap-2 flex-wrap">
                <a-tag v-if="item.project?.code" color="blue" class="rounded-md m-0">{{ item.project.code }}</a-tag>
                <span class="font-bold text-gray-800 text-sm">{{ item.project?.name || 'Dự án không xác định' }}</span>
                <a-tag :color="progressStatusColor(item.progress_status)" class="rounded-full text-[10px] m-0">{{ progressStatusLabel(item.progress_status) }}</a-tag>
              </div>
              <div v-if="item.category" class="text-xs text-gray-400 mt-1">Hạng mục: {{ item.category }}</div>
            </div>
            <div class="flex items-center gap-1">
              <a-button v-if="item.project_id" type="link" size="small" class="px-1 text-xs" @click="goProject(item.project_id)">Mở dự án ↗</a-button>
              <a-tooltip title="Sửa công trình"><a-button type="text" size="small" @click="$emit('edit', item)"><EditOutlined /></a-button></a-tooltip>
              <a-tooltip v-if="canUpdate" title="Thêm file"><a-button type="text" size="small" @click="$emit('attach', item)"><PlusOutlined /></a-button></a-tooltip>
              <a-popconfirm title="Xóa nhà thầu khỏi dự án này?" ok-text="Xóa" cancel-text="Hủy" @confirm="$emit('delete', item.id)">
                <a-button type="text" size="small" danger><DeleteOutlined /></a-button>
              </a-popconfirm>
            </div>
          </div>

          <!-- Chỉ số tài chính riêng của công trình -->
          <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5 text-center">
            <div class="bg-blue-50/70 p-2.5 rounded-xl border border-blue-100">
              <div class="text-[10px] text-blue-500 font-bold uppercase">Giá trị HĐ</div>
              <div class="text-xs font-bold text-blue-700 mt-0.5">{{ fmtVal(item.total_quote) }}</div>
            </div>
            <div class="bg-emerald-50/70 p-2.5 rounded-xl border border-emerald-100">
              <div class="text-[10px] text-emerald-600 font-bold uppercase">Đã thanh toán</div>
              <div class="text-xs font-bold text-emerald-700 mt-0.5">{{ fmtVal(item.total_paid) }}</div>
            </div>
            <div
              class="p-2.5 rounded-xl border"
              :class="Number(item.remaining_amount || 0) < 0 ? 'bg-red-50/70 border-red-200' : 'bg-amber-50/70 border-amber-100'"
            >
              <div
                class="text-[10px] font-bold uppercase"
                :class="Number(item.remaining_amount || 0) < 0 ? 'text-red-500' : 'text-amber-600'"
              >Công nợ còn lại</div>
              <div
                class="text-xs font-bold mt-0.5"
                :class="Number(item.remaining_amount || 0) < 0 ? 'text-red-600' : 'text-amber-700'"
              >{{ fmtVal(item.remaining_amount) }}</div>
              <div v-if="item.pending_amount > 0" class="text-[10px] text-orange-500 mt-0.5">Chờ duyệt: {{ fmtVal(item.pending_amount) }}</div>
            </div>
          </div>

          <div v-if="item.progress_start_date || item.progress_end_date" class="text-[11px] text-gray-500 flex items-center gap-1.5">
            <CalendarOutlined class="text-gray-400" /> Thời gian dự kiến: {{ fmtDate(item.progress_start_date) }} → {{ fmtDate(item.progress_end_date) }}
          </div>

          <!-- Lịch sử thanh toán của công trình -->
          <div class="pt-2 border-t border-gray-100">
            <div class="text-xs font-bold text-emerald-700 mb-2">💳 Lịch sử thanh toán ({{ item.payments?.length || 0 }})</div>
            <div v-if="!item.payments?.length" class="text-xs text-gray-400 italic py-2">Chưa có giao dịch thanh toán nào</div>
            <div v-else class="space-y-2">
              <div v-for="p in item.payments" :key="p.id" class="p-2.5 bg-gray-50 rounded-xl border border-gray-100 text-xs">
                <div class="flex justify-between items-start gap-2">
                  <div>
                    <span class="font-bold text-gray-800">{{ p.payment_stage || 'Thanh toán' }}</span>
                    <span class="text-[11px] text-gray-400 ml-2">{{ fmtDate(p.payment_date) }}</span>
                    <span v-if="p.payment_method_label" class="text-[11px] text-gray-400 ml-1">• {{ p.payment_method_label }}</span>
                  </div>
                  <span class="font-bold text-emerald-600 whitespace-nowrap">+{{ fmtVal(p.amount) }}</span>
                </div>
                <div v-if="p.description" class="text-[11px] text-gray-500 mt-0.5">{{ p.description }}</div>
                <div class="flex justify-between items-center mt-1.5 pt-1.5 border-t border-gray-200/60">
                  <span class="crm-tag text-[10px]" :class="paymentVoucherTag(p.status)">{{ p.status_label }}</span>
                  <div v-if="p.attachments?.length" class="flex gap-2">
                    <a v-for="att in p.attachments" :key="att.id" :href="att.file_url || att.file_path" target="_blank" class="text-[11px] text-blue-600 hover:underline">📄 {{ att.original_name || att.file_name || 'Đính kèm' }}</a>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <!-- Tài liệu đính kèm của công trình -->
          <div v-if="item.attachments?.length" class="pt-2 border-t border-gray-100">
            <div class="text-xs font-bold text-gray-600 mb-1.5 flex items-center gap-1"><PaperClipOutlined /> Tài liệu đính kèm ({{ item.attachments.length }})</div>
            <div class="flex flex-wrap gap-2">
              <div v-for="att in item.attachments" :key="att.id" class="flex items-center gap-1.5 px-2.5 py-1 bg-gray-50 border border-gray-200 rounded-lg text-xs">
                <a :href="att.file_url || att.file_path" target="_blank" class="text-blue-600 hover:underline truncate max-w-[160px]">{{ att.original_name || att.file_name }}</a>
                <a-popconfirm v-if="canUpdate" title="Xóa tệp đính kèm này?" ok-text="Xóa" cancel-text="Hủy" @confirm="$emit('delete-file', att.id)">
                  <button type="button" class="text-gray-400 hover:text-red-500 font-bold">×</button>
                </a-popconfirm>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </a-drawer>
</template>

<script setup>
import { router } from '@inertiajs/vue3'
import { message } from 'ant-design-vue'
import {
  BankOutlined, CopyOutlined, EditOutlined, DeleteOutlined,
  PlusOutlined, CalendarOutlined, PaperClipOutlined,
} from '@ant-design/icons-vue'
import dayjs from 'dayjs'

defineProps({
  open: Boolean,
  loading: Boolean,
  error: { type: String, default: '' },
  data: { type: Object, default: null },
  canUpdate: Boolean,
})
defineEmits(['update:open', 'retry', 'edit', 'attach', 'delete', 'delete-file'])

const fmtVal = (v) => new Intl.NumberFormat('vi-VN').format(Number(v || 0)) + ' đ'
const fmtDate = (d) => d ? dayjs(d).format('DD/MM/YYYY') : '—'
const goProject = (projectId) => router.visit(`/projects/${projectId}?tab=subcontractors`)
const copyText = (t) => navigator?.clipboard?.writeText
  ? navigator.clipboard.writeText(t).then(() => message.success('Đã sao chép STK!')).catch(() => message.info(`STK: ${t}`))
  : message.info(`STK: ${t}`)
const progressStatusLabel = (s) => ({ not_started: 'Chưa bắt đầu', in_progress: 'Đang thi công', completed: 'Hoàn thành', delayed: 'Chậm tiến độ' }[s] || s || '—')
const progressStatusColor = (s) => ({ not_started: 'default', in_progress: 'blue', completed: 'green', delayed: 'red' }[s] || 'blue')
const paymentVoucherTag = (s) => ({
  paid: 'crm-tag--completed', accountant_confirmed: 'crm-tag--completed',
  pending_management_approval: 'crm-tag--pending', pending_accountant_confirmation: 'crm-tag--active',
  pending_management_revert: 'crm-tag--pending', draft: 'crm-tag--cancelled',
  rejected: 'crm-tag--overdue', cancelled: 'crm-tag--overdue',
}[s] || '')
</script>
