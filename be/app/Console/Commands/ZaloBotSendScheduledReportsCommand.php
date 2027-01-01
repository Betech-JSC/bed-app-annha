<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Models\ZaloScheduledReport;
use App\Services\ZaloBot\ClaudeZaloAgentService;
use App\Services\ZaloBot\ZaloBotApiService;
use Carbon\CarbonImmutable;
use Cron\CronExpression;
use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ZaloBotSendScheduledReportsCommand extends Command
{
    private const DEFAULT_TIMEZONE = 'Asia/Ho_Chi_Minh';

    private const DUE_WINDOW_MINUTES = 5;

    protected $signature = 'zalo-bot:send-scheduled-reports
                            {--report-id= : Run only a specific scheduled report ID}
                            {--dry-run : List due reports without calling Anthropic/Zalo API or mutating DB}
                            {--force : Ignore cron schedule window and idempotency checks}';

    protected $description = 'Kiểm tra và gửi các báo cáo định kỳ Zalo Bot đã đến hạn theo cron expression và quyền RBAC của người dùng sở hữu';

    public function handle(
        ClaudeZaloAgentService $agent,
        ZaloBotApiService $zalo
    ): int {
        $reportIdOption = $this->option('report-id');
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');

        $query = ZaloScheduledReport::query()
            ->with('user')
            ->orderBy('id');

        if ($reportIdOption !== null && trim((string) $reportIdOption) !== '') {
            $rawId = trim((string) $reportIdOption);
            if (! ctype_digit($rawId) || (int) $rawId <= 0) {
                $this->error("Giá trị --report-id không hợp lệ: {$rawId}");

                return self::FAILURE;
            }

            $query->where('id', (int) $rawId);
        } else {
            $query->where('is_active', true);
        }

        $reports = $query->get();

        if ($reports->isEmpty()) {
            $this->info('Không có báo cáo định kỳ nào phù hợp để xử lý.');

            return self::SUCCESS;
        }

        $dueCount = 0;
        $sentCount = 0;
        $failedCount = 0;
        $skippedCount = 0;

        foreach ($reports as $report) {
            $timezone = $this->resolveTimezone((string) ($report->timezone ?? self::DEFAULT_TIMEZONE));
            $nowTz = CarbonImmutable::now($timezone);

            try {
                $cron = new CronExpression(trim((string) $report->cron_expression));
                $lastDue = CarbonImmutable::instance($cron->getPreviousRunDate($nowTz, 0, true, $timezone))
                    ->setTimezone($timezone);
            } catch (Throwable $e) {
                $errorMsg = 'Cron expression không hợp lệ: '.$e->getMessage();
                $this->error("Report #{$report->id} ({$report->name}): {$errorMsg}");
                Log::warning('ZaloBotSendScheduledReportsCommand: invalid cron expression', [
                    'report_id' => $report->id,
                    'cron_expression' => $report->cron_expression,
                    'error' => $e->getMessage(),
                ]);

                if (! $dryRun) {
                    $report->update([
                        'last_status' => 'failed',
                        'last_error' => Str::limit($errorMsg, 1000),
                    ]);
                }

                $failedCount++;

                continue;
            }

            if (! $force) {
                $windowStart = $nowTz->subMinutes(self::DUE_WINDOW_MINUTES);
                if ($lastDue->lessThan($windowStart)) {
                    $skippedCount++;

                    continue;
                }

                if ($report->last_run_at !== null) {
                    $lastRunTz = CarbonImmutable::instance($report->last_run_at)->setTimezone($timezone);
                    if ($lastRunTz->greaterThanOrEqualTo($lastDue)) {
                        $skippedCount++;

                        continue;
                    }
                }
            }

            $dueCount++;

            if (! $report->user instanceof User) {
                $errorMsg = "Thiếu tài khoản ERP (user_id={$report->user_id}) làm neo phân quyền RBAC.";
                $this->error("Report #{$report->id} ({$report->name}): {$errorMsg}");
                Log::error('ZaloBotSendScheduledReportsCommand: missing RBAC anchor user', [
                    'report_id' => $report->id,
                    'user_id' => $report->user_id,
                ]);

                if (! $dryRun) {
                    $report->update([
                        'last_run_at' => now(),
                        'last_status' => 'failed',
                        'last_error' => $errorMsg,
                    ]);
                }

                $failedCount++;

                continue;
            }

            $prompt = $this->buildPrompt($report, $nowTz);
            if ($prompt === '') {
                $errorMsg = "Không tạo được prompt cho report_type={$report->report_type} (custom_prompt đang trống).";
                $this->error("Report #{$report->id} ({$report->name}): {$errorMsg}");

                if (! $dryRun) {
                    $report->update([
                        'last_run_at' => now(),
                        'last_status' => 'failed',
                        'last_error' => $errorMsg,
                    ]);
                }

                $failedCount++;

                continue;
            }

            if ($dryRun) {
                $this->line(sprintf(
                    '[DRY-RUN] DUE Report #%d | name="%s" | type=%s | user=#%d (%s) | chat_id=%s | cron="%s" (%s) | last_due=%s | last_run_at=%s',
                    $report->id,
                    $report->name,
                    $report->report_type,
                    $report->user->id,
                    $report->user->email,
                    $report->zalo_chat_id,
                    $report->cron_expression,
                    $timezone,
                    $lastDue->format('Y-m-d H:i:s'),
                    $report->last_run_at !== null ? $report->last_run_at->toDateTimeString() : 'never'
                ));

                continue;
            }

            $traceId = 'sched-report-'.$report->id.'-'.Str::uuid();

            try {
                $result = $agent->handleMessage(
                    user: $report->user,
                    chatId: (string) $report->zalo_chat_id,
                    chatType: 'PRIVATE',
                    zaloUserId: 'scheduled_report:'.$report->id,
                    senderName: 'Báo cáo tự động: '.$report->name,
                    text: $prompt,
                    zaloMessageId: null,
                    traceId: $traceId
                );

                $replyText = trim((string) ($result['reply'] ?? ''));
                if ($replyText === '') {
                    throw new \RuntimeException('Agent trả về nội dung báo cáo trống.');
                }

                /** @var array<int, array<string, mixed>> $attachments */
                $attachments = is_array($result['attachments'] ?? null) ? $result['attachments'] : [];
                $attachmentsEnabled = (bool) config('zalo_bot.bi_enabled', true)
                    || (bool) config('zalo_bot.charts_enabled', false);
                $sentPhotos = 0;
                if ($attachmentsEnabled && $attachments !== []) {
                    $sentPhotos = $this->sendChartAttachments($zalo, (string) $report->zalo_chat_id, $attachments, $report->id, $traceId);
                }

                if ($sentPhotos > 0) {
                    $replyText = $this->deduplicateCaptionFromReply($replyText, $attachments);
                }

                if ($replyText !== '') {
                    $header = "📅 [{$report->name} — {$nowTz->format('d/m/Y H:i')}]\n\n";
                    $sendRes = $zalo->sendMessage((string) $report->zalo_chat_id, $header.$replyText);

                    if (! ($sendRes['ok'] ?? false)) {
                        $desc = (string) ($sendRes['description'] ?? 'Zalo sendMessage returned ok=false');

                        throw new \RuntimeException('Gửi tin nhắn Zalo thất bại: '.$desc);
                    }
                } elseif ($sentPhotos === 0) {
                    throw new \RuntimeException('Agent trả về nội dung báo cáo trống và không có ảnh biểu đồ hợp lệ.');
                }

                $report->update([
                    'last_run_at' => now(),
                    'last_status' => 'success',
                    'last_error' => null,
                ]);

                $this->info("Đã gửi Report #{$report->id} ({$report->name}) tới chat_id={$report->zalo_chat_id}.");
                $sentCount++;
            } catch (Throwable $e) {
                $errorMsg = Str::limit($e->getMessage(), 1000);
                Log::error('ZaloBotSendScheduledReportsCommand: failed to run scheduled report', [
                    'trace_id' => $traceId,
                    'report_id' => $report->id,
                    'user_id' => $report->user->id,
                    'zalo_chat_id' => $report->zalo_chat_id,
                    'error' => $errorMsg,
                ]);

                $report->update([
                    'last_run_at' => now(),
                    'last_status' => 'failed',
                    'last_error' => $errorMsg,
                ]);

                $this->error("Report #{$report->id} ({$report->name}) thất bại: {$errorMsg}");
                $failedCount++;
            }
        }

        if ($dryRun) {
            $this->info("Hoàn tất --dry-run: {$dueCount} báo cáo đến hạn, {$skippedCount} bỏ qua, {$failedCount} lỗi cấu hình.");

            return $failedCount > 0 ? self::FAILURE : self::SUCCESS;
        }

        $this->info("Hoàn tất: {$sentCount} đã gửi, {$skippedCount} bỏ qua, {$failedCount} lỗi (tổng đến hạn: {$dueCount}).");

        return $failedCount > 0 && $sentCount === 0 ? self::FAILURE : self::SUCCESS;
    }

    private function resolveTimezone(string $raw): string
    {
        $candidate = trim($raw);
        if ($candidate === '') {
            return self::DEFAULT_TIMEZONE;
        }

        try {
            new DateTimeZone($candidate);

            return $candidate;
        } catch (Throwable) {
            return self::DEFAULT_TIMEZONE;
        }
    }

    private function buildPrompt(ZaloScheduledReport $report, CarbonImmutable $nowTz): string
    {
        $dateLabel = $nowTz->format('d/m/Y');
        $type = strtolower(trim((string) $report->report_type));
        $customPrompt = trim((string) ($report->custom_prompt ?? ''));

        return match ($type) {
            ZaloScheduledReport::REPORT_TYPE_DAILY_BRIEFING => "Hãy tổng hợp Báo cáo điều hành buổi sáng ngày {$dateLabel} dựa trên dữ liệu ERP thật trong phạm vi quyền của tôi (ưu tiên xuất biểu đồ BI nếu phù hợp): (1) Tổng quan các dự án đang hoạt động & tiến độ nổi bật, (2) Tình hình doanh thu/chi phí/dòng tiền chính, (3) Các đầu việc hoặc phê duyệt cần xử lý ưu tiên hôm nay. Phần nhận xét bên dưới phải ngắn gọn (< 1.400 ký tự), phân tích trọng tâm và TUYỆT ĐỐI KHÔNG lặp lại tiêu đề/chú thích ảnh hay các thẻ KPI đã có trên biểu đồ.",
            ZaloScheduledReport::REPORT_TYPE_APPROVAL_DIGEST => "Hãy tổng hợp Danh sách hồ sơ đang chờ phê duyệt tính đến ngày {$dateLabel} từ dữ liệu ERP thật trong phạm vi quyền của tôi (chi phí, thanh toán, đề xuất/yêu cầu chờ duyệt), nêu rõ số lượng, mã hồ sơ, giá trị tiền và người đề xuất nổi bật. Trình bày ngắn gọn, dễ đọc trên Zalo.",
            ZaloScheduledReport::REPORT_TYPE_BUDGET_ALERT => "Hãy kiểm tra và cảnh báo Ngân sách & Dòng tiền ngày {$dateLabel} dựa trên dữ liệu ERP thật trong phạm vi quyền của tôi (ưu tiên xuất biểu đồ BI nếu phù hợp): liệt kê các dự án có dấu hiệu vượt ngân sách, tỷ lệ chi cao bất thường hoặc công nợ cần lưu ý, kèm khuyến nghị ngắn gọn. TUYỆT ĐỐI KHÔNG lặp lại nguyên văn tiêu đề/chú thích ảnh hay các thẻ KPI đã hiển thị trên biểu đồ.",
            ZaloScheduledReport::REPORT_TYPE_CUSTOM_PROMPT => $customPrompt,
            default => $customPrompt,
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $attachments
     */
    private function sendChartAttachments(
        ZaloBotApiService $zalo,
        string $chatId,
        array $attachments,
        int $reportId,
        string $traceId
    ): int {
        $uploadMode = strtolower(trim((string) config('zalo_bot.photo_upload_mode', 'url')));
        $sentCount = 0;

        foreach ($attachments as $attachment) {
            if (! is_array($attachment) || ($attachment['type'] ?? null) !== 'photo') {
                continue;
            }

            $photoSource = $uploadMode === 'multipart'
                ? trim((string) ($attachment['path'] ?? ''))
                : trim((string) ($attachment['url'] ?? ''));

            if ($photoSource === '') {
                continue;
            }

            $caption = isset($attachment['caption']) && is_string($attachment['caption'])
                ? $attachment['caption']
                : null;

            try {
                $photoRes = $zalo->sendPhoto($chatId, $photoSource, $caption, $uploadMode);
                if ($photoRes['ok'] ?? false) {
                    $sentCount++;
                } else {
                    Log::warning('ZaloBotSendScheduledReportsCommand: sendPhoto returned error', [
                        'trace_id' => $traceId,
                        'report_id' => $reportId,
                        'chat_id' => $chatId,
                        'mode' => $uploadMode,
                        'description' => $photoRes['description'] ?? null,
                    ]);
                }
            } catch (Throwable $e) {
                Log::warning('ZaloBotSendScheduledReportsCommand: sendPhoto threw exception', [
                    'trace_id' => $traceId,
                    'report_id' => $reportId,
                    'chat_id' => $chatId,
                    'mode' => $uploadMode,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $sentCount;
    }

    /**
     * Deduplicate redundant chart captions from the follow-up text message.
     *
     * @param  array<int, array<string, mixed>>  $attachments
     */
    public function deduplicateCaptionFromReply(string $replyText, array $attachments): string
    {
        $trimmed = trim($replyText);
        if ($trimmed === '') {
            return '';
        }

        $normalizedCaptions = [];
        $fallbackCommentary = '';

        foreach ($attachments as $attachment) {
            if (! is_array($attachment)) {
                continue;
            }

            $caption = $this->normalizeComparableText((string) ($attachment['caption'] ?? ''));
            if ($caption !== '') {
                $normalizedCaptions[] = $caption;
            }

            if ($fallbackCommentary === '' && is_string($attachment['commentary'] ?? null)) {
                $candidate = trim($attachment['commentary']);
                if ($candidate !== '') {
                    $fallbackCommentary = $candidate;
                }
            }
        }

        if ($normalizedCaptions === []) {
            return $trimmed;
        }

        $normalizedReply = $this->normalizeComparableText($trimmed);
        if (in_array($normalizedReply, $normalizedCaptions, true)) {
            return $fallbackCommentary;
        }

        // Strip a leading line that merely echoes an attachment caption verbatim
        $lines = preg_split('/\R/u', $trimmed) ?: [];
        while ($lines !== []) {
            $firstNorm = $this->normalizeComparableText((string) $lines[0]);
            if ($firstNorm === '' || in_array($firstNorm, $normalizedCaptions, true)) {
                array_shift($lines);
                continue;
            }
            break;
        }

        $cleaned = trim(implode("\n", $lines));

        return $cleaned !== '' ? $cleaned : $fallbackCommentary;
    }

    private function normalizeComparableText(string $text): string
    {
        $clean = mb_strtolower(trim($text), 'UTF-8');
        $clean = (string) preg_replace('/^[📊📈📉📋📌•\-*\s]+/u', '', $clean);
        $clean = (string) preg_replace('/[\x{2013}\x{2014}]/u', '-', $clean);
        $clean = (string) preg_replace('/\s+/u', ' ', $clean);

        return trim($clean, " \t\n\r\0\x0B.:;");
    }
}
