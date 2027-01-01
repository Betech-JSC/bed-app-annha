<template>
  <Head title="Tổng quan điều hành" />

  <!-- PAGE HEADER + FILTER BAR -->
  <div class="flex flex-wrap items-center justify-between gap-4 mb-6">
    <div>
      <h1 class="text-2xl font-bold text-gray-900">Tổng quan điều hành</h1>
      <div class="flex items-center gap-2.5 mt-1 flex-wrap">
        <p class="text-sm text-gray-500">Bảng điều khiển CEO — Tự động làm mới mỗi 30 giây</p>
        <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200/70">
          <span class="w-1.5 h-1.5 rounded-full bg-emerald-500" :class="isPolling ? 'animate-ping' : ''"></span>
          Cập nhật lúc {{ lastUpdatedText }}
        </span>
      </div>
    </div>
    <div class="flex items-center gap-3 flex-wrap">
      <!-- Project Selector Dropdown -->
      <a-select
        v-model:value="selectedProjectId"
        placeholder="Chọn dự án"
        style="width: 240px"
        class="rounded-xl font-medium"
        show-search
        option-filter-prop="label"
        @change="onProjectChange"
      >
        <a-select-option value="all">📁 Tất cả dự án</a-select-option>
        <a-select-option v-for="p in projectsList" :key="p.id" :value="p.id" :label="`${p.code} - ${p.name}`">
          {{ p.code }} - {{ p.name }}
        </a-select-option>
      </a-select>

      <a-segmented v-model:value="activePeriod" :options="periodOptions" @change="onPeriodChange" />
      <a-range-picker v-if="activePeriod === 'Tùy chỉnh'" v-model:value="customRange" format="DD/MM/YYYY" @change="onCustomRange" size="middle" class="rounded-xl" />
      <a-switch v-model:checked="compareMode" @change="onCompareToggle" size="small" />
      <span class="text-xs text-gray-500">So sánh kỳ trước</span>
      <a-button size="middle" class="rounded-xl" :loading="isPolling" @click="refreshNow">
        <template #icon><ReloadOutlined /></template>
        Làm mới
      </a-button>
      <a-button type="primary" size="middle" class="rounded-xl premium-button shadow-blue" @click="openReportModal">
        <template #icon><BarChartOutlined /></template>
        Báo cáo
      </a-button>
    </div>
  </div>

  <!-- KPI EXECUTIVE BANNER -->
  <div class="kpi-banner mb-6">
    <div class="kpi-banner__bg"></div>
    <div class="kpi-banner__content">
      <div class="kpi-item">
        <div class="kpi-label">{{ selectedProjectId === 'all' ? 'Dòng tiền ròng công ty' : 'Dòng tiền ròng dự án' }}</div>
        <div class="kpi-value" :class="(selectedProjectId === 'all' ? liveStats.companyNetCashFlow : liveStats.netCashFlow) >= 0 ? 'kpi-value--green' : 'kpi-value--red'">
          {{ fmt(selectedProjectId === 'all' ? liveStats.companyNetCashFlow : liveStats.netCashFlow) }}
        </div>
        <div class="kpi-sub kpi-sub--blue">
          {{ selectedProjectId === 'all' ? `Ròng DA: ${fmt(liveStats.netCashFlow)}` : `Kỳ này: ${fmt(livePeriodStats?.netCashFlow)}` }}
        </div>
        <div v-if="compareMode && livePrevPeriodStats" class="kpi-delta" :class="deltaClass(livePeriodStats?.netCashFlow, livePrevPeriodStats?.netCashFlow)">
          {{ deltaText(livePeriodStats?.netCashFlow, livePrevPeriodStats?.netCashFlow) }}
        </div>
      </div>
      <div class="kpi-sep"></div>
      <div class="kpi-item">
        <div class="kpi-label">Tổng thực thu KH</div>
        <div class="kpi-value kpi-value--cyan">{{ fmt(liveStats.paidPayments) }}</div>
        <div class="kpi-sub kpi-sub--blue">Kỳ này: {{ fmt(livePeriodStats?.paidPayments) }}</div>
        <div v-if="compareMode && livePrevPeriodStats" class="kpi-delta" :class="deltaClass(livePeriodStats?.paidPayments, livePrevPeriodStats?.paidPayments)">
          {{ deltaText(livePeriodStats?.paidPayments, livePrevPeriodStats?.paidPayments) }}
        </div>
      </div>
      <div class="kpi-sep"></div>
      <div class="kpi-item">
        <div class="kpi-label">Thực chi dự án</div>
        <div class="kpi-value kpi-value--amber">{{ fmt(liveStats.totalCosts) }}</div>
        <div class="kpi-sub kpi-sub--amber">Kỳ này: {{ fmt(livePeriodStats?.costs) }}</div>
        <div v-if="compareMode && livePrevPeriodStats" class="kpi-delta" :class="deltaClass(livePrevPeriodStats?.costs, livePeriodStats?.costs)">
          {{ deltaText(livePeriodStats?.costs, livePrevPeriodStats?.costs) }}
        </div>
      </div>
      <div class="kpi-sep"></div>
      <div class="kpi-item">
        <div class="kpi-label">Thanh khoản</div>
        <div class="kpi-value" :class="liveStats.paidPayments >= liveStats.totalCosts ? 'text-emerald-400' : 'text-rose-400'">
          {{ (liveStats.paidPayments / (liveStats.totalCosts || 1)).toFixed(2) }}x
        </div>
        <div class="kpi-sub" :class="liveStats.paidPayments >= liveStats.totalCosts ? 'kpi-sub--green' : 'kpi-sub--red'">
          {{ liveStats.paidPayments >= liveStats.totalCosts ? 'An toàn ✅' : 'Thâm hụt ⚠️' }}
        </div>
      </div>
    </div>
  </div>

  <!-- FINANCIAL SUMMARY CARDS: ROW 1 (HIỂN THỊ SỐ ĐẦY ĐỦ) -->
  <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-4">
    <StatCard :value="fmt(liveStats.totalPayables || 0)" label="Nợ phải trả (NPP + Thầu Phụ)" icon="DollarOutlined" variant="danger" format="text" />
    <StatCard :value="fmt(liveStats.totalReceivables || 0)" label="Nợ phải thu (Khách)" icon="DollarOutlined" variant="warning" format="text" />
    <StatCard
      :value="fmt(liveStats.expectedProfit ?? 0)"
      label="Lợi nhuận ước tính DA"
      :icon="(liveStats.expectedProfit ?? 0) >= 0 ? 'RiseOutlined' : 'FallOutlined'"
      :variant="(liveStats.expectedProfit ?? 0) >= 0 ? 'success' : 'danger'"
      :subtext="((liveStats.paidPayments || 0) + (liveStats.totalReceivables || 0)) > 0 ? `${liveStats.expectedProfitMargin ?? 0}%` : ''"
      :tooltip="`Lợi nhuận ước tính DA: ${fmt(liveStats.expectedProfit ?? 0)} = (Tổng thực thu + Nợ phải thu) - Chi phí DA đã chi - Nợ phải trả (NPP + Thầu phụ)`"
      format="text"
    />
  </div>

  <!-- COMPANY OVERHEAD & ASSET BREAKDOWN ROW (WHEN VIEWING ALL) -->
  <div v-if="selectedProjectId === 'all'" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
    <StatCard
      :value="fmt(liveStats.operatingCosts || 0)"
      label="Chi phí vận hành"
      icon="BankOutlined"
      variant="primary"
      format="text"
      tooltip="Chi phí vận hành công ty đã duyệt (không gồm Lương công ty và Mua tài sản)"
    />
    <StatCard
      :value="fmt(liveStats.payrollCosts || 0)"
      label="Chi phí lương công ty"
      icon="TeamOutlined"
      variant="accent"
      format="text"
      tooltip="Chi phí lương văn phòng/công ty đã duyệt (project_id IS NULL)"
    />
    <StatCard
      :value="fmt(liveStats.assetPurchaseCosts || 0)"
      label="Chi phí mua tài sản"
      icon="ToolOutlined"
      variant="warning"
      format="text"
      tooltip="Tổng chi mua tài sản/thiết bị đã duyệt (đã chống cộng trùng với bảng equipment_purchases)"
    />
    <StatCard
      :value="fmt(liveStats.warehouseInventoryCosts || 0)"
      label="Vật tư kho tồn chưa xuất"
      icon="InboxOutlined"
      variant="success"
      format="text"
      :subtext="liveStats.warehouseBillsApproved ? `Nhập kho: ${fmtCompact(liveStats.warehouseBillsApproved)}` : ''"
      tooltip="Giá trị vật tư đã nhập kho công ty (approved) trừ phần đã xuất sang dự án (chống cộng trùng)"
    />
  </div>

  <!-- STAT CARDS: PROJECT STATUS ROW -->
  <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-8">
    <StatCard :value="liveStats.totalProjects" label="Tổng dự án" :icon="ProjectOutlined" variant="primary" />
    <StatCard :value="liveStats.activeProjects" label="Đang thi công" :icon="ThunderboltOutlined" variant="warning" />
    <StatCard :value="liveStats.completedProjects" label="Hoàn thành" :icon="CheckCircleOutlined" variant="success" />
    <StatCard :value="liveStats.planningProjects" label="Chờ thi công" :icon="ClockCircleOutlined" variant="accent" />
  </div>

  <!-- BIỂU ĐỒ 1 (Ảnh 2): Dòng tiền dự án 2 tầng -->
  <div class="mb-8">
    <ProjectCashflowDualChart
      :data="liveCharts?.projectCashflowDual"
      :title="selectedProjectId === 'all' ? 'Dòng tiền dự án theo tháng (Toàn công ty)' : 'Dòng tiền dự án theo tháng'"
    />
  </div>

  <!-- BIỂU ĐỒ 2 (Ảnh 3): Tổng quan Thu - Chi - Công nợ theo từng công trình -->
  <div v-if="selectedProjectId === 'all'" class="mb-8">
    <ProjectOverviewComparisonChart :data="liveCharts?.perProjectOverview" />
  </div>

  <!-- CHARTS ROW 2: Cost by Group (1/2) + Monthly Revenue vs Cost (1/2) -->
  <div class="grid grid-cols-1 xl:grid-cols-2 gap-6 mb-8">
    <ChartCard title="Chi phí theo nhóm" :subtitle="'Tổng DA: ' + fmt(liveStats.totalCosts)" :height="300">
      <Bar :data="costGroupData" :options="hBarOpts" />
    </ChartCard>
    <ChartCard title="Thu — Chi theo tháng" subtitle="6 tháng gần nhất (thực thu)" :height="300">
      <Bar :data="monthlyCompData" :options="vBarOpts" />
    </ChartCard>
  </div>

  <!-- CHARTS ROW 3: Top 5 Cost + Cost Status + Project Progress -->
  <div class="grid grid-cols-1 xl:grid-cols-3 gap-6 mb-8">
    <ChartCard title="Top 5 DA chi phí cao" subtitle="Xếp hạng tổng chi" :height="260">
      <Bar :data="topCostData" :options="hBarOpts" />
    </ChartCard>
    <ChartCard title="Trạng thái chi phí" subtitle="Phân bổ duyệt chi" :height="260">
      <Doughnut :data="costStatusData" :options="costStatusOpts" />
    </ChartCard>
    <div class="crm-content-card">
      <div class="crm-content-card__header">
        <h3 class="crm-content-card__title">
          <span class="icon-badge icon-badge--primary"><RocketOutlined /></span> Tiến độ & Chi tiêu
        </h3>
      </div>
      <div class="p-4 space-y-4 overflow-y-auto" style="max-height: 310px;">
        <div v-for="p in liveProjectProgress" :key="p.id" class="border-b border-slate-50 pb-3 last:border-0 last:pb-0 cursor-pointer hover:bg-slate-50 rounded-lg p-2 transition-colors" @click="router.visit(`/projects/${p.id}`)">
          <div class="flex items-center justify-between mb-1.5">
            <div class="text-sm font-semibold text-gray-800 truncate max-w-[180px]">{{ p.name }}</div>
            <a-tag :color="p.financial_health === 'danger' ? 'red' : p.financial_health === 'warning' ? 'orange' : 'green'" class="rounded-lg text-[10px]">
              {{ p.financial_health === 'danger' ? 'Vượt NS 🚨' : p.financial_health === 'warning' ? 'Cận biên ⚠️' : 'An toàn ✅' }}
            </a-tag>
          </div>
          <div class="space-y-1">
            <div class="flex items-center justify-between text-xs text-gray-500">
              <span>Tiến độ thi công:</span>
              <span class="font-bold text-slate-700">{{ p.progress }}%</span>
            </div>
            <a-progress :percent="p.progress" :size="4" stroke-color="#1B4F72" :show-info="false" />
            
            <div class="flex items-center justify-between text-xs text-gray-500 mt-1">
              <span>Tiêu hao ngân sách:</span>
              <span class="font-bold" :class="p.financial_health === 'danger' ? 'text-red-500' : 'text-slate-700'">{{ p.cost_percentage }}%</span>
            </div>
            <a-progress :percent="p.cost_percentage" :size="4" :stroke-color="p.financial_health === 'danger' ? '#EF4444' : '#F59E0B'" :show-info="false" />
          </div>
        </div>
        <div v-if="!liveProjectProgress?.length" class="text-center text-gray-400 py-8 text-sm">Không có dự án đang thi công</div>
      </div>
    </div>
  </div>

  <!-- DATA TABLES ROW: Pending Costs + Subcontractor Debt -->
  <div class="grid grid-cols-1 xl:grid-cols-3 gap-6 mb-8">
    <!-- Pending Costs (takes 2/3) -->
    <div class="xl:col-span-2 crm-content-card">
      <div class="crm-content-card__header">
        <h3 class="crm-content-card__title"><span class="icon-badge icon-badge--danger"><ExclamationCircleOutlined /></span> Chi phí chờ duyệt</h3>
        <a-button type="link" @click="router.visit('/approvals')">Xem tất cả →</a-button>
      </div>
      <a-table :columns="pendingCostCols" :data-source="livePendingCostsList" :pagination="false" row-key="id" class="crm-table" size="small">
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'name'">
            <div class="font-medium text-sm text-gray-800">{{ record.name }}</div>
            <div class="text-xs text-gray-400">{{ record.project }}</div>
          </template>
          <template v-if="column.key === 'amount'">
            <span class="font-semibold text-sm">{{ fmt(record.amount) }}</span>
          </template>
          <template v-if="column.key === 'status'">
            <a-tag :color="record.status?.includes('management') ? 'orange' : 'blue'" class="rounded-lg text-xs">
              {{ record.status?.includes('management') ? 'Chờ BĐH' : 'Chờ KT' }}
            </a-tag>
          </template>
          <template v-if="column.key === 'action'">
            <div class="flex items-center gap-1.5 justify-center">
              <a-button
                v-slot:icon
                v-if="canApprove(record)"
                type="primary"
                size="small"
                class="rounded-lg bg-emerald-600 hover:bg-emerald-500 border-none flex items-center justify-center text-xs px-2.5 h-7"
                :loading="isSubmitting"
                @click="handleQuickApprove(record)"
              >
                Duyệt
              </a-button>
              <a-button
                v-slot:icon
                v-if="canApprove(record)"
                type="primary"
                danger
                ghost
                size="small"
                class="rounded-lg flex items-center justify-center text-xs px-2.5 h-7"
                :loading="isSubmitting"
                @click="handleQuickReject(record)"
              >
                Từ chối
              </a-button>
              <span v-else class="text-xs text-gray-400">Không có quyền</span>
            </div>
          </template>
        </template>
      </a-table>
    </div>

    <!-- Partner Debts (takes 1/3) -->
    <div class="crm-content-card">
      <div class="crm-content-card__header">
        <h3 class="crm-content-card__title"><span class="icon-badge icon-badge--warning"><DollarOutlined /></span> Công nợ đối tác</h3>
      </div>
      <a-table :columns="debtCols" :data-source="livePartnerDebts" :pagination="false" row-key="id" class="crm-table" size="small">
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'name'">
            <span class="font-medium text-xs text-gray-800 truncate block max-w-[140px]" :title="record.name">{{ record.name }}</span>
          </template>
          <template v-if="column.key === 'type'">
            <a-tag :color="record.type === 'NCC' ? 'blue' : 'purple'" class="text-[10px] rounded-lg">
              {{ record.type }}
            </a-tag>
          </template>
          <template v-if="column.key === 'debt'">
            <span class="font-bold text-xs text-red-600">{{ fmtCompact(record.debt) }}</span>
          </template>
          <template v-if="column.key === 'paid_pct'">
            <a-progress :percent="record.total_quote > 0 ? Math.round(record.paid / record.total_quote * 100) : 0" :size="4" :stroke-color="'#10B981'" :show-info="true" style="width: 75px" />
          </template>
        </template>
      </a-table>
    </div>
  </div>

  <!-- RECENT PROJECTS TABLE + REALTIME ACTIVITY FEED -->
  <div class="grid grid-cols-1 xl:grid-cols-3 gap-6 mb-8">
    <!-- Recent Projects (takes 2/3) -->
    <div class="xl:col-span-2 crm-content-card">
      <div class="crm-content-card__header">
        <h3 class="crm-content-card__title"><span class="icon-badge icon-badge--primary"><ProjectOutlined /></span> Dự án gần đây</h3>
        <a-button type="link" @click="router.visit('/projects')">Xem tất cả →</a-button>
      </div>
      <a-table :columns="projectCols" :data-source="recentProjects" :pagination="false" row-key="id" class="crm-table" :scroll="{ x: 500 }">
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'name'">
            <div class="flex items-center gap-3 cursor-pointer" @click="router.visit(`/projects/${record.id}`)">
              <a-avatar :size="32" shape="square" class="project-avatar">{{ record.name?.charAt(0) }}</a-avatar>
              <div>
                <div class="font-semibold text-gray-800 text-xs truncate max-w-[180px]" :title="record.name">{{ record.name }}</div>
                <div class="text-[10px] text-gray-400 font-mono">{{ record.code }}</div>
              </div>
            </div>
          </template>
          <template v-if="column.key === 'status'">
            <span class="crm-tag" :class="statusClass(record.status)">{{ statusLabel(record.status) }}</span>
          </template>
          <template v-if="column.key === 'contract_value'">
            <span class="font-semibold text-xs">{{ fmtCompact(record.contract_value) }}</span>
          </template>
        </template>
      </a-table>
    </div>

    <!-- Realtime Activity Feed (takes 1/3) -->
    <div class="crm-content-card">
      <div class="crm-content-card__header">
        <h3 class="crm-content-card__title"><span class="icon-badge icon-badge--primary"><HistoryOutlined /></span> Hoạt động gần đây</h3>
      </div>
      <div class="p-4 space-y-3 overflow-y-auto" style="max-height: 295px;">
        <div v-for="(act, idx) in recentActivities" :key="idx" class="flex gap-2.5 items-start border-b border-gray-50 pb-2.5 last:border-0 last:pb-0">
          <a-avatar :size="28" :style="{ backgroundColor: act.color, verticalAlign: 'middle' }" class="flex-shrink-0 font-bold text-xs">
            {{ act.avatar }}
          </a-avatar>
          <div class="flex-1 min-w-0">
            <div class="text-[11px] font-semibold text-gray-800 leading-snug break-words">{{ act.title }}</div>
            <div class="text-[10px] text-gray-400 mt-0.5">{{ act.subtitle }}</div>
            <div class="flex items-center justify-between mt-1">
              <span class="text-[9px] text-gray-400 font-medium">{{ act.user }}</span>
              <span class="text-[9px] text-blue-500 bg-blue-50 px-1 py-0.5 rounded font-mono">{{ act.time_label }}</span>
            </div>
          </div>
        </div>
        <div v-if="!recentActivities || !recentActivities.length" class="text-center text-gray-400 py-12 text-xs">
          Không có hoạt động gần đây
        </div>
      </div>
    </div>
  </div>

  <!-- VISUAL EXECUTIVE REPORT MODAL -->
  <a-modal
    v-model:open="showReportModal"
    title="📊 Báo Cáo Phân Tích Điều Hành (Biểu Đồ)"
    :width="920"
    :footer="null"
    centered
    class="crm-modal"
  >
    <div class="space-y-6 pt-2">
      <!-- Filter Context Bar -->
      <div class="bg-slate-50 border border-slate-200/80 rounded-xl p-3.5 flex items-center justify-between flex-wrap gap-2 text-xs">
        <div class="flex items-center gap-2 text-slate-700 font-semibold">
          <span class="px-2.5 py-1 bg-blue-100 text-blue-800 rounded-lg font-bold">
            📅 Kỳ lọc: {{ filters?.periodLabel || 'Mặc định' }}
          </span>
          <span class="px-2.5 py-1 bg-purple-100 text-purple-800 rounded-lg font-bold">
            📁 {{ selectedProjectId === 'all' ? 'Tất cả dự án' : (projectsList?.find(p => p.id == selectedProjectId)?.name || 'Dự án đã chọn') }}
          </span>
        </div>
        <div class="text-slate-500 font-medium">
          Thời gian: <span class="font-mono font-bold text-slate-800">{{ filters?.from || '—' }} đến {{ filters?.to || '—' }}</span>
        </div>
      </div>

      <!-- KPI Summary Row -->
      <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
        <div class="bg-emerald-50/70 border border-emerald-200/60 rounded-xl p-3 text-center">
          <div class="text-[11px] font-bold text-emerald-700 uppercase tracking-wider">Thực Thu Trong Kỳ</div>
          <div class="text-base font-extrabold text-emerald-800 mt-1">{{ fmt(livePeriodStats?.paidPayments || 0) }}</div>
        </div>
        <div class="bg-amber-50/70 border border-amber-200/60 rounded-xl p-3 text-center">
          <div class="text-[11px] font-bold text-amber-700 uppercase tracking-wider">Thực Chi Trong Kỳ</div>
          <div class="text-base font-extrabold text-amber-800 mt-1">{{ fmt(livePeriodStats?.costs || 0) }}</div>
        </div>
        <div class="bg-blue-50/70 border border-blue-200/60 rounded-xl p-3 text-center">
          <div class="text-[11px] font-bold text-blue-700 uppercase tracking-wider">Dòng Tiền Ròng</div>
          <div class="text-base font-extrabold mt-1" :class="(livePeriodStats?.netCashFlow || 0) >= 0 ? 'text-blue-800' : 'text-rose-700'">
            {{ fmt(livePeriodStats?.netCashFlow || 0) }}
          </div>
        </div>
        <div class="bg-indigo-50/70 border border-indigo-200/60 rounded-xl p-3 text-center">
          <div class="text-[11px] font-bold text-indigo-700 uppercase tracking-wider">Dự Án Mới / Đã Xong</div>
          <div class="text-base font-extrabold text-indigo-800 mt-1">
            +{{ livePeriodStats?.newProjects || 0 }} / {{ livePeriodStats?.completedProjects || 0 }}
          </div>
        </div>
      </div>

      <!-- CHARTS SECTION -->
      <div class="space-y-6">
        <!-- 1. Cost Distribution in Filtered Period -->
        <ChartCard title="📊 Cơ cấu chi phí theo nhóm trong kỳ lọc" :subtitle="`Tổng chi trong kỳ: ${fmt(livePeriodStats?.costs || 0)}`" :height="260">
          <Bar :data="periodCostGroupData" :options="hBarOpts" />
        </ChartCard>

        <!-- 2. Revenue vs Cost Chart -->
        <ChartCard title="📈 Diễn biến Thực Thu vs Thực Chi theo tháng" subtitle="Thu thập từ các dự án" :height="260">
          <Bar :data="monthlyCompData" :options="vBarOpts" />
        </ChartCard>
      </div>

      <!-- Footer Buttons -->
      <div class="flex items-center justify-end gap-3 pt-3 border-t border-slate-100">
        <a-button @click="showReportModal = false">Đóng</a-button>
        <a-button type="primary" @click="handlePrintReport" class="premium-button shadow-blue">
          <template #icon><PrinterOutlined /></template> In / Lưu Báo Cáo
        </a-button>
      </div>
    </div>
  </a-modal>
