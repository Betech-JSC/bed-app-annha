/**
 * Power BI-grade HTML/CSS + ECharts Dashboard Template Builder
 * Designed for crisp Retina 2x PNG rendering on Zalo mobile & desktop.
 */

const PALETTE = [
  '#2563EB', // Blue 600
  '#0EA5E9', // Sky 500
  '#10B981', // Emerald 500
  '#F59E0B', // Amber 500
  '#EF4444', // Red 500
  '#8B5CF6', // Violet 500
  '#EC4899', // Pink 500
  '#64748B', // Slate 500
];

export function escapeHtml(value) {
  if (value === null || value === undefined) return '';
  return String(value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

export function formatViNumber(val) {
  if (val === null || val === undefined || val === '') return '0';
  if (typeof val === 'string') {
    const trimmed = val.trim();
    if (trimmed === '' || Number.isNaN(Number(trimmed))) {
      return trimmed;
    }
    val = Number(trimmed);
  }
  const num = Number(val);
  if (!Number.isFinite(num)) return '0';

  if (Math.abs(num - Math.round(num)) < 0.001) {
    return new Intl.NumberFormat('vi-VN', { maximumFractionDigits: 0 }).format(Math.round(num));
  }
  return trimTrailingZeros(new Intl.NumberFormat('vi-VN', { minimumFractionDigits: 0, maximumFractionDigits: 2 }).format(num));
}

function trimTrailingZeros(str) {
  if (!str.includes(',')) return str;
  return str.replace(/0+$/, '').replace(/,$/, '');
}

function formatTimestampVi() {
  try {
    const now = new Date();
    const parts = new Intl.DateTimeFormat('vi-VN', {
      timeZone: 'Asia/Ho_Chi_Minh',
      day: '2-digit',
      month: '2-digit',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
      hour12: false,
    }).formatToParts(now);

    const map = {};
    for (const p of parts) {
      map[p.type] = p.value;
    }
    return `${map.day}/${map.month}/${map.year} ${map.hour}:${map.minute}`;
  } catch {
    const now = new Date();
    const pad = (n) => String(n).padStart(2, '0');
    return `${pad(now.getDate())}/${pad(now.getMonth() + 1)}/${now.getFullYear()} ${pad(now.getHours())}:${pad(now.getMinutes())}`;
  }
}

function resolveKpiDelta(kpi) {
  const hasPct = kpi.delta_pct !== undefined && kpi.delta_pct !== null && String(kpi.delta_pct).trim() !== '';
  const hasDelta = kpi.delta !== undefined && kpi.delta !== null && String(kpi.delta).trim() !== '';

  if (!hasPct && !hasDelta) {
    return null;
  }

  let trend = typeof kpi.trend === 'string' ? kpi.trend.toLowerCase().trim() : '';
  if (!['up', 'down', 'neutral'].includes(trend)) {
    const sample = hasPct ? String(kpi.delta_pct).trim() : String(kpi.delta).trim();
    const numeric = Number(sample.replace(/[%▲▼,\s]/g, '').replace(',', '.'));
    if (sample.startsWith('-') || sample.startsWith('▼') || (Number.isFinite(numeric) && numeric < 0)) {
      trend = 'down';
    } else if (sample.startsWith('+') || sample.startsWith('▲') || (Number.isFinite(numeric) && numeric > 0)) {
      trend = 'up';
    } else {
      trend = 'neutral';
    }
  }

  const goodDir = kpi.good_direction === 'down' ? 'down' : 'up';
  let tone = 'neutral';
  if (trend !== 'neutral') {
    tone = trend === goodDir ? 'positive' : 'negative';
  }

  const arrow = trend === 'up' ? '▲' : trend === 'down' ? '▼' : '•';

  let pctText = '';
  if (hasPct) {
    if (typeof kpi.delta_pct === 'number') {
      const sign = kpi.delta_pct > 0 ? '+' : '';
      pctText = `${sign}${trimTrailingZeros(kpi.delta_pct.toFixed(1).replace('.', ','))}%`;
    } else {
      pctText = String(kpi.delta_pct).trim().replace(/^[▲▼]\s*/, '');
      if (!pctText.includes('%') && Number.isFinite(Number(pctText))) {
        const n = Number(pctText);
        pctText = `${n > 0 ? '+' : ''}${trimTrailingZeros(n.toFixed(1).replace('.', ','))}%`;
      }
    }
  }

  let deltaText = '';
  if (hasDelta) {
    if (typeof kpi.delta === 'number') {
      const sign = kpi.delta > 0 ? '+' : '';
      deltaText = `${sign}${formatViNumber(kpi.delta)}`;
    } else {
      deltaText = String(kpi.delta).trim().replace(/^[▲▼]\s*/, '');
    }
  }

  let label = '';
  if (pctText && deltaText) {
    label = `${arrow} ${pctText} (${deltaText})`;
  } else if (pctText) {
    label = `${arrow} ${pctText}`;
  } else {
    label = `${arrow} ${deltaText}`;
  }

  return { tone, label };
}

function renderKpisHtml(kpis, layout) {
  if (!Array.isArray(kpis) || kpis.length === 0) return '';

  const count = kpis.length;
  let cols = layout === 'landscape' ? Math.min(4, count) : Math.min(2, count);
  if (layout === 'mobile_portrait' && count === 1) cols = 1;

  const cards = kpis.slice(0, 8).map((kpi, idx) => {
    const label = escapeHtml(kpi.label ?? `Chỉ số ${idx + 1}`);
    const rawVal = kpi.value ?? '0';
    const valStr = typeof rawVal === 'number' ? formatViNumber(rawVal) : escapeHtml(String(rawVal));
    const plainValLen = String(typeof rawVal === 'number' ? formatViNumber(rawVal) : rawVal).length;
    const valSizeClass = plainValLen >= 15 ? ' kpi-value--xl' : (plainValLen >= 12 ? ' kpi-value--lg' : '');
    const unit = kpi.unit ? `<span class="kpi-unit">${escapeHtml(kpi.unit)}</span>` : '';
    const delta = resolveKpiDelta(kpi);
    const deltaHtml = delta
      ? `<div class="kpi-delta kpi-delta--${delta.tone}">${escapeHtml(delta.label)}</div>`
      : '';
    const accentColor = PALETTE[idx % PALETTE.length];

    return `
      <div class="kpi-card">
        <div class="kpi-accent" style="background:${accentColor};"></div>
        <div class="kpi-label">${label}</div>
        <div class="kpi-value-row">
          <span class="kpi-value${valSizeClass}">${valStr}</span>${unit}
        </div>
        ${deltaHtml}
      </div>
    `;
  });

  return `
    <section class="kpi-grid" style="grid-template-columns: repeat(${cols}, minmax(0, 1fr));">
      ${cards.join('\n')}
    </section>
  `;
}

function normalizeChartSeries(chart) {
  const rawSeries = Array.isArray(chart.series) ? chart.series : [];
  return rawSeries.slice(0, 8).map((s, idx) => {
    const dataSource = Array.isArray(s.data) ? s.data : (Array.isArray(s.values) ? s.values : []);
    const data = dataSource.map((v) => {
      const n = Number(v);
      return Number.isFinite(n) ? n : 0;
    });
    return {
      name: String(s.name ?? `Chuỗi ${idx + 1}`),
      data,
      type: s.type ? String(s.type).toLowerCase() : undefined,
      color: s.color || PALETTE[idx % PALETTE.length],
      stack: s.stack || undefined,
      yAxisIndex: typeof s.yAxisIndex === 'number' ? s.yAxisIndex : undefined,
    };
  });
}

function buildChartHeight(chart, layout) {
  const type = String(chart.type || 'bar').toLowerCase();
  const labelsCount = Array.isArray(chart.labels) ? chart.labels.length : 0;

  if (type === 'horizontal_bar') {
    return Math.max(340, Math.min(920, labelsCount * 58 + 108));
  }
  if (type === 'pie' || type === 'donut') {
    return layout === 'landscape' ? 400 : 440;
  }
  if (type === 'gauge') {
    return 320;
  }
  return layout === 'landscape' ? 420 : 450;
}

function renderChartsHtml(charts, layout) {
  if (!Array.isArray(charts) || charts.length === 0) return '';

  const validCharts = charts.slice(0, 4);
  const cols = layout === 'landscape' && validCharts.length >= 2 ? 2 : 1;

  const cards = validCharts.map((chart, idx) => {
    const title = escapeHtml(chart.title || `Biểu đồ ${idx + 1}`);
    const subtitleParts = [];
    if (chart.subtitle) subtitleParts.push(chart.subtitle);
    if (chart.unit) subtitleParts.push(`Đơn vị: ${chart.unit}`);
    const subtitleHtml = subtitleParts.length > 0
      ? `<div class="card-subtitle">${escapeHtml(subtitleParts.join(' • '))}</div>`
      : '';
    const height = buildChartHeight(chart, layout);

    return `
      <div class="card chart-card">
        <div class="card-header">
          <div class="card-title">${title}</div>
          ${subtitleHtml}
        </div>
        <div id="chart-${idx}" class="chart-canvas" style="height:${height}px;"></div>
      </div>
    `;
  });

  return `
    <section class="charts-grid" style="grid-template-columns: repeat(${cols}, minmax(0, 1fr));">
      ${cards.join('\n')}
    </section>
  `;
}

function detectCellAlignment(cellText, headerText, explicitAlign) {
  if (explicitAlign && ['left', 'right', 'center'].includes(explicitAlign.toLowerCase())) {
    return explicitAlign.toLowerCase();
  }
  const str = String(cellText ?? '').trim();
  if (/^[+\-▲▼]?\s*[\d.,]+(\s*(%|tỷ|tr|triệu|đ|vnđ|k|m|b|sp|đơn|người|ngày))?$/i.test(str)) {
    return 'right';
  }
  if (headerText && /doanh thu|chi phí|lợi nhuận|giá trị|tổng|số lượng|tỷ lệ|%|chênh lệch|tăng trưởng|kế hoạch|thực hiện/i.test(headerText)) {
    return 'right';
  }
  return 'left';
}

function detectVarianceTone(cell, headerText) {
  if (cell && typeof cell === 'object' && cell.tone) {
    return cell.tone;
  }
  const str = String(cell && typeof cell === 'object' ? (cell.text ?? cell.value ?? '') : (cell ?? '')).trim();
  const isVarianceHeader = Boolean(
    headerText && /chênh|tăng|giảm|biến động|so với|yoy|mom|delta|var|%/i.test(headerText)
  );
  const hasExplicitSign = /^[+▲]/.test(str) || /^[-▼]/.test(str);

  if (!isVarianceHeader && !hasExplicitSign) {
    return null;
  }
  if (/^[+▲]/.test(str)) return 'positive';
  if (/^[-▼]/.test(str)) return 'negative';
  return null;
}

function extractCellText(cell) {
  if (cell === null || cell === undefined) return '';
  if (typeof cell === 'object') {
    const raw = cell.text ?? cell.value ?? '';
    return typeof raw === 'number' ? formatViNumber(raw) : String(raw);
  }
  if (typeof cell === 'number') {
    return formatViNumber(cell);
  }
  return String(cell);
}

function renderTableHtml(table) {
  if (!table) return '';
  const headers = Array.isArray(table.headers)
    ? table.headers
    : (Array.isArray(table.columns) ? table.columns : []);
  if (headers.length === 0) return '';
  const alignments = Array.isArray(table.alignments) ? table.alignments : [];
  const rows = Array.isArray(table.rows) ? table.rows : [];
  const summaryRow = Array.isArray(table.summary_row) ? table.summary_row : null;

  if (rows.length === 0 && !summaryRow) return '';

  const headerCells = headers.map((h, i) => {
    const sampleCell = rows[0]?.[i];
    const sampleText = extractCellText(sampleCell);
    const align = detectCellAlignment(sampleText, String(h), alignments[i]);
    return `<th class="align-${align}">${escapeHtml(h)}</th>`;
  }).join('');

  const bodyRows = rows.slice(0, 25).map((row) => {
    const cells = headers.map((h, i) => {
      const cell = Array.isArray(row) ? row[i] : '';
      const text = extractCellText(cell);
      const align = detectCellAlignment(text, String(h), alignments[i]);
      const tone = detectVarianceTone(cell, String(h));
      const toneClass = tone ? ` cell-tone--${tone}` : '';
      return `<td class="align-${align}${toneClass}">${escapeHtml(text)}</td>`;
    }).join('');
    return `<tr>${cells}</tr>`;
  }).join('\n');

  let summaryHtml = '';
  if (summaryRow) {
    const sCells = headers.map((h, i) => {
      const cell = summaryRow[i];
      const text = extractCellText(cell);
      const align = detectCellAlignment(text, String(h), alignments[i]);
      const tone = detectVarianceTone(cell, String(h));
      const toneClass = tone ? ` cell-tone--${tone}` : '';
      return `<td class="align-${align}${toneClass}">${escapeHtml(text)}</td>`;
    }).join('');
    summaryHtml = `<tfoot><tr class="summary-row">${sCells}</tr></tfoot>`;
  }

  const titleHtml = table.title
    ? `<div class="card-header"><div class="card-title">${escapeHtml(table.title)}</div></div>`
    : '';

  return `
    <section class="card table-card">
      ${titleHtml}
      <div class="table-wrap">
        <table class="bi-table">
          <thead><tr>${headerCells}</tr></thead>
          <tbody>${bodyRows}</tbody>
          ${summaryHtml}
        </table>
      </div>
    </section>
  `;
}

/**
 * Serialize chart specs safely for client-side ECharts rendering inside Playwright.
 */
function prepareChartConfigs(charts) {
  if (!Array.isArray(charts)) return [];
  return charts.slice(0, 4).map((chart) => ({
    type: String(chart.type || 'bar').toLowerCase(),
    title: String(chart.title || ''),
    labels: Array.isArray(chart.labels) ? chart.labels.map((l) => String(l)) : [],
    series: normalizeChartSeries(chart),
    unit: chart.unit ? String(chart.unit) : '',
    secondary_unit: chart.secondary_unit ? String(chart.secondary_unit) : '',
    target: typeof chart.target === 'number' ? chart.target : null,
    max: typeof chart.max === 'number' ? chart.max : null,
  }));
}

export function buildDashboardHtml(spec) {
  const layout = spec.layout === 'landscape' ? 'landscape' : 'mobile_portrait';
  const width = layout === 'landscape' ? 1440 : 1080;

  const title = escapeHtml(spec.title || 'Báo cáo quản trị BI');
  const subtitle = spec.subtitle ? `<div class="header-subtitle">${escapeHtml(spec.subtitle)}</div>` : '';
  const periodBadge = spec.period_label
    ? `<div class="period-badge">${escapeHtml(spec.period_label)}</div>`
    : '';

  const kpisHtml = renderKpisHtml(spec.kpis, layout);
  const chartsHtml = renderChartsHtml(spec.charts, layout);
  const tableHtml = renderTableHtml(spec.table);

  const footerNote = escapeHtml(spec.footer_note || 'An Nhà ERP • Báo cáo BI tự động');
  const timestamp = escapeHtml(`Cập nhật: ${formatTimestampVi()}`);

  const chartConfigsJson = JSON.stringify(prepareChartConfigs(spec.charts))
    .replace(/</g, '\\u003c')
    .replace(/>/g, '\\u003e');

  return `<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=${width}, initial-scale=1.0" />
  <title>${title}</title>
  <style>
    * {
      box-sizing: border-box;
      margin: 0;
      padding: 0;
    }

    html, body {
      width: ${width}px;
      background: #F3F4F6;
      color: #0F172A;
      font-family: 'Be Vietnam Pro', 'Inter', -apple-system, BlinkMacSystemFont, 'SF Pro Text', 'Segoe UI', 'Helvetica Neue', 'DejaVu Sans', Arial, sans-serif;
      -webkit-font-smoothing: antialiased;
      -moz-osx-font-smoothing: grayscale;
      font-feature-settings: "cv02", "cv03", "cv04", "cv11";
    }

    .dashboard-root {
      width: ${width}px;
      background: #F3F4F6;
      padding-bottom: 24px;
    }

    /* Power BI Dark Navy Header Bar */
    .bi-header {
      background: linear-gradient(135deg, #0F172A 0%, #1E293B 100%);
      color: #FFFFFF;
      padding: 26px 32px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 20px;
      border-bottom: 4px solid #2563EB;
    }

    .header-left {
      min-width: 0;
      flex: 1;
    }

    .header-eyebrow {
      font-size: 12px;
      font-weight: 700;
      letter-spacing: 0.08em;
      text-transform: uppercase;
      color: #60A5FA;
      margin-bottom: 6px;
    }

    .header-title {
      font-size: ${layout === 'landscape' ? '30px' : '28px'};
      font-weight: 800;
      line-height: 1.25;
      color: #FFFFFF;
      letter-spacing: -0.01em;
    }

    .header-subtitle {
      margin-top: 6px;
      font-size: 15px;
      font-weight: 400;
      color: #CBD5E1;
      line-height: 1.4;
    }

    .period-badge {
      flex-shrink: 0;
      background: rgba(37, 99, 235, 0.22);
      border: 1px solid rgba(147, 197, 253, 0.4);
      color: #E0F2FE;
      font-size: 14px;
      font-weight: 700;
      padding: 10px 18px;
      border-radius: 999px;
      white-space: nowrap;
    }

    /* Main Content Container */
    .bi-content {
      padding: 24px 28px 0 28px;
      display: flex;
      flex-direction: column;
      gap: 20px;
    }

    /* KPI Cards */
    .kpi-grid {
      display: grid;
      gap: 16px;
    }

    .kpi-card {
      position: relative;
      background: #FFFFFF;
      border: 1px solid #E5E7EB;
      border-radius: 12px;
      padding: 18px 20px 18px 24px;
      box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
      overflow: hidden;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      gap: 8px;
    }

    .kpi-accent {
      position: absolute;
      left: 0;
      top: 0;
      bottom: 0;
      width: 5px;
    }

    .kpi-label {
      font-size: 14px;
      font-weight: 600;
      color: #64748B;
      line-height: 1.35;
    }

    .kpi-value-row {
      display: flex;
      align-items: baseline;
      flex-wrap: wrap;
      gap: 6px;
    }

    .kpi-value {
      font-size: ${layout === 'landscape' ? '28px' : '30px'};
      font-weight: 800;
      color: #0F172A;
      line-height: 1.18;
      font-variant-numeric: tabular-nums;
      letter-spacing: -0.02em;
      white-space: nowrap;
    }

    .kpi-value--lg {
      font-size: ${layout === 'landscape' ? '22px' : '24px'};
    }

    .kpi-value--xl {
      font-size: ${layout === 'landscape' ? '19px' : '21px'};
    }

    .kpi-unit {
      font-size: 15px;
      font-weight: 600;
      color: #64748B;
    }

    .kpi-delta {
      display: inline-flex;
      align-items: center;
      align-self: flex-start;
      font-size: 13px;
      font-weight: 700;
      padding: 4px 10px;
      border-radius: 6px;
      font-variant-numeric: tabular-nums;
      line-height: 1.3;
    }

    .kpi-delta--positive {
      background: #ECFDF5;
      color: #047857;
      border: 1px solid #A7F3D0;
    }

    .kpi-delta--negative {
      background: #FEF2F2;
      color: #B91C1C;
      border: 1px solid #FECACA;
    }

    .kpi-delta--neutral {
      background: #F1F5F9;
      color: #475569;
      border: 1px solid #E2E8F0;
    }

    /* Generic Cards (Charts & Tables) */
    .card {
      background: #FFFFFF;
      border: 1px solid #E5E7EB;
      border-radius: 12px;
      box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
      overflow: hidden;
    }

    .card-header {
      padding: 18px 22px 10px 22px;
      border-bottom: 1px solid #F1F5F9;
    }

    .card-title {
      font-size: 17px;
      font-weight: 700;
      color: #0F172A;
      line-height: 1.35;
    }

    .card-subtitle {
      margin-top: 3px;
      font-size: 13px;
      font-weight: 500;
      color: #64748B;
    }

    /* Charts Grid */
    .charts-grid {
      display: grid;
      gap: 20px;
    }

    .chart-canvas {
      width: 100%;
      padding: 8px 12px 12px 12px;
    }

    /* Power BI Comparison Table */
    .table-wrap {
      width: 100%;
      overflow: hidden;
    }

    .bi-table {
      width: 100%;
      border-collapse: collapse;
      font-size: 14px;
      font-variant-numeric: tabular-nums;
    }

    .bi-table thead th {
      background: #F8FAFC;
      color: #334155;
      font-weight: 700;
      font-size: 13px;
      padding: 13px 16px;
      border-bottom: 2px solid #CBD5E1;
      white-space: nowrap;
    }

    .bi-table tbody td {
      padding: 12px 16px;
      color: #1E293B;
      border-bottom: 1px solid #F1F5F9;
      line-height: 1.4;
    }

    .bi-table tbody tr:nth-child(even) {
      background: #F8FAFC;
    }

    .bi-table tbody tr:last-child td {
      border-bottom: none;
    }

    .bi-table tfoot tr.summary-row td {
      background: #EFF6FF;
      color: #0F172A;
      font-weight: 800;
      padding: 14px 16px;
      border-top: 2px solid #93C5FD;
    }

    .align-left { text-align: left; white-space: normal; word-break: break-word; }
    .align-right { text-align: right; white-space: nowrap; }
    .align-center { text-align: center; }

    .cell-tone--positive {
      color: #047857 !important;
      font-weight: 700;
    }

    .cell-tone--negative {
      color: #B91C1C !important;
      font-weight: 700;
    }

    .cell-tone--neutral {
      color: #475569 !important;
      font-weight: 600;
    }

    /* Footer */
    .bi-footer {
      margin-top: 20px;
      padding: 14px 28px 0 28px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      font-size: 12.5px;
      font-weight: 500;
      color: #64748B;
      border-top: 1px solid #E2E8F0;
    }
  </style>
</head>
<body>
  <div class="dashboard-root" id="dashboard-root">
    <header class="bi-header">
      <div class="header-left">
        <div class="header-eyebrow">AN NHÀ ERP • BUSINESS INTELLIGENCE</div>
        <h1 class="header-title">${title}</h1>
        ${subtitle}
      </div>
      ${periodBadge}
    </header>

    <main class="bi-content">
      ${kpisHtml}
      ${chartsHtml}
      ${tableHtml}
    </main>

    <footer class="bi-footer">
      <span>${footerNote}</span>
      <span>${timestamp}</span>
    </footer>
  </div>

  <script>
    window.__BI_CHARTS__ = ${chartConfigsJson};

    window.renderBiCharts = function renderBiCharts() {
      const charts = window.__BI_CHARTS__ || [];
      const PALETTE = ${JSON.stringify(PALETTE)};

      function trimZeros(str) {
        if (!str.includes(',')) return str;
        return str.replace(/0+$/, '').replace(/,$/, '');
      }

      function fmtNum(val) {
        const num = Number(val);
        if (!Number.isFinite(num)) return '0';
        if (Math.abs(num - Math.round(num)) < 0.001) {
          return new Intl.NumberFormat('vi-VN', { maximumFractionDigits: 0 }).format(Math.round(num));
        }
        return trimZeros(new Intl.NumberFormat('vi-VN', { minimumFractionDigits: 0, maximumFractionDigits: 2 }).format(num));
      }

      function wrapLabel(str, maxLineChars) {
        const text = String(str || '').trim();
        if (text.length <= maxLineChars) return text;
        const words = text.split(/\\s+/);
        const lines = [];
        let current = '';
        for (const word of words) {
          if (!current) {
            current = word;
          } else if (current.length + 1 + word.length <= maxLineChars) {
            current += ' ' + word;
          } else {
            lines.push(current);
            current = word;
          }
        }
        if (current) lines.push(current);
        return lines.join('\\n');
      }

      function buildOption(cfg) {
        const type = cfg.type;
        const labels = cfg.labels || [];
        const seriesList = cfg.series || [];
        const baseTextStyle = {
          fontFamily: "'Be Vietnam Pro', 'Inter', -apple-system, BlinkMacSystemFont, 'SF Pro Text', 'Segoe UI', 'Helvetica Neue', Arial, sans-serif",
          color: '#334155',
        };

        // 1. GAUGE
        if (type === 'gauge') {
          const firstSeries = seriesList[0] || { name: '', data: [0] };
          const val = Number(firstSeries.data[0] ?? 0);
          const maxVal = cfg.max || (val > 100 ? Math.ceil(val * 1.2) : 100);
          const ratio = maxVal > 0 ? val / maxVal : 0;
          const color = ratio >= 0.8 ? '#10B981' : (ratio >= 0.5 ? '#2563EB' : '#F59E0B');
          const unitSuffix = cfg.unit || '%';

          return {
            animation: false,
            textStyle: baseTextStyle,
            series: [{
              type: 'gauge',
              startAngle: 205,
              endAngle: -25,
              min: 0,
              max: maxVal,
              center: ['50%', '62%'],
              radius: '92%',
              progress: {
                show: true,
                width: 24,
                roundCap: true,
                itemStyle: { color },
              },
              pointer: { show: false },
              axisLine: {
                roundCap: true,
                lineStyle: { width: 24, color: [[1, '#E2E8F0']] },
              },
              axisTick: { show: false },
              splitLine: { show: false },
              axisLabel: {
                distance: 32,
                color: '#64748B',
                fontSize: 12,
                formatter: (v) => (v === 0 || v === maxVal ? fmtNum(v) + (unitSuffix === '%' ? '%' : '') : ''),
              },
              title: {
                show: true,
                offsetCenter: [0, '24%'],
                fontSize: 15,
                fontWeight: 600,
                color: '#64748B',
              },
              detail: {
                valueAnimation: false,
                offsetCenter: [0, '-8%'],
                fontSize: 42,
                fontWeight: 800,
                color: '#0F172A',
                formatter: (v) => fmtNum(v) + (unitSuffix ? (unitSuffix === '%' ? '%' : ' ' + unitSuffix) : ''),
              },
              data: [{ value: val, name: firstSeries.name || labels[0] || 'Hoàn thành' }],
            }],
          };
        }

        // 2. PIE / DONUT
        if (type === 'pie' || type === 'donut') {
          const firstSeries = seriesList[0] || { name: 'Tỷ trọng', data: [] };
          const items = labels.map((lbl, i) => ({
            name: lbl,
            value: Math.max(0, Number(firstSeries.data[i] ?? 0)),
            itemStyle: { color: PALETTE[i % PALETTE.length] },
          }));
          const total = items.reduce((acc, it) => acc + it.value, 0);
          const isDonut = type === 'donut';

          const totalText = fmtNum(total);
          const donutTotalFontSize = totalText.length > 12 ? 14 : (totalText.length > 9 ? 17 : 21);

          return {
            animation: false,
            textStyle: baseTextStyle,
            legend: {
              bottom: 4,
              left: 'center',
              itemWidth: 12,
              itemHeight: 12,
              itemGap: 14,
              textStyle: { fontSize: 12.5, color: '#334155' },
              formatter: (name) => String(name || ''),
            },
            graphic: isDonut ? [
              {
                type: 'text',
                left: 'center',
                top: '37%',
                style: {
                  text: 'Tổng cộng',
                  fill: '#64748B',
                  fontSize: 12.5,
                  fontWeight: 600,
                  textAlign: 'center',
                },
              },
              {
                type: 'text',
                left: 'center',
                top: '44%',
                style: {
                  text: totalText,
                  fill: '#0F172A',
                  fontSize: donutTotalFontSize,
                  fontWeight: 800,
                  textAlign: 'center',
                },
              },
            ] : [],
            series: [{
              name: firstSeries.name || 'Tỷ trọng',
              type: 'pie',
              radius: isDonut ? ['46%', '70%'] : '64%',
              center: ['50%', '42%'],
              avoidLabelOverlap: true,
              itemStyle: {
                borderColor: '#FFFFFF',
                borderWidth: 2,
                borderRadius: isDonut ? 6 : 4,
              },
              label: {
                show: true,
                fontSize: 12,
                fontWeight: 600,
                lineHeight: 16,
                color: '#1E293B',
                formatter: (p) => wrapLabel(p.name, 26) + '\\n' + p.percent.toFixed(1).replace('.', ',') + '%',
              },
              labelLine: {
                length: 14,
                length2: 12,
                lineStyle: { color: '#94A3B8' },
              },
              data: items,
            }],
          };
        }

        // 3. HORIZONTAL BAR
        if (type === 'horizontal_bar') {
          const showLegend = seriesList.length > 1;
          const eSeries = seriesList.map((s, sIdx) => ({
            name: s.name,
            type: 'bar',
            stack: s.stack,
            barMaxWidth: seriesList.length > 1 ? 20 : 28,
            data: s.data.map((v) => ({
              value: v,
              itemStyle: {
                color: v < 0 && seriesList.length === 1 ? '#EF4444' : (s.color || PALETTE[sIdx % PALETTE.length]),
                borderRadius: v >= 0 ? [0, 6, 6, 0] : [6, 0, 0, 6],
              },
            })),
            label: {
              show: true,
              position: 'right',
              distance: 8,
              fontSize: 12,
              fontWeight: 700,
              color: '#1E293B',
              formatter: (p) => fmtNum(p.value),
            },
          }));

          return {
            animation: false,
            textStyle: baseTextStyle,
            legend: showLegend ? {
              top: 4,
              left: 'center',
              itemWidth: 12,
              itemHeight: 12,
              itemGap: 18,
              textStyle: { fontSize: 13, color: '#334155' },
            } : undefined,
            grid: {
              left: 16,
              right: 145,
              top: showLegend ? 44 : 16,
              bottom: 18,
              containLabel: true,
            },
            xAxis: {
              type: 'value',
              splitLine: { lineStyle: { color: '#E2E8F0', type: 'dashed' } },
              axisLabel: { color: '#64748B', fontSize: 11.5, formatter: (v) => fmtNum(v) },
            },
            yAxis: {
              type: 'category',
              inverse: true,
              data: labels.map((l) => wrapLabel(l, 32)),
              axisLine: { lineStyle: { color: '#CBD5E1' } },
              axisTick: { show: false },
              axisLabel: { color: '#1E293B', fontSize: 12.5, fontWeight: 600, lineHeight: 16 },
            },
            series: eSeries,
          };
        }

        // 4. CARTESIAN CHARTS: bar, grouped_bar, stacked_bar, line, combo
        const showLegend = seriesList.length > 1 || type === 'combo';
        const maxLabelLen = labels.reduce((m, l) => Math.max(m, String(l).length), 0);
        const needsRotate = labels.length > 7 || (labels.length > 5 && maxLabelLen > 10);
        const totalBars = labels.length * seriesList.length;

        const hasSecondaryAxis = Boolean(cfg.secondary_unit) || seriesList.some((s) => s.yAxisIndex === 1);
        const yAxes = [
          {
            type: 'value',
            name: cfg.unit || '',
            nameTextStyle: { color: '#64748B', fontSize: 12, padding: [0, 0, 4, 0] },
            splitLine: { lineStyle: { color: '#E2E8F0', type: 'dashed' } },
            axisLabel: { color: '#64748B', fontSize: 12, formatter: (v) => fmtNum(v) },
          },
        ];

        if (hasSecondaryAxis) {
          yAxes.push({
            type: 'value',
            name: cfg.secondary_unit || '%',
            nameTextStyle: { color: '#64748B', fontSize: 12, padding: [0, 0, 4, 0] },
            splitLine: { show: false },
            axisLabel: {
              color: '#64748B',
              fontSize: 12,
              formatter: (v) => fmtNum(v) + (cfg.secondary_unit === '%' || !cfg.secondary_unit ? '%' : ''),
            },
          });
        }

        const eSeries = seriesList.map((s, sIdx) => {
          let sType = s.type;
          if (!sType) {
            if (type === 'line') sType = 'line';
            else if (type === 'combo') sType = sIdx === seriesList.length - 1 && seriesList.length > 1 ? 'line' : 'bar';
            else sType = 'bar';
          }

          const color = s.color || PALETTE[sIdx % PALETTE.length];
          const yAxisIndex = s.yAxisIndex ?? (hasSecondaryAxis && sType === 'line' ? 1 : 0);

          if (sType === 'line') {
            return {
              name: s.name,
              type: 'line',
              yAxisIndex,
              smooth: 0.25,
              symbol: 'circle',
              symbolSize: 8,
              itemStyle: { color, borderColor: '#FFFFFF', borderWidth: 2 },
              lineStyle: { width: 3, color },
              areaStyle: seriesList.length === 1 ? {
                color: new echarts.graphic.LinearGradient(0, 0, 0, 1, [
                  { offset: 0, color: color + '33' },
                  { offset: 1, color: color + '04' },
                ]),
              } : undefined,
              label: {
                show: totalBars <= 24,
                position: 'top',
                distance: 6,
                fontSize: 11,
                fontWeight: 700,
                color: '#0F172A',
                formatter: (p) => fmtNum(p.value) + (yAxisIndex === 1 && (!cfg.secondary_unit || cfg.secondary_unit === '%') ? '%' : ''),
              },
              labelLayout: { hideOverlap: true },
              data: s.data,
            };
          }

          const isStacked = type === 'stacked_bar' || Boolean(s.stack);
          const isTopStack = isStacked && sIdx === seriesList.length - 1;

          return {
            name: s.name,
            type: 'bar',
            yAxisIndex,
            stack: isStacked ? (s.stack || 'total') : undefined,
            barMaxWidth: seriesList.length > 2 ? 26 : 42,
            barGap: '16%',
            itemStyle: {
              color,
              borderRadius: isStacked ? (isTopStack ? [5, 5, 0, 0] : [0, 0, 0, 0]) : [6, 6, 0, 0],
            },
            label: {
              show: isStacked ? (totalBars <= 20) : (totalBars <= 22),
              position: isStacked ? 'inside' : 'top',
              distance: 5,
              fontSize: seriesList.length > 2 ? 10 : 11,
              fontWeight: 700,
              color: isStacked ? '#FFFFFF' : '#1E293B',
              formatter: (p) => {
                if (isStacked && Math.abs(Number(p.value)) < 0.001) return '';
                return fmtNum(p.value);
              },
            },
            labelLayout: { hideOverlap: true },
            data: s.data.map((v) => ({
              value: v,
              itemStyle: (v < 0 && seriesList.length === 1 && !isStacked)
                ? { color: '#EF4444', borderRadius: [0, 0, 6, 6] }
                : undefined,
            })),
          };
        });

        return {
          animation: false,
          textStyle: baseTextStyle,
          legend: showLegend ? {
            top: 4,
            left: 'center',
            itemWidth: 12,
            itemHeight: 12,
            itemGap: 18,
            textStyle: { fontSize: 13, color: '#334155' },
          } : undefined,
          grid: {
            left: 16,
            right: hasSecondaryAxis ? 20 : 18,
            top: showLegend ? 54 : 36,
            bottom: needsRotate ? 20 : 14,
            containLabel: true,
          },
          xAxis: {
            type: 'category',
            data: labels.map((l) => wrapLabel(l, needsRotate ? 20 : 18)),
            axisLine: { lineStyle: { color: '#CBD5E1' } },
            axisTick: { show: false },
            axisLabel: {
              color: '#475569',
              fontSize: 12,
              fontWeight: 500,
              lineHeight: 15,
              interval: 0,
              rotate: needsRotate ? 24 : 0,
              margin: 10,
            },
          },
          yAxis: yAxes,
          series: eSeries,
        };
      }

      charts.forEach((cfg, idx) => {
        const el = document.getElementById('chart-' + idx);
        if (!el || typeof window.echarts === 'undefined') return;
        const instance = window.echarts.init(el, null, {
          renderer: 'canvas',
          devicePixelRatio: 2,
        });
        instance.setOption(buildOption(cfg));
      });
    };
  </script>
</body>
</html>`;
}
