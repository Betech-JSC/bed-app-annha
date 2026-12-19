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

        $fontPath = $this->resolveFontPath();
        $isVndUnit = $this->isVndUnit($unit);

        $maxLabelLen = 0;
        foreach ($labels as $lbl) {
            $maxLabelLen = max($maxLabelLen, mb_strlen($lbl, 'UTF-8'));
        }
        $useHorizontalBar = ($type === 'bar') && ($maxLabelLen > 14 || (count($labels) > 5 && $maxLabelLen > 10));

        // Dynamic canvas dimensions so full Vietnamese labels & full VND numbers never clip or overlap.
        $canvasWidth = ($useHorizontalBar || $type === 'pie') ? 1200 : self::WIDTH;
        $titleLines = $this->wrapText($title, $canvasWidth >= 1200 ? 74 : 62, 2);
        $subtitleLines = $subtitleLine !== '' ? $this->wrapText($subtitleLine, $canvasWidth >= 1200 ? 110 : 92, 2) : [];

        $headerBottom = 40 + (count($titleLines) - 1) * 26;
        if ($subtitleLines !== []) {
            $headerBottom += 24 + (count($subtitleLines) - 1) * 18;
        }

        $showLegend = ($type === 'grouped_bar') || ($type === 'line' && count($series) > 1);
        $plotTop = $headerBottom + 24;
        if ($showLegend) {
            $plotTop += 30;
        }

        $canvasHeight = self::HEIGHT;
        if ($useHorizontalBar) {
            $rowHeight = $maxLabelLen > 34 ? 56 : 46;
            $canvasHeight = max(self::HEIGHT, $plotTop + 16 + count($labels) * $rowHeight + 76);
        } elseif ($type === 'pie') {
            $canvasHeight = max(self::HEIGHT, $plotTop + 20 + min(count($labels), 16) * 44 + 60);
        } elseif ($maxLabelLen > 12) {
            $canvasHeight = max(self::HEIGHT, 640);
        }

        $image = imagecreatetruecolor($canvasWidth, $canvasHeight);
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

            // Colors
            $bg = $this->alloc($image, 255, 255, 255);
            $cardBorder = $this->alloc($image, 226, 232, 240);
            $titleColor = $this->alloc($image, 15, 23, 42);
            $mutedColor = $this->alloc($image, 100, 116, 139);
            $gridColor = $this->alloc($image, 226, 232, 240);
            $axisColor = $this->alloc($image, 148, 163, 184);

            // Background + outer subtle frame
            imagefilledrectangle($image, 0, 0, $canvasWidth - 1, $canvasHeight - 1, $bg);
            imagerectangle($image, 0, 0, $canvasWidth - 1, $canvasHeight - 1, $cardBorder);

            // Top accent bar
            $accentBar = $this->alloc($image, 37, 99, 235);
            imagefilledrectangle($image, 0, 0, $canvasWidth - 1, 5, $accentBar);

            // Header: Title & Subtitle (word-wrapped, never aggressively truncated)
            $cursorY = 40;
            foreach ($titleLines as $tLine) {
                $this->drawText($image, $fontPath, 17, 44, $cursorY, $titleColor, $tLine);
                $cursorY += 26;
            }
            if ($subtitleLines !== []) {
                $cursorY += 2;
                foreach ($subtitleLines as $sLine) {
                    $this->drawText($image, $fontPath, 11, 44, $cursorY, $mutedColor, $sLine);
                    $cursorY += 18;
                }
            }

            if ($showLegend) {
                $this->drawHorizontalLegend($image, $fontPath, $series, 44, $plotTop - 16, $canvasWidth, $titleColor);
            }

            $plotArea = [
                'left' => 120,
                'top' => $plotTop + 12,
                'right' => $canvasWidth - 44,
                'bottom' => $canvasHeight - ($maxLabelLen > 12 && ! $useHorizontalBar ? 112 : 86),
            ];

            if ($useHorizontalBar) {
                $this->renderHorizontalBarChart(
                    $image,
                    $fontPath,
                    $canvasWidth,
                    $plotTop + 8,
                    $canvasHeight - 54,
                    $labels,
                    $series[0],
                    $isVndUnit,
                    $gridColor,
                    $axisColor,
                    $titleColor,
                    $mutedColor
                );
            } else {
                match ($type) {
                    'bar' => $this->renderBarChart($image, $fontPath, $plotArea, $labels, $series[0], $isVndUnit, $gridColor, $axisColor, $titleColor, $mutedColor),
                    'grouped_bar' => $this->renderGroupedBarChart($image, $fontPath, $plotArea, $labels, $series, $isVndUnit, $gridColor, $axisColor, $titleColor, $mutedColor),
                    'line' => $this->renderLineChart($image, $fontPath, $plotArea, $labels, $series, $isVndUnit, $gridColor, $axisColor, $titleColor, $mutedColor),
                    'pie' => $this->renderPieChart($image, $fontPath, $canvasWidth, $canvasHeight, $plotTop, $labels, $series[0], $isVndUnit, $titleColor, $mutedColor),
                };
            }

            // Footer watermark (Asia/Ho_Chi_Minh timezone)
            $footer = 'An Nhà ERP • '.now('Asia/Ho_Chi_Minh')->format('d/m/Y H:i');
            $footerWidth = $this->measureTextWidth($fontPath, 9, $footer);
            $this->drawText($image, $fontPath, 9, $canvasWidth - 44 - $footerWidth, $canvasHeight - 16, $mutedColor, $footer);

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
            'width' => $canvasWidth,
            'height' => $canvasHeight,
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
     * Render a clean horizontal bar chart for long Vietnamese project/supplier/subcontractor names
     * with full VND values displayed neatly beside each bar.
     *
     * @param  array<int, string>  $labels
     * @param  array{name: string, values: array<int, float>, rgb: array{0: int, 1: int, 2: int}}  $series
     */
    private function renderHorizontalBarChart(
        GdImage $image,
        ?string $fontPath,
        int $canvasWidth,
        int $plotTop,
        int $plotBottom,
        array $labels,
        array $series,
        bool $isVndUnit,
        int $gridColor,
        int $axisColor,
        int $titleColor,
        int $mutedColor
    ): void {
        [$minVal, $maxVal, $step] = $this->computeNiceValueRange([$series]);

        // Measure wrapped labels and full value labels to size left/right margins dynamically.
        $wrappedLabels = [];
        $maxLabelWidthPx = 0;
        foreach ($labels as $label) {
            $lines = $this->wrapText($label, 38, 2);
            $wrappedLabels[] = $lines;
            foreach ($lines as $line) {
                $maxLabelWidthPx = max($maxLabelWidthPx, $this->measureTextWidth($fontPath, 10, $line));
            }
        }

        $maxValWidthPx = 0;
        foreach ($series['values'] as $v) {
            $formattedVal = $this->formatNumber($v, $isVndUnit);
            $maxValWidthPx = max($maxValWidthPx, $this->measureTextWidth($fontPath, 10, $formattedVal));
        }

        $plotLeft = max(210, min(460, 44 + $maxLabelWidthPx + 18));
        $plotRight = $canvasWidth - max(140, $maxValWidthPx + 36);
        if ($plotRight - $plotLeft < 260) {
            $plotLeft = 360;
            $plotRight = $canvasWidth - 180;
        }

        $axisY = $plotBottom - 24;
        $range = max(0.0001, $maxVal - $minVal);
        $ticks = max(1, (int) round($range / $step));

        // Vertical gridlines + X-axis tick labels
        for ($i = 0; $i <= $ticks; $i++) {
            $val = $minVal + $i * $step;
            $x = $this->valueToX($val, $minVal, $maxVal, $plotLeft, $plotRight);
            imageline($image, $x, $plotTop, $x, $axisY, $i === 0 ? $axisColor : $gridColor);

            $tickLabel = $this->formatNumber($val, false);
            $tw = $this->measureTextWidth($fontPath, 8, $tickLabel);
            $this->drawText($image, $fontPath, 8, $x - (int) floor($tw / 2), $axisY + 18, $mutedColor, $tickLabel);
        }

        // Bottom X-axis line
        imageline($image, $plotLeft, $axisY, $plotRight, $axisY, $axisColor);

        $zeroX = $this->valueToX(0.0, $minVal, $maxVal, $plotLeft, $plotRight);
        if ($minVal < 0.0 && $maxVal > 0.0) {
            imageline($image, $zeroX, $plotTop, $zeroX, $axisY, $axisColor);
        }

        $count = count($labels);
        $usableHeight = max(1, $axisY - $plotTop);
        $rowSlot = $usableHeight / max(1, $count);
        $barHeight = (int) max(16, min(28, $rowSlot * 0.54));

        foreach ($labels as $i => $label) {
            $val = $series['values'][$i] ?? 0.0;
            $centerY = (int) round($plotTop + ($i + 0.5) * $rowSlot);
            $y1 = $centerY - (int) floor($barHeight / 2);
            $y2 = $y1 + $barHeight;

            $valX = $this->valueToX($val, $minVal, $maxVal, $plotLeft, $plotRight);
            $x1 = min($zeroX, $valX);
            $x2 = max($zeroX, $valX);
            if ($x2 === $x1) {
                $x2 = min($plotRight, $x1 + 3);
            }

            $rgb = $val < 0 ? [239, 68, 68] : self::PALETTE[$i % count(self::PALETTE)];
            $barColor = $this->alloc($image, $rgb[0], $rgb[1], $rgb[2]);
            imagefilledrectangle($image, $x1, $y1, $x2, $y2, $barColor);

            // Full wrapped label on the left (right-aligned to plotLeft - 14)
            $lines = $wrappedLabels[$i];
            $lineHeight = 15;
            $totalTextH = count($lines) * $lineHeight;
            $startLineY = $centerY - (int) floor($totalTextH / 2) + 11;
            foreach ($lines as $lIdx => $lineText) {
                $lw = $this->measureTextWidth($fontPath, 10, $lineText);
                $this->drawText(
                    $image,
                    $fontPath,
                    10,
                    max(24, $plotLeft - 14 - $lw),
                    $startLineY + $lIdx * $lineHeight,
                    $titleColor,
                    $lineText
                );
            }

            // Full VND value beside bar tip
            $formatted = $this->formatNumber($val, $isVndUnit);
            $vw = $this->measureTextWidth($fontPath, 10, $formatted);
            $valTextX = $val >= 0 ? ($x2 + 10) : max($plotLeft + 4, $x1 - 10 - $vw);
            $this->drawText($image, $fontPath, 10, $valTextX, $centerY + 4, $titleColor, $formatted);
        }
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
        bool $isVndUnit,
        int $gridColor,
        int $axisColor,
        int $titleColor,
        int $mutedColor
    ): void {
        [$minVal, $maxVal, $step] = $this->computeNiceValueRange([$series]);
        $plot['left'] = $this->computeDynamicLeftMargin($fontPath, $minVal, $maxVal, $step, $plot['left']);
        $zeroY = $this->drawCartesianGrid($image, $fontPath, $plot, $minVal, $maxVal, $step, $gridColor, $axisColor, $mutedColor);

        $count = count($labels);
        $plotWidth = $plot['right'] - $plot['left'];
        $slotWidth = $plotWidth / max(1, $count);
        $barWidth = (int) max(14, min(68, $slotWidth * 0.56));
        $maxLineChars = max(10, (int) floor($slotWidth / 7.5));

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

            // Value label (full VND number)
            $formatted = $this->formatNumber($val, $isVndUnit);
            $valFontSize = mb_strlen($formatted, 'UTF-8') > 11 ? 8 : 9;
            $vw = $this->measureTextWidth($fontPath, $valFontSize, $formatted);
            $valTextY = $val >= 0 ? max($plot['top'] - 4, $yTop - 7) : min($plot['bottom'] + 14, $yBottom + 14);
            $this->drawText($image, $fontPath, $valFontSize, $centerX - (int) floor($vw / 2), $valTextY, $titleColor, $formatted);

            // Wrapped X-axis label (no aggressive truncation)
            $wrapped = $this->wrapText($label, $maxLineChars, 3);
            foreach ($wrapped as $lIdx => $lineText) {
                $lw = $this->measureTextWidth($fontPath, 9, $lineText);
                $this->drawText($image, $fontPath, 9, $centerX - (int) floor($lw / 2), $plot['bottom'] + 22 + $lIdx * 15, $mutedColor, $lineText);
            }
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
        bool $isVndUnit,
        int $gridColor,
        int $axisColor,
        int $titleColor,
        int $mutedColor
    ): void {
        [$minVal, $maxVal, $step] = $this->computeNiceValueRange($seriesList);
        $plot['left'] = $this->computeDynamicLeftMargin($fontPath, $minVal, $maxVal, $step, $plot['left']);
        $zeroY = $this->drawCartesianGrid($image, $fontPath, $plot, $minVal, $maxVal, $step, $gridColor, $axisColor, $mutedColor);

        $count = count($labels);
        $seriesCount = count($seriesList);
        $plotWidth = $plot['right'] - $plot['left'];
        $groupWidth = $plotWidth / max(1, $count);
        $usableGroupWidth = $groupWidth * 0.74;
        $barGap = 4;
        $barWidth = (int) max(8, min(36, ($usableGroupWidth - ($seriesCount - 1) * $barGap) / max(1, $seriesCount)));
        $totalBarsWidth = $seriesCount * $barWidth + ($seriesCount - 1) * $barGap;
        $maxLineChars = max(10, (int) floor($groupWidth / 7.5));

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
                    $formatted = $this->formatNumber($val, false);
                    $vw = $this->measureTextWidth($fontPath, 8, $formatted);
                    $barCenterX = (int) floor(($x1 + $x2) / 2);
                    $valTextY = $val >= 0 ? max($plot['top'] - 4, $yTop - 6) : min($plot['bottom'] + 13, $yBottom + 13);
                    $this->drawText($image, $fontPath, 8, $barCenterX - (int) floor($vw / 2), $valTextY, $titleColor, $formatted);
                }
            }

            $wrapped = $this->wrapText($label, $maxLineChars, 3);
            foreach ($wrapped as $lIdx => $lineText) {
                $lw = $this->measureTextWidth($fontPath, 9, $lineText);
                $this->drawText($image, $fontPath, 9, $groupCenterX - (int) floor($lw / 2), $plot['bottom'] + 22 + $lIdx * 15, $mutedColor, $lineText);
            }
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
        bool $isVndUnit,
        int $gridColor,
        int $axisColor,
        int $titleColor,
        int $mutedColor
    ): void {
        [$minVal, $maxVal, $step] = $this->computeNiceValueRange($seriesList);
        $plot['left'] = $this->computeDynamicLeftMargin($fontPath, $minVal, $maxVal, $step, $plot['left']);
        $this->drawCartesianGrid($image, $fontPath, $plot, $minVal, $maxVal, $step, $gridColor, $axisColor, $mutedColor);

        $count = count($labels);
        $plotWidth = $plot['right'] - $plot['left'];
        $stepX = $count > 1 ? ($plotWidth / ($count - 1)) : 0.0;
        $white = $this->alloc($image, 255, 255, 255);
        $maxLineChars = max(10, (int) floor(($plotWidth / max(1, $count)) / 7.5));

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
                    $formatted = $this->formatNumber($val, false);
                    $vw = $this->measureTextWidth($fontPath, 8, $formatted);
                    $this->drawText($image, $fontPath, 8, $px - (int) floor($vw / 2), max($plot['top'] - 4, $py - 11), $titleColor, $formatted);
                }
            }
        }

        // Wrapped X-axis labels
        foreach ($labels as $i => $label) {
            $x = $count === 1
                ? (int) round($plot['left'] + $plotWidth / 2)
                : (int) round($plot['left'] + $i * $stepX);
            $wrapped = $this->wrapText($label, $maxLineChars, 3);
            foreach ($wrapped as $lIdx => $lineText) {
                $lw = $this->measureTextWidth($fontPath, 9, $lineText);
                $this->drawText($image, $fontPath, 9, $x - (int) floor($lw / 2), $plot['bottom'] + 22 + $lIdx * 15, $mutedColor, $lineText);
            }
        }
    }

    /**
     * @param  array<int, string>  $labels
     * @param  array{name: string, values: array<int, float>, rgb: array{0: int, 1: int, 2: int}}  $series
     */
    private function renderPieChart(
        GdImage $image,
        ?string $fontPath,
        int $canvasWidth,
        int $canvasHeight,
        int $plotTop,
        array $labels,
        array $series,
        bool $isVndUnit,
        int $titleColor,
        int $mutedColor
    ): void {
        $positiveValues = array_map(static fn (float $v): float => max(0.0, $v), $series['values']);
        $total = array_sum($positiveValues);

        $centerX = 250;
        $centerY = (int) round(($plotTop + $canvasHeight - 44) / 2);
        $diameter = 320;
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
        imagefilledellipse($image, $centerX, $centerY, 150, 150, $white);
        $totalLabel = 'Tổng';
        $totalVal = $this->formatNumber($total, false);
        $totalFontSize = mb_strlen($totalVal, 'UTF-8') > 11 ? 9 : (mb_strlen($totalVal, 'UTF-8') > 8 ? 11 : 12);
        $tlw = $this->measureTextWidth($fontPath, 10, $totalLabel);
        $tvw = $this->measureTextWidth($fontPath, $totalFontSize, $totalVal);
        $this->drawText($image, $fontPath, 10, $centerX - (int) floor($tlw / 2), $centerY - 6, $mutedColor, $totalLabel);
        $this->drawText($image, $fontPath, $totalFontSize, $centerX - (int) floor($tvw / 2), $centerY + 14, $titleColor, $totalVal);

        // Right-side legend with full wrapped names & full VND amounts
        $legendX = 460;
        $rowStep = 40;
        $visibleSlices = array_slice($slices, 0, 16);
        $legendY = max($plotTop + 18, $centerY - (int) floor((count($visibleSlices) * $rowStep) / 2));

        foreach ($visibleSlices as $idx => $slice) {
            $y = $legendY + $idx * $rowStep;
            $swatchColor = $this->alloc($image, $slice['rgb'][0], $slice['rgb'][1], $slice['rgb'][2]);
            imagefilledrectangle($image, $legendX, $y - 11, $legendX + 14, $y + 3, $swatchColor);

            $detail = sprintf('%s (%.1f%%)', $this->formatNumber($slice['value'], $isVndUnit), $slice['pct']);
            $dw = $this->measureTextWidth($fontPath, 10, $detail);
            $this->drawText($image, $fontPath, 10, $canvasWidth - 44 - $dw, $y, $mutedColor, $detail);

            $nameLines = $this->wrapText($slice['label'], 38, 2);
            foreach ($nameLines as $lIdx => $nLine) {
                $this->drawText($image, $fontPath, 10, $legendX + 24, $y + $lIdx * 15, $titleColor, $nLine);
            }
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
        int $canvasWidth,
        int $textColor
    ): void {
        $cursorX = $startX;
        foreach ($seriesList as $series) {
            $swatch = $this->alloc($image, $series['rgb'][0], $series['rgb'][1], $series['rgb'][2]);
            imagefilledrectangle($image, $cursorX, $y - 10, $cursorX + 12, $y + 2, $swatch);
            $name = $this->truncate($series['name'], 60);
            $this->drawText($image, $fontPath, 10, $cursorX + 18, $y, $textColor, $name);
            $cursorX += 18 + $this->measureTextWidth($fontPath, 10, $name) + 22;
            if ($cursorX > $canvasWidth - 120) {
                break;
            }
        }
    }

    /**
     * Draw horizontal gridlines, Y-axis tick labels with nice rounded steps, and return the Y coordinate of the 0 baseline.
     *
     * @param  array{left: int, top: int, right: int, bottom: int}  $plot
     */
    private function drawCartesianGrid(
        GdImage $image,
        ?string $fontPath,
        array $plot,
        float $minVal,
        float $maxVal,
        float $step,
        int $gridColor,
        int $axisColor,
        int $mutedColor
    ): int {
        $range = max(0.0001, $maxVal - $minVal);
        $ticks = max(1, (int) round($range / max(0.0001, $step)));

        for ($i = 0; $i <= $ticks; $i++) {
            $val = $minVal + $step * $i;
            $y = $this->valueToY($val, $minVal, $maxVal, $plot['top'], $plot['bottom']);

            imageline($image, $plot['left'], $y, $plot['right'], $y, $i === 0 ? $axisColor : $gridColor);

            $tickLabel = $this->formatNumber($val, false);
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
     * Compute clean human-readable axis range [niceMin, niceMax, niceStep] using 1, 2, 2.5, 5 × 10^n steps.
     *
     * @param  array<int, array{name: string, values: array<int, float>, rgb: array{0: int, 1: int, 2: int}}>  $seriesList
     * @return array{0: float, 1: float, 2: float}
     */
    private function computeNiceValueRange(array $seriesList, int $targetTicks = 5): array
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
            return [0.0, 5.0, 1.0];
        }

        $rawRange = max(0.0001, $max - $min);
        $step = $this->niceStep($rawRange / max(1, $targetTicks));

        $niceMax = $max > 0.0 ? ceil($max / $step) * $step : 0.0;
        if ($max > 0.0 && $niceMax < $max * 1.05) {
            $niceMax += $step;
        }

        $niceMin = $min < 0.0 ? floor($min / $step) * $step : 0.0;
        if ($min < 0.0 && $niceMin > $min * 1.05) {
            $niceMin -= $step;
        }

        return [$niceMin, $niceMax, $step];
    }

    private function niceStep(float $roughStep): float
    {
        if ($roughStep <= 0.0) {
            return 1.0;
        }

        $exponent = floor(log10($roughStep));
        $magnitude = 10 ** $exponent;
        $fraction = $roughStep / $magnitude;

        $niceFraction = match (true) {
            $fraction <= 1.0 => 1.0,
            $fraction <= 2.0 => 2.0,
            $fraction <= 2.5 => 2.5,
            $fraction <= 5.0 => 5.0,
            default => 10.0,
        };

        return $niceFraction * $magnitude;
    }

    private function computeDynamicLeftMargin(?string $fontPath, float $minVal, float $maxVal, float $step, int $minMargin): int
    {
        $range = max(0.0001, $maxVal - $minVal);
        $ticks = max(1, (int) round($range / max(0.0001, $step)));
        $maxTickWidth = 0;

        for ($i = 0; $i <= $ticks; $i++) {
            $label = $this->formatNumber($minVal + $step * $i, false);
            $maxTickWidth = max($maxTickWidth, $this->measureTextWidth($fontPath, 9, $label));
        }

        return max($minMargin, min(220, $maxTickWidth + 32));
    }

    private function valueToX(float $value, float $minVal, float $maxVal, int $left, int $right): int
    {
        $range = max(0.0001, $maxVal - $minVal);
        $ratio = ($value - $minVal) / $range;

        return (int) round($left + $ratio * ($right - $left));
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

    private function isVndUnit(string $unit): bool
    {
        $clean = trim($unit);
        if ($clean === '') {
            return false;
        }

        return preg_match('/^(vnđ|vnd|đ|đồng)$/iu', $clean) === 1;
    }

    private function formatNumber(float $value, bool $appendVndSuffix = false): string
    {
        $suffix = $appendVndSuffix ? ' đ' : '';

        if (abs($value - round($value)) < 0.001) {
            return number_format((float) round($value), 0, ',', '.').$suffix;
        }

        return $this->trimDecimal(number_format($value, 2, ',', '.')).$suffix;
    }

    /**
     * Wrap Vietnamese text cleanly by word boundaries into at most $maxLines lines.
     *
     * @return array<int, string>
     */
    private function wrapText(string $text, int $maxCharsPerLine, int $maxLines = 2): array
    {
        $clean = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($clean === '' || mb_strlen($clean, 'UTF-8') <= $maxCharsPerLine) {
            return [$clean];
        }

        $words = preg_split('/\s+/u', $clean) ?: [$clean];
        $lines = [];
        $current = '';

        foreach ($words as $word) {
            if ($current === '') {
                $current = $word;
            } elseif (mb_strlen($current.' '.$word, 'UTF-8') <= $maxCharsPerLine) {
                $current .= ' '.$word;
            } else {
                $lines[] = $current;
                $current = $word;
            }
        }

        if ($current !== '') {
            $lines[] = $current;
        }

        if (count($lines) <= $maxLines) {
            return $lines;
        }

        $kept = array_slice($lines, 0, $maxLines - 1);
        $overflow = implode(' ', array_slice($lines, $maxLines - 1));
        $kept[] = $this->truncate($overflow, max($maxCharsPerLine + 4, 24));

        return $kept;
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