</template>

<script setup>
import { ref, computed, watch, h } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import { Doughnut, Bar } from 'vue-chartjs'
import { Chart as ChartJS, CategoryScale, LinearScale, BarElement, ArcElement, Title, Tooltip, Legend } from 'chart.js'
import CrmLayout from '@/Layouts/CrmLayout.vue'
import StatCard from '@/Components/Crm/StatCard.vue'
import ChartCard from '@/Components/Crm/ChartCard.vue'
import ProjectCashflowDualChart from '@/Components/Crm/Charts/ProjectCashflowDualChart.vue'
import ProjectOverviewComparisonChart from '@/Components/Crm/Charts/ProjectOverviewComparisonChart.vue'
import { useChart, CHART_COLORS } from '@/Composables/useChart'
import { useAutoPolling } from '@/Composables/useAutoPolling'
import { message, Modal } from 'ant-design-vue'
import dayjs from 'dayjs'
import {
  ProjectOutlined, ThunderboltOutlined, CheckCircleOutlined, ClockCircleOutlined,
  ExclamationCircleOutlined, DollarOutlined, ToolOutlined,
  BarChartOutlined, RocketOutlined, HistoryOutlined,
  CloseOutlined, CheckOutlined, PrinterOutlined, ReloadOutlined
} from '@ant-design/icons-vue'

