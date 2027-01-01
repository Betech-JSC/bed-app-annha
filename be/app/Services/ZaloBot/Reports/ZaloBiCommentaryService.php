<?php

declare(strict_types=1);

namespace App\Services\ZaloBot\Reports;

/**
 * Deterministic, zero-latency CFO analytical commentary builder for Zalo BI dashboards.
 *
 * Produces a concise 4-part Vietnamese plain-text analysis directly from a verified BI `$spec`
 * so `/bc <preset>` commands and fallback paths ALWAYS deliver meaningful executive insights
 * below the chart image (never repeating the 1-line photo caption).
 */
class ZaloBiCommentaryService
{
    private const MAX_COMMENTARY_CHARS = 1400;

    /**
     * Build structured 4-part Vietnamese executive commentary for a preset or custom BI dashboard spec.
     *
     * @param  array<string, mixed>  $spec
     */
    public function buildForSpec(string $reportType, array $spec): string
    {
        $type = strtolower(trim($reportType));
        $title = $this->cleanText((string) ($spec['title'] ?? 'Báo cáo quản trị BI'));
        $periodLabel = $this->cleanText((string) ($spec['period_label'] ?? ''));

        /** @var array<int, array<string, mixed>> $kpis */
        $kpis = is_array($spec['kpis'] ?? null) ? array_values(array_filter($spec['kpis'], 'is_array')) : [];
        /** @var array<string, mixed> $callout */
        $callout = is_array($spec['callout'] ?? null) ? $spec['callout'] : [];
        /** @var array<string, mixed> $table */
        $table = is_array($spec['table'] ?? null) ? $spec['table'] : [];
        /** @var array<int, array<string, mixed>> $charts */
        $charts = is_array($spec['charts'] ?? null) ? array_values(array_filter($spec['charts'], 'is_array')) : [];

        $headline = $this->buildHeadline($type, $title, $periodLabel, $callout, $kpis, $table, $charts);
        $analysisBullets = $this->buildAnalysisBullets($type, $kpis, $table, $charts);
        $riskBullets = $this->buildRiskBullets($type, $callout, $kpis);
        $actionBullets = $this->buildActionBullets($type, $callout, $kpis);

        $sections = [];
        $sections[] = "📌 Điểm nhấn chính: {$headline}";

        if ($analysisBullets !== []) {
            $sections[] = "📊 Phân tích trọng tâm:\n".implode("\n", array_map(
                static fn (string $line): string => "• {$line}",
                array_slice($analysisBullets, 0, 4)
            ));
        }

        if ($riskBullets !== []) {
            $sections[] = "⚠️ Cảnh báo & lưu ý:\n".implode("\n", array_map(
                static fn (string $line): string => "• {$line}",
                array_slice($riskBullets, 0, 2)
            ));
        }

        if ($actionBullets !== []) {
            $sections[] = "🎯 Đề xuất hành động:\n".implode("\n", array_map(
                static fn (string $line): string => "• {$line}",
                array_slice($actionBullets, 0, 2)
            ));
        }

        $text = trim(implode("\n\n", $sections));
        if (mb_strlen($text, 'UTF-8') > self::MAX_COMMENTARY_CHARS) {
            $text = rtrim(mb_substr($text, 0, self::MAX_COMMENTARY_CHARS - 3, 'UTF-8')).'...';
        }

        return $text;
    }

    /**
     * Build commentary for an ad-hoc/custom dashboard spec without a specific preset type.
     *
     * @param  array<string, mixed>  $spec
     */
    public function buildGenericFromSpec(array $spec): string
    {
        return $this->buildForSpec('custom', $spec);
    }

