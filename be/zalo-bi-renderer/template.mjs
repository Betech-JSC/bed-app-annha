/**
 * Executive Power BI-grade HTML/CSS + ECharts Dashboard Template Builder
 * Designed for crisp Retina 2x PNG rendering on Zalo mobile & desktop.
 *
 * Craft foundation:
 * - Bundled offline SIL OFL Be Vietnam Pro WOFF2 (400..800, Vietnamese + Latin)
 * - IBCS / Executive CFO restrained semantic palette (60/30/10)
 * - Hybrid VND formatting: compact (1,47 tỷ / 79,5 tr) on charts, exact VND in tables & subvalues
 * - Executive chart suite: waterfall, bullet/progress_bar, donut_kpi, combo, grouped_bar,
 *   stacked_bar, horizontal_bar, bar, line, donut, pie, gauge
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

// Restrained IBCS-aligned executive palette
const EXECUTIVE_PALETTE = [
  '#1D4ED8', // Blueprint Blue (primary actual)
  '#059669', // Emerald 600 (positive / profit)
  '#D97706', // Warm Amber 600 (cost / watch)
  '#4F46E5', // Indigo 600 (secondary series)
  '#0284C7', // Sky 600 (tertiary)
  '#DC2626', // Coral Red 600 (risk / overrun)
  '#64748B', // Slate 500 (benchmark / other)
  '#0F3D91', // Deep Navy (total / summary)
];

const THEMES = {
  executive_light: {
    isDark: false,
    canvasBg: '#F4F6F9',
    cardBg: '#FFFFFF',
    cardHighlightBg: '#F8FAFF',
    cardHighlightBorder: '#BFDBFE',
    surfaceSubtle: '#F8FAFC',
    surfaceTrack: '#E8EDF3',
    headerBg: 'linear-gradient(135deg, #0B1324 0%, #15223B 60%, #1B2D4F 100%)',
    headerBorder: '#2563EB',
    textPrimary: '#0F172A',
    textSecondary: '#334155',
    textTertiary: '#64748B',
    textMuted: '#94A3B8',
    borderHairline: 'rgba(15, 23, 42, 0.08)',
    borderStrong: '#CBD5E1',
    gridLine: '#E2E8F0',
    zeroLine: '#94A3B8',
    cardShadow: '0 0 0 1px rgba(15, 23, 42, 0.06), 0 2px 6px rgba(15, 23, 42, 0.04), 0 8px 20px -8px rgba(15, 23, 42, 0.06)',
    tableRowEven: '#FAFBFD',
    tableSummaryBg: '#EFF6FF',
    tableSummaryBorder: '#93C5FD',
    donutStroke: '#FFFFFF',
    accentBlue: '#1D4ED8',
    accentNavy: '#0F3D91',
    positive: '#059669',
    positiveBg: '#ECFDF5',
    positiveBorder: '#A7F3D0',
    warning: '#B45309',
    warningBg: '#FFFBEB',
    warningBorder: '#FDE68A',
    negative: '#DC2626',
    negativeBg: '#FEF2F2',
    negativeBorder: '#FECACA',
    info: '#1D4ED8',
    infoBg: '#EFF6FF',
    infoBorder: '#BFDBFE',
    neutral: '#475569',
    neutralBg: '#F1F5F9',
    neutralBorder: '#E2E8F0',
  },
  executive_dark: {
    isDark: true,
    canvasBg: '#090E1A',
    cardBg: '#111827',
    cardHighlightBg: '#13203A',
    cardHighlightBorder: 'rgba(96, 165, 250, 0.45)',
    surfaceSubtle: '#172033',
    surfaceTrack: '#1F2937',
    headerBg: 'linear-gradient(135deg, #060A14 0%, #0F172A 60%, #172554 100%)',
    headerBorder: '#3B82F6',
    textPrimary: '#F8FAFC',
    textSecondary: '#E2E8F0',
    textTertiary: '#94A3B8',
    textMuted: '#64748B',
    borderHairline: 'rgba(255, 255, 255, 0.08)',
    borderStrong: 'rgba(255, 255, 255, 0.16)',
    gridLine: 'rgba(148, 163, 184, 0.16)',
    zeroLine: 'rgba(148, 163, 184, 0.45)',
    cardShadow: '0 0 0 1px rgba(255, 255, 255, 0.08), 0 8px 24px rgba(0, 0, 0, 0.35)',
    tableRowEven: 'rgba(255, 255, 255, 0.025)',
    tableSummaryBg: 'rgba(37, 99, 235, 0.18)',
    tableSummaryBorder: 'rgba(96, 165, 250, 0.45)',
    donutStroke: '#111827',
    accentBlue: '#3B82F6',
    accentNavy: '#2563EB',
    positive: '#34D399',
    positiveBg: 'rgba(16, 185, 129, 0.15)',
    positiveBorder: 'rgba(52, 211, 153, 0.35)',
    warning: '#FBBF24',
    warningBg: 'rgba(245, 158, 11, 0.15)',
    warningBorder: 'rgba(251, 191, 36, 0.35)',
    negative: '#F87171',
    negativeBg: 'rgba(239, 68, 68, 0.16)',
    negativeBorder: 'rgba(248, 113, 113, 0.35)',
    info: '#60A5FA',
    infoBg: 'rgba(59, 130, 246, 0.16)',
    infoBorder: 'rgba(96, 165, 250, 0.35)',
    neutral: '#CBD5E1',
    neutralBg: 'rgba(148, 163, 184, 0.14)',
    neutralBorder: 'rgba(148, 163, 184, 0.25)',
  },
};

let cachedFontFaceCss = null;

/**
 * Load bundled local Be Vietnam Pro WOFF2 subsets as inline data-URI @font-face rules
 * so headless Chromium renders razor-sharp Vietnamese typography 100% offline.
 */
export function buildEmbeddedFontFaceCss() {
  if (cachedFontFaceCss !== null) {
    return cachedFontFaceCss;
  }

  const fontsDir = path.join(__dirname, 'assets', 'fonts');
  const manifestPath = path.join(fontsDir, 'manifest.json');

  if (!fs.existsSync(manifestPath)) {
    cachedFontFaceCss = '';
    return cachedFontFaceCss;
  }

  try {
    const manifest = JSON.parse(fs.readFileSync(manifestPath, 'utf8'));
    if (!Array.isArray(manifest)) {
      cachedFontFaceCss = '';
      return cachedFontFaceCss;
    }

    const rules = [];
    for (const entry of manifest) {
      if (!entry?.file || !entry?.weight) continue;
      const filePath = path.join(fontsDir, entry.file);
      if (!fs.existsSync(filePath)) continue;
      const buf = fs.readFileSync(filePath);
      if (buf.length < 16 || buf.subarray(0, 4).toString('ascii') !== 'wOF2') continue;
      const b64 = buf.toString('base64');
      const rangeLine = entry.unicodeRange ? `  unicode-range: ${entry.unicodeRange};\n` : '';
      rules.push(
        `@font-face {\n` +
        `  font-family: 'Be Vietnam Pro';\n` +
        `  font-style: normal;\n` +
        `  font-weight: ${Number(entry.weight)};\n` +
        `  font-display: block;\n` +
        `  src: url('data:font/woff2;base64,${b64}') format('woff2');\n` +
        `${rangeLine}}`
      );
    }

    cachedFontFaceCss = rules.join('\n');
    return cachedFontFaceCss;
  } catch {
    cachedFontFaceCss = '';
    return cachedFontFaceCss;
  }
}