ChartJS.register(CategoryScale, LinearScale, BarElement, ArcElement, Title, Tooltip, Legend)
defineOptions({ layout: CrmLayout })

const props = defineProps({
  stats: Object,
  charts: Object,
  recentProjects: Array,
  periodStats: Object,
  prevPeriodStats: Object,
  projectProgress: Array,
  pendingCostsList: Array,
  subcontractorDebt: Array,
  partnerDebts: Array,
  filters: Object,
  projectsList: Array,
  recentActivities: Array,
})

const { defaultOptions, doughnutOptions, barOptions, formatCompact } = useChart()

// ── Reactive live state (synced with Inertia props + 30s auto-polling) ──
const liveStats = ref({ ...(props.stats || {}) })
const liveCharts = ref({ ...(props.charts || {}) })
const livePeriodStats = ref(props.periodStats ? { ...props.periodStats } : null)
const livePrevPeriodStats = ref(props.prevPeriodStats ? { ...props.prevPeriodStats } : null)
const liveProjectProgress = ref([...(props.projectProgress || [])])
const livePendingCostsList = ref([...(props.pendingCostsList || [])])
const livePartnerDebts = ref([...(props.partnerDebts || [])])

watch(() => props.stats, (v) => { if (v) liveStats.value = { ...v } }, { deep: true })
watch(() => props.charts, (v) => { if (v) liveCharts.value = { ...v } }, { deep: true })
watch(() => props.periodStats, (v) => { livePeriodStats.value = v ? { ...v } : null }, { deep: true })
watch(() => props.prevPeriodStats, (v) => { livePrevPeriodStats.value = v ? { ...v } : null }, { deep: true })
watch(() => props.projectProgress, (v) => { liveProjectProgress.value = [...(v || [])] }, { deep: true })
watch(() => props.pendingCostsList, (v) => { livePendingCostsList.value = [...(v || [])] }, { deep: true })
watch(() => props.partnerDebts, (v) => { livePartnerDebts.value = [...(v || [])] }, { deep: true })

