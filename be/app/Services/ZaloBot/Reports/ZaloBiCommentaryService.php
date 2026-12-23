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

        $headline = $this->buildHeadline($type, $title, $periodLabel, $callout, $kpis);
        $analysisBullets = $this->buildAnalysisBullets($kpis, $table);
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
     * @param  array<string, mixed>  $callout
     * @param  array<int, array<string, mixed>>  $kpis
     */
    private function buildHeadline(
        string $type,
        string $title,
        string $periodLabel,
        array $callout,
        array $kpis
    ): string {
        $calloutText = $this->cleanText((string) ($callout['text'] ?? ''));
        if ($calloutText !== '') {
            return $calloutText;
        }

        // Prefer highlighted KPI if present, otherwise synthesize from first 2 KPIs.
        foreach ($kpis as $kpi) {
            if (($kpi['highlight'] ?? false) === true) {
                $label = $this->cleanText((string) ($kpi['label'] ?? ''));
                $value = $this->cleanText((string) ($kpi['value'] ?? ''));
                $delta = $this->cleanText((string) ($kpi['delta'] ?? ''));
                if ($label !== '' && $value !== '') {
                    $periodSuffix = $periodLabel !== '' ? " ({$periodLabel})" : '';
                    $deltaSuffix = $delta !== '' ? " [{$delta}]" : '';

                    return "{$label} đạt {$value}{$deltaSuffix}{$periodSuffix}.";
                }
            }
        }

        $parts = [];
        foreach (array_slice($kpis, 0, 2) as $kpi) {
            $label = $this->cleanText((string) ($kpi['label'] ?? ''));
            $value = $this->cleanText((string) ($kpi['value'] ?? ''));
            if ($label !== '' && $value !== '') {
                $parts[] = "{$label}: {$value}";
            }
        }

        if ($parts !== []) {
            $periodSuffix = $periodLabel !== '' ? " ({$periodLabel})" : '';

            return implode('; ', $parts)."{$periodSuffix}.";
        }

        return match ($type) {
            'taichinh' => "Tổng hợp doanh thu, chi phí và biên lợi nhuận{$this->periodSuffix($periodLabel)}.",
            'congno' => "Đối chiếu công nợ phải thu khách hàng và phải trả đối tác{$this->periodSuffix($periodLabel)}.",
            'dongtien' => "Theo dõi dòng tiền thực thu, thực chi và tồn quỹ{$this->periodSuffix($periodLabel)}.",
            'duan' => "Đánh giá dự toán, thực chi và tiến độ thi công dự án{$this->periodSuffix($periodLabel)}.",
            'kpi' => "Tổng hợp tỷ lệ hoàn thành mục tiêu KPI{$this->periodSuffix($periodLabel)}.",
            'chiphi' => "Phân tích cơ cấu và biến động chi phí theo nhóm{$this->periodSuffix($periodLabel)}.",
            default => "Tổng hợp số liệu trọng yếu cho {$title}{$this->periodSuffix($periodLabel)}.",
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $kpis
     * @param  array<string, mixed>  $table
     * @return array<int, string>
     */
    private function buildAnalysisBullets(array $kpis, array $table): array
    {
        $bullets = [];

        foreach (array_slice($kpis, 0, 4) as $kpi) {
            $label = $this->cleanText((string) ($kpi['label'] ?? ''));
            $value = $this->cleanText((string) ($kpi['value'] ?? ''));
            if ($label === '' || $value === '') {
                continue;
            }

            $details = [];
            $unit = $this->cleanText((string) ($kpi['unit'] ?? ''));
            $delta = $this->cleanText((string) ($kpi['delta'] ?? ''));
            $status = $this->cleanText((string) ($kpi['status_label'] ?? ''));

            if ($delta !== '' && $delta !== $value && $delta !== '—') {
                $details[] = $delta;
            }
            if ($unit !== '' && $unit !== $delta && mb_strlen($unit, 'UTF-8') <= 60) {
                $details[] = $unit;
            }
            if ($status !== '') {
                $details[] = $status;
            }

            $detailStr = $details !== [] ? ' ('.implode(' • ', array_slice($details, 0, 2)).')' : '';
            $bullets[] = "{$label}: {$value}{$detailStr}.";
        }

        // Append top table driver when few KPIs were present.
        if (count($bullets) < 3) {
            $rows = is_array($table['rows'] ?? null) ? array_values($table['rows']) : [];
            $headers = is_array($table['headers'] ?? null) ? array_values($table['headers']) : [];
            if ($rows !== [] && is_array($rows[0]) && count($rows[0]) >= 2) {
                $firstRow = $rows[0];
                $name = $this->cleanText((string) ($firstRow[0] ?? ''));
                $val = $this->cleanText((string) ($firstRow[1] ?? ''));
                $colLabel = $this->cleanText((string) ($headers[1] ?? 'Giá trị'));
                if ($name !== '' && $val !== '' && ! str_starts_with(mb_strtolower($name, 'UTF-8'), 'chưa có')) {
                    $bullets[] = "Hạng mục nổi bật: {$name} — {$colLabel}: {$val}.";
                }
            }
        }

        return $bullets;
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
            default => [
                'Đối chiếu chi tiết từng hạng mục trên bảng số liệu và gõ yêu cầu đào sâu theo mã dự án/đối tác nếu cần.',
            ],
        };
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