    /**
     * Synthesize a non-duplicative executive takeaway headline (never copying $callout['text'] verbatim).
     *
     * @param  array<string, mixed>  $callout
     * @param  array<int, array<string, mixed>>  $kpis
     * @param  array<string, mixed>  $table
     * @param  array<int, array<string, mixed>>  $charts
     */
    private function buildHeadline(
        string $type,
        string $title,
        string $periodLabel,
        array $callout,
        array $kpis,
        array $table,
        array $charts
    ): string {
        $periodSuffix = $this->periodSuffix($periodLabel);
        $calloutTone = strtolower(trim((string) ($callout['tone'] ?? '')));
        $concentration = $this->extractTopConcentration($charts);

        if ($concentration !== null) {
            $topName = $concentration['top_name'];
            $topPct = $concentration['top_pct_label'];

            return match ($type) {
                'vanhanh' => "Cơ cấu chi phí vận hành{$periodSuffix} tập trung lớn nhất ở nhóm {$topName} ({$topPct}), cần bám sát định mức chi định kỳ.",
                'chiphi' => "Chi phí{$periodSuffix} tập trung cao nhất tại {$topName} ({$topPct} tỷ trọng), là trọng tâm tối ưu ngân sách.",
                'congno' => "Rủi ro công nợ{$periodSuffix} tập trung chủ yếu ở {$topName} ({$topPct}), cần ưu tiên xử lý sớm.",
                'dongtien' => "Biến động dòng tiền{$periodSuffix} chịu chi phối mạnh từ {$topName} ({$topPct}), cần giữ cân đối thanh khoản.",
                'duan' => "Tiến độ và giải ngân dự án{$periodSuffix} nổi bật tại hạng mục {$topName} ({$topPct}).",
                'kpi' => "Kết quả KPI{$periodSuffix} phân hóa rõ với trọng số cao tại {$topName} ({$topPct}).",
                default => "Tỷ trọng trọng yếu{$periodSuffix} tập trung vào {$topName} ({$topPct}), chi phối kết quả chung của {$title}.",
            };
        }

        // Synthesize from highlighted KPI status/margin without echoing callout text verbatim.
        foreach ($kpis as $kpi) {
            if (($kpi['highlight'] ?? false) === true) {
                $label = $this->cleanText((string) ($kpi['label'] ?? ''));
                $value = $this->cleanText((string) ($kpi['value'] ?? ''));
                $statusLabel = $this->cleanText((string) ($kpi['status_label'] ?? ''));
                if ($label !== '' && $value !== '') {
                    $toneNote = match (true) {
                        $statusLabel !== '' => " ở ngưỡng {$statusLabel}",
                        $calloutTone === 'negative' => ' đang ở vùng cảnh báo cao',
                        $calloutTone === 'warning' => ' cần theo dõi sát biến động',
                        default => ' duy trì ổn định',
                    };

                    return "Trọng tâm điều hành{$periodSuffix}: {$label} ghi nhận {$value}{$toneNote}.";
                }
            }
        }

        $topTable = $this->extractTopTableInsight($table);
        if ($topTable !== null) {
            return "Trọng tâm{$periodSuffix} nghiêng về {$topTable['name']} ({$topTable['col_label']}: {$topTable['val']}).";
        }

        return match ($type) {
            'taichinh' => "Cân đối doanh thu, chi phí và biên lợi nhuận thực tế{$periodSuffix} cần kiểm soát chặt các khoản phải trả.",
            'congno' => "Cần ưu tiên thu hồi công nợ phải thu trọng yếu và cân đối lịch trả đối tác{$periodSuffix}.",
            'dongtien' => "Dòng tiền thực thu — thực chi và tồn quỹ{$periodSuffix} là cơ sở điều phối lịch giải ngân kỳ tới.",
            'duan' => "Đánh giá chênh lệch dự toán — thực chi và tiến độ thi công dự án{$periodSuffix}.",
            'kpi' => "Đánh giá mức độ hoàn thành mục tiêu KPI và các đầu việc dưới ngưỡng{$periodSuffix}.",
            'chiphi' => "Phân tích mức độ tập trung và biến động chi phí theo nhóm{$periodSuffix}.",
            'vanhanh' => "Chi phí vận hành công ty (loại trừ chi phí dự án và bảng lương){$periodSuffix} cần theo dõi sát cơ cấu định phí và phiếu chờ duyệt.",
            default => "Tổng hợp tín hiệu điều hành trọng yếu cho {$title}{$periodSuffix}.",
        };
    }