export function escapeHtml(value) {
  if (value === null || value === undefined) return '';
  return String(value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function trimTrailingZeros(str) {
  if (!str.includes(',')) return str;
  return str.replace(/0+$/, '').replace(/,$/, '');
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
  return trimTrailingZeros(
    new Intl.NumberFormat('vi-VN', { minimumFractionDigits: 0, maximumFractionDigits: 2 }).format(num)
  );
}

export function isVndUnit(unit) {
  const clean = String(unit || '').trim().toLowerCase();
  if (!clean) return false;
  return /^(vnđ|vnd|đ|đồng)$/.test(clean);
}

/**
 * Executive Vietnamese compact currency formatter for chart axes, bar labels, and KPI hero display.
 * Examples:
 *  - 1470000000 -> "1,47 tỷ"
 *  - -161519600 -> "-161,5 tr"
 *  - 79533868   -> "79,5 tr"
 *  - 450000     -> "450 k"
 */
export function fmtCompactVi(val, unit = '', options = {}) {
  const num = Number(val);
  if (!Number.isFinite(num)) return '0';

  const forceCompact = Boolean(options.forceCompact);
  const withSign = Boolean(options.withSign);
  const appendDong = Boolean(options.appendDong);
  const vnd = forceCompact || isVndUnit(unit);
  const abs = Math.abs(num);
  const sign = num < 0 ? '-' : (withSign && num > 0 ? '+' : '');

  if (vnd || abs >= 1_000_000) {
    if (abs >= 1_000_000_000) {
      const scaled = abs / 1_000_000_000;
      const decimals = scaled >= 100 ? 0 : (scaled >= 10 ? 1 : 2);
      const formatted = trimTrailingZeros(scaled.toFixed(decimals).replace('.', ','));
      return `${sign}${formatted} tỷ${appendDong ? ' đ' : ''}`;
    }
    if (abs >= 1_000_000) {
      const scaled = abs / 1_000_000;
      const decimals = scaled >= 100 ? 1 : (scaled >= 10 ? 1 : 2);
      const formatted = trimTrailingZeros(scaled.toFixed(decimals).replace('.', ','));
      return `${sign}${formatted} tr${appendDong ? ' đ' : ''}`;
    }
    if (abs >= 10_000 && vnd) {
      const scaled = abs / 1_000;
      const formatted = trimTrailingZeros(scaled.toFixed(scaled >= 100 ? 0 : 1).replace('.', ','));
      return `${sign}${formatted} k${appendDong ? ' đ' : ''}`;
    }
  }

  const base = formatViNumber(abs);
  if (unit === '%') {
    return `${sign}${base}%`;
  }
  return `${sign}${base}${appendDong && vnd ? ' đ' : ''}`;
}

/**
 * Parse a Vietnamese exact VND string like "1.470.000.000 đ" or "-74.523.800 đ" into a number.
 */
function parseViVndString(str) {
  if (typeof str !== 'string') return null;
  const trimmed = str.trim();
  const m = trimmed.match(/^([+-]?)\s*(\d{1,3}(?:\.\d{3})+)(?:\s*(?:đ|vnđ|vnd))$/i);
  if (!m) return null;
  const sign = m[1] === '-' ? -1 : 1;
  const digits = m[2].replace(/\./g, '');
  const n = Number(digits);
  return Number.isFinite(n) ? sign * n : null;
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

function normalizeTone(tone, fallback = 'neutral') {
  const t = String(tone || '').toLowerCase().trim();
  if (['positive', 'good', 'success', 'green'].includes(t)) return 'positive';
  if (['warning', 'warn', 'amber', 'yellow', 'watch'].includes(t)) return 'warning';
  if (['negative', 'bad', 'danger', 'risk', 'red', 'error'].includes(t)) return 'negative';
  if (['info', 'blue', 'primary'].includes(t)) return 'info';
  if (['neutral', 'slate', 'gray'].includes(t)) return 'neutral';
  return fallback;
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
  if (kpi.tone) {
    tone = normalizeTone(kpi.tone, 'neutral');
  } else if (trend !== 'neutral') {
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
      // Compact huge exact VND deltas inside pill to avoid pill wrapping overflow
      const rawDeltaStr = String(kpi.delta).trim().replace(/^[▲▼]\s*/, '');
      const parsedDelta = parseViVndString(rawDeltaStr);
      if (parsedDelta !== null && Math.abs(parsedDelta) >= 1_000_000) {
        deltaText = fmtCompactVi(parsedDelta, 'VNĐ', {
          forceCompact: true,
          withSign: rawDeltaStr.startsWith('+'),
        });
      } else {
        deltaText = rawDeltaStr;
      }
    }
  }

  let label = '';
  if (pctText && deltaText) {
    // Avoid duplicate percent when deltaText already contains pctText
    if (deltaText.includes(pctText) || deltaText.includes(pctText.replace(/^\+/, ''))) {
      label = `${arrow} ${deltaText}`;
    } else {
      label = `${arrow} ${pctText} (${deltaText})`;
    }
  } else if (pctText) {
    label = `${arrow} ${pctText}`;
  } else {
    label = `${arrow} ${deltaText}`;
  }

  return { tone, label };
}

function renderCalloutHtml(callout) {
  if (!callout) return '';
  let tone = 'info';
  let title = '';
  let text = '';

  if (typeof callout === 'string') {
    text = callout.trim();
  } else if (typeof callout === 'object') {
    tone = normalizeTone(callout.tone, 'info');
    title = String(callout.title || '').trim();
    text = String(callout.text || callout.message || '').trim();
  }

  if (!title && !text) return '';

  const iconSvg = tone === 'positive'
    ? '<svg width="16" height="16" viewBox="0 0 20 20" fill="none"><circle cx="10" cy="10" r="8.5" stroke="currentColor" stroke-width="1.8"/><path d="M6.5 10.2L8.9 12.6L13.8 7.6" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/></svg>'
    : (tone === 'warning' || tone === 'negative')
      ? '<svg width="16" height="16" viewBox="0 0 20 20" fill="none"><path d="M10 2.6L18 16.6H2L10 2.6Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M10 7.8V11.6" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/><circle cx="10" cy="14.2" r="1" fill="currentColor"/></svg>'
      : '<svg width="16" height="16" viewBox="0 0 20 20" fill="none"><circle cx="10" cy="10" r="8.5" stroke="currentColor" stroke-width="1.8"/><path d="M10 9V14" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/><circle cx="10" cy="6.4" r="1.1" fill="currentColor"/></svg>';

  const titleHtml = title ? `<span class="callout-title">${escapeHtml(title)}</span>` : '';
  const textHtml = text ? `<span class="callout-text">${escapeHtml(text)}</span>` : '';

  return `
    <section class="callout-strip callout-strip--${tone}">
      <div class="callout-icon">${iconSvg}</div>
      <div class="callout-body">
        ${titleHtml}${title && text ? '<span class="callout-sep">•</span>' : ''}${textHtml}
      </div>
    </section>
  `;
}

function renderKpisHtml(kpis, layout) {
  if (!Array.isArray(kpis) || kpis.length === 0) return '';

  const sliced = kpis.slice(0, 8);
  const count = sliced.length;
  let cols = layout === 'landscape' ? Math.min(4, count) : Math.min(2, count);
  if (layout === 'mobile_portrait' && count === 1) cols = 1;
  if (layout === 'mobile_portrait' && count === 3) cols = 3;

  const cards = sliced.map((kpi, idx) => {
    const label = escapeHtml(kpi.label ?? `Chỉ số ${idx + 1}`);
    const rawVal = kpi.value ?? '0';
    let heroStr = '';
    let subvalueStr = kpi.subvalue ? String(kpi.subvalue).trim() : '';

    // Smart executive hybrid display: if value is a long exact VND string (>= 1M),
    // promote crisp compact value as Hero and keep exact VND as calm subvalue right below.
    if (typeof rawVal === 'number') {
      if (Math.abs(rawVal) >= 1_000_000 && (!kpi.unit || isVndUnit(kpi.unit))) {
        heroStr = fmtCompactVi(rawVal, 'VNĐ', { forceCompact: true, appendDong: true });
        if (!subvalueStr) subvalueStr = `${formatViNumber(rawVal)} đ`;
      } else {
        heroStr = formatViNumber(rawVal);
      }
    } else {
      const strVal = String(rawVal).trim();
      const parsedVnd = parseViVndString(strVal);
      if (parsedVnd !== null && Math.abs(parsedVnd) >= 1_000_000 && !subvalueStr) {
        heroStr = fmtCompactVi(parsedVnd, 'VNĐ', {
          forceCompact: true,
          withSign: strVal.startsWith('+'),
          appendDong: true,
        });
        subvalueStr = strVal;
      } else {
        heroStr = strVal;
        if (!subvalueStr && typeof kpi.raw_value === 'number' && Number.isFinite(kpi.raw_value)) {
          subvalueStr = `${formatViNumber(kpi.raw_value)} đ`;
        }
      }
    }

    const plainLen = heroStr.length;
    const valSizeClass = plainLen >= 16 ? ' kpi-value--xl' : (plainLen >= 12 ? ' kpi-value--lg' : '');
    const highlightClass = kpi.highlight ? ' kpi-card--highlight' : '';

    const statusLabel = kpi.status_label ? String(kpi.status_label).trim() : '';
    const statusTone = normalizeTone(kpi.status_tone || (kpi.highlight ? 'info' : 'neutral'), 'neutral');
    const statusHtml = statusLabel
      ? `<span class="status-pill status-pill--${statusTone}"><span class="status-dot"></span>${escapeHtml(statusLabel)}</span>`
      : '';

    const unitText = kpi.unit ? String(kpi.unit).trim() : '';
    const subParts = [];
    if (subvalueStr) subParts.push(`<span class="kpi-subvalue">${escapeHtml(subvalueStr)}</span>`);
    if (unitText && unitText !== subvalueStr) {
      subParts.push(`<span class="kpi-meta">${escapeHtml(unitText)}</span>`);
    }
    const subRowHtml = subParts.length > 0
      ? `<div class="kpi-subrow">${subParts.join('<span class="kpi-subdot">·</span>')}</div>`
      : '';

    const delta = resolveKpiDelta(kpi);
    const deltaHtml = delta
      ? `<div class="kpi-delta kpi-delta--${delta.tone}">${escapeHtml(delta.label)}</div>`
      : '';

    // Optional progress bar inside KPI card
    let progressHtml = '';
    if (typeof kpi.progress === 'number' && Number.isFinite(kpi.progress)) {
      const rawPct = Math.max(0, kpi.progress);
      const clampedWidth = Math.min(100, rawPct);
      const barTone = kpi.status_tone
        ? normalizeTone(kpi.status_tone, 'info')
        : (kpi.good_direction === 'down'
          ? (rawPct > 100 ? 'negative' : (rawPct >= 85 ? 'warning' : 'positive'))
          : (rawPct >= 80 ? 'positive' : (rawPct >= 50 ? 'info' : 'warning')));
      const targetText = kpi.target_label
        ? escapeHtml(kpi.target_label)
        : `${trimTrailingZeros(rawPct.toFixed(1).replace('.', ','))}%`;

      progressHtml = `
        <div class="kpi-progress">
          <div class="kpi-progress-track">
            <div class="kpi-progress-fill kpi-progress-fill--${barTone}" style="width:${clampedWidth}%;"></div>
          </div>
          <div class="kpi-progress-label">${targetText}</div>
        </div>
      `;
    }

    return `
      <div class="kpi-card${highlightClass}">
        <div class="kpi-top">
          <div class="kpi-label">${label}</div>
          ${statusHtml}
        </div>
        <div class="kpi-value-wrap">
          <div class="kpi-value${valSizeClass}">${escapeHtml(heroStr)}</div>
          ${subRowHtml}
        </div>
        ${progressHtml}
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
      color: s.color || EXECUTIVE_PALETTE[idx % EXECUTIVE_PALETTE.length],
      stack: s.stack || undefined,
      yAxisIndex: typeof s.yAxisIndex === 'number' ? s.yAxisIndex : undefined,
    };
  });
}

function normalizeWaterfallItems(chart) {
  if (Array.isArray(chart.items) && chart.items.length > 0) {
    return chart.items.map((it, idx, arr) => {
      const rawVal = Number(it.value ?? 0);
      const val = Number.isFinite(rawVal) ? rawVal : 0;
      let kind = String(it.kind || '').toLowerCase().trim();
      if (!['start', 'increase', 'decrease', 'total'].includes(kind)) {
        if (idx === 0) kind = 'start';
        else if (idx === arr.length - 1) kind = 'total';
        else kind = val < 0 ? 'decrease' : 'increase';
      }
      return {
        label: String(it.label ?? it.name ?? `Mục ${idx + 1}`),
        value: val,
        kind,
        color: it.color ? String(it.color) : null,
      };
    });
  }

  const labels = Array.isArray(chart.labels) ? chart.labels : [];
  const firstSeries = normalizeChartSeries(chart)[0] || { data: [] };
  const kinds = Array.isArray(chart.kinds) ? chart.kinds : [];

  return labels.map((lbl, idx, arr) => {
    const val = Number(firstSeries.data[idx] ?? 0);
    let kind = String(kinds[idx] || '').toLowerCase().trim();
    if (!['start', 'increase', 'decrease', 'total'].includes(kind)) {
      if (idx === 0) kind = 'start';
      else if (idx === arr.length - 1) kind = 'total';
      else kind = val < 0 ? 'decrease' : 'increase';
    }
    return {
      label: String(lbl),
      value: Number.isFinite(val) ? val : 0,
      kind,
      color: null,
    };
  });
}

function normalizeBulletItems(chart) {
  const defaultTarget = typeof chart.target === 'number' && Number.isFinite(chart.target) ? chart.target : 100;
  const defaultUnit = String(chart.unit || '%');

  if (Array.isArray(chart.items) && chart.items.length > 0) {
    return chart.items.slice(0, 12).map((it, idx) => {
      const actual = Number(it.actual ?? it.value ?? 0);
      const target = Number(it.target ?? defaultTarget);
      const maxVal = typeof it.max === 'number' && it.max > 0
        ? it.max
        : Math.max(actual * 1.15, target * 1.15, defaultUnit === '%' ? 110 : 1);
      const thresholds = Array.isArray(it.thresholds) && it.thresholds.length >= 2
        ? [Number(it.thresholds[0]), Number(it.thresholds[1])]
        : [target * 0.6, target * 0.85];
      return {
        label: String(it.label ?? it.name ?? `Chỉ tiêu ${idx + 1}`),
        subtitle: it.subtitle ? String(it.subtitle) : '',
        actual: Number.isFinite(actual) ? actual : 0,
        target: Number.isFinite(target) && target > 0 ? target : defaultTarget,
        max: Number.isFinite(maxVal) && maxVal > 0 ? maxVal : 100,
        unit: String(it.unit ?? defaultUnit),
        thresholds,
      };
    });
  }

  const labels = Array.isArray(chart.labels) ? chart.labels : [];
  const firstSeries = normalizeChartSeries(chart)[0] || { data: [] };
  const maxAcross = Math.max(
    defaultTarget * 1.15,
    ...firstSeries.data.map((v) => Math.abs(Number(v) || 0) * 1.15),
    defaultUnit === '%' ? 110 : 1
  );

  return labels.slice(0, 12).map((lbl, idx) => {
    const actual = Number(firstSeries.data[idx] ?? 0);
    return {
      label: String(lbl),
      subtitle: '',
      actual: Number.isFinite(actual) ? actual : 0,
      target: defaultTarget,
      max: maxAcross,
      unit: defaultUnit,
      thresholds: [defaultTarget * 0.6, defaultTarget * 0.85],
    };
  });
}

function normalizeDonutKpiData(chart) {
  let items = [];
  if (Array.isArray(chart.data) && chart.data.length > 0) {
    items = chart.data.map((d, idx) => ({
      name: String(d.name ?? d.label ?? `Mục ${idx + 1}`),
      value: Math.max(0, Number(d.value ?? 0) || 0),
      color: d.color || EXECUTIVE_PALETTE[idx % EXECUTIVE_PALETTE.length],
    }));
  } else {
    const labels = Array.isArray(chart.labels) ? chart.labels : [];
    const firstSeries = normalizeChartSeries(chart)[0] || { data: [] };
    items = labels.map((lbl, idx) => ({
      name: String(lbl),
      value: Math.max(0, Number(firstSeries.data[idx] ?? 0) || 0),
      color: EXECUTIVE_PALETTE[idx % EXECUTIVE_PALETTE.length],
    }));
  }

  const total = items.reduce((acc, it) => acc + it.value, 0);
  return { items, total };
}

function renderBulletHtml(chart) {
  const items = normalizeBulletItems(chart);
  if (items.length === 0) {
    return '<div class="empty-chart">Chưa có dữ liệu mục tiêu</div>';
  }

  const sampleTarget = items[0].target;
  const sampleUnit = items[0].unit;
  const targetLegendVal = sampleUnit === '%'
    ? `${formatViNumber(sampleTarget)}%`
    : fmtCompactVi(sampleTarget, sampleUnit);

  const rowsHtml = items.map((it) => {
    const scaleMax = Math.max(it.max, it.actual, it.target, 1);
    const actualPct = Math.min(100, Math.max(0, (it.actual / scaleMax) * 100));
    const targetPct = Math.min(99, Math.max(1, (it.target / scaleMax) * 100));
    const warnPct = Math.min(100, Math.max(0, (it.thresholds[0] / scaleMax) * 100));
    const goodPct = Math.min(100, Math.max(warnPct, (it.thresholds[1] / scaleMax) * 100));

    const ratio = it.target > 0 ? it.actual / it.target : 0;
    let tone = 'negative';
    let badgeText = 'Chậm';
    if (ratio >= 1.0) {
      tone = 'positive';
      badgeText = 'Đạt';
    } else if (ratio >= 0.8) {
      tone = 'info';
      badgeText = 'Gần đạt';
    } else if (ratio >= 0.6) {
      tone = 'warning';
      badgeText = 'Cần đẩy';
    }

    const valFormatted = it.unit === '%'
      ? `${it.actual.toFixed(1).replace('.', ',')}%`
      : fmtCompactVi(it.actual, it.unit);
    const subHtml = it.subtitle ? `<span class="bullet-sub">${escapeHtml(it.subtitle)}</span>` : '';

    return `
      <div class="bullet-row">
        <div class="bullet-label-col">
          <div class="bullet-name">${escapeHtml(it.label)}</div>
          ${subHtml}
        </div>
        <div class="bullet-track-col">
          <div class="bullet-track">
            <div class="bullet-band bullet-band--low" style="width:${warnPct}%;"></div>
            <div class="bullet-band bullet-band--mid" style="left:${warnPct}%;width:${Math.max(0, goodPct - warnPct)}%;"></div>
            <div class="bullet-band bullet-band--high" style="left:${goodPct}%;width:${Math.max(0, 100 - goodPct)}%;"></div>
            <div class="bullet-bar bullet-bar--${tone}" style="width:${actualPct}%;"></div>
            <div class="bullet-target-marker" style="left:${targetPct}%;"></div>
          </div>
        </div>
        <div class="bullet-val-col">
          <span class="bullet-val">${escapeHtml(valFormatted)}</span>
          <span class="status-pill status-pill--${tone} status-pill--xs">${badgeText}</span>
        </div>
      </div>
    `;
  }).join('\n');

  return `
    <div class="bullet-wrap">
      <div class="bullet-legend">
        <span class="bullet-legend-item"><span class="bullet-swatch bullet-swatch--actual"></span>Thực đạt</span>
        <span class="bullet-legend-item"><span class="bullet-swatch bullet-swatch--target"></span>Mục tiêu (${escapeHtml(targetLegendVal)})</span>
        <span class="bullet-legend-item"><span class="bullet-swatch bullet-swatch--band-good"></span>Vùng đạt (≥85%)</span>
      </div>
      <div class="bullet-list">
        ${rowsHtml}
      </div>
    </div>
  `;
}

function renderDonutKpiHtml(chart, idx) {
  const { items, total } = normalizeDonutKpiData(chart);
  const unit = String(chart.unit || '');
  const isVnd = isVndUnit(unit);
  const visibleItems = items.slice(0, 8);

  const listHtml = visibleItems.map((it) => {
    const pct = total > 0 ? (it.value / total) * 100 : 0;
    const pctText = `${pct.toFixed(1).replace('.', ',')}%`;
    const valText = isVnd
      ? `${formatViNumber(it.value)} đ`
      : (unit ? `${formatViNumber(it.value)} ${unit}` : formatViNumber(it.value));

    return `
      <div class="dk-item">
        <div class="dk-row-top">
          <div class="dk-name-wrap">
            <span class="dk-dot" style="background:${escapeHtml(it.color)};"></span>
            <span class="dk-name">${escapeHtml(it.name)}</span>
          </div>
          <div class="dk-nums">
            <span class="dk-val">${escapeHtml(valText)}</span>
            <span class="dk-pct">${escapeHtml(pctText)}</span>
          </div>
        </div>
        <div class="dk-bar-track">
          <div class="dk-bar-fill" style="width:${Math.min(100, pct)}%;background:${escapeHtml(it.color)};"></div>
        </div>
      </div>
    `;
  }).join('\n');

  return `
    <div class="donut-kpi-grid">
      <div class="donut-kpi-left">
        <div id="chart-${idx}" class="chart-canvas donut-kpi-canvas"></div>
      </div>
      <div class="donut-kpi-right">
        ${listHtml || '<div class="empty-chart">Chưa có dữ liệu</div>'}
      </div>
    </div>
  `;
}

function buildChartHeight(chart, layout) {
  const type = String(chart.type || 'bar').toLowerCase();
  const labelsCount = Array.isArray(chart.labels) ? chart.labels.length : (Array.isArray(chart.items) ? chart.items.length : 0);

  if (type === 'horizontal_bar') {
    return Math.max(300, Math.min(780, labelsCount * 54 + 92));
  }
  if (type === 'waterfall') {
    return layout === 'landscape' ? 390 : 410;
  }
  if (type === 'pie' || type === 'donut') {
    return layout === 'landscape' ? 370 : 400;
  }
  if (type === 'gauge') {
    return 300;
  }
  return layout === 'landscape' ? 380 : 410;
}

function renderChartsHtml(charts, layout) {
  if (!Array.isArray(charts) || charts.length === 0) return '';

  const validCharts = charts.slice(0, 4);
  const cols = layout === 'landscape' && validCharts.length >= 2 ? 2 : 1;

  const cards = validCharts.map((chart, idx) => {
    const type = String(chart.type || 'bar').toLowerCase();
    const title = escapeHtml(chart.title || `Biểu đồ ${idx + 1}`);
    const subtitleParts = [];
    if (chart.subtitle) subtitleParts.push(chart.subtitle);
    if (chart.unit) {
      const hasAxis = !['donut_kpi', 'donut', 'pie', 'gauge', 'bullet', 'progress_bar'].includes(type);
      subtitleParts.push(isVndUnit(chart.unit) && hasAxis ? 'Đơn vị: VNĐ (rút gọn trên trục)' : `Đơn vị: ${chart.unit}`);
    }
    const subtitleHtml = subtitleParts.length > 0
      ? `<div class="card-subtitle">${escapeHtml(subtitleParts.join(' • '))}</div>`
      : '';

    const typeBadgeMap = {
      waterfall: 'Cầu nối lợi nhuận',
      bullet: 'So sánh mục tiêu',
      progress_bar: 'So sánh mục tiêu',
      donut_kpi: 'Cơ cấu tỷ trọng',
      combo: 'Xu hướng kết hợp',
    };
    const typeBadge = typeBadgeMap[type]
      ? `<span class="chart-type-badge">${typeBadgeMap[type]}</span>`
      : '';

    let bodyHtml = '';
    if (type === 'bullet' || type === 'progress_bar') {
      bodyHtml = renderBulletHtml(chart);
    } else if (type === 'donut_kpi') {
      bodyHtml = renderDonutKpiHtml(chart, idx);
    } else {
      const height = buildChartHeight(chart, layout);
      bodyHtml = `<div id="chart-${idx}" class="chart-canvas" style="height:${height}px;"></div>`;
    }

    return `
      <div class="card chart-card">
        <div class="card-header card-header--row">
          <div class="card-header-main">
            <div class="card-title">${title}</div>
            ${subtitleHtml}
          </div>
          ${typeBadge}
        </div>
        ${bodyHtml}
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
  if (/^[+\-▲▼]?\s*[\d.,]+(\s*(%|đ%|tỷ|tr|triệu|đ|vnđ|k|m|b|sp|đơn|người|ngày))?$/i.test(str)) {
    return 'right';
  }
  if (headerText && /doanh thu|chi phí|lợi nhuận|giá trị|tổng|số lượng|tỷ lệ|%|chênh lệch|tăng trưởng|kế hoạch|thực hiện|tiến độ|dự toán|thực chi|đã tt|còn nợ/i.test(headerText)) {
    return 'right';
  }
  return 'left';
}

function detectVarianceTone(cell, headerText) {
  if (cell && typeof cell === 'object' && cell.tone) {
    return normalizeTone(cell.tone, 'neutral');
  }
  const str = String(cell && typeof cell === 'object' ? (cell.text ?? cell.value ?? '') : (cell ?? '')).trim();
  const isVarianceHeader = Boolean(
    headerText && /chênh|tăng|giảm|biến động|so với|yoy|mom|delta|var|^%$/i.test(headerText)
  );
  const hasExplicitSign = /^[+▲]/.test(str) || /^[-▼]/.test(str);

  if (!isVarianceHeader && !hasExplicitSign) {
    return null;
  }
  if (/^[+▲]/.test(str)) return 'positive';
  if (/^[-▼]/.test(str)) return 'negative';
  return null;
}

function detectStatusPillTone(text, headerText) {
  const isStatusCol = Boolean(headerText && /trạng thái|status|loại|đánh giá|xếp loại/i.test(headerText));
  if (!isStatusCol) return null;
  const low = String(text || '').trim().toLowerCase();
  if (!low || low === '—' || low === '-') return null;

  if (/hoàn thành|đạt kpi|^đạt$|tốt|thu hồi tốt|ổn định|an toàn|phải thu/.test(low)) return 'positive';
  if (/đang thi công|đang thực hiện|đang chạy|kế hoạch/.test(low)) return 'info';
  if (/cảnh báo|chờ thực hiện|trả ncc|trả ntp|theo dõi/.test(low)) return 'warning';
  if (/quá hạn|không đạt|vượt|trễ|rủi ro|đã hủy|lỗ|âm/.test(low)) return 'negative';
  return 'neutral';
}

function detectProgressCell(text, headerText) {
  const isProgressCol = Boolean(headerText && /tiến độ|% đạt|% đã tt|% sd|hoàn thành/i.test(headerText));
  if (!isProgressCol) return null;
  const m = String(text || '').trim().match(/^(\d+(?:[.,]\d+)?)\s*%$/);
  if (!m) return null;
  const pct = Number(m[1].replace(',', '.'));
  return Number.isFinite(pct) ? pct : null;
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

function renderTableCellInner(cell, text, headerText, isSummary = false) {
  const statusTone = !isSummary ? detectStatusPillTone(text, headerText) : null;
  if (statusTone) {
    return `<span class="status-pill status-pill--${statusTone} status-pill--sm"><span class="status-dot"></span>${escapeHtml(text)}</span>`;
  }

  const progPct = !isSummary ? detectProgressCell(text, headerText) : null;
  if (progPct !== null) {
    const clamped = Math.min(100, Math.max(0, progPct));
    const isUsage = /% sd/i.test(headerText);
    const tone = isUsage
      ? (progPct > 100 ? 'negative' : (progPct >= 85 ? 'warning' : 'positive'))
      : (progPct >= 80 ? 'positive' : (progPct >= 40 ? 'info' : 'warning'));
    return `
      <span class="table-prog">
        <span class="table-prog-bar"><span class="table-prog-fill table-prog-fill--${tone}" style="width:${clamped}%;"></span></span>
        <span class="table-prog-val">${escapeHtml(text)}</span>
      </span>
    `;
  }

  const varTone = detectVarianceTone(cell, headerText);
  if (varTone && (varTone === 'positive' || varTone === 'negative')) {
    return `<span class="var-pill var-pill--${varTone}">${escapeHtml(text)}</span>`;
  }

  return escapeHtml(text);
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
      const inner = renderTableCellInner(cell, text, String(h), false);
      return `<td class="align-${align}">${inner}</td>`;
    }).join('');
    return `<tr>${cells}</tr>`;
  }).join('\n');

  let summaryHtml = '';
  if (summaryRow) {
    const sCells = headers.map((h, i) => {
      const cell = summaryRow[i];
      const text = extractCellText(cell);
      const align = detectCellAlignment(text, String(h), alignments[i]);
      const inner = renderTableCellInner(cell, text, String(h), true);
      return `<td class="align-${align}">${inner}</td>`;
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
  return charts.slice(0, 4).map((chart, idx) => {
    const type = String(chart.type || 'bar').toLowerCase();
    const base = {
      idx,
      type,
      title: String(chart.title || ''),
      labels: Array.isArray(chart.labels) ? chart.labels.map((l) => String(l)) : [],
      series: normalizeChartSeries(chart),
      unit: chart.unit ? String(chart.unit) : '',
      secondary_unit: chart.secondary_unit ? String(chart.secondary_unit) : '',
      target: typeof chart.target === 'number' ? chart.target : null,
      max: typeof chart.max === 'number' ? chart.max : null,
      exact_labels: Boolean(chart.exact_labels),
      benchmark: chart.benchmark && typeof chart.benchmark === 'object'
        ? {
            value: Number(chart.benchmark.value),
            label: String(chart.benchmark.label || 'Mục tiêu'),
          }
        : null,
    };

    if (type === 'waterfall') {
      base.waterfallItems = normalizeWaterfallItems(chart);
    } else if (type === 'donut_kpi') {
      const normalized = normalizeDonutKpiData(chart);
      base.donutItems = normalized.items;
      base.donutTotal = normalized.total;
      base.center_label = String(chart.center_label || 'Tổng cộng');
      let centerValStr = chart.center_value ? String(chart.center_value).trim() : '';
      if (centerValStr !== '') {
        const parsedCenter = parseViVndString(centerValStr);
        if (parsedCenter !== null && Math.abs(parsedCenter) >= 1_000_000) {
          centerValStr = fmtCompactVi(parsedCenter, 'VNĐ', { forceCompact: true });
        }
      }
      base.center_value = centerValStr;
    }

    return base;
  });
}

export function buildDashboardHtml(spec) {
  const layout = spec.layout === 'landscape' ? 'landscape' : 'mobile_portrait';
  const width = layout === 'landscape' ? 1440 : 1080;
  const themeKey = spec.theme === 'executive_dark' ? 'executive_dark' : 'executive_light';
  const theme = THEMES[themeKey];

  const title = escapeHtml(spec.title || 'Báo cáo quản trị BI');
  const subtitle = spec.subtitle ? `<div class="header-subtitle">${escapeHtml(spec.subtitle)}</div>` : '';
  const periodBadge = spec.period_label
    ? `<div class="period-badge">${escapeHtml(spec.period_label)}</div>`
    : '';
  const scopeBadge = spec.scope_badge
    ? `<div class="scope-badge">${escapeHtml(spec.scope_badge)}</div>`
    : '';

  const badgesHtml = (periodBadge || scopeBadge)
    ? `<div class="header-badges">${scopeBadge}${periodBadge}</div>`
    : '';

  const calloutHtml = renderCalloutHtml(spec.callout);
  const kpisHtml = renderKpisHtml(spec.kpis, layout);
  const chartsHtml = renderChartsHtml(spec.charts, layout);
  const tableHtml = renderTableHtml(spec.table);

  const footerNote = escapeHtml(spec.footer_note || 'An Nhà ERP • Executive BI Dashboard');
  const timestamp = escapeHtml(`Cập nhật: ${formatTimestampVi()}`);

  const fontFaceCss = buildEmbeddedFontFaceCss();
  const chartConfigsJson = JSON.stringify(prepareChartConfigs(spec.charts))
    .replace(/</g, '\\u003c')
    .replace(/>/g, '\\u003e');
  const themeJson = JSON.stringify(theme)
    .replace(/</g, '\\u003c')
    .replace(/>/g, '\\u003e');

  return `<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=${width}, initial-scale=1.0" />
  <title>${title}</title>
  <style>
    ${fontFaceCss}

    :root {
      --canvas-bg: ${theme.canvasBg};
      --card-bg: ${theme.cardBg};
      --card-highlight-bg: ${theme.cardHighlightBg};
      --card-highlight-border: ${theme.cardHighlightBorder};
      --surface-subtle: ${theme.surfaceSubtle};
      --surface-track: ${theme.surfaceTrack};
      --text-primary: ${theme.textPrimary};
      --text-secondary: ${theme.textSecondary};
      --text-tertiary: ${theme.textTertiary};
      --text-muted: ${theme.textMuted};
      --border-hairline: ${theme.borderHairline};
      --border-strong: ${theme.borderStrong};
      --card-shadow: ${theme.cardShadow};
      --table-row-even: ${theme.tableRowEven};
      --table-summary-bg: ${theme.tableSummaryBg};
      --table-summary-border: ${theme.tableSummaryBorder};
      --accent-blue: ${theme.accentBlue};
      --positive: ${theme.positive};
      --positive-bg: ${theme.positiveBg};
      --positive-border: ${theme.positiveBorder};
      --warning: ${theme.warning};
      --warning-bg: ${theme.warningBg};
      --warning-border: ${theme.warningBorder};
      --negative: ${theme.negative};
      --negative-bg: ${theme.negativeBg};
      --negative-border: ${theme.negativeBorder};
      --info: ${theme.info};
      --info-bg: ${theme.infoBg};
      --info-border: ${theme.infoBorder};
      --neutral: ${theme.neutral};
      --neutral-bg: ${theme.neutralBg};
      --neutral-border: ${theme.neutralBorder};
    }

    * {
      box-sizing: border-box;
      margin: 0;
      padding: 0;
    }

    html, body {
      width: ${width}px;
      background: var(--canvas-bg);
      color: var(--text-primary);
      font-family: 'Be Vietnam Pro', -apple-system, BlinkMacSystemFont, 'Segoe UI', 'Helvetica Neue', Arial, sans-serif;
      -webkit-font-smoothing: antialiased;
      -moz-osx-font-smoothing: grayscale;
      font-feature-settings: "cv02", "cv03", "cv04", "cv11";
    }

    .dashboard-root {
      width: ${width}px;
      background: var(--canvas-bg);
      padding-bottom: 24px;
    }

    /* Executive Architectural Navy Header */
    .bi-header {
      position: relative;
      background: ${theme.headerBg};
      color: #FFFFFF;
      padding: 26px 32px 24px 32px;
      display: flex;
      align-items: flex-start;
      justify-content: space-between;
      gap: 20px;
      border-bottom: 3px solid ${theme.headerBorder};
      overflow: hidden;
    }

    .bi-header::before {
      content: '';
      position: absolute;
      inset: 0;
      background-image: radial-gradient(rgba(148, 163, 184, 0.14) 1px, transparent 1px);
      background-size: 20px 20px;
      pointer-events: none;
    }

    .header-left {
      position: relative;
      z-index: 1;
      min-width: 0;
      flex: 1;
    }

    .header-eyebrow-row {
      display: flex;
      align-items: center;
      gap: 8px;
      margin-bottom: 8px;
    }

    .brand-mark {
      width: 8px;
      height: 8px;
      border-radius: 2px;
      background: #3B82F6;
      box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.25);
    }

    .header-eyebrow {
      font-size: 11px;
      font-weight: 700;
      letter-spacing: 0.1em;
      text-transform: uppercase;
      color: #93C5FD;
    }

    .header-title {
      font-size: ${layout === 'landscape' ? '28px' : '26px'};
      font-weight: 800;
      line-height: 1.24;
      color: #FFFFFF;
      letter-spacing: -0.02em;
      text-wrap: balance;
    }

    .header-subtitle {
      margin-top: 6px;
      font-size: 14px;
      font-weight: 400;
      color: #CBD5E1;
      line-height: 1.45;
    }

    .header-badges {
      position: relative;
      z-index: 1;
      flex-shrink: 0;
      display: flex;
      flex-direction: column;
      align-items: flex-end;
      gap: 8px;
      padding-top: 2px;
    }

    .period-badge {
      background: rgba(37, 99, 235, 0.24);
      border: 1px solid rgba(147, 197, 253, 0.36);
      color: #EFF6FF;
      font-size: 13px;
      font-weight: 600;
      padding: 7px 14px;
      border-radius: 999px;
      white-space: nowrap;
      font-variant-numeric: tabular-nums;
    }

    .scope-badge {
      background: rgba(255, 255, 255, 0.1);
      border: 1px solid rgba(255, 255, 255, 0.18);
      color: #E2E8F0;
      font-size: 12px;
      font-weight: 600;
      padding: 4px 11px;
      border-radius: 6px;
      white-space: nowrap;
      letter-spacing: 0.02em;
    }

    /* Main Content Container */
    .bi-content {
      padding: 20px 28px 0 28px;
      display: flex;
      flex-direction: column;
      gap: 18px;
    }

    /* Executive Callout Strip */
    .callout-strip {
      display: flex;
      align-items: flex-start;
      gap: 12px;
      padding: 13px 16px;
      border-radius: 10px;
      border: 1px solid var(--info-border);
      border-left-width: 4px;
      background: var(--info-bg);
      color: var(--info);
    }

    .callout-strip--positive {
      background: var(--positive-bg);
      border-color: var(--positive-border);
      border-left-color: var(--positive);
      color: var(--positive);
    }

    .callout-strip--warning {
      background: var(--warning-bg);
      border-color: var(--warning-border);
      border-left-color: var(--warning);
      color: var(--warning);
    }

    .callout-strip--negative {
      background: var(--negative-bg);
      border-color: var(--negative-border);
      border-left-color: var(--negative);
      color: var(--negative);
    }

    .callout-icon {
      flex-shrink: 0;
      margin-top: 2px;
      display: flex;
    }

    .callout-body {
      font-size: 13.5px;
      line-height: 1.48;
      color: var(--text-primary);
    }

    .callout-title {
      font-weight: 700;
      color: inherit;
    }

    .callout-sep {
      margin: 0 7px;
      color: var(--text-muted);
    }

    .callout-text {
      font-weight: 500;
      color: var(--text-secondary);
    }

    /* Status & Variance Pills */
    .status-pill {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      font-size: 11.5px;
      font-weight: 600;
      padding: 3px 9px;
      border-radius: 999px;
      white-space: nowrap;
      border: 1px solid transparent;
      line-height: 1.25;
    }

    .status-pill--sm {
      font-size: 11.5px;
      padding: 3px 9px;
    }

    .status-pill--xs {
      font-size: 10.5px;
      padding: 2px 7px;
    }

    .status-dot {
      width: 6px;
      height: 6px;
      border-radius: 50%;
      background: currentColor;
      flex-shrink: 0;
    }

    .status-pill--positive { background: var(--positive-bg); color: var(--positive); border-color: var(--positive-border); }
    .status-pill--warning  { background: var(--warning-bg);  color: var(--warning);  border-color: var(--warning-border); }
    .status-pill--negative { background: var(--negative-bg); color: var(--negative); border-color: var(--negative-border); }
    .status-pill--info     { background: var(--info-bg);     color: var(--info);     border-color: var(--info-border); }
    .status-pill--neutral  { background: var(--neutral-bg);  color: var(--neutral);  border-color: var(--neutral-border); }

    /* KPI Hero Strip */
    .kpi-grid {
      display: grid;
      gap: 14px;
    }

    .kpi-card {
      position: relative;
      background: var(--card-bg);
      border-radius: 12px;
      padding: 16px 18px;
      box-shadow: var(--card-shadow);
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      gap: 8px;
      overflow: hidden;
    }

    .kpi-card--highlight {
      background: var(--card-highlight-bg);
      box-shadow: 0 0 0 1.5px var(--card-highlight-border), 0 6px 18px -6px rgba(29, 78, 216, 0.16);
    }

    .kpi-card--highlight::before {
      content: '';
      position: absolute;
      top: 0;
      left: 0;
      right: 0;
      height: 3px;
      background: var(--accent-blue);
    }

    .kpi-top {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 8px;
    }

    .kpi-label {
      font-size: 11.5px;
      font-weight: 700;
      letter-spacing: 0.04em;
      text-transform: uppercase;
      color: var(--text-tertiary);
      line-height: 1.3;
    }

    .kpi-value-wrap {
      display: flex;
      flex-direction: column;
      gap: 3px;
    }

    .kpi-value {
      font-size: ${layout === 'landscape' ? '28px' : '30px'};
      font-weight: 800;
      color: var(--text-primary);
      line-height: 1.14;
      font-variant-numeric: tabular-nums;
      letter-spacing: -0.025em;
      white-space: nowrap;
    }

    .kpi-value--lg {
      font-size: ${layout === 'landscape' ? '23px' : '25px'};
    }

    .kpi-value--xl {
      font-size: ${layout === 'landscape' ? '19px' : '21px'};
    }

    .kpi-subrow {
      display: flex;
      align-items: center;
      flex-wrap: wrap;
      gap: 5px;
      font-size: 12px;
      line-height: 1.35;
      color: var(--text-tertiary);
      font-variant-numeric: tabular-nums;
    }

    .kpi-subvalue {
      font-weight: 600;
      color: var(--text-secondary);
    }

    .kpi-subdot {
      color: var(--text-muted);
    }

    .kpi-meta {
      font-weight: 500;
      color: var(--text-tertiary);
    }

    .kpi-progress {
      display: flex;
      align-items: center;
      gap: 10px;
      margin-top: 2px;
    }

    .kpi-progress-track {
      flex: 1;
      height: 6px;
      border-radius: 999px;
      background: var(--surface-track);
      overflow: hidden;
    }

    .kpi-progress-fill {
      height: 100%;
      border-radius: 999px;
    }

    .kpi-progress-fill--positive { background: var(--positive); }
    .kpi-progress-fill--info     { background: var(--accent-blue); }
    .kpi-progress-fill--warning  { background: #D97706; }
    .kpi-progress-fill--negative { background: var(--negative); }

    .kpi-progress-label {
      font-size: 11.5px;
      font-weight: 600;
      color: var(--text-tertiary);
      white-space: nowrap;
      font-variant-numeric: tabular-nums;
    }

    .kpi-delta {
      display: inline-flex;
      align-items: center;
      align-self: flex-start;
      font-size: 12px;
      font-weight: 700;
      padding: 3px 9px;
      border-radius: 6px;
      font-variant-numeric: tabular-nums;
      line-height: 1.3;
      border: 1px solid transparent;
    }

    .kpi-delta--positive { background: var(--positive-bg); color: var(--positive); border-color: var(--positive-border); }
    .kpi-delta--warning  { background: var(--warning-bg);  color: var(--warning);  border-color: var(--warning-border); }
    .kpi-delta--negative { background: var(--negative-bg); color: var(--negative); border-color: var(--negative-border); }
    .kpi-delta--info     { background: var(--info-bg);     color: var(--info);     border-color: var(--info-border); }
    .kpi-delta--neutral  { background: var(--neutral-bg);  color: var(--neutral);  border-color: var(--neutral-border); }

    /* Cards (Charts & Tables) */
    .card {
      background: var(--card-bg);
      border-radius: 12px;
      box-shadow: var(--card-shadow);
      overflow: hidden;
    }

    .card-header {
      padding: 16px 20px 12px 20px;
      border-bottom: 1px solid var(--border-hairline);
    }

    .card-header--row {
      display: flex;
      align-items: flex-start;
      justify-content: space-between;
      gap: 14px;
    }

    .card-header-main {
      min-width: 0;
      flex: 1;
    }

    .card-title {
      font-size: 16px;
      font-weight: 700;
      color: var(--text-primary);
      line-height: 1.35;
      letter-spacing: -0.01em;
    }

    .card-subtitle {
      margin-top: 3px;
      font-size: 12.5px;
      font-weight: 500;
      color: var(--text-tertiary);
    }

    .chart-type-badge {
      flex-shrink: 0;
      font-size: 11px;
      font-weight: 600;
      color: var(--text-tertiary);
      background: var(--surface-subtle);
      border: 1px solid var(--border-hairline);
      padding: 4px 10px;
      border-radius: 999px;
      white-space: nowrap;
    }

    /* Charts Grid */
    .charts-grid {
      display: grid;
      gap: 18px;
    }

    .chart-canvas {
      width: 100%;
      padding: 6px 12px 10px 12px;
    }

    .empty-chart {
      padding: 36px 20px;
      text-align: center;
      font-size: 13.5px;
      color: var(--text-tertiary);
    }

    /* Bullet Chart Component */
    .bullet-wrap {
      padding: 14px 20px 18px 20px;
      display: flex;
      flex-direction: column;
      gap: 14px;
    }

    .bullet-legend {
      display: flex;
      align-items: center;
      flex-wrap: wrap;
      gap: 16px;
      font-size: 12px;
      font-weight: 500;
      color: var(--text-tertiary);
    }

    .bullet-legend-item {
      display: inline-flex;
      align-items: center;
      gap: 6px;
    }

    .bullet-swatch {
      display: inline-block;
      border-radius: 2px;
    }

    .bullet-swatch--actual {
      width: 14px;
      height: 8px;
      background: var(--accent-blue);
    }

    .bullet-swatch--target {
      width: 3px;
      height: 13px;
      background: var(--text-primary);
    }

    .bullet-swatch--band-good {
      width: 14px;
      height: 8px;
      background: ${theme.isDark ? 'rgba(52, 211, 153, 0.22)' : '#DCFCE7'};
      border: 1px solid ${theme.isDark ? 'rgba(52, 211, 153, 0.35)' : '#BBF7D0'};
    }

    .bullet-list {
      display: flex;
      flex-direction: column;
      gap: 13px;
    }

    .bullet-row {
      display: grid;
      grid-template-columns: minmax(210px, 34%) 1fr 140px;
      align-items: center;
      gap: 16px;
    }

    .bullet-label-col {
      min-width: 0;
    }

    .bullet-name {
      font-size: 13px;
      font-weight: 600;
      color: var(--text-primary);
      line-height: 1.35;
      word-break: break-word;
    }

    .bullet-sub {
      display: block;
      margin-top: 2px;
      font-size: 11.5px;
      color: var(--text-tertiary);
    }

    .bullet-track-col {
      position: relative;
      padding: 4px 0;
    }

    .bullet-track {
      position: relative;
      height: 22px;
      border-radius: 5px;
      background: var(--surface-track);
      overflow: visible;
    }

    .bullet-band {
      position: absolute;
      top: 0;
      bottom: 0;
    }

    .bullet-band--low {
      left: 0;
      border-radius: 5px 0 0 5px;
      background: ${theme.isDark ? 'rgba(248, 113, 113, 0.14)' : '#FEF2F2'};
    }

    .bullet-band--mid {
      background: ${theme.isDark ? 'rgba(251, 191, 36, 0.14)' : '#FFFBEB'};
    }

    .bullet-band--high {
      border-radius: 0 5px 5px 0;
      background: ${theme.isDark ? 'rgba(52, 211, 153, 0.14)' : '#ECFDF5'};
    }

    .bullet-bar {
      position: absolute;
      left: 0;
      top: 5px;
      height: 12px;
      border-radius: 0 4px 4px 0;
      z-index: 2;
    }

    .bullet-bar--positive { background: var(--positive); }
    .bullet-bar--info     { background: var(--accent-blue); }
    .bullet-bar--warning  { background: #D97706; }
    .bullet-bar--negative { background: var(--negative); }

    .bullet-target-marker {
      position: absolute;
      top: -4px;
      bottom: -4px;
      width: 3px;
      margin-left: -1.5px;
      border-radius: 2px;
      background: var(--text-primary);
      z-index: 3;
    }

    .bullet-val-col {
      display: flex;
      align-items: center;
      justify-content: flex-end;
      gap: 8px;
      white-space: nowrap;
    }

    .bullet-val {
      font-size: 13.5px;
      font-weight: 700;
      color: var(--text-primary);
      font-variant-numeric: tabular-nums;
    }

    /* Donut KPI Split Layout */
    .donut-kpi-grid {
      display: grid;
      grid-template-columns: 310px 1fr;
      align-items: center;
      gap: 20px;
      padding: 14px 20px 18px 14px;
    }

    .donut-kpi-left {
      display: flex;
      align-items: center;
      justify-content: center;
    }

    .donut-kpi-canvas {
      width: 300px;
      height: 270px;
      padding: 0;
    }

    .donut-kpi-right {
      display: flex;
      flex-direction: column;
      gap: 11px;
      min-width: 0;
    }

    .dk-item {
      display: flex;
      flex-direction: column;
      gap: 5px;
    }

    .dk-row-top {
      display: flex;
      align-items: baseline;
      justify-content: space-between;
      gap: 12px;
    }

    .dk-name-wrap {
      display: flex;
      align-items: center;
      gap: 8px;
      min-width: 0;
      flex: 1;
    }

    .dk-dot {
      width: 10px;
      height: 10px;
      border-radius: 3px;
      flex-shrink: 0;
    }

    .dk-name {
      font-size: 13px;
      font-weight: 600;
      color: var(--text-primary);
      line-height: 1.3;
      word-break: break-word;
    }

    .dk-nums {
      display: flex;
      align-items: baseline;
      gap: 8px;
      flex-shrink: 0;
      font-variant-numeric: tabular-nums;
    }

    .dk-val {
      font-size: 12.5px;
      font-weight: 600;
      color: var(--text-secondary);
      white-space: nowrap;
    }

    .dk-pct {
      font-size: 12.5px;
      font-weight: 700;
      color: var(--text-primary);
      min-width: 44px;
      text-align: right;
    }

    .dk-bar-track {
      height: 4px;
      border-radius: 999px;
      background: var(--surface-track);
      overflow: hidden;
    }

    .dk-bar-fill {
      height: 100%;
      border-radius: 999px;
    }

    /* Executive Comparison Table */
    .table-wrap {
      width: 100%;
      overflow: hidden;
    }

    .bi-table {
      width: 100%;
      border-collapse: collapse;
      font-size: 13.5px;
      font-variant-numeric: tabular-nums;
    }

    .bi-table thead th {
      background: var(--surface-subtle);
      color: var(--text-tertiary);
      font-weight: 700;
      font-size: 11.5px;
      letter-spacing: 0.03em;
      text-transform: uppercase;
      padding: 12px 16px;
      border-bottom: 1.5px solid var(--border-strong);
      white-space: nowrap;
    }

    .bi-table tbody td {
      padding: 11px 16px;
      color: var(--text-secondary);
      border-bottom: 1px solid var(--border-hairline);
      line-height: 1.4;
      vertical-align: middle;
    }

    .bi-table tbody td:first-child {
      font-weight: 600;
      color: var(--text-primary);
    }

    .bi-table tbody tr:nth-child(even) {
      background: var(--table-row-even);
    }

    .bi-table tbody tr:last-child td {
      border-bottom: none;
    }

    .bi-table tfoot tr.summary-row td {
      background: var(--table-summary-bg);
      color: var(--text-primary);
      font-weight: 800;
      padding: 13px 16px;
      border-top: 2px solid var(--table-summary-border);
    }

    .align-left   { text-align: left; white-space: normal; word-break: break-word; }
    .align-right  { text-align: right; white-space: nowrap; }
    .align-center { text-align: center; }

    .var-pill {
      display: inline-block;
      padding: 2px 8px;
      border-radius: 5px;
      font-weight: 700;
      font-size: 12.5px;
      white-space: nowrap;
    }

    .var-pill--positive { background: var(--positive-bg); color: var(--positive); }
    .var-pill--negative { background: var(--negative-bg); color: var(--negative); }

    .table-prog {
      display: inline-flex;
      align-items: center;
      justify-content: flex-end;
      gap: 8px;
    }

    .table-prog-bar {
      width: 44px;
      height: 5px;
      border-radius: 999px;
      background: var(--surface-track);
      overflow: hidden;
      display: inline-block;
    }

    .table-prog-fill {
      display: block;
      height: 100%;
      border-radius: 999px;
    }

    .table-prog-fill--positive { background: var(--positive); }
    .table-prog-fill--info     { background: var(--accent-blue); }
    .table-prog-fill--warning  { background: #D97706; }
    .table-prog-fill--negative { background: var(--negative); }

    .table-prog-val {
      font-weight: 600;
      color: var(--text-primary);
      min-width: 44px;
      text-align: right;
    }

    /* Footer */
    .bi-footer {
      margin-top: 18px;
      padding: 12px 28px 0 28px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      font-size: 12px;
      font-weight: 500;
      color: var(--text-tertiary);
      border-top: 1px solid var(--border-hairline);
    }
  </style>
</head>
<body>
  <div class="dashboard-root" id="dashboard-root">
    <header class="bi-header">
      <div class="header-left">
        <div class="header-eyebrow-row">
          <span class="brand-mark"></span>
          <div class="header-eyebrow">AN NHÀ ERP • EXECUTIVE BUSINESS INTELLIGENCE</div>
        </div>
        <h1 class="header-title">${title}</h1>
        ${subtitle}
      </div>
      ${badgesHtml}
    </header>

    <main class="bi-content">
      ${calloutHtml}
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
    window.__BI_THEME__ = ${themeJson};

    window.renderBiCharts = function renderBiCharts() {
      const charts = window.__BI_CHARTS__ || [];
      const THEME = window.__BI_THEME__ || {};
      const PALETTE = ${JSON.stringify(EXECUTIVE_PALETTE)};
      const FONT_FAMILY = "'Be Vietnam Pro', -apple-system, BlinkMacSystemFont, 'Segoe UI', 'Helvetica Neue', Arial, sans-serif";

      function trimZeros(str) {
        if (!str.includes(',')) return str;
        return str.replace(/0+$/, '').replace(/,$/, '');
      }

      function fmtExact(val) {
        const num = Number(val);
        if (!Number.isFinite(num)) return '0';
        if (Math.abs(num - Math.round(num)) < 0.001) {
          return new Intl.NumberFormat('vi-VN', { maximumFractionDigits: 0 }).format(Math.round(num));
        }
        return trimZeros(new Intl.NumberFormat('vi-VN', { minimumFractionDigits: 0, maximumFractionDigits: 2 }).format(num));
      }

      function isVnd(unit) {
        const c = String(unit || '').trim().toLowerCase();
        return /^(vnđ|vnd|đ|đồng)$/.test(c);
      }

      function fmtCompact(val, unit, opts) {
        const num = Number(val);
        if (!Number.isFinite(num)) return '0';
        const o = opts || {};
        if (o.exact) return fmtExact(num);
        const abs = Math.abs(num);
        const sign = num < 0 ? '-' : (o.withSign && num > 0 ? '+' : '');
        const vnd = isVnd(unit) || abs >= 1000000;

        if (vnd) {
          if (abs >= 1000000000) {
            const s = abs / 1000000000;
            const d = s >= 100 ? 0 : (s >= 10 ? 1 : 2);
            return sign + trimZeros(s.toFixed(d).replace('.', ',')) + ' tỷ';
          }
          if (abs >= 1000000) {
            const s = abs / 1000000;
            const d = s >= 100 ? 1 : (s >= 10 ? 1 : 2);
            return sign + trimZeros(s.toFixed(d).replace('.', ',')) + ' tr';
          }
          if (abs >= 10000 && isVnd(unit)) {
            const s = abs / 1000;
            return sign + trimZeros(s.toFixed(s >= 100 ? 0 : 1).replace('.', ',')) + ' k';
          }
        }
        if (unit === '%') {
          return sign + fmtExact(abs) + '%';
        }
        return sign + fmtExact(abs);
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

      function buildBenchmarkMarkLine(benchmark, unit, exact) {
        if (!benchmark || !Number.isFinite(benchmark.value)) return undefined;
        return {
          silent: true,
          symbol: ['none', 'none'],
          lineStyle: {
            color: THEME.negative || '#DC2626',
            width: 1.8,
            type: 'dashed',
          },
          label: {
            show: true,
            position: 'insideEndTop',
            formatter: benchmark.label + ': ' + fmtCompact(benchmark.value, unit, { exact }),
            color: THEME.negative || '#DC2626',
            backgroundColor: THEME.negativeBg || '#FEF2F2',
            borderColor: THEME.negativeBorder || '#FECACA',
            borderWidth: 1,
            borderRadius: 4,
            padding: [3, 7],
            fontSize: 11,
            fontWeight: 700,
            fontFamily: FONT_FAMILY,
          },
          data: [{ yAxis: benchmark.value }],
        };
      }

      function buildOption(cfg) {
        const type = cfg.type;
        const labels = cfg.labels || [];
        const seriesList = cfg.series || [];
        const unit = cfg.unit || '';
        const exact = Boolean(cfg.exact_labels);
        const baseTextStyle = {
          fontFamily: FONT_FAMILY,
          color: THEME.textSecondary || '#334155',
        };

        // 0. WATERFALL (McKinsey / CFO Profit & Variance Bridge via ECharts Custom Series)
        if (type === 'waterfall') {
          const rawItems = Array.isArray(cfg.waterfallItems) ? cfg.waterfallItems : [];
          let running = 0;
          const computed = rawItems.map((it, idx) => {
            const kind = it.kind;
            let startY = 0;
            let endY = 0;
            let displayDelta = it.value;

            if (kind === 'start') {
              startY = 0;
              endY = it.value;
              running = endY;
            } else if (kind === 'total') {
              startY = 0;
              endY = Number.isFinite(it.value) ? it.value : running;
              running = endY;
            } else if (kind === 'decrease') {
              const delta = it.value > 0 ? -it.value : it.value;
              displayDelta = delta;
              startY = running;
              endY = running + delta;
              running = endY;
            } else {
              const delta = it.value < 0 ? Math.abs(it.value) : it.value;
              displayDelta = delta;
              startY = running;
              endY = running + delta;
              running = endY;
            }

            let fill = it.color;
            if (!fill) {
              if (kind === 'start') fill = '#1E3A8A';
              else if (kind === 'total') fill = endY >= 0 ? '#059669' : '#DC2626';
              else if (kind === 'decrease') fill = '#DC2626';
              else fill = '#059669';
            }

            const labelText = kind === 'start'
              ? fmtCompact(endY, unit, { exact })
              : (kind === 'total'
                ? fmtCompact(endY, unit, { exact })
                : fmtCompact(displayDelta, unit, { exact, withSign: true }));

            return {
              idx,
              label: it.label,
              kind,
              startY,
              endY,
              displayDelta,
              fill,
              labelText,
            };
          });

          function niceCeil(val) {
            if (!Number.isFinite(val) || val <= 0) return 0;
            const exp = Math.floor(Math.log10(val));
            const mag = Math.pow(10, exp);
            const norm = val / mag;
            const step = norm <= 1.2 ? 0.2 : (norm <= 2.5 ? 0.5 : (norm <= 5 ? 1 : 2));
            return Math.ceil(norm / step) * step * mag;
          }

          let minY = 0;
          let maxY = 0;
          for (const c of computed) {
            minY = Math.min(minY, c.startY, c.endY);
            maxY = Math.max(maxY, c.startY, c.endY);
          }
          const span = Math.max(1, maxY - minY);
          const yMax = maxY > 0 ? niceCeil(maxY + span * 0.16) : 0;
          const yMin = minY < 0 ? -niceCeil(Math.abs(minY) + span * 0.16) : 0;
          const labelWrapLimit = computed.length <= 5 ? 20 : 15;

          return {
            animation: false,
            textStyle: baseTextStyle,
            legend: {
              top: 4,
              left: 12,
              itemWidth: 11,
              itemHeight: 11,
              itemGap: 18,
              textStyle: { fontSize: 12, fontWeight: 600, color: THEME.textTertiary || '#64748B' },
              data: [
                { name: 'Khởi đầu / Hợp đồng', icon: 'roundRect', itemStyle: { color: '#1E3A8A' } },
                { name: 'Giảm trừ / Chi phí / Nợ', icon: 'roundRect', itemStyle: { color: '#DC2626' } },
                { name: 'Tăng thêm / Lợi nhuận', icon: 'roundRect', itemStyle: { color: '#059669' } },
              ],
            },
            grid: {
              left: 16,
              right: 20,
              top: 48,
              bottom: 18,
              containLabel: true,
            },
            xAxis: {
              type: 'category',
              data: computed.map((c) => wrapLabel(c.label, labelWrapLimit)),
              axisLine: { lineStyle: { color: THEME.zeroLine || '#94A3B8', width: 1.2 } },
              axisTick: { show: false },
              axisLabel: {
                color: THEME.textPrimary || '#0F172A',
                fontSize: 12,
                fontWeight: 600,
                lineHeight: 16,
                interval: 0,
                margin: 12,
              },
            },
            yAxis: {
              type: 'value',
              min: yMin,
              max: yMax,
              splitLine: { lineStyle: { color: THEME.gridLine || '#E2E8F0', type: 'dashed' } },
              axisLabel: {
                color: THEME.textTertiary || '#64748B',
                fontSize: 11.5,
                fontWeight: 500,
                formatter: (v) => fmtCompact(v, unit, { exact }),
              },
            },
            series: [
              // Dummy legend-only series so ECharts displays legend items cleanly
              { name: 'Khởi đầu / Hợp đồng', type: 'bar', data: [], itemStyle: { color: '#1E3A8A' } },
              { name: 'Giảm trừ / Chi phí / Nợ', type: 'bar', data: [], itemStyle: { color: '#DC2626' } },
              { name: 'Tăng thêm / Lợi nhuận', type: 'bar', data: [], itemStyle: { color: '#059669' } },
              {
                type: 'custom',
                silent: true,
                renderItem: function (params, api) {
                  const i = params.dataIndex;
                  const item = computed[i];
                  if (!item) return null;

                  const bandW = api.size([1, 0])[0];
                  const barW = Math.min(76, Math.max(36, bandW * 0.54));
                  const pStart = api.coord([i, item.startY]);
                  const pEnd = api.coord([i, item.endY]);
                  const x = pStart[0] - barW / 2;
                  const yTop = Math.min(pStart[1], pEnd[1]);
                  const yBot = Math.max(pStart[1], pEnd[1]);
                  const h = Math.max(4, yBot - yTop);

                  const isNegBar = item.endY < item.startY;
                  const radius = item.kind === 'start' || item.kind === 'total'
                    ? (item.endY >= 0 ? [6, 6, 0, 0] : [0, 0, 6, 6])
                    : [4, 4, 4, 4];

                  const children = [
                    {
                      type: 'rect',
                      shape: { x, y: yTop, width: barW, height: h, r: radius },
                      style: {
                        fill: item.fill,
                        shadowBlur: item.kind === 'total' ? 10 : 0,
                        shadowColor: item.kind === 'total' ? 'rgba(5, 150, 105, 0.22)' : 'transparent',
                        shadowOffsetY: 3,
                      },
                    },
                  ];

                  // Dashed bridge connector to next bar
                  if (i < computed.length - 1) {
                    const nextCenter = api.coord([i + 1, item.endY]);
                    const nextX = nextCenter[0] - barW / 2;
                    children.push({
                      type: 'line',
                      shape: {
                        x1: x + barW + 2,
                        y1: pEnd[1],
                        x2: nextX - 2,
                        y2: pEnd[1],
                      },
                      style: {
                        stroke: THEME.zeroLine || '#94A3B8',
                        lineWidth: 1.2,
                        lineDash: [4, 3],
                      },
                    });
                  }

                  // Crisp bold data label
                  const labelAbove = item.kind === 'total' ? item.endY >= 0 : !isNegBar || yTop > 48;
                  const labelY = labelAbove ? (yTop - 10) : (yBot + 16);
                  const labelColor = item.kind === 'decrease'
                    ? (THEME.negative || '#DC2626')
                    : (item.kind === 'total' && item.endY >= 0
                      ? (THEME.positive || '#059669')
                      : (THEME.textPrimary || '#0F172A'));

                  children.push({
                    type: 'text',
                    style: {
                      text: item.labelText,
                      x: pStart[0],
                      y: labelY,
                      textAlign: 'center',
                      textVerticalAlign: 'bottom',
                      fill: labelColor,
                      font: '700 12.5px ' + FONT_FAMILY,
                    },
                  });

                  return { type: 'group', children };
                },
                data: computed.map((c) => [c.idx, c.endY]),
              },
            ],
          };
        }

        // 1. DONUT_KPI (Left clean thin-ring donut paired with HTML ranked legend)
        if (type === 'donut_kpi') {
          const items = (cfg.donutItems || []).map((it) => ({
            name: it.name,
            value: it.value,
            itemStyle: { color: it.color },
          }));
          const total = Number(cfg.donutTotal || 0);
          const centerVal = cfg.center_value || fmtCompact(total, unit, { exact });
          const valFontSize = centerVal.length > 12 ? 13.5 : (centerVal.length > 9 ? 16 : 21);

          return {
            animation: false,
            textStyle: baseTextStyle,
            graphic: [
              {
                type: 'text',
                left: 'center',
                top: '40%',
                style: {
                  text: cfg.center_label || 'Tổng cộng',
                  fill: THEME.textTertiary || '#64748B',
                  fontSize: 11.5,
                  fontWeight: 600,
                  fontFamily: FONT_FAMILY,
                  textAlign: 'center',
                },
              },
              {
                type: 'text',
                left: 'center',
                top: '49%',
                style: {
                  text: centerVal,
                  fill: THEME.textPrimary || '#0F172A',
                  fontSize: valFontSize,
                  fontWeight: 800,
                  fontFamily: FONT_FAMILY,
                  textAlign: 'center',
                },
              },
            ],
            series: [{
              type: 'pie',
              radius: ['60%', '84%'],
              center: ['50%', '50%'],
              padAngle: 2,
              itemStyle: {
                borderColor: THEME.donutStroke || '#FFFFFF',
                borderWidth: 2,
                borderRadius: 5,
              },
              label: { show: false },
              labelLine: { show: false },
              data: items.length > 0 ? items : [{ name: 'Trống', value: 1, itemStyle: { color: '#E2E8F0' } }],
            }],
          };
        }

        // 2. GAUGE
        if (type === 'gauge') {
          const firstSeries = seriesList[0] || { name: '', data: [0] };
          const val = Number(firstSeries.data[0] ?? 0);
          const maxVal = cfg.max || (val > 100 ? Math.ceil(val * 1.2) : 100);
          const ratio = maxVal > 0 ? val / maxVal : 0;
          const color = ratio >= 0.8 ? '#059669' : (ratio >= 0.5 ? '#1D4ED8' : '#D97706');
          const unitSuffix = unit || '%';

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
              radius: '90%',
              progress: {
                show: true,
                width: 22,
                roundCap: true,
                itemStyle: { color },
              },
              pointer: { show: false },
              axisLine: {
                roundCap: true,
                lineStyle: { width: 22, color: [[1, THEME.surfaceTrack || '#E8EDF3']] },
              },
              axisTick: { show: false },
              splitLine: { show: false },
              axisLabel: {
                distance: 30,
                color: THEME.textTertiary || '#64748B',
                fontSize: 11.5,
                formatter: (v) => (v === 0 || v === maxVal ? fmtCompact(v, unitSuffix, { exact }) : ''),
              },
              title: {
                show: true,
                offsetCenter: [0, '24%'],
                fontSize: 14,
                fontWeight: 600,
                color: THEME.textTertiary || '#64748B',
              },
              detail: {
                valueAnimation: false,
                offsetCenter: [0, '-8%'],
                fontSize: 38,
                fontWeight: 800,
                color: THEME.textPrimary || '#0F172A',
                formatter: (v) => fmtCompact(v, unitSuffix, { exact }),
              },
              data: [{ value: val, name: firstSeries.name || labels[0] || 'Hoàn thành' }],
            }],
          };
        }

        // 3. PIE / DONUT (legacy compatibility, polished styling)
        if (type === 'pie' || type === 'donut') {
          const firstSeries = seriesList[0] || { name: 'Tỷ trọng', data: [] };
          const items = labels.map((lbl, i) => ({
            name: lbl,
            value: Math.max(0, Number(firstSeries.data[i] ?? 0)),
            itemStyle: { color: PALETTE[i % PALETTE.length] },
          }));
          const total = items.reduce((acc, it) => acc + it.value, 0);
          const isDonut = type === 'donut';
          const totalText = fmtCompact(total, unit, { exact });

          return {
            animation: false,
            textStyle: baseTextStyle,
            legend: {
              bottom: 4,
              left: 'center',
              itemWidth: 11,
              itemHeight: 11,
              itemGap: 14,
              textStyle: { fontSize: 12, fontWeight: 500, color: THEME.textSecondary || '#334155' },
            },
            graphic: isDonut ? [
              {
                type: 'text',
                left: 'center',
                top: '36%',
                style: {
                  text: 'Tổng cộng',
                  fill: THEME.textTertiary || '#64748B',
                  fontSize: 12,
                  fontWeight: 600,
                  fontFamily: FONT_FAMILY,
                  textAlign: 'center',
                },
              },
              {
                type: 'text',
                left: 'center',
                top: '43%',
                style: {
                  text: totalText,
                  fill: THEME.textPrimary || '#0F172A',
                  fontSize: totalText.length > 10 ? 16 : 20,
                  fontWeight: 800,
                  fontFamily: FONT_FAMILY,
                  textAlign: 'center',
                },
              },
            ] : [],
            series: [{
              name: firstSeries.name || 'Tỷ trọng',
              type: 'pie',
              radius: isDonut ? ['48%', '70%'] : '64%',
              center: ['50%', '42%'],
              padAngle: isDonut ? 1.5 : 0,
              avoidLabelOverlap: true,
              itemStyle: {
                borderColor: THEME.donutStroke || '#FFFFFF',
                borderWidth: 2,
                borderRadius: isDonut ? 5 : 4,
              },
              label: {
                show: true,
                fontSize: 11.5,
                fontWeight: 600,
                lineHeight: 15,
                color: THEME.textPrimary || '#1E293B',
                formatter: (p) => wrapLabel(p.name, 24) + '\\n' + p.percent.toFixed(1).replace('.', ',') + '%',
              },
              labelLine: {
                length: 12,
                length2: 10,
                lineStyle: { color: THEME.zeroLine || '#94A3B8' },
              },
              data: items,
            }],
          };
        }

        // 4. HORIZONTAL BAR
        if (type === 'horizontal_bar') {
          const showLegend = seriesList.length > 1;
          const eSeries = seriesList.map((s, sIdx) => ({
            name: s.name,
            type: 'bar',
            stack: s.stack,
            barMaxWidth: seriesList.length > 1 ? 18 : 26,
            barGap: '18%',
            data: s.data.map((v) => ({
              value: v,
              itemStyle: {
                color: v < 0 && seriesList.length === 1 ? '#DC2626' : (s.color || PALETTE[sIdx % PALETTE.length]),
                borderRadius: v >= 0 ? [0, 5, 5, 0] : [5, 0, 0, 5],
              },
            })),
            label: {
              show: true,
              position: 'right',
              distance: 8,
              fontSize: 11.5,
              fontWeight: 700,
              color: THEME.textPrimary || '#0F172A',
              formatter: (p) => fmtCompact(p.value, unit, { exact }),
            },
          }));

          return {
            animation: false,
            textStyle: baseTextStyle,
            legend: showLegend ? {
              top: 4,
              left: 12,
              itemWidth: 11,
              itemHeight: 11,
              itemGap: 18,
              textStyle: { fontSize: 12.5, fontWeight: 600, color: THEME.textSecondary || '#334155' },
            } : undefined,
            grid: {
              left: 14,
              right: 84,
              top: showLegend ? 42 : 14,
              bottom: 16,
              containLabel: true,
            },
            xAxis: {
              type: 'value',
              splitLine: { lineStyle: { color: THEME.gridLine || '#E2E8F0', type: 'dashed' } },
              axisLabel: {
                color: THEME.textTertiary || '#64748B',
                fontSize: 11,
                formatter: (v) => fmtCompact(v, unit, { exact }),
              },
            },
            yAxis: {
              type: 'category',
              inverse: true,
              data: labels.map((l) => wrapLabel(l, 30)),
              axisLine: { lineStyle: { color: THEME.zeroLine || '#CBD5E1' } },
              axisTick: { show: false },
              axisLabel: {
                color: THEME.textPrimary || '#0F172A',
                fontSize: 12,
                fontWeight: 600,
                lineHeight: 16,
              },
            },
            series: eSeries,
          };
        }

        // 5. CARTESIAN CHARTS: bar, grouped_bar, stacked_bar, line, combo
        const showLegend = seriesList.length > 1 || type === 'combo';
        const maxLabelLen = labels.reduce((m, l) => Math.max(m, String(l).length), 0);
        const needsRotate = labels.length > 7 || (labels.length > 5 && maxLabelLen > 11);
        const totalBars = labels.length * seriesList.length;

        const hasSecondaryAxis = Boolean(cfg.secondary_unit) || seriesList.some((s) => s.yAxisIndex === 1);
        const yAxes = [
          {
            type: 'value',
            splitLine: { lineStyle: { color: THEME.gridLine || '#E2E8F0', type: 'dashed' } },
            axisLabel: {
              color: THEME.textTertiary || '#64748B',
              fontSize: 11.5,
              fontWeight: 500,
              formatter: (v) => fmtCompact(v, unit, { exact }),
            },
          },
        ];

        if (hasSecondaryAxis) {
          yAxes.push({
            type: 'value',
            name: cfg.secondary_unit || '%',
            nameTextStyle: { color: THEME.textTertiary || '#64748B', fontSize: 11.5, padding: [0, 0, 4, 0] },
            splitLine: { show: false },
            axisLabel: {
              color: THEME.textTertiary || '#64748B',
              fontSize: 11.5,
              formatter: (v) => fmtCompact(v, cfg.secondary_unit || '%', { exact }),
            },
          });
        }

        const benchmarkMarkLine = buildBenchmarkMarkLine(cfg.benchmark, unit, exact);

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
              itemStyle: { color, borderColor: THEME.cardBg || '#FFFFFF', borderWidth: 2 },
              lineStyle: { width: 3, color },
              areaStyle: seriesList.length === 1 ? {
                color: new echarts.graphic.LinearGradient(0, 0, 0, 1, [
                  { offset: 0, color: color + '2E' },
                  { offset: 1, color: color + '03' },
                ]),
              } : undefined,
              label: {
                show: totalBars <= 24,
                position: 'top',
                distance: 7,
                fontSize: 11,
                fontWeight: 700,
                color: THEME.textPrimary || '#0F172A',
                formatter: (p) => fmtCompact(p.value, yAxisIndex === 1 ? (cfg.secondary_unit || '%') : unit, { exact }),
              },
              labelLayout: { hideOverlap: true },
              markLine: sIdx === 0 ? benchmarkMarkLine : undefined,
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
            barMaxWidth: seriesList.length > 2 ? 26 : 44,
            barGap: '18%',
            itemStyle: {
              color,
              borderRadius: isStacked ? (isTopStack ? [5, 5, 0, 0] : [0, 0, 0, 0]) : [6, 6, 0, 0],
            },
            label: {
              show: isStacked ? (totalBars <= 20) : (totalBars <= 22),
              position: isStacked ? 'inside' : 'top',
              distance: 6,
              fontSize: seriesList.length > 2 ? 10.5 : 11.5,
              fontWeight: 700,
              color: isStacked ? '#FFFFFF' : (THEME.textPrimary || '#0F172A'),
              formatter: (p) => {
                if (isStacked && Math.abs(Number(p.value)) < 0.001) return '';
                return fmtCompact(p.value, unit, { exact });
              },
            },
            labelLayout: { hideOverlap: true },
            markLine: sIdx === 0 ? benchmarkMarkLine : undefined,
            data: s.data.map((v) => ({
              value: v,
              itemStyle: (v < 0 && seriesList.length === 1 && !isStacked)
                ? { color: '#DC2626', borderRadius: [0, 0, 6, 6] }
                : undefined,
            })),
          };
        });

        return {
          animation: false,
          textStyle: baseTextStyle,
          legend: showLegend ? {
            top: 4,
            left: 12,
            itemWidth: 11,
            itemHeight: 11,
            itemGap: 18,
            textStyle: { fontSize: 12.5, fontWeight: 600, color: THEME.textSecondary || '#334155' },
          } : undefined,
          grid: {
            left: 14,
            right: hasSecondaryAxis ? 20 : 18,
            top: showLegend ? 48 : 34,
            bottom: needsRotate ? 20 : 14,
            containLabel: true,
          },
          xAxis: {
            type: 'category',
            data: labels.map((l) => wrapLabel(l, needsRotate ? 18 : 16)),
            axisLine: { lineStyle: { color: THEME.zeroLine || '#94A3B8', width: 1.1 } },
            axisTick: { show: false },
            axisLabel: {
              color: THEME.textSecondary || '#334155',
              fontSize: 11.5,
              fontWeight: 600,
              lineHeight: 15,
              interval: 0,
              rotate: needsRotate ? 22 : 0,
              margin: 10,
            },
          },
          yAxis: yAxes,
          series: eSeries,
        };
      }

      charts.forEach((cfg) => {
        if (cfg.type === 'bullet' || cfg.type === 'progress_bar') return;
        const el = document.getElementById('chart-' + cfg.idx);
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