// ── Filters ──
const periodOptions = ['Tháng', 'Quý', 'Năm', 'Tùy chỉnh']
const periodMap = { 'Tháng': 'month', 'Quý': 'quarter', 'Năm': 'year', 'Tùy chỉnh': 'custom' }
const periodMapReverse = { month: 'Tháng', quarter: 'Quý', year: 'Năm', custom: 'Tùy chỉnh' }
const activePeriod = ref(periodMapReverse[props.filters?.period] || 'Tháng')
const compareMode = ref(props.filters?.compare || false)
const selectedProjectId = ref(props.filters?.project_id || 'all')
const customRange = ref(null)

const fetchRealtimeDashboard = async () => {
  const params = {
    period: periodMap[activePeriod.value] || 'month',
    compare: compareMode.value ? 1 : 0,
    project_id: selectedProjectId.value,
  }
  if (params.period === 'custom' && customRange.value?.[0] && customRange.value?.[1]) {
    params.from = customRange.value[0].format('YYYY-MM-DD')
    params.to = customRange.value[1].format('YYYY-MM-DD')
  }
  const { data } = await axios.get('/dashboard/realtime-data', { params })
  if (data?.stats) liveStats.value = { ...liveStats.value, ...data.stats }
  if (data?.charts) liveCharts.value = { ...liveCharts.value, ...data.charts }
  if (data?.periodStats !== undefined) livePeriodStats.value = data.periodStats
  if (data?.prevPeriodStats !== undefined) livePrevPeriodStats.value = data.prevPeriodStats
  if (data?.projectProgress) liveProjectProgress.value = data.projectProgress
  if (data?.pendingCostsList) livePendingCostsList.value = data.pendingCostsList
  if (data?.partnerDebts) livePartnerDebts.value = data.partnerDebts
}