    /**
     * Synthesize non-duplicative analytical bullets (concentration %, period variance drivers,
     * table rankings, pending approval/payables impact) instead of echoing the 4 KPI cards verbatim.
     *
     * @param  array<int, array<string, mixed>>  $kpis
     * @param  array<string, mixed>  $table
     * @param  array<int, array<string, mixed>>  $charts
     * @return array<int, string>
     */
    private function buildAnalysisBullets(string $type, array $kpis, array $table, array $charts): array
    {
        $bullets = [];

        // 1. Category / project concentration from charts
        $concentration = $this->extractTopConcentration($charts);
        if ($concentration !== null) {
            $line = "Mức độ tập trung: {$concentration['top_name']} chiếm {$concentration['top_pct_label']} tổng cơ cấu ({$concentration['top_value_label']})";
            if ($concentration['second_name'] !== null) {
                $line .= ", theo sau là {$concentration['second_name']} ({$concentration['second_pct_label']}; Top 2 chiếm {$concentration['top2_pct_label']})";
            }
            $bullets[] = $line.'.';
        }

        // 2. Period-over-period variance driver from multi-point chart series
        $variance = $this->extractPeriodVariance($charts);
        if ($variance !== null) {
            $bullets[] = $variance;
        }

        // 3. Table driver / ranking insight
        $tableInsights = $this->extractTableInsights($table);
        foreach ($tableInsights as $insight) {
            $bullets[] = $insight;
        }

        // 4. Pending approval / payables / margin impact derived selectively from KPIs
        foreach ($kpis as $kpi) {
            $label = $this->cleanText((string) ($kpi['label'] ?? ''));
            $value = $this->cleanText((string) ($kpi['value'] ?? ''));
            $unit = $this->cleanText((string) ($kpi['unit'] ?? ''));
            $delta = $this->cleanText((string) ($kpi['delta'] ?? ''));
            if ($label === '' || $value === '') {
                continue;
            }

            $lowerLabel = mb_strtolower($label, 'UTF-8');
            $lowerDelta = mb_strtolower($delta, 'UTF-8');
            $lowerUnit = mb_strtolower($unit, 'UTF-8');

            if (str_contains($lowerLabel, 'chờ duyệt') || str_contains($lowerLabel, 'pending')) {
                if (! preg_match('/^0(\s|$|đ|%)/u', $value)) {
                    $extra = $unit !== '' ? " ({$unit})" : '';
                    $bullets[] = "Tác động hồ sơ chờ duyệt: {$value}{$extra} chưa hạch toán chính thức, cần dự trù ngân sách khi phê duyệt.";
                }
                continue;
            }

            if (
                str_contains($lowerUnit, 'biên')
                || str_contains($lowerDelta, 'nợ phải chi')
                || str_contains($lowerDelta, 'công nợ')
            ) {
                $parts = array_values(array_filter([$unit, $delta], static fn (string $s): bool => $s !== '' && $s !== '—'));
                if ($parts !== []) {
                    $bullets[] = "Áp lực biên & nghĩa vụ chi: {$label} ({$value}) chịu tác động trực tiếp từ ".implode(' và ', array_slice($parts, 0, 2)).'.';
                }
            }
        }

        // 5. Minimal fallback if spec had neither charts nor rich table/impact KPIs
        if ($bullets === [] && $kpis !== []) {
            $first = $kpis[0];
            $label = $this->cleanText((string) ($first['label'] ?? ''));
            $value = $this->cleanText((string) ($first['value'] ?? ''));
            if ($label !== '' && $value !== '') {
                $bullets[] = "Chỉ số nền cần theo dõi tiếp là {$label} ({$value}); đối chiếu bảng chi tiết trên ảnh để xác định nguyên nhân gốc.";
            }
        }

        if ($bullets === [] && $type === 'vanhanh') {
            $bullets[] = 'Dữ liệu chỉ tổng hợp chi phí vận hành công ty (project_id = NULL), đã tách riêng chi phí công trình và bảng lương nhân sự.';
        }

        return array_values(array_unique($bullets));
    }

