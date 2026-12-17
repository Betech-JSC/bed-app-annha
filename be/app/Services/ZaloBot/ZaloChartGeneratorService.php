<?php

declare(strict_types=1);

namespace App\Services\ZaloBot;

use GdImage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class ZaloChartGeneratorService
{
    public const WIDTH = 1000;

    public const HEIGHT = 600;

    public const TTL_HOURS = 24;

    /**
     * @var array<int, string>
     */
    public const SUPPORTED_TYPES = ['bar', 'grouped_bar', 'pie', 'line'];

    /**
     * Clean corporate palette (RGB).
     *
     * @var array<int, array{0: int, 1: int, 2: int}>
     */
    private const PALETTE = [
        [37, 99, 235],   // Blue 600
        [16, 185, 129],  // Emerald 500
        [245, 158, 11],  // Amber 500
        [239, 68, 68],   // Red 500
        [139, 92, 246],  // Violet 500
        [6, 182, 212],   // Cyan 500
        [236, 72, 153],  // Pink 500
        [100, 116, 139], // Slate 500
    ];

    /**
     * Generate a 1000x600 PNG chart locally using ext-gd and return metadata with a 24h temporary signed URL.
     *
     * @param  array{
     *     type?: string,
     *     title?: string,
     *     subtitle?: string,
     *     unit?: string,
     *     labels?: array<int, string>,
     *     values?: array<int, float|int>,
     *     series?: array<int, array{name?: string, values?: array<int, float|int>, color?: string}>
     * }  $spec
     * @return array{uuid: string, path: string, url: string, width: int, height: int}
     */
    public function generate(array $spec): array
    {
        if (! extension_loaded('gd')) {
            throw new RuntimeException('PHP extension ext-gd is required to render Zalo charts.');
        }

        $type = strtolower(trim((string) ($spec['type'] ?? 'bar')));
        if (! in_array($type, self::SUPPORTED_TYPES, true)) {
            throw new InvalidArgumentException(sprintf(
                'Unsupported chart type "%s". Supported types: %s.',
                $type,
                implode(', ', self::SUPPORTED_TYPES)
            ));
        }

        $title = trim((string) ($spec['title'] ?? 'Biểu đồ báo cáo'));
        if ($title === '') {
            $title = 'Biểu đồ báo cáo';
        }

        $subtitle = trim((string) ($spec['subtitle'] ?? ''));
        $unit = trim((string) ($spec['unit'] ?? ''));
        $subtitleLine = $this->buildSubtitleLine($subtitle, $unit);

        $rawLabels = is_array($spec['labels'] ?? null) ? array_values($spec['labels']) : [];
        $labels = array_slice(
            array_map(static fn ($label): string => trim((string) $label), $rawLabels),
            0,
            16
        );

        $series = $this->normalizeSeries($spec, $labels, $unit);

        if ($labels === [] || $series === []) {
            throw new InvalidArgumentException('Biểu đồ cần có ít nhất 1 nhãn và 1 giá trị.');
        }

        // Ensure directory exists and opportunistically clean expired files.
        $dir = $this->storageDirectory();
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException("Unable to create chart storage directory: {$dir}");
        }

        try {
            $this->cleanupExpired(self::TTL_HOURS);
        } catch (Throwable) {
            // Opportunistic cleanup must never block chart generation.
        }

        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        if ($image === false) {
            throw new RuntimeException('Failed to initialize GD canvas.');
        }

        $uuid = (string) Str::uuid();
        $path = $dir.DIRECTORY_SEPARATOR.$uuid.'.png';

        try {
            imagealphablending($image, true);
            imagesavealpha($image, true);
            if (function_exists('imageantialias')) {
                @imageantialias($image, true);
            }

            $fontPath = $this->resolveFontPath();

            // Colors
            $bg = $this->alloc($image, 255, 255, 255);
            $cardBorder = $this->alloc($image, 226, 232, 240);
            $titleColor = $this->alloc($image, 15, 23, 42);
            $mutedColor = $this->alloc($image, 100, 116, 139);
            $gridColor = $this->alloc($image, 226, 232, 240);
            $axisColor = $this->alloc($image, 148, 163, 184);

            // Background + outer subtle frame
            imagefilledrectangle($image, 0, 0, self::WIDTH - 1, self::HEIGHT - 1, $bg);
            imagerectangle($image, 0, 0, self::WIDTH - 1, self::HEIGHT - 1, $cardBorder);

            // Top accent bar
            $accentBar = $this->alloc($image, 37, 99, 235);
            imagefilledrectangle($image, 0, 0, self::WIDTH - 1, 5, $accentBar);

            // Header: Title & Subtitle
            $this->drawText($image, $fontPath, 18, 44, 42, $titleColor, $this->truncate($title, 68));
            if ($subtitleLine !== '') {
                $this->drawText($image, $fontPath, 11, 44, 66, $mutedColor, $this->truncate($subtitleLine, 95));
            }

            $showLegend = ($type === 'grouped_bar') || ($type === 'line' && count($series) > 1);
            $plotTop = $subtitleLine !== '' ? 92 : 76;

            if ($showLegend) {
                $this->drawHorizontalLegend($image, $fontPath, $series, 44, $plotTop, $titleColor);
                $plotTop += 28;
            }

            $plotArea = [
                'left' => 96,
                'top' => $plotTop + 12,
                'right' => self::WIDTH - 44,
                'bottom' => self::HEIGHT - 86,
            ];

            match ($type) {
                'bar' => $this->renderBarChart($image, $fontPath, $plotArea, $labels, $series[0], $gridColor, $axisColor, $titleColor, $mutedColor),
                'grouped_bar' => $this->renderGroupedBarChart($image, $fontPath, $plotArea, $labels, $series, $gridColor, $axisColor, $titleColor, $mutedColor),
                'line' => $this->renderLineChart($image, $fontPath, $plotArea, $labels, $series, $gridColor, $axisColor, $titleColor, $mutedColor),
                'pie' => $this->renderPieChart($image, $fontPath, $plotTop, $labels, $series[0], $titleColor, $mutedColor),
            };

            // Footer watermark
            $footer = 'An Nhà ERP • '.now()->format('d/m/Y H:i');
            $footerWidth = $this->measureTextWidth($fontPath, 9, $footer);
            $this->drawText($image, $fontPath, 9, self::WIDTH - 44 - $footerWidth, self::HEIGHT - 16, $mutedColor, $footer);

            $saved = imagepng($image, $path, 6);
            if (! $saved || ! is_file($path)) {
                throw new RuntimeException("Failed to write PNG chart to {$path}.");
            }
        } finally {
            imagedestroy($image);
        }

        $url = URL::temporarySignedRoute(
            'zalo-bot.charts.show',
            now()->addHours(self::TTL_HOURS),
            ['uuid' => $uuid]
        );

        return [
            'uuid' => $uuid,
            'path' => $path,
            'url' => $url,
            'width' => self::WIDTH,
            'height' => self::HEIGHT,
        ];
    }

    public function storageDirectory(): string
    {
        return storage_path('app/zalo_charts');
    }

    /**
     * Remove PNG chart files older than $ttlHours.
     */
    public function cleanupExpired(int $ttlHours = self::TTL_HOURS): int
    {
        $dir = $this->storageDirectory();
        if (! is_dir($dir)) {
            return 0;
        }

        $cutoff = time() - max(1, $ttlHours) * 3600;
        $deleted = 0;

        foreach (glob($dir.DIRECTORY_SEPARATOR.'*.png') ?: [] as $file) {
            if (is_file($file) && (@filemtime($file) ?: time()) < $cutoff) {
                if (@unlink($file)) {
                    $deleted++;
                }
            }
        }

        return $deleted;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<int, string>  $labels
     * @return array<int, array{name: string, values: array<int, float>, rgb: array{0: int, 1: int, 2: int}}>
     */
    private function normalizeSeries(array $spec, array $labels, string $unit): array
    {
        $labelCount = count($labels);
        $normalized = [];

        if (is_array($spec['series'] ?? null) && $spec['series'] !== []) {
            foreach (array_slice(array_values($spec['series']), 0, 8) as $idx => $item) {
                if (! is_array($item)) {
                    continue;
                }
                $rawVals = is_array($item['values'] ?? null) ? array_values($item['values']) : [];
                $vals = [];
                for ($i = 0; $i < $labelCount; $i++) {
                    $raw = $rawVals[$i] ?? null;
                    $vals[] = is_numeric($raw) && is_finite((float) $raw) ? (float) $raw : 0.0;
                }
                $rgb = $this->parseColorOrPalette(isset($item['color']) ? (string) $item['color'] : null, $idx);
                $normalized[] = [
                    'name' => trim((string) ($item['name'] ?? ('Chuỗi '.($idx + 1)))),
                    'values' => $vals,
                    'rgb' => $rgb,
                ];
            }
        } elseif (is_array($spec['values'] ?? null) && $spec['values'] !== []) {
            $rawVals = array_values($spec['values']);
            $vals = [];
            for ($i = 0; $i < $labelCount; $i++) {
                $raw = $rawVals[$i] ?? null;
                $vals[] = is_numeric($raw) && is_finite((float) $raw) ? (float) $raw : 0.0;
            }
            $normalized[] = [
                'name' => $unit !== '' ? $unit : 'Giá trị',
                'values' => $vals,
                'rgb' => self::PALETTE[0],
            ];
        }

        return $normalized;
    }

    /**
     * @param  array{left: int, top: int, right: int, bottom: int}  $plot
     * @param  array<int, string>  $labels
     * @param  array{name: string, values: array<int, float>, rgb: array{0: int, 1: int, 2: int}}  $series
     */
    private function renderBarChart(
        GdImage $image,
        ?string $fontPath,
        array $plot,
        array $labels,
        array $series,
        int $gridColor,
        int $axisColor,
        int $titleColor,
        int $mutedColor
    ): void {
        [$minVal, $maxVal] = $this->computeValueRange([$series]);
        $zeroY = $this->drawCartesianGrid($image, $fontPath, $plot, $minVal, $maxVal, $gridColor, $axisColor, $mutedColor);

        $count = count($labels);
        $plotWidth = $plot['right'] - $plot['left'];
        $slotWidth = $plotWidth / max(1, $count);
        $barWidth = (int) max(14, min(68, $slotWidth * 0.56));
        $maxLabelChars = $count > 10 ? 8 : ($count > 6 ? 12 : 16);

        foreach ($labels as $i => $label) {
            $val = $series['values'][$i] ?? 0.0;
            $centerX = (int) round($plot['left'] + ($i + 0.5) * $slotWidth);
            $x1 = $centerX - (int) floor($barWidth / 2);
            $x2 = $x1 + $barWidth;

            $valY = $this->valueToY($val, $minVal, $maxVal, $plot['top'], $plot['bottom']);
            $yTop = min($valY, $zeroY);
            $yBottom = max($valY, $zeroY);

            $rgb = $val < 0 ? [239, 68, 68] : self::PALETTE[$i % count(self::PALETTE)];
            $barColor = $this->alloc($image, $rgb[0], $rgb[1], $rgb[2]);

            if ($yBottom === $yTop) {
                $yTop = max($plot['top'], $yBottom - 2);
            }
            imagefilledrectangle($image, $x1, $yTop, $x2, $yBottom, $barColor);

            // Value label
            $formatted = $this->formatNumber($val);
            $vw = $this->measureTextWidth($fontPath, 9, $formatted);
            $valTextY = $val >= 0 ? max($plot['top'] - 4, $yTop - 7) : min($plot['bottom'] + 14, $yBottom + 14);
            $this->drawText($image, $fontPath, 9, $centerX - (int) floor($vw / 2), $valTextY, $titleColor, $formatted);

            // X-axis label
            $shortLabel = $this->truncate($label, $maxLabelChars);
            $lw = $this->measureTextWidth($fontPath, 9, $shortLabel);
            $this->drawText($image, $fontPath, 9, $centerX - (int) floor($lw / 2), $plot['bottom'] + 24, $mutedColor, $shortLabel);
        }
    }

    /**
     * @param  array{left: int, top: int, right: int, bottom: int}  $plot
     * @param  array<int, string>  $labels
     * @param  array<int, array{name: string, values: array<int, float>, rgb: array{0: int, 1: int, 2: int}}>  $seriesList
     */
    private function renderGroupedBarChart(
        GdImage $image,
        ?string $fontPath,
        array $plot,
        array $labels,
        array $seriesList,
        int $gridColor,
        int $axisColor,
        int $titleColor,
        int $mutedColor
    ): void {
        [$minVal, $maxVal] = $this->computeValueRange($seriesList);
        $zeroY = $this->drawCartesianGrid($image, $fontPath, $plot, $minVal, $maxVal, $gridColor, $axisColor, $mutedColor);

        $count = count($labels);
        $seriesCount = count($seriesList);
        $plotWidth = $plot['right'] - $plot['left'];
        $groupWidth = $plotWidth / max(1, $count);
        $usableGroupWidth = $groupWidth * 0.74;
        $barGap = 4;
        $barWidth = (int) max(8, min(36, ($usableGroupWidth - ($seriesCount - 1) * $barGap) / max(1, $seriesCount)));
        $totalBarsWidth = $seriesCount * $barWidth + ($seriesCount - 1) * $barGap;
        $maxLabelChars = $count > 8 ? 9 : 14;

        foreach ($labels as $i => $label) {
            $groupCenterX = (int) round($plot['left'] + ($i + 0.5) * $groupWidth);
            $startX = $groupCenterX - (int) floor($totalBarsWidth / 2);

            foreach ($seriesList as $sIdx => $series) {
                $val = $series['values'][$i] ?? 0.0;
                $x1 = $startX + $sIdx * ($barWidth + $barGap);
                $x2 = $x1 + $barWidth;

                $valY = $this->valueToY($val, $minVal, $maxVal, $plot['top'], $plot['bottom']);
                $yTop = min($valY, $zeroY);
                $yBottom = max($valY, $zeroY);
                if ($yBottom === $yTop) {
                    $yTop = max($plot['top'], $yBottom - 2);
                }

                $rgb = $series['rgb'];
                $barColor = $this->alloc($image, $rgb[0], $rgb[1], $rgb[2]);
                imagefilledrectangle($image, $x1, $yTop, $x2, $yBottom, $barColor);

                // Value label (skip if bars are too narrow to avoid clutter)
                if ($barWidth >= 18) {
                    $formatted = $this->formatNumber($val);
                    $vw = $this->measureTextWidth($fontPath, 8, $formatted);
                    $barCenterX = (int) floor(($x1 + $x2) / 2);
                    $valTextY = $val >= 0 ? max($plot['top'] - 4, $yTop - 6) : min($plot['bottom'] + 13, $yBottom + 13);
                    $this->drawText($image, $fontPath, 8, $barCenterX - (int) floor($vw / 2), $valTextY, $titleColor, $formatted);
                }
            }

            $shortLabel = $this->truncate($label, $maxLabelChars);
            $lw = $this->measureTextWidth($fontPath, 9, $shortLabel);
            $this->drawText($image, $fontPath, 9, $groupCenterX - (int) floor($lw / 2), $plot['bottom'] + 24, $mutedColor, $shortLabel);
        }
    }

    /**
     * @param  array{left: int, top: int, right: int, bottom: int}  $plot
     * @param  array<int, string>  $labels
     * @param  array<int, array{name: string, values: array<int, float>, rgb: array{0: int, 1: int, 2: int}}>  $seriesList
     */
    private function renderLineChart(
        GdImage $image,
        ?string $fontPath,
        array $plot,
        array $labels,
        array $seriesList,
        int $gridColor,
        int $axisColor,
        int $titleColor,
        int $mutedColor
    ): void {
        [$minVal, $maxVal] = $this->computeValueRange($seriesList);
        $this->drawCartesianGrid($image, $fontPath, $plot, $minVal, $maxVal, $gridColor, $axisColor, $mutedColor);

        $count = count($labels);
        $plotWidth = $plot['right'] - $plot['left'];
        $stepX = $count > 1 ? ($plotWidth / ($count - 1)) : 0.0;
        $white = $this->alloc($image, 255, 255, 255);
        $maxLabelChars = $count > 10 ? 8 : 13;

        foreach ($seriesList as $series) {
            $rgb = $series['rgb'];
            $lineColor = $this->alloc($image, $rgb[0], $rgb[1], $rgb[2]);
            $points = [];

            foreach ($labels as $i => $label) {
                $val = $series['values'][$i] ?? 0.0;
                $x = $count === 1
                    ? (int) round($plot['left'] + $plotWidth / 2)
                    : (int) round($plot['left'] + $i * $stepX);
                $y = $this->valueToY($val, $minVal, $maxVal, $plot['top'], $plot['bottom']);
                $points[] = [$x, $y, $val];
            }

            imagesetthickness($image, 3);
            for ($i = 1, $n = count($points); $i < $n; $i++) {
                imageline($image, $points[$i - 1][0], $points[$i - 1][1], $points[$i][0], $points[$i][1], $lineColor);
            }
            imagesetthickness($image, 1);

            foreach ($points as [$px, $py, $val]) {
                imagefilledellipse($image, $px, $py, 11, 11, $lineColor);
                imagefilledellipse($image, $px, $py, 5, 5, $white);

                if (count($seriesList) <= 2) {
                    $formatted = $this->formatNumber($val);
                    $vw = $this->measureTextWidth($fontPath, 8, $formatted);
                    $this->drawText($image, $fontPath, 8, $px - (int) floor($vw / 2), max($plot['top'] - 4, $py - 11), $titleColor, $formatted);
                }
            }
        }

        // X-axis labels
        foreach ($labels as $i => $label) {
            $x = $count === 1
                ? (int) round($plot['left'] + $plotWidth / 2)
                : (int) round($plot['left'] + $i * $stepX);
            $shortLabel = $this->truncate($label, $maxLabelChars);
            $lw = $this->measureTextWidth($fontPath, 9, $shortLabel);
            $this->drawText($image, $fontPath, 9, $x - (int) floor($lw / 2), $plot['bottom'] + 24, $mutedColor, $shortLabel);
        }
    }

    /**
     * @param  array<int, string>  $labels
     * @param  array{name: string, values: array<int, float>, rgb: array{0: int, 1: int, 2: int}}  $series
     */
    private function renderPieChart(
        GdImage $image,
        ?string $fontPath,
        int $plotTop,
        array $labels,
        array $series,
        int $titleColor,
        int $mutedColor
    ): void {
        $positiveValues = array_map(static fn (float $v): float => max(0.0, $v), $series['values']);
        $total = array_sum($positiveValues);

        $centerX = 290;
        $centerY = (int) round(($plotTop + self::HEIGHT - 44) / 2);
        $diameter = 340;
        $white = $this->alloc($image, 255, 255, 255);

        if ($total <= 0.0) {
            $emptyColor = $this->alloc($image, 226, 232, 240);
            imagefilledellipse($image, $centerX, $centerY, $diameter, $diameter, $emptyColor);
            $msg = 'Không có dữ liệu dương';
            $mw = $this->measureTextWidth($fontPath, 11, $msg);
            $this->drawText($image, $fontPath, 11, $centerX - (int) floor($mw / 2), $centerY + 4, $mutedColor, $msg);

            return;
        }

        $startAngle = -90.0;
        $slices = [];

        foreach ($labels as $i => $label) {
            $val = $positiveValues[$i] ?? 0.0;
            $pct = ($val / $total) * 100.0;
            $sweep = ($val / $total) * 360.0;
            $rgb = self::PALETTE[$i % count(self::PALETTE)];

            $slices[] = [
                'label' => $label,
                'value' => $val,
                'pct' => $pct,
                'rgb' => $rgb,
            ];

            if ($sweep > 0.0) {
                $sliceColor = $this->alloc($image, $rgb[0], $rgb[1], $rgb[2]);
                $endAngle = $startAngle + $sweep;
                $startInt = (int) round($startAngle);
                $endInt = (int) round($endAngle);

                if ($sweep >= 359.5) {
                    imagefilledellipse($image, $centerX, $centerY, $diameter, $diameter, $sliceColor);
                } elseif ($endInt > $startInt) {
                    imagefilledarc(
                        $image,
                        $centerX,
                        $centerY,
                        $diameter,
                        $diameter,
                        $startInt,
                        $endInt,
                        $sliceColor,
                        IMG_ARC_PIE
                    );
                }

                $startAngle = $endAngle;
            }
        }

        // Subtle donut hole for modern readability
        imagefilledellipse($image, $centerX, $centerY, 130, 130, $white);
        $totalLabel = 'Tổng';
        $totalVal = $this->formatNumber($total);
        $tlw = $this->measureTextWidth($fontPath, 10, $totalLabel);
        $tvw = $this->measureTextWidth($fontPath, 13, $totalVal);
        $this->drawText($image, $fontPath, 10, $centerX - (int) floor($tlw / 2), $centerY - 6, $mutedColor, $totalLabel);
        $this->drawText($image, $fontPath, 13, $centerX - (int) floor($tvw / 2), $centerY + 16, $titleColor, $totalVal);

        // Right-side legend
        $legendX = 520;
        $legendY = max($plotTop + 18, $centerY - (int) floor((min(count($slices), 12) * 32) / 2));

        foreach (array_slice($slices, 0, 12) as $idx => $slice) {
            $y = $legendY + $idx * 32;
            $swatchColor = $this->alloc($image, $slice['rgb'][0], $slice['rgb'][1], $slice['rgb'][2]);
            imagefilledrectangle($image, $legendX, $y - 11, $legendX + 14, $y + 3, $swatchColor);

            $name = $this->truncate($slice['label'], 24);
            $detail = sprintf('%s (%.1f%%)', $this->formatNumber($slice['value']), $slice['pct']);
            $this->drawText($image, $fontPath, 10, $legendX + 24, $y, $titleColor, $name);

            $dw = $this->measureTextWidth($fontPath, 10, $detail);
            $this->drawText($image, $fontPath, 10, self::WIDTH - 44 - $dw, $y, $mutedColor, $detail);
        }
    }

    /**
     * @param  array<int, array{name: string, values: array<int, float>, rgb: array{0: int, 1: int, 2: int}}>  $seriesList
     */
    private function drawHorizontalLegend(
        GdImage $image,
        ?string $fontPath,
        array $seriesList,
        int $startX,
        int $y,
        int $textColor
    ): void {
        $cursorX = $startX;
        foreach ($seriesList as $series) {
            $swatch = $this->alloc($image, $series['rgb'][0], $series['rgb'][1], $series['rgb'][2]);
            imagefilledrectangle($image, $cursorX, $y - 10, $cursorX + 12, $y + 2, $swatch);
            $name = $this->truncate($series['name'], 22);
            $this->drawText($image, $fontPath, 10, $cursorX + 18, $y, $textColor, $name);
            $cursorX += 18 + $this->measureTextWidth($fontPath, 10, $name) + 22;
            if ($cursorX > self::WIDTH - 120) {
                break;
            }
        }
    }

    /**
     * Draw horizontal gridlines, Y-axis tick labels, and return the Y coordinate of the 0 baseline.
     *
     * @param  array{left: int, top: int, right: int, bottom: int}  $plot
     */
    private function drawCartesianGrid(
        GdImage $image,
        ?string $fontPath,
        array $plot,
        float $minVal,
        float $maxVal,
        int $gridColor,
        int $axisColor,
        int $mutedColor
    ): int {
        $ticks = 5;
        $range = max(0.0001, $maxVal - $minVal);

        for ($i = 0; $i <= $ticks; $i++) {
            $ratio = $i / $ticks;
            $val = $minVal + $range * $ratio;
            $y = $this->valueToY($val, $minVal, $maxVal, $plot['top'], $plot['bottom']);

            imageline($image, $plot['left'], $y, $plot['right'], $y, $i === 0 ? $axisColor : $gridColor);

            $tickLabel = $this->formatNumber($val);
            $tw = $this->measureTextWidth($fontPath, 9, $tickLabel);
            $this->drawText($image, $fontPath, 9, $plot['left'] - 10 - $tw, $y + 4, $mutedColor, $tickLabel);
        }

        // Y-axis line
        imageline($image, $plot['left'], $plot['top'], $plot['left'], $plot['bottom'], $axisColor);

        // Zero baseline if negative values exist
        $zeroY = $this->valueToY(0.0, $minVal, $maxVal, $plot['top'], $plot['bottom']);
        if ($minVal < 0.0 && $maxVal > 0.0) {
            imageline($image, $plot['left'], $zeroY, $plot['right'], $zeroY, $axisColor);
        }

        return $zeroY;
    }

    /**
     * @param  array<int, array{name: string, values: array<int, float>, rgb: array{0: int, 1: int, 2: int}}>  $seriesList
     * @return array{0: float, 1: float}
     */
    private function computeValueRange(array $seriesList): array
    {
        $min = 0.0;
        $max = 0.0;

        foreach ($seriesList as $series) {
            foreach ($series['values'] as $v) {
                if ($v < $min) {
                    $min = $v;
                }
                if ($v > $max) {
                    $max = $v;
                }
            }
        }

        if ($min === 0.0 && $max === 0.0) {
            return [0.0, 1.0];
        }

        $max = $max > 0.0 ? $max * 1.12 : 0.0;
        $min = $min < 0.0 ? $min * 1.12 : 0.0;

        return [$min, $max];
    }

    private function valueToY(float $value, float $minVal, float $maxVal, int $top, int $bottom): int
    {
        $range = max(0.0001, $maxVal - $minVal);
        $ratio = ($value - $minVal) / $range;

        return (int) round($bottom - $ratio * ($bottom - $top));
    }

    private function resolveFontPath(): ?string
    {
        if (! function_exists('imagettftext')) {
            return null;
        }

        $candidates = [
            resource_path('fonts/DejaVuSans.ttf'),
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            '/usr/share/fonts/dejavu/DejaVuSans.ttf',
            '/System/Library/Fonts/Supplemental/Arial.ttf',
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function drawText(
        GdImage $image,
        ?string $fontPath,
        int $fontSize,
        int $x,
        int $y,
        int $color,
        string $text
    ): void {
        if ($fontPath !== null) {
            $result = @imagettftext($image, (float) $fontSize, 0.0, $x, $y, $color, $fontPath, $text);
            if ($result !== false) {
                return;
            }
        }

        // Graceful fallback when FreeType or TTF is unavailable.
        $gdFont = $fontSize >= 14 ? 5 : ($fontSize >= 11 ? 4 : 3);
        $ascii = Str::ascii($text);
        imagestring($image, $gdFont, $x, max(0, $y - imagefontheight($gdFont)), $ascii, $color);
    }

    private function measureTextWidth(?string $fontPath, int $fontSize, string $text): int
    {
        if ($fontPath !== null && function_exists('imagettfbbox')) {
            $bbox = @imagettfbbox((float) $fontSize, 0.0, $fontPath, $text);
            if (is_array($bbox)) {
                return (int) abs($bbox[2] - $bbox[0]);
            }
        }

        $gdFont = $fontSize >= 14 ? 5 : ($fontSize >= 11 ? 4 : 3);

        return strlen(Str::ascii($text)) * imagefontwidth($gdFont);
    }

    private function buildSubtitleLine(string $subtitle, string $unit): string
    {
        if ($subtitle !== '' && $unit !== '') {
            return "{$subtitle} • Đơn vị: {$unit}";
        }
        if ($unit !== '') {
            return "Đơn vị: {$unit}";
        }

        return $subtitle;
    }

    private function formatNumber(float $value): string
    {
        $abs = abs($value);
        if ($abs >= 1_000_000_000) {
            return $this->trimDecimal(number_format($value / 1_000_000_000, 2, ',', '.')).' tỷ';
        }
        if ($abs >= 1_000_000) {
            return $this->trimDecimal(number_format($value / 1_000_000, 1, ',', '.')).' tr';
        }
        if ($abs >= 1_000) {
            return number_format($value, 0, ',', '.');
        }
        if (abs($value - round($value)) < 0.001) {
            return (string) (int) round($value);
        }

        return $this->trimDecimal(number_format($value, 2, ',', '.'));
    }

    private function trimDecimal(string $formatted): string
    {
        if (! str_contains($formatted, ',')) {
            return $formatted;
        }

        return rtrim(rtrim($formatted, '0'), ',');
    }

    private function truncate(string $text, int $maxChars): string
    {
        if (mb_strlen($text, 'UTF-8') <= $maxChars) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, max(1, $maxChars - 1), 'UTF-8')).'…';
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function parseColorOrPalette(?string $hex, int $index): array
    {
        if ($hex !== null) {
            $clean = ltrim(trim($hex), '#');
            if (preg_match('/^[0-9a-fA-F]{6}$/', $clean) === 1) {
                return [
                    (int) hexdec(substr($clean, 0, 2)),
                    (int) hexdec(substr($clean, 2, 2)),
                    (int) hexdec(substr($clean, 4, 2)),
                ];
            }
        }

        return self::PALETTE[$index % count(self::PALETTE)];
    }

    private function alloc(GdImage $image, int $r, int $g, int $b): int
    {
        $color = imagecolorallocate($image, $r, $g, $b);

        return $color === false ? 0 : $color;
    }
}