const { lastUpdatedText, isPolling, refreshNow } = useAutoPolling(fetchRealtimeDashboard, { intervalMs: 30000 })

const showReportModal = ref(false)
const openReportModal = () => {
  showReportModal.value = true
}
const handlePrintReport = () => {
  window.print()
}

if (props.filters?.period === 'custom' && props.filters?.from && props.filters?.to) {
  customRange.value = [dayjs(props.filters.from), dayjs(props.filters.to)]
}

const navigateDashboard = (extraParams = {}) => {
  const params = {
    period: periodMap[activePeriod.value] || 'month',
    compare: compareMode.value,
    project_id: selectedProjectId.value,
    ...extraParams
  }
  if (params.period === 'custom' && customRange.value?.[0] && customRange.value?.[1]) {
    params.from = customRange.value[0].format('YYYY-MM-DD')
    params.to = customRange.value[1].format('YYYY-MM-DD')
  }
  router.get('/dashboard', params, { preserveState: true, preserveScroll: true })
}

const onPeriodChange = (val) => {
  navigateDashboard({ period: periodMap[val] || 'month' })
}
const onCompareToggle = (val) => {
  compareMode.value = val
  navigateDashboard()
}
const onCustomRange = (dates) => {
  if (dates?.[0] && dates?.[1]) {
    customRange.value = dates
    navigateDashboard({
      period: 'custom',
      from: dates[0].format('YYYY-MM-DD'),
      to: dates[1].format('YYYY-MM-DD')
    })
  }
}
const onProjectChange = (val) => {
  selectedProjectId.value = val
  navigateDashboard()
}