    /**
     * @param  array<string, mixed>  $callout
     * @param  array<int, array<string, mixed>>  $kpis
     * @return array<int, string>
     */
    private function buildRiskBullets(string $type, array $callout, array $kpis): array
    {
        $risks = [];
        $calloutTone = strtolower(trim((string) ($callout['tone'] ?? '')));

        foreach ($kpis as $kpi) {
            $label = $this->cleanText((string) ($kpi['label'] ?? ''));
            $value = $this->cleanText((string) ($kpi['value'] ?? ''));
            $statusTone = strtolower(trim((string) ($kpi['status_tone'] ?? '')));
            $statusLabel = $this->cleanText((string) ($kpi['status_label'] ?? ''));
            $trend = strtolower(trim((string) ($kpi['trend'] ?? '')));
            $goodDir = strtolower(trim((string) ($kpi['good_direction'] ?? 'up')));
            $delta = $this->cleanText((string) ($kpi['delta'] ?? ''));

            if ($label === '' || $value === '') {
                continue;
            }

            if (in_array($statusTone, ['negative', 'warning'], true)) {
                $tag = $statusLabel !== '' ? " ({$statusLabel})" : '';
                $extra = $delta !== '' && $delta !== $value ? " — {$delta}" : '';
                $risks[] = "{$label} ở mức {$value}{$tag}{$extra}, cần theo dõi sát.";
            } elseif (
                ($trend === 'down' && $goodDir === 'up')
                || ($trend === 'up' && $goodDir === 'down')
            ) {
                $extra = $delta !== '' && $delta !== $value ? " ({$delta})" : '';
                $risks[] = "{$label} biến động bất lợi ở mức {$value}{$extra}.";
            }
        }

        if ($risks === []) {
            if (in_array($calloutTone, ['negative', 'warning'], true)) {
                $risks[] = 'Một số chỉ tiêu đang ở ngưỡng cảnh báo, cần rà soát chi tiết bảng số liệu đính kèm.';
            } else {
                $risks[] = match ($type) {
                    'taichinh' => 'Cần tiếp tục đối chiếu công nợ NCC/NTP và các phiếu chi chờ duyệt để bảo toàn biên lợi nhuận thực tế.',
                    'congno' => 'Theo dõi sát tiến độ thanh toán của các hợp đồng còn dư nợ lớn để tránh hụt dòng tiền thi công.',
                    'dongtien' => 'Duy trì cân đối lịch thu theo giai đoạn và lịch giải ngân nhà thầu phụ/vật tư trong tháng tới.',
                    'duan' => 'Kiểm soát chặt các nhóm chi phí đã sử dụng trên 80% dự toán và các lỗi/rủi ro đang mở.',
                    'kpi' => 'Rà soát sớm các KPI đang thực hiện có tỷ lệ hoàn thành dưới 80% trước kỳ chốt đánh giá.',
                    'chiphi' => 'Rà soát nhóm chi phí chiếm tỷ trọng cao nhất để kiểm soát định mức vật tư và nhân công.',
                    'vanhanh' => 'Theo dõi nguy cơ tăng định phí văn phòng/OPEX ngoài dự kiến và các phiếu chi vận hành chờ duyệt cuối kỳ.',
                    default => 'Chưa ghi nhận cảnh báo vượt ngưỡng nghiêm trọng trong dữ liệu hiện có; cần theo dõi định kỳ.',
                };
            }
        }

        return array_values(array_unique($risks));
    }

