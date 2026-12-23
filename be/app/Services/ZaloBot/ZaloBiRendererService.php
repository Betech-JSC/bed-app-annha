<?php

declare(strict_types=1);

namespace App\Services\ZaloBot;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class ZaloBiRendererService
{
    public function __construct(
        private readonly ZaloChartGeneratorService $chartGenerator
    ) {
    }

    /**
     * Render a Power BI-grade dashboard PNG (Retina 2x via Playwright + ECharts),
     * falling back gracefully to ext-gd (ZaloChartGeneratorService) if Playwright fails or is disabled.
     *
     * @param  array{
     *     title?: string,
     *     subtitle?: string,
     *     period_label?: string,
     *     scope_badge?: string,
     *     theme?: string,
     *     callout?: array<string, mixed>|string,
     *     layout?: string,
     *     kpis?: array<int, array<string, mixed>>,
     *     charts?: array<int, array<string, mixed>>,
     *     table?: array<string, mixed>,
     *     footer_note?: string
     * }  $spec
     * @return array{
     *     success: bool,
     *     driver: 'playwright'|'gd',
     *     path: string,
     *     url: string,
     *     uuid: string,
     *     caption: string,
     *     error: ?string
     * }
     */
    public function renderDashboard(array $spec): array
    {
        $title = trim((string) ($spec['title'] ?? ''));
        if ($title === '') {
            $title = 'Báo cáo quản trị BI';
            $spec['title'] = $title;
        }

        $periodLabel = trim((string) ($spec['period_label'] ?? ''));
        $caption = $this->buildCaption($title, $periodLabel);

        $defaultLayout = (string) config('zalo_bot.bi_renderer.default_layout', 'mobile_portrait');
        $layout = strtolower(trim((string) ($spec['layout'] ?? $defaultLayout)));
        if (! in_array($layout, ['mobile_portrait', 'landscape'], true)) {
            $layout = 'mobile_portrait';
        }
        $spec['layout'] = $layout;

        $defaultTheme = (string) config('zalo_bot.bi_renderer.theme', 'executive_light');
        $theme = strtolower(trim((string) ($spec['theme'] ?? $defaultTheme)));
        if (! in_array($theme, ['executive_light', 'executive_dark'], true)) {
            $theme = 'executive_light';
        }
        $spec['theme'] = $theme;

        $driver = strtolower(trim((string) config('zalo_bot.bi_renderer.driver', 'playwright')));

        if ($driver !== 'gd') {
            try {
                return $this->renderWithPlaywright($spec, $caption);
            } catch (Throwable $e) {
                Log::warning('ZaloBiRendererService: Playwright render failed, falling back to GD.', [
                    'error' => $e->getMessage(),
                    'title' => $title,
                ]);

                return $this->fallbackToGd($spec, $caption, $e->getMessage());
            }
        }

        return $this->fallbackToGd($spec, $caption, null);
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{
     *     success: bool,
     *     driver: 'playwright',
     *     path: string,
     *     url: string,
     *     uuid: string,
     *     caption: string,
     *     error: ?string
     * }
     */
    private function renderWithPlaywright(array $spec, string $caption): array
    {
        $scriptPath = (string) config('zalo_bot.bi_renderer.script_path', base_path('zalo-bi-renderer/render.mjs'));
        if (! is_file($scriptPath)) {
            throw new RuntimeException("BI renderer script not found at: {$scriptPath}");
        }

        $nodeBinary = $this->resolveNodeBinary((string) config('zalo_bot.bi_renderer.node_binary', 'node'));
        $timeoutSeconds = max(5, (int) config('zalo_bot.bi_renderer.timeout_seconds', 25));

        $dir = $this->chartGenerator->storageDirectory();
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException("Unable to create chart storage directory: {$dir}");
        }

        try {
            $this->chartGenerator->cleanupExpired(ZaloChartGeneratorService::TTL_HOURS);
        } catch (Throwable) {
            // Opportunistic cleanup must never block dashboard rendering.
        }

        $uuid = (string) Str::uuid();
        $path = $dir.DIRECTORY_SEPARATOR.$uuid.'.png';

        $payload = json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $tmpDir = sys_get_temp_dir();
        $env = [
            'HOME' => $tmpDir,
            'XDG_CONFIG_HOME' => $tmpDir.'/zalo-bi-chromium-config',
            'XDG_CACHE_HOME' => $tmpDir.'/zalo-bi-chromium-cache',
        ];
        $browsersPath = $this->resolvePlaywrightBrowsersPath();
        if ($browsersPath !== null) {
            $env['PLAYWRIGHT_BROWSERS_PATH'] = $browsersPath;
        }

        $process = new Process(
            [$nodeBinary, $scriptPath, $path],
            dirname($scriptPath),
            $env,
            $payload,
            (float) $timeoutSeconds
        );

        $process->run();

        if (! $process->isSuccessful()) {
            $stderr = trim($process->getErrorOutput());
            $stdout = trim($process->getOutput());
            $detail = $stderr !== '' ? $stderr : ($stdout !== '' ? $stdout : 'Unknown exit code '.$process->getExitCode());
            @unlink($path);
            throw new RuntimeException("Node BI renderer failed: {$detail}");
        }

        if (! is_file($path) || (int) @filesize($path) < 100) {
            @unlink($path);
            throw new RuntimeException("BI renderer exited cleanly but produced no valid PNG at {$path}.");
        }

        $url = URL::temporarySignedRoute(
            'zalo-bot.charts.show',
            now()->addHours(ZaloChartGeneratorService::TTL_HOURS),
            ['uuid' => $uuid]
        );

        return [
            'success' => true,
            'driver' => 'playwright',
            'path' => $path,
            'url' => $url,
            'uuid' => $uuid,
            'caption' => $caption,
            'error' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{
     *     success: bool,
     *     driver: 'gd',
     *     path: string,
     *     url: string,
     *     uuid: string,
     *     caption: string,
     *     error: ?string
     * }
     */
    private function fallbackToGd(array $spec, string $caption, ?string $playwrightError): array
    {
        try {
            $gdSpec = $this->convertDashboardSpecToGdChartSpec($spec);
            $result = $this->chartGenerator->generate($gdSpec);

            return [
                'success' => true,
                'driver' => 'gd',
                'path' => $result['path'],
                'url' => $result['url'],
                'uuid' => $result['uuid'],
                'caption' => $caption,
                'error' => $playwrightError,
            ];
        } catch (Throwable $e) {
            $errorMsg = $playwrightError !== null
                ? "Playwright: {$playwrightError} | GD fallback: {$e->getMessage()}"
                : $e->getMessage();

            Log::error('ZaloBiRendererService: GD fallback also failed.', [
                'error' => $errorMsg,
            ]);

            return [
                'success' => false,
                'driver' => 'gd',
                'path' => '',
                'url' => '',
                'uuid' => '',
                'caption' => $caption,
                'error' => $errorMsg,
            ];
        }
    }

    /**
     * Build a strict 1-line Vietnamese caption for Zalo photo message.
     */
    private function buildCaption(string $title, string $periodLabel): string
    {
        $cleanTitle = preg_replace('/\s+/u', ' ', trim($title)) ?? trim($title);
        $cleanPeriod = preg_replace('/\s+/u', ' ', trim($periodLabel)) ?? trim($periodLabel);

        $caption = $cleanPeriod !== ''
            ? "{$cleanTitle} — {$cleanPeriod}"
            : $cleanTitle;

        if (mb_strlen($caption, 'UTF-8') > 140) {
            $caption = rtrim(mb_substr($caption, 0, 139, 'UTF-8')).'…';
        }

        return $caption;
    }

    /**
     * Convert rich BI dashboard spec into a compatible single-chart spec for ZaloChartGeneratorService (ext-gd).
     *
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private function convertDashboardSpecToGdChartSpec(array $spec): array
    {
        $title = (string) ($spec['title'] ?? 'Biểu đồ báo cáo');
        $subtitle = trim((string) ($spec['subtitle'] ?? ($spec['period_label'] ?? '')));

        $charts = is_array($spec['charts'] ?? null) ? array_values($spec['charts']) : [];
        if ($charts !== [] && is_array($charts[0])) {
            $first = $charts[0];
            $rawType = strtolower(trim((string) ($first['type'] ?? 'bar')));
            $rawSeries = is_array($first['series'] ?? null) ? array_values($first['series']) : [];
            $labels = is_array($first['labels'] ?? null) ? array_values($first['labels']) : [];

            $gdSeries = [];
            foreach ($rawSeries as $idx => $s) {
                if (! is_array($s)) {
                    continue;
                }
                $vals = is_array($s['data'] ?? null)
                    ? $s['data']
                    : (is_array($s['values'] ?? null) ? $s['values'] : []);
                $gdSeries[] = [
                    'name' => (string) ($s['name'] ?? ('Chuỗi '.($idx + 1))),
                    'values' => array_values($vals),
                    'color' => isset($s['color']) ? (string) $s['color'] : null,
                ];
            }

            // Support structured executive chart payloads (`items` for waterfall/bullet, `data` for donut_kpi)
            if ($gdSeries === [] && is_array($first['items'] ?? null) && $first['items'] !== []) {
                $itemLabels = [];
                $itemValues = [];
                foreach ($first['items'] as $idx => $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $itemLabels[] = (string) ($item['label'] ?? $item['name'] ?? ('Mục '.($idx + 1)));
                    $val = $item['actual'] ?? $item['value'] ?? 0;
                    $itemValues[] = is_numeric($val) ? (float) $val : 0.0;
                }
                if ($itemLabels !== []) {
                    $labels = $itemLabels;
                    $gdSeries[] = [
                        'name' => (string) ($first['title'] ?? 'Giá trị'),
                        'values' => $itemValues,
                        'color' => null,
                    ];
                }
            } elseif ($gdSeries === [] && is_array($first['data'] ?? null) && $first['data'] !== []) {
                $dataLabels = [];
                $dataValues = [];
                foreach ($first['data'] as $idx => $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $dataLabels[] = (string) ($row['name'] ?? $row['label'] ?? ('Mục '.($idx + 1)));
                    $val = $row['value'] ?? 0;
                    $dataValues[] = is_numeric($val) ? (float) $val : 0.0;
                }
                if ($dataLabels !== []) {
                    $labels = $dataLabels;
                    $gdSeries[] = [
                        'name' => (string) ($first['title'] ?? 'Tỷ trọng'),
                        'values' => $dataValues,
                        'color' => null,
                    ];
                }
            }

            $gdType = match ($rawType) {
                'bar', 'grouped_bar', 'pie', 'line' => $rawType,
                'donut', 'donut_kpi' => 'pie',
                'waterfall', 'bullet', 'progress_bar' => 'bar',
                'stacked_bar', 'horizontal_bar', 'combo' => count($gdSeries) > 1 ? 'grouped_bar' : 'bar',
                default => 'bar',
            };

            return [
                'type' => $gdType,
                'title' => (string) ($first['title'] ?? $title),
                'subtitle' => $subtitle,
                'unit' => (string) ($first['unit'] ?? ''),
                'labels' => $labels,
                'series' => $gdSeries,
            ];
        }

        // Synthesize a bar chart from KPI cards if no chart was provided.
        $kpis = is_array($spec['kpis'] ?? null) ? array_values($spec['kpis']) : [];
        $labels = [];
        $values = [];
        foreach (array_slice($kpis, 0, 8) as $kpi) {
            if (! is_array($kpi)) {
                continue;
            }
            $labels[] = (string) ($kpi['label'] ?? 'Chỉ số');
            $rawVal = $kpi['value'] ?? 0;
            if (is_numeric($rawVal)) {
                $values[] = (float) $rawVal;
            } else {
                $numeric = preg_replace('/[^0-9.\-]/', '', str_replace(',', '.', (string) $rawVal));
                $values[] = is_numeric($numeric) ? (float) $numeric : 0.0;
            }
        }

        return [
            'type' => 'bar',
            'title' => $title,
            'subtitle' => $subtitle,
            'labels' => $labels !== [] ? $labels : [$title],
            'values' => $values !== [] ? $values : [0],
        ];
    }

    public function resolvePlaywrightBrowsersPath(): ?string
    {
        $configured = trim((string) config('zalo_bot.bi_renderer.playwright_browsers_path', ''));
        if ($configured !== '') {
            return $configured;
        }

        if (is_dir('/opt/ms-playwright')) {
            return '/opt/ms-playwright';
        }

        return null;
    }

    private function resolveNodeBinary(string $configured): string
    {
        $configured = trim($configured);
        if ($configured !== '' && $configured !== 'node' && is_executable($configured)) {
            return $configured;
        }

        $candidates = [
            '/opt/homebrew/bin/node',
            '/usr/local/bin/node',
            '/usr/bin/node',
        ];

        $home = $_SERVER['HOME'] ?? $_ENV['HOME'] ?? (function_exists('posix_getpwuid') && function_exists('posix_geteuid')
            ? (posix_getpwuid(posix_geteuid())['dir'] ?? '')
            : '');

        if (is_string($home) && $home !== '') {
            $nvmNodes = glob(rtrim($home, '/').'/.nvm/versions/node/*/bin/node') ?: [];
            rsort($nvmNodes);
            $candidates = array_merge($nvmNodes, $candidates);
        }

        foreach ($candidates as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }

        return $configured !== '' ? $configured : 'node';
    }
}