// ── Permissions Helpers ──
const page = usePage()
const can = (perm) => {
  const user = page.props.auth?.user
  if (!user) return false
  if (user.super_admin) return true
  return user.permissions?.includes(perm) || false
}

const canApprove = (record) => {
  if (record.status === 'pending_management_approval') {
    return record.project_id ? can('cost.approve.management') : can('company_cost.approve.management')
  } else if (record.status === 'pending_accountant_approval') {
    return record.project_id ? can('cost.approve.accountant') : can('company_cost.approve.accountant')
  }
  return false
}

// ── Quick Approvals Handlers ──
const isSubmitting = ref(false)

const handleQuickApprove = (record) => {
  Modal.confirm({
    title: 'Xác nhận duyệt chi phí',
    content: `Bạn có chắc chắn muốn duyệt khoản chi "${record.name}" với số tiền ${fmt(record.amount)}?`,
    okText: 'Duyệt',
    cancelText: 'Hủy',
    centered: true,
    async onOk() {
      isSubmitting.value = true
      const url = record.status === 'pending_management_approval'
        ? `/approvals/${record.id}/approve-management`
        : `/approvals/${record.id}/approve-accountant`
        
      router.post(url, {}, {
        preserveState: true,
        preserveScroll: true,
        onSuccess: () => {
          message.success('Đã duyệt chi phí thành công')
        },
        onError: (err) => {
          message.error(err.message || 'Không thể duyệt chi phí')
        },
        onFinish: () => {
          isSubmitting.value = false
        }
      })
    }
  })
}