    /**
     * @param  array<string, mixed>  $callout
     * @param  array<int, array<string, mixed>>  $kpis
     * @return array<int, string>
     */
    private function buildActionBullets(string $type, array $callout, array $kpis): array
    {
        $calloutTone = strtolower(trim((string) ($callout['tone'] ?? '')));
        $hasNegative = $calloutTone === 'negative';

        foreach ($kpis as $kpi) {
            if (strtolower(trim((string) ($kpi['status_tone'] ?? ''))) === 'negative') {
                $hasNegative = true;
                break;
            }
        }

        return match ($type) {
            'taichinh' => $hasNegative
                ? [
                    'Ưu tiên đôn đốc thu hồi công nợ khách hàng và rà soát lại các khoản chi/nợ NCC-NTP trọng yếu ngay trong tuần.',
                    'Tách rõ các hạng mục phát sinh chưa nghiệm thu để lập phụ lục thu hồi kịp thời.',
                ]
                : [
                    'Duy trì kỷ luật kiểm soát chi phí theo dự toán và bám sát lịch thu đợt tiếp theo.',
                ],
            'congno' => [
                'Tập trung thu hồi Top 3 dự án có dư nợ phải thu khách hàng lớn nhất trước kỳ giải ngân.',
                'Lập lịch thanh toán cuốn chiếu cho nhà thầu phụ và NCC theo dòng tiền thực thu.',
            ],
            'dongtien' => $hasNegative
                ? [
                    'Rà soát ngay các đợt thanh toán khách hàng đến hạn và giãn lịch chi chưa cấp bách để dương dòng tiền ròng.',
                ]
                : [
                    'Giữ mức đệm tồn quỹ an toàn và đối chiếu kế hoạch giải ngân vật tư/thầu phụ tháng tới.',
                ],
            'duan' => $hasNegative
                ? [
                    'Làm việc ngay với chỉ huy trưởng về các nhóm chi phí vượt dự toán hoặc hạng mục chậm tiến độ (SPI/CPI < 1).',
                ]
                : [
                    'Tiếp tục bám sát khối lượng nghiệm thu theo tiến độ để tối ưu vòng quay vốn dự án.',
                ],
            'kpi' => [
                'Ưu tiên hỗ trợ và chốt mốc hành động tuần cho các KPI dưới 80% mục tiêu.',
            ],
            'chiphi' => [
                'Kiểm tra đơn giá và khối lượng thực xuất tại nhóm chi phí tăng mạnh nhất so với kỳ trước.',
            ],
            'vanhanh' => $hasNegative
                ? [
                    'Rà soát ngay nhóm chi phí vận hành chiếm tỷ trọng cao nhất và siết hạn mức các khoản chi định kỳ ngoài kế hoạch.',
                    'Kiểm tra chứng từ các phiếu chi vận hành đang chờ duyệt trước khi giải ngân.',
                ]
                : [
                    'Đối chiếu định kỳ các khoản định phí (mặt bằng, hành chính, phần mềm) và xử lý dứt điểm phiếu chi vận hành chờ duyệt.',
                ],
            default => [
                'Đối chiếu chi tiết từng hạng mục trên bảng số liệu và gõ yêu cầu đào sâu theo mã dự án/đối tác nếu cần.',
            ],
        };
    }

