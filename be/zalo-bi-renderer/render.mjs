#!/usr/bin/env node
/**
 * Zalo BI Dashboard Renderer CLI
 * Reads JSON dashboard spec from stdin, renders HTML/CSS + ECharts via Playwright Chromium headless
 * at 2x Retina deviceScaleFactor, and writes the PNG to the output path argument.
 *
 * Usage:
 *   echo '{"title":"Báo cáo"}' | node render.mjs /path/to/output.png
 */

import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';
import { buildDashboardHtml } from './template.mjs';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

async function readStdin() {
  const chunks = [];
  for await (const chunk of process.stdin) {
    chunks.push(chunk);
  }
  return Buffer.concat(chunks).toString('utf8');
}

/**
 * Resolve a usable Chromium executable path:
 * 1. PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH env override
 * 2. Playwright's default bundled chromium.executablePath()
 * 3. Fallback to any cached chromium-* or chromium_headless_shell-* in ms-playwright cache
 * 4. System Chrome/Chromium binaries
 */
function resolveChromiumExecutable() {
  const envPath = process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH;
  if (envPath && fs.existsSync(envPath)) {
    return envPath;
  }

  try {
    const defaultPath = chromium.executablePath();
    if (defaultPath && fs.existsSync(defaultPath)) {
      return defaultPath;
    }
  } catch {
    // Continue to fallback scan
  }

  const cacheRoots = [
    ...(process.env.PLAYWRIGHT_BROWSERS_PATH ? [process.env.PLAYWRIGHT_BROWSERS_PATH] : []),
    '/opt/ms-playwright',
    path.join(os.homedir(), 'Library', 'Caches', 'ms-playwright'),
    path.join(os.homedir(), '.cache', 'ms-playwright'),
    '/root/.cache/ms-playwright',
  ];

  const candidateRelPaths = [
    'chrome-mac-arm64/Google Chrome for Testing.app/Contents/MacOS/Google Chrome for Testing',
    'chrome-mac/Chromium.app/Contents/MacOS/Chromium',
    'chrome-headless-shell-mac-arm64/chrome-headless-shell',
    'chrome-headless-shell-mac/chrome-headless-shell',
    'chrome-linux/chrome',
    'chrome-linux64/chrome',
    'chrome-headless-shell-linux64/chrome-headless-shell',
  ];

  for (const root of cacheRoots) {
    if (!fs.existsSync(root)) continue;
    let entries = [];
    try {
      entries = fs.readdirSync(root)
        .filter((name) => name.startsWith('chromium'))
        .sort()
        .reverse();
    } catch {
      continue;
    }

    for (const entry of entries) {
      for (const rel of candidateRelPaths) {
        const full = path.join(root, entry, rel);
        if (fs.existsSync(full)) {
          return full;
        }
      }
    }
  }

  const systemCandidates = [
    '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    '/usr/bin/chromium',
    '/usr/bin/chromium-browser',
    '/usr/bin/google-chrome',
  ];

  for (const bin of systemCandidates) {
    if (fs.existsSync(bin)) {
      return bin;
    }
  }

  return undefined;
}

async function main() {
  const outputPath = process.argv[2];
  if (!outputPath) {
    process.stderr.write('Usage: node render.mjs <output-png-path> (reads JSON spec from stdin)\n');
    process.exit(1);
  }

  const rawInput = (await readStdin()).trim();
  if (!rawInput) {
    process.stderr.write('Error: Empty JSON spec on stdin.\n');
    process.exit(1);
  }

  let spec;
  try {
    spec = JSON.parse(rawInput);
  } catch (err) {
    process.stderr.write(`Error: Invalid JSON spec: ${err.message}\n`);
    process.exit(1);
  }

  const layout = spec.layout === 'landscape' ? 'landscape' : 'mobile_portrait';
  const viewportWidth = layout === 'landscape' ? 1440 : 1080;

  const html = buildDashboardHtml(spec);
  const echartsPath = path.join(__dirname, 'node_modules', 'echarts', 'dist', 'echarts.min.js');
  if (!fs.existsSync(echartsPath)) {
    process.stderr.write(`Error: ECharts bundle not found at ${echartsPath}. Run npm install in be/zalo-bi-renderer.\n`);
    process.exit(1);
  }

  const outDir = path.dirname(path.resolve(outputPath));
  fs.mkdirSync(outDir, { recursive: true });

  const executablePath = resolveChromiumExecutable();
  const tmpRoot = os.tmpdir();
  const xdgConfig = path.join(tmpRoot, 'zalo-bi-chromium-config');
  const xdgCache = path.join(tmpRoot, 'zalo-bi-chromium-cache');
  fs.mkdirSync(xdgConfig, { recursive: true });
  fs.mkdirSync(xdgCache, { recursive: true });

  const launchOptions = {
    headless: true,
    env: {
      ...process.env,
      HOME: tmpRoot,
      XDG_CONFIG_HOME: xdgConfig,
      XDG_CACHE_HOME: xdgCache,
    },
    args: [
      '--no-sandbox',
      '--disable-setuid-sandbox',
      '--disable-dev-shm-usage',
      '--disable-gpu',
      '--disable-crash-reporter',
      '--font-render-hinting=none',
    ],
  };
  if (executablePath) {
    launchOptions.executablePath = executablePath;
  }

  let browser;
  try {
    browser = await chromium.launch(launchOptions);
    const context = await browser.newContext({
      viewport: { width: viewportWidth, height: 900 },
      deviceScaleFactor: 2,
    });
    const page = await context.newPage();

    await page.setContent(html, { waitUntil: 'domcontentloaded' });
    await page.addScriptTag({ path: echartsPath });

    // CRITICAL: Wait for embedded Be Vietnam Pro WOFF2 fonts to finish loading BEFORE
    // calling ECharts init/paint so Canvas 2D text uses Be Vietnam Pro instead of system fallback.
    const fontsLoaded = await page.evaluate(async () => {
      if (document.fonts && typeof document.fonts.load === 'function') {
        await Promise.all([400, 500, 600, 700, 800].map((w) =>
          document.fonts.load(`${w} 16px "Be Vietnam Pro"`, 'Báo cáo lợi nhuận 1.470.000 đ').catch(() => [])
        ));
      }
      if (document.fonts && document.fonts.ready) {
        await document.fonts.ready;
      }
      return document.fonts ? document.fonts.size : 0;
    });

    await page.evaluate(() => {
      if (typeof window.renderBiCharts === 'function') {
        window.renderBiCharts();
      }
    });

    // Allow ECharts canvas rasterization to settle cleanly
    await page.evaluate(async () => {
      await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    });

    const rootEl = await page.$('#dashboard-root');
    if (!rootEl) {
      throw new Error('Missing #dashboard-root container');
    }

    const box = await rootEl.boundingBox();
    const finalHeight = Math.max(400, Math.ceil(box?.height || 900));
    await page.setViewportSize({ width: viewportWidth, height: finalHeight });

    await rootEl.screenshot({
      path: outputPath,
      type: 'png',
    });

    process.stdout.write(JSON.stringify({
      ok: true,
      path: outputPath,
      width: viewportWidth * 2,
      height: finalHeight * 2,
      layout,
      fontsLoaded,
    }) + '\n');
  } finally {
    if (browser) {
      await browser.close();
    }
  }
}

main().catch((err) => {
  process.stderr.write(`Renderer error: ${err?.stack || err?.message || String(err)}\n`);
  process.exit(1);
});