const handleQuickReject = (record) => {
  let rejectReason = ''
  Modal.confirm({
    title: 'Từ chối duyệt chi phí',
    content: () => h('div', { class: 'space-y-3' }, [
      h('div', `Nhập lý do từ chối khoản chi "${record.name}":`),
      h('textarea', {
        class: 'w-full border border-gray-300 rounded-lg p-2 text-sm outline-none focus:ring-2 focus:ring-red-500/20 focus:border-red-500',
        rows: 3,
        placeholder: 'Lý do từ chối (bắt buộc)...',
        onInput: (e) => { rejectReason = e.target.value }
      })
    ]),
    okText: 'Từ chối',
    okType: 'danger',
    cancelText: 'Hủy',
    centered: true,
    async onOk() {
      if (!rejectReason.trim()) {
        message.warning('Vui lòng nhập lý do từ chối')
        return Promise.reject()
      }
      isSubmitting.value = true
      router.post(`/approvals/${record.id}/reject`, {
        reason: rejectReason,
        type: record.status === 'pending_management_approval' ? 'management' : 'accountant'
      }, {
        preserveState: true,
        preserveScroll: true,
        onSuccess: () => {
          message.success('Đã từ chối duyệt chi phí')
        },
        onError: (err) => {
          message.error(err.message || 'Có lỗi xảy ra')
        },
        onFinish: () => {
          isSubmitting.value = false
        }
      })
    }
  })
}

// ── Formatters ──
const fmt = (v) => {
  if (!v && v !== 0) return '0đ'
  return new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND', maximumFractionDigits: 0 }).format(v)
}
const fmtCompact = (v) => {
  if (!v && v !== 0) return '0đ'
  return formatCompact(v) + 'đ'
}

// ── Delta helpers ──
const deltaText = (current, prev) => {
  if (!prev || prev === 0) return '+∞'
  const pct = ((current - prev) / Math.abs(prev) * 100).toFixed(1)
  return (pct >= 0 ? '+' : '') + pct + '%'
}
const deltaClass = (current, prev) => {
  if (!prev) return 'kpi-delta--up'
  return current >= prev ? 'kpi-delta--up' : 'kpi-delta--down'
}

// ── CHART: Cost by Group ──
const hBarOpts = computed(() => ({
  ...barOptions,
  plugins: { ...barOptions.plugins, tooltip: { ...barOptions.plugins?.tooltip, callbacks: { label: (ctx) => fmt(ctx.raw) } } }
}))
const costGroupData = computed(() => ({
  labels: liveCharts.value?.costByType?.labels || [],
  datasets: [{ label: 'Chi phí', data: liveCharts.value?.costByType?.data || [], backgroundColor: CHART_COLORS.soft, borderColor: CHART_COLORS.primary, borderWidth: 1, borderRadius: 8 }]
}))
const periodCostGroupData = computed(() => ({
  labels: liveCharts.value?.periodCostGroups?.labels?.length ? liveCharts.value.periodCostGroups.labels : (liveCharts.value?.costByType?.labels || []),
  datasets: [{ label: 'Chi phí trong kỳ', data: liveCharts.value?.periodCostGroups?.data?.length ? liveCharts.value.periodCostGroups.data : (liveCharts.value?.costByType?.data || []), backgroundColor: 'rgba(59, 130, 246, 0.75)', borderColor: '#2563EB', borderWidth: 1, borderRadius: 8 }]
}))

// ── CHART: Monthly Comparison ──
const vBarOpts = computed(() => ({
  ...defaultOptions,
  plugins: { ...defaultOptions.plugins, tooltip: { ...defaultOptions.plugins.tooltip, callbacks: { label: (ctx) => `${ctx.dataset.label}: ${fmt(ctx.raw)}` } } },
  scales: { ...defaultOptions.scales, y: { ...defaultOptions.scales.y, ticks: { ...defaultOptions.scales.y.ticks, callback: (v) => formatCompact(v) } } }
}))
const monthlyCompData = computed(() => ({
  labels: liveCharts.value?.monthlyComparison?.labels || [],
  datasets: [
    { label: 'Thu thực tế', data: liveCharts.value?.monthlyComparison?.revenue || [], backgroundColor: 'rgba(27,79,114,0.75)', borderRadius: 8, barThickness: 24 },
    { label: 'Chi phí', data: liveCharts.value?.monthlyComparison?.cost || [], backgroundColor: 'rgba(231,76,60,0.65)', borderRadius: 8, barThickness: 24 },
  ]
}))

// ── CHART: Top 5 Cost ──
const topCostData = computed(() => ({
  labels: liveCharts.value?.topProjectsCost?.labels || [],
  datasets: [{ label: 'Chi phí', data: liveCharts.value?.topProjectsCost?.data || [], backgroundColor: ['rgba(231,76,60,0.8)', 'rgba(243,156,18,0.8)', 'rgba(46,134,193,0.8)', 'rgba(142,68,173,0.8)', 'rgba(29,131,72,0.8)'], borderRadius: 8 }]
}))

// ── CHART: Cost Status Donut ──
const costStatusOpts = computed(() => ({ ...doughnutOptions, cutout: '65%', plugins: { ...doughnutOptions.plugins, legend: { ...doughnutOptions.plugins.legend, position: 'bottom' } } }))
const costStatusData = computed(() => ({
  labels: liveCharts.value?.costStatus?.labels || [],
  datasets: [{ data: liveCharts.value?.costStatus?.data || [], backgroundColor: liveCharts.value?.costStatus?.colors || [], hoverOffset: 6 }]
}))

// ── TABLE COLUMNS ──
const pendingCostCols = [
  { title: 'Chi phí', key: 'name', width: 200 },
  { title: 'Số tiền', key: 'amount', align: 'right', width: 140 },
  { title: 'Trạng thái', key: 'status', width: 100 },
  { title: 'Ngày tạo', dataIndex: 'created_at', width: 100 },
  { title: 'Thao tác', key: 'action', width: 160, align: 'center' }
]
const debtCols = [
  { title: 'Đối tác', key: 'name', width: 130 },
  { title: 'Loại', key: 'type', width: 60 },
  { title: 'Còn nợ', key: 'debt', align: 'right', width: 90 },
  { title: 'Đã trả', key: 'paid_pct', width: 100 },
]
const projectCols = [
  { title: 'Tên dự án', key: 'name', width: 260 },
  { title: 'Quản lý', dataIndex: 'manager', width: 130 },
  { title: 'Trạng thái', key: 'status', width: 110 },
  { title: 'Giá trị HĐ', key: 'contract_value', align: 'right', width: 110 },
]