    /**
     * Extract top-1 / top-2 concentration % from breakdown charts (donut_kpi, donut, pie, horizontal_bar, bar).
     *
     * @param  array<int, array<string, mixed>>  $charts
     * @return ?array{
     *     top_name: string,
     *     top_value_label: string,
     *     top_pct_label: string,
     *     second_name: ?string,
     *     second_pct_label: ?string,
     *     top2_pct_label: ?string
     * }
     */
    private function extractTopConcentration(array $charts): ?array
    {
        $preferredTypes = ['donut_kpi', 'donut', 'pie', 'horizontal_bar', 'bar'];
        $orderedCharts = [];
        foreach ($preferredTypes as $pt) {
            foreach ($charts as $chart) {
                if (strtolower(trim((string) ($chart['type'] ?? ''))) === $pt) {
                    $orderedCharts[] = $chart;
                }
            }
        }

        foreach ($orderedCharts as $chart) {
            $pairs = [];
            $unit = $this->cleanText((string) ($chart['unit'] ?? ''));

            if (is_array($chart['data'] ?? null) && $chart['data'] !== []) {
                foreach ($chart['data'] as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $name = $this->cleanText((string) ($item['name'] ?? $item['label'] ?? ''));
                    $val = (float) ($item['value'] ?? 0);
                    if ($name !== '' && $val > 0) {
                        $pairs[] = ['name' => $name, 'value' => $val];
                    }
                }
            } elseif (is_array($chart['labels'] ?? null) && is_array($chart['series'][0]['data'] ?? null)) {
                $labels = array_values($chart['labels']);
                $data = array_values($chart['series'][0]['data']);
                // Skip time-series labels (T01/2026, Q1, 2026-01...) for concentration calculation
                $looksChronological = isset($labels[0]) && preg_match('/^(T\d{1,2}\/\d{2,4}|Q[1-4]|\d{4}-\d{2}|Tháng\s+\d+)/iu', (string) $labels[0]) === 1;
                if ($looksChronological) {
                    continue;
                }

                $count = min(count($labels), count($data));
                for ($i = 0; $i < $count; $i++) {
                    $name = $this->cleanText((string) ($labels[$i] ?? ''));
                    $val = (float) ($data[$i] ?? 0);
                    if ($name !== '' && $val > 0) {
                        $pairs[] = ['name' => $name, 'value' => $val];
                    }
                }
            }

            if (count($pairs) < 2) {
                continue;
            }

            usort($pairs, static fn (array $a, array $b): int => $b['value'] <=> $a['value']);
            $total = array_sum(array_column($pairs, 'value'));
            if ($total <= 0) {
                continue;
            }

            $top = $pairs[0];
            $topPct = round(($top['value'] / $total) * 100, 1);
            $second = $pairs[1] ?? null;
            $secondPct = $second !== null ? round(($second['value'] / $total) * 100, 1) : null;
            $top2Pct = $secondPct !== null ? round($topPct + $secondPct, 1) : null;

            return [
                'top_name' => $top['name'],
                'top_value_label' => $this->formatChartValue($top['value'], $unit),
                'top_pct_label' => BiFormattingHelper::formatPercent($topPct, false, 1),
                'second_name' => $second !== null ? $second['name'] : null,
                'second_pct_label' => $secondPct !== null ? BiFormattingHelper::formatPercent($secondPct, false, 1) : null,
                'top2_pct_label' => $top2Pct !== null ? BiFormattingHelper::formatPercent($top2Pct, false, 1) : null,
            ];
        }

        return null;
    }

    /**
     * Extract period-over-period variance driver from chronological charts (line, combo, bar).
     *
     * @param  array<int, array<string, mixed>>  $charts
     */
    private function extractPeriodVariance(array $charts): ?string
    {
        foreach ($charts as $chart) {
            $chartType = strtolower(trim((string) ($chart['type'] ?? '')));
            if (! in_array($chartType, ['line', 'combo', 'bar', 'grouped_bar'], true)) {
                continue;
            }

            $labels = is_array($chart['labels'] ?? null) ? array_values($chart['labels']) : [];
            $seriesList = is_array($chart['series'] ?? null) ? array_values($chart['series']) : [];
            if (count($labels) < 2 || $seriesList === [] || ! is_array($seriesList[0]['data'] ?? null)) {
                continue;
            }

            $firstLabel = (string) ($labels[0] ?? '');
            $isChronological = in_array($chartType, ['line', 'combo'], true)
                || preg_match('/^(T\d{1,2}\/\d{2,4}|Q[1-4]|\d{4}-\d{2}|Tháng\s+\d+)/iu', $firstLabel) === 1;
            if (! $isChronological) {
                continue;
            }

            $data = array_values($seriesList[0]['data']);
            $seriesName = $this->cleanText((string) ($seriesList[0]['name'] ?? ($chart['title'] ?? 'Chỉ tiêu')));
            $count = min(count($labels), count($data));
            if ($count < 2) {
                continue;
            }

            $currVal = (float) ($data[$count - 1] ?? 0);
            $prevVal = (float) ($data[$count - 2] ?? 0);
            $currLabel = $this->cleanText((string) $labels[$count - 1]);
            $prevLabel = $this->cleanText((string) $labels[$count - 2]);

            $maxIdx = 0;
            $maxVal = (float) ($data[0] ?? 0);
            for ($i = 1; $i < $count; $i++) {
                if ((float) ($data[$i] ?? 0) > $maxVal) {
                    $maxVal = (float) $data[$i];
                    $maxIdx = $i;
                }
            }
            $peakLabel = $this->cleanText((string) $labels[$maxIdx]);

            if (abs($prevVal) > 0.0001) {
                $pct = round((($currVal - $prevVal) / abs($prevVal)) * 100, 1);
                $direction = $pct > 0 ? 'tăng' : ($pct < 0 ? 'giảm' : 'đi ngang');
                $pctText = BiFormattingHelper::formatPercent(abs($pct), false, 1);
                $peakNote = $peakLabel !== $currLabel ? " (đỉnh kỳ tại {$peakLabel})" : '';

                return "Xu hướng {$seriesName}: {$currLabel} {$direction} {$pctText} so với {$prevLabel}{$peakNote}.";
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $table
     * @return ?array{name: string, col_label: string, val: string}
     */
    private function extractTopTableInsight(array $table): ?array
    {
        $rows = is_array($table['rows'] ?? null) ? array_values($table['rows']) : [];
        $headers = is_array($table['headers'] ?? null) ? array_values($table['headers']) : [];

        if ($rows === [] || ! is_array($rows[0]) || count($rows[0]) < 2) {
            return null;
        }

        $firstRow = $rows[0];
        $name = $this->cleanText((string) ($firstRow[0] ?? ''));
        $val = $this->cleanText((string) ($firstRow[1] ?? ''));
        $colLabel = $this->cleanText((string) ($headers[1] ?? 'Giá trị'));

        if ($name === '' || $val === '' || str_starts_with(mb_strtolower($name, 'UTF-8'), 'chưa có')) {
            return null;
        }

        return [
            'name' => $name,
            'col_label' => $colLabel,
            'val' => $val,
        ];
    }

    /**
     * @param  array<string, mixed>  $table
     * @return array<int, string>
     */
    private function extractTableInsights(array $table): array
    {
        $insights = [];
        $rows = is_array($table['rows'] ?? null) ? array_values($table['rows']) : [];
        $headers = is_array($table['headers'] ?? null) ? array_values($table['headers']) : [];

        $validRows = array_values(array_filter($rows, function (mixed $row): bool {
            if (! is_array($row) || count($row) < 2) {
                return false;
            }
            $name = mb_strtolower($this->cleanText((string) ($row[0] ?? '')), 'UTF-8');

            return $name !== '' && ! str_starts_with($name, 'chưa có');
        }));

        if ($validRows === []) {
            return [];
        }

        $top = $validRows[0];
        $name = $this->cleanText((string) ($top[0] ?? ''));
        $val = $this->cleanText((string) ($top[1] ?? ''));
        $col1 = $this->cleanText((string) ($headers[1] ?? 'Giá trị'));
        $extraCol = '';
        if (isset($top[2]) && $this->cleanText((string) $top[2]) !== '' && $this->cleanText((string) $top[2]) !== '—') {
            $col2 = $this->cleanText((string) ($headers[2] ?? ''));
            $val2 = $this->cleanText((string) $top[2]);
            $extraCol = $col2 !== '' ? " ({$col2}: {$val2})" : " ({$val2})";
        }
        $insights[] = "Khoản mục dẫn đầu bảng: {$name} — {$col1} {$val}{$extraCol}.";

        if (count($validRows) >= 2) {
            $second = $validRows[1];
            $name2 = $this->cleanText((string) ($second[0] ?? ''));
            $val2 = $this->cleanText((string) ($second[1] ?? ''));
            if ($name2 !== '' && $val2 !== '') {
                $insights[] = "Đứng thứ hai là {$name2} ({$val2}); tổng cộng có ".count($validRows).' hạng mục trọng yếu trong bảng đối chiếu.';
            }
        }

        return $insights;
    }

    private function formatChartValue(float $value, string $unit): string
    {
        $lowerUnit = mb_strtolower($unit, 'UTF-8');
        if ($lowerUnit === 'vnđ' || $lowerUnit === 'vnd' || $lowerUnit === 'đ') {
            return BiFormattingHelper::formatVnd($value);
        }

        $formatted = BiFormattingHelper::formatNumber($value);

        return $unit !== '' ? "{$formatted} {$unit}" : $formatted;
    }

    private function periodSuffix(string $periodLabel): string
    {
        return $periodLabel !== '' ? " ({$periodLabel})" : '';
    }

    private function cleanText(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }
}