const statusLabel = (s) => ({ planning: 'Lập kế hoạch', in_progress: 'Đang thi công', completed: 'Hoàn thành', suspended: 'Tạm dừng', cancelled: 'Hủy bỏ' })[s] || s
const statusClass = (s) => ({ planning: 'crm-tag--pending', in_progress: 'crm-tag--active', completed: 'crm-tag--completed', suspended: 'crm-tag--pending', cancelled: 'crm-tag--overdue' })[s] || ''
</script>

<style scoped>
/* ─── KPI Banner ─── */
.kpi-banner {
  position: relative;
  border-radius: 24px;
  overflow: hidden;
  border: 1px solid rgba(255, 255, 255, 0.08);
  box-shadow: 0 20px 40px rgba(12, 27, 42, 0.25);
}
.kpi-banner__bg {
  position: absolute;
  inset: 0;
  background: linear-gradient(135deg, #08121e 0%, #0f2d4a 60%, #174b76 100%);
}
.kpi-banner__bg::before {
  content: '';
  position: absolute;
  inset: 0;
  background: 
    radial-gradient(circle at 10% 20%, rgba(46, 134, 193, 0.25) 0%, transparent 50%),
    radial-gradient(circle at 90% 80%, rgba(245, 158, 11, 0.15) 0%, transparent 45%),
    radial-gradient(circle at 50% 50%, rgba(16, 185, 129, 0.08) 0%, transparent 60%);
  filter: blur(40px);
}
.kpi-banner__content {
  position: relative;
  z-index: 2;
  display: flex;
  align-items: center;
  justify-content: space-around;
  padding: 32px 40px;
  gap: 20px;
  backdrop-filter: blur(12px);
  background: rgba(8, 18, 30, 0.4);
}
.kpi-item {
  text-align: center;
  flex: 1;
  transition: transform 0.3s ease, filter 0.3s ease;
}
.kpi-item:hover {
  transform: translateY(-2px);
  filter: drop-shadow(0 0 8px rgba(255, 255, 255, 0.1));
}
.kpi-label {
  font-size: 11px;
  font-weight: 700;
  color: rgba(255, 255, 255, 0.45);
  text-transform: uppercase;
  letter-spacing: 0.15em;
  margin-bottom: 8px;
}
.kpi-value {
  font-size: 28px;
  font-weight: 800;
  color: #ffffff;
  letter-spacing: -0.03em;
  text-shadow: 0 2px 10px rgba(0, 0, 0, 0.3);
}
.kpi-value--amber {
  color: #fbbf24;
  text-shadow: 0 2px 12px rgba(245, 158, 11, 0.35);
}
.kpi-value--green {
  color: #34d399;
  text-shadow: 0 2px 12px rgba(52, 211, 153, 0.35);
}
.kpi-value--red {
  color: #f87171;
  text-shadow: 0 2px 12px rgba(239, 68, 68, 0.35);
}
.kpi-value--cyan {
  color: #22d3ee;
  text-shadow: 0 2px 12px rgba(34, 211, 238, 0.35);
}
.kpi-sub {
  font-size: 11px;
  font-weight: 600;
  margin-top: 6px;
  display: inline-block;
}
.kpi-sub--blue {
  color: rgba(147, 197, 253, 0.85);
}
.kpi-sub--amber {
  color: rgba(253, 230, 138, 0.85);
}
.kpi-sub--green {
  color: rgba(167, 243, 208, 0.85);
}
.kpi-sub--red {
  color: rgba(252, 165, 165, 0.85);
}
.kpi-sep {
  width: 1px;
  height: 64px;
  background: linear-gradient(to bottom, transparent, rgba(255, 255, 255, 0.15), transparent);
  flex-shrink: 0;
}
.kpi-delta {
  font-size: 11px;
  font-weight: 700;
  margin-top: 4px;
  padding: 2px 8px;
  border-radius: 8px;
  display: inline-block;
}
.kpi-delta--up {
  background: rgba(16, 185, 129, 0.2);
  color: #6EE7B7;
}
.kpi-delta--down {
  background: rgba(239, 68, 68, 0.2);
  color: #FCA5A5;
}

/* ─── Misc ─── */
.icon-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  border-radius: 10px;
  margin-right: 10px;
  font-size: 15px;
  flex-shrink: 0;
}
.icon-badge--primary {
  background: rgba(27, 79, 114, 0.08);
  color: #1B4F72;
}
.icon-badge--danger {
  background: rgba(239, 68, 68, 0.08);
  color: #EF4444;
}
.icon-badge--warning {
  background: rgba(243, 156, 18, 0.08);
  color: #F39C12;
}
.icon-badge--success {
  background: rgba(16, 185, 129, 0.08);
  color: #10B981;
}
.project-avatar {
  background: linear-gradient(135deg, #1B4F72, #2E86C1) !important;
  color: #fff !important;
  font-weight: 700 !important;
  font-size: 12px !important;
  border-radius: 8px !important;
}

@media (max-width: 768px) {
  .kpi-banner__content {
    flex-direction: column;
    gap: 12px;
    padding: 20px;
  }
  .kpi-sep {
    width: 80px;
    height: 1px;
  }
  .kpi-value {
    font-size: 22px;
  }
}
</style>
