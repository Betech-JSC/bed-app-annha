<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\User;
use App\Models\ZaloBotRule;
use App\Models\ZaloLink;
use App\Models\ZaloMessage;
use App\Models\ZaloPendingAction;
use App\Models\ZaloScheduledReport;
use App\Services\ZaloBot\ClaudeZaloAgentService;
use App\Services\ZaloBot\Reports\BiFormattingHelper;
use App\Services\ZaloBot\Reports\ZaloBiReportDispatcher;
use App\Services\ZaloBot\ZaloBotApiService;
use App\Services\ZaloBot\ZaloConversationSummaryService;
use App\Services\ZaloBot\ZaloIntentRouterService;
use App\Services\ZaloBot\ZaloMcpToolBridgeService;
use App\Services\ZaloBot\ZaloModelSelectorService;
use App\Services\ZaloBot\ZaloSkillImporterService;
use App\Services\ZaloBot\ZaloUserPreferenceService;
use Cron\CronExpression;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class ProcessZaloBotUpdateJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    private const LINK_APPROVAL_TOOL_NAME = '__zalo_link_approval__';

    private const LINK_PREAPPROVE_TOOL_NAME = '__zalo_link_preapprove__';

    private const GUEST_ONBOARDING_TOOL_NAME = '__zalo_guest_onboarding__';

    public int $tries = 2;

    public int $timeout = 180;

    public readonly string $traceId;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly array $payload,
        ?string $traceId = null
    ) {
        $this->traceId = ($traceId !== null && trim($traceId) !== '')
            ? trim($traceId)
            : (string) Str::uuid();
    }

    public function handle(
        ZaloBotApiService $zalo,
        ClaudeZaloAgentService $agent,
        ZaloMcpToolBridgeService $toolBridge,
        ZaloSkillImporterService $skillImporter,
        ?ZaloUserPreferenceService $userPreferences = null,
        ?ZaloConversationSummaryService $conversationSummary = null,
        ?ZaloIntentRouterService $intentRouter = null,
        ?ZaloModelSelectorService $modelSelector = null,
        ?ZaloBiReportDispatcher $biReportDispatcher = null
    ): void {
        $userPreferences ??= app(ZaloUserPreferenceService::class);
        $conversationSummary ??= app(ZaloConversationSummaryService::class);
        $intentRouter ??= app(ZaloIntentRouterService::class);
        $modelSelector ??= app(ZaloModelSelectorService::class);
        $biReportDispatcher ??= app(ZaloBiReportDispatcher::class);
        $message = is_array($this->payload['message'] ?? null) ? $this->payload['message'] : [];
        if ($message === []) {
            return;
        }

        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        if (($from['is_bot'] ?? false) === true) {
            return;
        }

        $rawText = trim((string) ($message['text'] ?? ''));
        if ($rawText === '') {
            return;
        }

        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        $chatId = isset($chat['id']) ? trim((string) $chat['id']) : '';
        $chatType = strtoupper(trim((string) ($chat['chat_type'] ?? 'PRIVATE')));
        if (! in_array($chatType, ['PRIVATE', 'GROUP'], true)) {
            $chatType = 'PRIVATE';
        }

        $fromId = isset($from['id']) ? trim((string) $from['id']) : '';
        $displayName = trim((string) ($from['display_name'] ?? ''));
        $messageId = isset($message['message_id']) ? trim((string) $message['message_id']) : '';
        $messageDate = isset($message['date']) && is_numeric($message['date']) ? (int) $message['date'] : 0;

        if ($chatId === '' || $fromId === '') {
            return;
        }

        // Idempotency / Retry Deduplication: only skip if a reply was already completed for this message_id.
        if ($messageId !== '' && $this->isMessageAlreadyCompleted($chatId, $messageId)) {
            return;
        }

        $isAutoReplay = ($this->payload['_auto_replay'] ?? false) === true;
        $strippedText = $isAutoReplay ? $rawText : $this->stripLeadingBotMention($rawText);

        // 1. Handle built-in commands (/chatid, /start, /help, /clear, /link, /pref, /model, /report, /rule, /skill, /member).
        if ($this->handleBuiltInCommand(
            $strippedText,
            $chatId,
            $chatType,
            $fromId,
            $displayName,
            $zalo,
            $skillImporter,
            $userPreferences,
            $conversationSummary,
            $modelSelector
        )) {
            return;
        }

        // 2. Handle 1-word Admin approval commands (DUYET / THAY / TUCHOI [4-digit CODE]).
        if ($this->handleLinkApprovalCommand($strippedText, $chatId, $fromId, $zalo)) {
            return;
        }

        // 3. Handle text confirmation for ZaloPendingAction (XN <CODE>, XACNHAN <CODE>, HUY <CODE>).
        if ($this->handlePendingActionConfirmation($strippedText, $chatId, $fromId, $zalo, $toolBridge)) {
            return;
        }

        // 4. Normal message: strip optional leading @<bot_name> or /crm prefix.
        $cleanText = $this->stripCrmPrefix($strippedText);
        if ($cleanText === '') {
            $zalo->sendMessage(
                $chatId,
                'Bạn muốn tra cứu thông tin ERP nào? Hãy nhập câu hỏi kèm theo (VD: /crm danh sách dự án đang thi công).'
            );

            return;
        }

        // Look up linked ERP user.
        /** @var ZaloLink|null $link */
        $link = ZaloLink::query()
            ->with('user')
            ->where('zalo_user_id', $fromId)
            ->where('is_active', true)
            ->first();

        if (! $link instanceof ZaloLink || $link->user === null) {
            $isLocked = ZaloLink::query()
                ->where('zalo_user_id', $fromId)
                ->where('is_active', false)
                ->exists();

            if ($isLocked) {
                $zalo->sendMessage(
                    $chatId,
                    '⛔ Tài khoản của bạn đang bị quản trị viên khóa quyền dùng Bot. Vui lòng liên hệ Admin để mở lại.'
                );

                return;
            }

            // Allow unlinked users to simply reply their VN phone number or email without typing /link.
            if ($this->isStandalonePhoneOrEmail($cleanText)) {
                Cache::forget("zalo_bot:awaiting_link:{$chatId}:{$fromId}");
                $this->handleLinkCommand($cleanText, $chatId, $chatType, $fromId, $displayName, $zalo);

                return;
            }

            // 0-Step Guest Onboarding: when Admin approval is required, capture the guest's question and notify Admin
            // so Admin only needs to send `/duyet <SĐT>` to bind & auto-reply without the employee typing /link.
            if (
                (bool) config('zalo_bot.require_admin_approval', true)
                && ! $isAutoReplay
                && $this->handleGuestOnboardingRequest(
                    pendingQuestion: $cleanText,
                    chatId: $chatId,
                    chatType: $chatType,
                    fromId: $fromId,
                    displayName: $displayName,
                    messageId: $messageId,
                    messageDate: $messageDate,
                    zalo: $zalo
                )
            ) {
                return;
            }

            Cache::put("zalo_bot:awaiting_link:{$chatId}:{$fromId}", true, now()->addMinutes(10));

            $zalo->sendMessage(
                $chatId,
                "👋 Chào bạn! Để bắt đầu hỏi Bot An Nhà, hãy nhập trực tiếp số điện thoại (hoặc email) tài khoản CRM của bạn:\n"
                ."• Nhắn ngay SĐT: 0912345678 (không cần gõ /link)\n"
                ."• Hoặc dùng lệnh: /link 0912345678\n"
                .'(Trong nhóm nhắn: @Bot An Nhà 0912345678 hoặc @Bot An Nhà /link 0912345678)'
            );

            return;
        }

        $senderName = $displayName !== '' ? $displayName : (string) $link->user->name;

        // 4. Intercept Power BI quick commands (/bc ...) after ZaloLink check so RBAC applies.
        if ($biReportDispatcher->canHandleCommand($cleanText)) {
            $this->handleBiCommand(
                commandText: $cleanText,
                user: $link->user,
                chatId: $chatId,
                messageId: $messageId,
                zalo: $zalo,
                biReportDispatcher: $biReportDispatcher
            );

            return;
        }

        $zalo->sendChatAction($chatId, 'typing');

        $profile = $intentRouter->route($cleanText);
        if ($profile->sendFastAck && is_string($profile->fastAckMessage) && trim($profile->fastAckMessage) !== '') {
            try {
                $zalo->sendMessage($chatId, $profile->fastAckMessage);
            } catch (Throwable $e) {
                Log::warning('ProcessZaloBotUpdateJob: fast ack send failed safely', [
                    'trace_id' => $this->traceId,
                    'zalo_message_id' => $messageId !== '' ? $messageId : null,
                    'chat_id' => $chatId,
                    'intent_profile' => $profile->name,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $result = $agent->handleMessage(
            user: $link->user,
            chatId: $chatId,
            chatType: $chatType,
            zaloUserId: $fromId,
            senderName: $senderName,
            text: $cleanText,
            zaloMessageId: $messageId !== '' ? $messageId : null,
            traceId: $this->traceId
        );

        $reply = $result['reply'];
        $pendingActions = $result['pending_actions'];
        /** @var array<int, array<string, mixed>> $attachments */
        $attachments = is_array($result['attachments'] ?? null) ? $result['attachments'] : [];
        $anyPhotoFailed = false;
        /** @var array<int, string> $sentPhotoCaptions */
        $sentPhotoCaptions = [];

        if ($attachments !== []) {
            $uploadMode = strtolower(trim((string) config('zalo_bot.photo_upload_mode', 'url')));
            foreach ($attachments as $attachment) {
                if (! is_array($attachment) || ($attachment['type'] ?? null) !== 'photo') {
                    continue;
                }

                $photoSource = $uploadMode === 'multipart'
                    ? trim((string) ($attachment['path'] ?? ''))
                    : trim((string) ($attachment['url'] ?? ''));

                if ($photoSource === '') {
                    $anyPhotoFailed = true;
                    Log::warning('ProcessZaloBotUpdateJob: skipping photo attachment with empty source', [
                        'trace_id' => $this->traceId,
                        'zalo_message_id' => $messageId !== '' ? $messageId : null,
                        'chat_id' => $chatId,
                        'mode' => $uploadMode,
                        'uuid' => $attachment['uuid'] ?? null,
                    ]);

                    continue;
                }

                $caption = isset($attachment['caption']) && is_string($attachment['caption'])
                    ? $attachment['caption']
                    : null;

                try {
                    $photoRes = $zalo->sendPhoto($chatId, $photoSource, $caption, $uploadMode);
                    if (! ($photoRes['ok'] ?? false)) {
                        $anyPhotoFailed = true;
                        Log::warning('ProcessZaloBotUpdateJob: sendPhoto returned error, continuing with text reply', [
                            'trace_id' => $this->traceId,
                            'zalo_message_id' => $messageId !== '' ? $messageId : null,
                            'chat_id' => $chatId,
                            'mode' => $uploadMode,
                            'uuid' => $attachment['uuid'] ?? null,
                            'status' => $photoRes['status'] ?? null,
                            'description' => $photoRes['description'] ?? null,
                        ]);
                    } elseif ($caption !== null && trim($caption) !== '') {
                        $sentPhotoCaptions[] = trim($caption);
                    }
                } catch (Throwable $e) {
                    $anyPhotoFailed = true;
                    Log::warning('ProcessZaloBotUpdateJob: sendPhoto threw exception, continuing with text reply', [
                        'trace_id' => $this->traceId,
                        'zalo_message_id' => $messageId !== '' ? $messageId : null,
                        'chat_id' => $chatId,
                        'mode' => $uploadMode,
                        'uuid' => $attachment['uuid'] ?? null,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        if ($anyPhotoFailed) {
            $reply .= "\n\n_(Lưu ý: không gửi được ảnh biểu đồ lúc này, vui lòng xem số liệu tóm tắt ở trên.)_";
        }

        if ($pendingActions !== []) {
            $ttlMinutes = max(1, (int) config('zalo_bot.pending_action_ttl_minutes', 10));
            $confirmLines = [];

            foreach ($pendingActions as $action) {
                $code = (string) $action->confirm_code;
                $label = count($pendingActions) > 1 ? " [{$action->tool_name}]" : '';
                $confirmLines[] = "Để thực thi{$label}, người tạo lệnh nhắn: XN {$code} (hoặc HUY {$code} để hủy, hiệu lực {$ttlMinutes} phút).";
            }

            $reply .= "\n\n".implode("\n", $confirmLines);
        }

        $isDuplicateCaptionOnly = $sentPhotoCaptions !== []
            && ! $anyPhotoFailed
            && $pendingActions === []
            && $this->isDuplicatePhotoCaption($reply, $sentPhotoCaptions);

        if ($isDuplicateCaptionOnly) {
            $sendRes = ['ok' => true];
        } else {
            $sendRes = $zalo->sendMessage($chatId, $reply);
        }

        if ($messageId !== '' && ($sendRes['ok'] ?? true)) {
            Cache::put("zalo_bot:completed:{$messageId}", true, now()->addHours(24));
        }

        try {
            $conversationSummary->maybeSummarize($chatId);
        } catch (Throwable $e) {
            Log::warning('ProcessZaloBotUpdateJob: post-send conversation summarization failed safely', [
                'trace_id' => $this->traceId,
                'zalo_message_id' => $messageId !== '' ? $messageId : null,
                'chat_id' => $chatId,
                'user_id' => $link->user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function failed(Throwable $e): void
    {
        $message = is_array($this->payload['message'] ?? null) ? $this->payload['message'] : [];
        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        $chatId = isset($chat['id']) ? trim((string) $chat['id']) : '';
        $messageId = isset($message['message_id']) ? trim((string) $message['message_id']) : '';

        Log::error('ProcessZaloBotUpdateJob failed permanently', [
            'trace_id' => $this->traceId,
            'chat_id' => $chatId !== '' ? $chatId : null,
            'zalo_message_id' => $messageId !== '' ? $messageId : null,
            'exception' => $e::class,
            'error' => $e->getMessage(),
        ]);

        if ($chatId === '') {
            return;
        }

        try {
            app(ZaloBotApiService::class)->sendMessage(
                $chatId,
                "⚠️ Xin lỗi, hệ thống gặp sự cố khi xử lý yêu cầu của bạn. Vui lòng thử lại sau ít phút. (Mã tra cứu: {$this->traceId})"
            );
        } catch (Throwable $sendError) {
            Log::warning('ProcessZaloBotUpdateJob failed() could not send error notice to user', [
                'trace_id' => $this->traceId,
                'chat_id' => $chatId,
                'error' => $sendError->getMessage(),
            ]);
        }
    }

    private function handleBiCommand(
        string $commandText,
        User $user,
        string $chatId,
        string $messageId,
        ZaloBotApiService $zalo,
        ZaloBiReportDispatcher $biReportDispatcher
    ): void {
        $zalo->sendChatAction($chatId, 'typing');

        try {
            $result = $biReportDispatcher->handleCommand($commandText, $user);
        } catch (Throwable $e) {
            Log::error('ProcessZaloBotUpdateJob: /bc command failed', [
                'trace_id' => $this->traceId,
                'zalo_message_id' => $messageId !== '' ? $messageId : null,
                'chat_id' => $chatId,
                'user_id' => $user->id,
                'command' => $commandText,
                'error' => $e->getMessage(),
            ]);

            $zalo->sendMessage($chatId, '⚠️ Không thể tạo báo cáo Power BI lúc này: '.$e->getMessage());

            return;
        }

        $type = (string) ($result['type'] ?? 'error');

        if ($type === 'dashboard') {
            /** @var array<string, mixed> $attachment */
            $attachment = is_array($result['attachment'] ?? null) ? $result['attachment'] : [];
            $caption = trim((string) ($result['caption'] ?? $attachment['caption'] ?? ''));
            $uploadMode = strtolower(trim((string) config('zalo_bot.photo_upload_mode', 'url')));

            $photoSource = $uploadMode === 'multipart'
                ? trim((string) ($attachment['path'] ?? ''))
                : trim((string) ($attachment['url'] ?? ''));

            if ($photoSource === '') {
                $fallbackMode = $uploadMode === 'multipart' ? 'url' : 'multipart';
                $fallbackSource = $fallbackMode === 'multipart'
                    ? trim((string) ($attachment['path'] ?? ''))
                    : trim((string) ($attachment['url'] ?? ''));

                if ($fallbackSource !== '') {
                    $uploadMode = $fallbackMode;
                    $photoSource = $fallbackSource;
                }
            }

            if ($photoSource === '') {
                Log::warning('ProcessZaloBotUpdateJob: /bc dashboard returned empty photo source', [
                    'trace_id' => $this->traceId,
                    'zalo_message_id' => $messageId !== '' ? $messageId : null,
                    'chat_id' => $chatId,
                    'user_id' => $user->id,
                    'command' => $commandText,
                ]);
                $zalo->sendMessage($chatId, '⚠️ Không thể xuất ảnh báo cáo Power BI lúc này. Vui lòng thử lại sau.');

                return;
            }

            try {
                $photoRes = $zalo->sendPhoto($chatId, $photoSource, $caption !== '' ? $caption : null, $uploadMode);
                if ($photoRes['ok'] ?? false) {
                    $commentary = trim((string) ($result['commentary'] ?? $attachment['commentary'] ?? ''));
                    if ($commentary !== '' && ! $this->isDuplicatePhotoCaption($commentary, $caption !== '' ? [$caption] : [])) {
                        try {
                            $zalo->sendMessage($chatId, $commentary);
                        } catch (Throwable $commentaryError) {
                            Log::warning('ProcessZaloBotUpdateJob: /bc commentary sendMessage failed safely', [
                                'trace_id' => $this->traceId,
                                'zalo_message_id' => $messageId !== '' ? $messageId : null,
                                'chat_id' => $chatId,
                                'user_id' => $user->id,
                                'error' => $commentaryError->getMessage(),
                            ]);
                        }
                    }

                    if ($messageId !== '') {
                        Cache::put("zalo_bot:completed:{$messageId}", true, now()->addHours(24));
                    }

                    return;
                }

                Log::warning('ProcessZaloBotUpdateJob: /bc sendPhoto returned error', [
                    'trace_id' => $this->traceId,
                    'zalo_message_id' => $messageId !== '' ? $messageId : null,
                    'chat_id' => $chatId,
                    'user_id' => $user->id,
                    'mode' => $uploadMode,
                    'status' => $photoRes['status'] ?? null,
                    'description' => $photoRes['description'] ?? null,
                ]);

                $zalo->sendMessage($chatId, '⚠️ Không gửi được ảnh báo cáo Power BI qua Zalo lúc này. Vui lòng thử lại sau.');
            } catch (Throwable $e) {
                Log::warning('ProcessZaloBotUpdateJob: /bc sendPhoto threw exception', [
                    'trace_id' => $this->traceId,
                    'zalo_message_id' => $messageId !== '' ? $messageId : null,
                    'chat_id' => $chatId,
                    'user_id' => $user->id,
                    'mode' => $uploadMode,
                    'error' => $e->getMessage(),
                ]);

                $zalo->sendMessage($chatId, '⚠️ Lỗi khi gửi ảnh báo cáo Power BI qua Zalo: '.$e->getMessage());
            }

            return;
        }

        $text = trim((string) ($result['text'] ?? ''));
        if ($text === '') {
            $text = $type === 'help'
                ? 'Cú pháp: /bc [taichinh | vanhanh | congno | dongtien | duan | kpi | chiphi]'
                : '⚠️ Không thể xử lý lệnh báo cáo Power BI. Gõ /bc help để xem hướng dẫn.';
        }

        $sendRes = $zalo->sendMessage($chatId, $text);
        if ($messageId !== '' && ($sendRes['ok'] ?? true)) {
            Cache::put("zalo_bot:completed:{$messageId}", true, now()->addHours(24));
        }
    }

    /**
     * @param  array<int, string>  $sentCaptions
     */
    private function isDuplicatePhotoCaption(string $text, array $sentCaptions): bool
    {
        $normalizedText = $this->normalizeCaptionText($text);
        if ($normalizedText === '') {
            return true;
        }

        foreach ($sentCaptions as $caption) {
            $normalizedCaption = $this->normalizeCaptionText($caption);
            if ($normalizedCaption !== '' && $normalizedText === $normalizedCaption) {
                return true;
            }
        }

        return false;
    }

    private function normalizeCaptionText(string $text): string
    {
        $clean = mb_strtolower(trim($text), 'UTF-8');
        $clean = (string) preg_replace('/^[📊📈📉📋📌•\-*\s]+/u', '', $clean);
        $clean = (string) preg_replace('/[\x{2013}\x{2014}]/u', '-', $clean);
        $clean = (string) preg_replace('/\s+/u', ' ', $clean);

        return trim($clean, " \t\n\r\0\x0B.:;");
    }

    private function isMessageAlreadyCompleted(string $chatId, string $messageId): bool
    {
        if (Cache::has("zalo_bot:completed:{$messageId}")) {
            return true;
        }

        return ZaloMessage::query()
            ->where('chat_id', $chatId)
            ->where('role', 'assistant')
            ->where('meta->reply_to_zalo_message_id', $messageId)
            ->exists();
    }

    private function handleBuiltInCommand(
        string $text,
        string $chatId,
        string $chatType,
        string $fromId,
        string $displayName,
        ZaloBotApiService $zalo,
        ZaloSkillImporterService $skillImporter,
        ZaloUserPreferenceService $userPreferences,
        ZaloConversationSummaryService $conversationSummary,
        ZaloModelSelectorService $modelSelector
    ): bool {
        if (! preg_match('/^\/([\p{L}0-9_]+)(?:\s+(.*))?$/su', $text, $matches)) {
            return false;
        }

        $command = mb_strtolower($matches[1], 'UTF-8');
        if (in_array($command, ['duyet', 'duyệt'], true)) {
            $command = 'duyet';
        } elseif (in_array($command, ['huy', 'hủy', 'huỷ'], true)) {
            $command = 'huy';
        }
        $argument = trim($matches[2] ?? '');

        if ($command === 'chatid') {
            $lines = [
                "🆔 Chat ID: {$chatId}",
                "💬 Loại hội thoại: {$chatType}",
                "👤 Zalo User ID: {$fromId}",
            ];

            $zalo->sendMessage($chatId, implode("\n", $lines));

            return true;
        }

        if ($command === 'start' || $command === 'help') {
            $botName = trim((string) config('zalo_bot.bot_name', 'Bot ERP An Nha'));
            $botMention = $botName !== '' ? "@{$botName}" : '@Bot';

            $helpText = "🤖 Trợ lý AI ERP BED An Nha (Zalo Bot)\n\n"
                ."Cách sử dụng:\n"
                ."- Chat riêng: nhắn câu hỏi trực tiếp.\n"
                ."- Trong nhóm: tag {$botMention} hoặc bắt đầu bằng /crm <câu hỏi>.\n\n"
                ."Các lệnh hỗ trợ:\n"
                ."- /bc [taichinh | vanhanh | congno | dongtien | duan | kpi | chiphi] : Xuất nhanh Power BI Dashboard (/bc help để xem chi tiết)\n"
                ."- /link <SĐT | Email | MÃ> : Liên kết tài khoản Zalo với CRM trong 1 bước\n"
                ."- /model [auto | haiku | sonnet | opus | <số>] : Chọn model AI xử lý\n"
                ."- /pref [show | set <unit|style|scope|chart|project> <giá_trị> | note <nội_dung> | delnote <1..5> | reset] : Tùy chọn cá nhân\n"
                ."- /report [list | add <daily_briefing|approval_digest|budget_alert|custom> <cron> | on/off/toggle <id>] : Quản lý báo cáo định kỳ\n"
                ."- /clear : Xóa lịch sử & tóm tắt hội thoại hiện tại\n"
                ."- /chatid : Xem Chat ID và loại hội thoại\n"
                ."- /rule list | add <nội dung> | on/off/del <id> : Quản lý quy tắc bot\n"
                ."- /skill list | add <Tiêu đề> | <Nội dung> | install/import <GitHub URL> | route <id> <always|on_demand> | <triggers> | <tags> | sync/on/off/del <id> : Quản lý kỹ năng bot\n"
                ."- /duyet <SĐT | Email | MÃ> : Duyệt kích hoạt nhân viên mới (tự gắn nick & trả lời luôn) hoặc duyệt trước 24h (chỉ Admin/Owner)\n"
                ."- /huy <SĐT | Email | MÃ> : Bỏ qua/từ chối yêu cầu, hủy duyệt trước hoặc khóa quyền dùng Bot (chỉ Admin/Owner)\n"
                ."- /member [list | code <SĐT|email> | link <SĐT|email> <zalo_id> | unlink <SĐT|email> [zalo_id] | on/off <SĐT|email>] : Quản lý thành viên hỏi Bot (chỉ Admin/Owner)\n"
                ."- DUYET / THAY / TUCHOI [MÃ] : Duyệt 1 chạm, thay thế hoặc từ chối yêu cầu liên kết Zalo mới (chỉ Admin/Owner)\n"
                ."- XN <MÃ> / HUY <MÃ> : Xác nhận hoặc hủy thao tác ghi/duyệt\n"
                .'- /help : Xem hướng dẫn này';

            $zalo->sendMessage($chatId, $helpText);

            return true;
        }

        if ($command === 'clear') {
            /** @var ZaloLink|null $link */
            $link = ZaloLink::query()
                ->with('user')
                ->where('zalo_user_id', $fromId)
                ->where('is_active', true)
                ->first();

            if (! $link instanceof ZaloLink || $link->user === null) {
                $zalo->sendMessage(
                    $chatId,
                    '⚠️ Tài khoản Zalo của bạn chưa liên kết ERP. Hãy dùng /link <SĐT | Email | MÃ> trước khi xóa lịch sử hội thoại.'
                );

                return true;
            }

            $deleted = ZaloMessage::query()->where('chat_id', $chatId)->delete();
            $conversationSummary->clearSummary($chatId);

            $zalo->sendMessage(
                $chatId,
                "🧹 Đã xóa lịch sử hội thoại ({$deleted} tin nhắn) và bản tóm tắt cho cuộc trò chuyện này."
            );

            return true;
        }

        if ($command === 'link') {
            $this->handleLinkCommand($argument, $chatId, $chatType, $fromId, $displayName, $zalo);

            return true;
        }

        if ($command === 'duyet') {
            $this->handleDuyetCommand($argument, $chatId, $fromId, $zalo);

            return true;
        }

        if ($command === 'huy') {
            $this->handleHuyCommand($argument, $chatId, $fromId, $zalo);

            return true;
        }

        if ($command === 'pref') {
            $this->handlePrefCommand($argument, $chatId, $fromId, $zalo, $userPreferences);

            return true;
        }

        if ($command === 'model' || $command === 'models') {
            $this->handleModelCommand($argument, $chatId, $fromId, $zalo, $userPreferences, $modelSelector);

            return true;
        }

        if ($command === 'report' || $command === 'reports') {
            $this->handleReportCommand($argument, $chatId, $fromId, $zalo);

            return true;
        }

        if ($command === 'rule') {
            $this->handleRuleCommand($argument, $chatId, $fromId, $zalo);

            return true;
        }

        if ($command === 'skill') {
            $this->handleSkillCommand($argument, $chatId, $fromId, $zalo, $skillImporter);

            return true;
        }

        if ($command === 'member' || $command === 'members') {
            $this->handleMemberCommand($argument, $chatId, $fromId, $zalo);

            return true;
        }

        return false;
    }

    private function isStandalonePhoneOrEmail(string $text): bool
    {
        $clean = trim($text);
        if ($clean === '' || str_starts_with($clean, '/')) {
            return false;
        }

        if ($this->normalizeVietnamesePhone($clean) !== null) {
            return true;
        }

        return preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/u', $clean) === 1;
    }

    private function handleLinkCommand(
        string $argument,
        string $chatId,
        string $chatType,
        string $fromId,
        string $displayName,
        ZaloBotApiService $zalo
    ): void {
        if ($argument === '') {
            $zalo->sendMessage(
                $chatId,
                "⚠️ Vui lòng nhập số điện thoại, email CRM hoặc mã liên kết.\nVí dụ: /link 0912345678"
            );

            return;
        }

        $code = strtoupper($argument);

        // Branch 1 (backward compatible): one-time 8-char /link <CODE> issued by Admin/CLI (always instant).
        /** @var ZaloLink|null $link */
        $link = ZaloLink::query()
            ->with('user')
            ->where('link_code', $code)
            ->where('is_active', true)
            ->where('link_code_expires_at', '>', now())
            ->first();

        if ($link instanceof ZaloLink && $link->user !== null) {
            // Release this specific zalo_user_id from any other row (unique constraint) without
            // deactivating this ERP user's other linked zalo_user_ids (1-1 + multiple groups).
            $releasedPrevious = ZaloLink::query()
                ->where('zalo_user_id', $fromId)
                ->where('id', '!=', $link->id)
                ->update([
                    'zalo_user_id' => null,
                    'zalo_display_name' => null,
                    'is_active' => false,
                ]);

            $link->update([
                'zalo_user_id' => $fromId,
                'zalo_display_name' => $displayName !== '' ? $displayName : null,
                'link_code' => null,
                'link_code_expires_at' => null,
                'linked_at' => now(),
                'is_active' => true,
            ]);

            $this->cancelPendingGuestOnboardingForZaloId($fromId, 'Superseded by one-time /link code');

            Log::info('ProcessZaloBotUpdateJob: /link succeeded via one-time code', [
                'trace_id' => $this->traceId,
                'chat_id' => $chatId,
                'from_id' => $fromId,
                'display_name' => $displayName !== '' ? $displayName : null,
                'target_user_id' => $link->user->id,
                'link_id' => $link->id,
                'released_previous_links' => $releasedPrevious,
            ]);

            $zaloAccountLabel = $displayName !== '' ? "{$displayName} (Zalo ID: {$fromId})" : "Zalo ID: {$fromId}";
            $zalo->sendMessage(
                $chatId,
                "✅ Liên kết thành công!\n"
                ."- Tài khoản Zalo: {$zaloAccountLabel}\n"
                ."- Tài khoản ERP: {$link->user->name} ({$link->user->email})\n\n"
                .'Bạn đã có thể hỏi dữ liệu ERP ngay bây giờ.'
            );

            return;
        }

        // Branch 2: employee enters their CRM phone number or email.
        $isEmail = str_contains($argument, '@');
        $normalizedPhone = $isEmail ? null : $this->normalizeVietnamesePhone($argument);

        if (! $isEmail && $normalizedPhone === null) {
            $zalo->sendMessage(
                $chatId,
                '❌ Mã liên kết không hợp lệ hoặc đã hết hạn. Bạn có thể liên kết nhanh bằng SĐT hoặc Email CRM: /link 0912345678'
            );

            return;
        }

        $matchedUsers = $this->findErpUsersByIdentifier($argument);

        if ($matchedUsers->isEmpty()) {
            $zalo->sendMessage(
                $chatId,
                '❌ Không tìm thấy tài khoản CRM khớp với thông tin bạn nhập. Vui lòng kiểm tra lại SĐT/Email hoặc liên hệ Admin.'
            );

            return;
        }

        if ($matchedUsers->count() > 1) {
            $zalo->sendMessage(
                $chatId,
                '⚠️ Có nhiều tài khoản CRM trùng số điện thoại này. Vui lòng nhập Email tài khoản CRM để xác định chính xác: /link <email>'
            );

            return;
        }

        /** @var User $targetUser */
        $targetUser = $matchedUsers->first();

        // Self-overwrite guard: if sender's Zalo ID is ALREADY actively linked to a DIFFERENT ERP user,
        // refuse to overwrite their own link ("đá chủ ra") and guide them clearly.
        /** @var ZaloLink|null $existingSenderLink */
        $existingSenderLink = ZaloLink::query()
            ->with(['user.roles'])
            ->where('zalo_user_id', $fromId)
            ->where('is_active', true)
            ->where('user_id', '!=', $targetUser->id)
            ->first();

        if ($existingSenderLink instanceof ZaloLink && $existingSenderLink->user !== null) {
            $existingUser = $existingSenderLink->user;
            $existingRole = $this->resolveMemberRoleLabel($existingUser);
            $senderLabel = $displayName !== '' ? "\"{$displayName}\" (Zalo ID: {$fromId})" : "Zalo ID: {$fromId}";
            $unlinkTarget = is_string($existingUser->phone) && trim($existingUser->phone) !== ''
                ? trim($existingUser->phone)
                : (string) $existingUser->email;

            Log::warning('ProcessZaloBotUpdateJob: /link self-overwrite blocked', [
                'trace_id' => $this->traceId,
                'chat_id' => $chatId,
                'from_id' => $fromId,
                'display_name' => $displayName !== '' ? $displayName : null,
                'existing_user_id' => $existingUser->id,
                'target_user_id' => $targetUser->id,
            ]);

            $zalo->sendMessage(
                $chatId,
                "⚠️ Không thể liên kết đè tài khoản!\n"
                ."Tài khoản Zalo {$senderLabel} hiện đã liên kết với ERP: {$existingUser->name} ({$existingRole}).\n\n"
                ."💡 Lệnh /link <SĐT> chỉ dùng để liên kết chính tài khoản Zalo của người gửi, KHÔNG dùng để gắn cho nhân viên khác.\n"
                ."• Để thêm {$targetUser->name}: nhờ {$targetUser->name} tự nhắn trực tiếp \"/link {$argument}\" (hoặc chỉ nhắn SĐT {$argument}) từ Zalo của họ để gửi yêu cầu duyệt 1 chạm tới Admin.\n"
                ."• Nếu Admin cố ý muốn đổi tài khoản ERP cho Zalo này: hãy gỡ liên kết cũ trước bằng lệnh /member unlink {$unlinkTarget} {$fromId}"
            );

            return;
        }

        // Security Layer 1: Do NOT allow self-unlock if Admin previously locked this ERP user or sender Zalo ID.
        $isTargetLockedByAdmin = ZaloLink::query()
            ->where('user_id', $targetUser->id)
            ->whereNotNull('zalo_user_id')
            ->where('is_active', false)
            ->exists();

        $isSenderLockedByAdmin = ZaloLink::query()
            ->where('zalo_user_id', $fromId)
            ->where('is_active', false)
            ->exists();

        if ($isTargetLockedByAdmin || $isSenderLockedByAdmin) {
            Log::warning('ProcessZaloBotUpdateJob: /link blocked by security layer 1 (admin locked)', [
                'trace_id' => $this->traceId,
                'chat_id' => $chatId,
                'from_id' => $fromId,
                'display_name' => $displayName !== '' ? $displayName : null,
                'target_user_id' => $targetUser->id,
                'target_locked' => $isTargetLockedByAdmin,
                'sender_locked' => $isSenderLockedByAdmin,
            ]);

            $zalo->sendMessage(
                $chatId,
                '⛔ Tài khoản của bạn đang bị quản trị viên khóa quyền dùng Bot. Vui lòng liên hệ Admin để mở lại.'
            );

            return;
        }

        $alreadyLinkedToTarget = ZaloLink::query()
            ->where('user_id', $targetUser->id)
            ->where('zalo_user_id', $fromId)
            ->where('is_active', true)
            ->exists();

        $conflictingLinks = $alreadyLinkedToTarget
            ? collect()
            : ZaloLink::query()
                ->where('user_id', $targetUser->id)
                ->where('is_active', true)
                ->whereNotNull('zalo_user_id')
                ->where('zalo_user_id', '!=', $fromId)
                ->orderByDesc('linked_at')
                ->orderByDesc('id')
                ->get();

        $holderNames = $conflictingLinks
            ->map(static function (ZaloLink $row): string {
                $name = is_string($row->zalo_display_name) ? trim($row->zalo_display_name) : '';

                return $name !== '' ? $name : (string) $row->zalo_user_id;
            })
            ->unique()
            ->values()
            ->all();

        $adminZaloIds = array_values(array_filter(
            array_map(static fn (mixed $v): string => trim((string) $v), (array) config('zalo_bot.admin_zalo_user_ids', [])),
            static fn (string $v): bool => $v !== ''
        ));

        $requireAdminApproval = (bool) config('zalo_bot.require_admin_approval', true);
        $isConfiguredAdminZalo = in_array($fromId, $adminZaloIds, true);

        // Instant-link bypass only when:
        // 1) Same Zalo ID re-linking same ERP account
        // 2) Sender Zalo ID is explicitly whitelisted in config('zalo_bot.admin_zalo_user_ids')
        // 3) Admin approval gate is disabled AND no conflicting Zalo link exists
        $canInstantLink = $alreadyLinkedToTarget
            || $isConfiguredAdminZalo
            || (! $requireAdminApproval && $conflictingLinks->isEmpty());

        if (! $canInstantLink) {
            if (! $requireAdminApproval) {
                // Security Layer 2 (when admin approval mode is disabled): reject hijack with actionable instructions.
                $holderDisplay = implode(', ', $holderNames);
                $identifierHint = is_string($targetUser->phone) && trim($targetUser->phone) !== ''
                    ? trim($targetUser->phone)
                    : (string) $targetUser->email;

                Log::warning('ProcessZaloBotUpdateJob: /link blocked by security layer 2 (already linked to another Zalo ID)', [
                    'trace_id' => $this->traceId,
                    'chat_id' => $chatId,
                    'from_id' => $fromId,
                    'display_name' => $displayName !== '' ? $displayName : null,
                    'target_user_id' => $targetUser->id,
                    'conflicting_zalo_user_ids' => $conflictingLinks->pluck('zalo_user_id')->values()->all(),
                    'conflicting_display_names' => $holderNames,
                ]);

                $zalo->sendMessage(
                    $chatId,
                    "⚠️ Tài khoản ERP {$targetUser->name} đã được liên kết với một tài khoản Zalo khác (\"{$holderDisplay}\").\n"
                    ."• Nếu bị gắn nhầm hoặc muốn đổi sang Zalo này: nhờ Admin chạy /member unlink {$identifierHint} để gỡ liên kết cũ, sau đó bạn nhắn lại /link {$identifierHint}.\n"
                    ."• Nếu cần thêm một Zalo ID phụ cho cùng tài khoản: nhờ Admin chạy /member code {$identifierHint}."
                );

                return;
            }

            // Check for an active proactive /duyet pre-approval for this ERP user before creating a pending request.
            if ($this->tryAutoActivateViaPreapproval(
                targetUser: $targetUser,
                chatId: $chatId,
                fromId: $fromId,
                displayName: $displayName,
                zalo: $zalo
            )) {
                return;
            }

            // 1-Word Admin Approval flow (stored in zalo_pending_actions, zero DB migrations).
            $this->createOrReuseLinkApprovalRequest(
                targetUser: $targetUser,
                argument: $argument,
                chatId: $chatId,
                chatType: $chatType,
                fromId: $fromId,
                displayName: $displayName,
                conflictingLinks: $conflictingLinks,
                holderNames: $holderNames,
                zalo: $zalo
            );

            return;
        }

        ZaloLink::query()->updateOrCreate(
            ['zalo_user_id' => $fromId],
            [
                'user_id' => $targetUser->id,
                'zalo_display_name' => $displayName !== '' ? $displayName : null,
                'link_code' => null,
                'link_code_expires_at' => null,
                'linked_at' => now(),
                'is_active' => true,
            ]
        );

        // Clear any leftover unlinked code row for this user.
        ZaloLink::query()
            ->where('user_id', $targetUser->id)
            ->whereNull('zalo_user_id')
            ->whereNotNull('link_code')
            ->update([
                'link_code' => null,
                'link_code_expires_at' => null,
                'is_active' => false,
            ]);

        $this->cancelPendingGuestOnboardingForZaloId($fromId, 'Superseded by /link self-link');

        $targetUser->loadMissing('roles');
        $roleLabel = $this->resolveMemberRoleLabel($targetUser);
        $zaloLabel = $displayName !== '' ? "\"{$displayName}\" (Zalo ID: {$fromId})" : "Zalo ID: {$fromId}";

        Log::info('ProcessZaloBotUpdateJob: /link succeeded via self-link', [
            'trace_id' => $this->traceId,
            'chat_id' => $chatId,
            'from_id' => $fromId,
            'display_name' => $displayName !== '' ? $displayName : null,
            'target_user_id' => $targetUser->id,
            'identifier_type' => $isEmail ? 'email' : 'phone',
            'was_relink' => $alreadyLinkedToTarget,
        ]);

        $zalo->sendMessage(
            $chatId,
            "✅ Đã liên kết thành công tài khoản {$targetUser->name} ({$roleLabel}) với Zalo {$zaloLabel}! Bạn có thể bắt đầu hỏi Bot An Nhà ngay bây giờ."
        );
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ZaloLink>  $conflictingLinks
     * @param  array<int, string>  $holderNames
     */
    private function createOrReuseLinkApprovalRequest(
        User $targetUser,
        string $argument,
        string $chatId,
        string $chatType,
        string $fromId,
        string $displayName,
        $conflictingLinks,
        array $holderNames,
        ZaloBotApiService $zalo
    ): void {
        $targetUser->loadMissing('roles');
        $roleLabel = $this->resolveMemberRoleLabel($targetUser);
        $ttl = max(5, (int) config('zalo_bot.link_approval_ttl_minutes', 30));
        $isConflict = $conflictingLinks->isNotEmpty();
        $holderDisplay = implode(', ', $holderNames);
        $requesterLabel = $displayName !== '' ? "{$displayName} ({$fromId})" : $fromId;
        $identifierHint = is_string($targetUser->phone) && trim($targetUser->phone) !== ''
            ? trim($targetUser->phone)
            : (string) $targetUser->email;

        $payloadArgs = [
            'requester_from_id' => $fromId,
            'requester_display_name' => $displayName !== '' ? $displayName : null,
            'requester_chat_id' => $chatId,
            'requester_chat_type' => $chatType,
            'identifier' => $argument,
            'is_conflict' => $isConflict,
            'holder_names' => $holderNames,
            'holder_zalo_ids' => $conflictingLinks
                ->pluck('zalo_user_id')
                ->map(static fn ($id): string => (string) $id)
                ->values()
                ->all(),
        ];

        $existingPendingRows = ZaloPendingAction::query()
            ->where('tool_name', self::LINK_APPROVAL_TOOL_NAME)
            ->where('zalo_user_id', $fromId)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->latest('created_at')
            ->get();

        /** @var ZaloPendingAction|null $sameTargetPending */
        $sameTargetPending = $existingPendingRows->first(
            static fn (ZaloPendingAction $row): bool => (int) $row->user_id === (int) $targetUser->id
        );

        if ($sameTargetPending instanceof ZaloPendingAction) {
            $sameTargetPending->update([
                'chat_id' => $chatId,
                'arguments' => $payloadArgs,
                'expires_at' => now()->addMinutes($ttl),
            ]);

            $existingCode = (string) $sameTargetPending->confirm_code;

            Log::info('ProcessZaloBotUpdateJob: /link pending admin approval reused', [
                'trace_id' => $this->traceId,
                'action_id' => $sameTargetPending->id,
                'confirm_code' => $existingCode,
                'chat_id' => $chatId,
                'from_id' => $fromId,
                'target_user_id' => $targetUser->id,
                'is_conflict' => $isConflict,
            ]);

            $zalo->sendMessage(
                $chatId,
                $this->formatRequesterApprovalWaitingMessage(
                    requesterLabel: $requesterLabel,
                    targetUser: $targetUser,
                    roleLabel: $roleLabel,
                    code: $existingCode,
                    ttl: $ttl,
                    isConflict: $isConflict,
                    holderDisplay: $holderDisplay
                )
            );

            return;
        }

        // Cancel older pending link requests from this same Zalo ID targeting a different ERP user (e.g. typo fix).
        $otherTargetIds = $existingPendingRows
            ->filter(static fn (ZaloPendingAction $row): bool => (int) $row->user_id !== (int) $targetUser->id)
            ->pluck('id')
            ->all();

        if ($otherTargetIds !== []) {
            ZaloPendingAction::query()
                ->whereIn('id', $otherTargetIds)
                ->update([
                    'status' => 'cancelled',
                    'resolved_at' => now(),
                    'result_summary' => 'Replaced by newer link request',
                ]);
        }

        $approvalCode = $this->generateUniqueLinkApprovalCode();

        $pending = ZaloPendingAction::query()->create([
            'confirm_code' => $approvalCode,
            'chat_id' => $chatId,
            'zalo_user_id' => $fromId,
            'user_id' => $targetUser->id,
            'tool_name' => self::LINK_APPROVAL_TOOL_NAME,
            'arguments' => $payloadArgs,
            'preview_text' => "Liên kết Zalo {$requesterLabel} -> ERP {$targetUser->name} ({$roleLabel})",
            'status' => 'pending',
            'expires_at' => now()->addMinutes($ttl),
        ]);

        $this->cancelPendingGuestOnboardingForZaloId($fromId, 'Superseded by explicit /link approval request');

        // Reply to requester first.
        $zalo->sendMessage(
            $chatId,
            $this->formatRequesterApprovalWaitingMessage(
                requesterLabel: $requesterLabel,
                targetUser: $targetUser,
                roleLabel: $roleLabel,
                code: $approvalCode,
                ttl: $ttl,
                isConflict: $isConflict,
                holderDisplay: $holderDisplay
            )
        );

        // Proactively push 1-1 DM to active Bot Admins (soft-fail per recipient).
        $adminRecipients = $this->resolveAdminNotificationZaloIds([$chatId, $fromId]);
        $adminAlert = "🔔 Yêu cầu liên kết Bot mới (mã: {$approvalCode})\n"
            ."• Zalo: {$requesterLabel}\n"
            ."• ERP: {$targetUser->name} ({$roleLabel} - {$identifierHint})\n";

        if ($isConflict) {
            $adminAlert .= "⚠️ Đang gắn với Zalo: \"{$holderDisplay}\"\n"
                ."👉 THAY {$approvalCode} (đổi sang Zalo mới) | DUYET {$approvalCode} (dùng cả 2 Zalo) | TUCHOI {$approvalCode} (từ chối).";
        } else {
            $adminAlert .= "👉 Trả lời nhanh: DUYET (hoặc DUYET {$approvalCode}) để duyệt, TUCHOI {$approvalCode} để từ chối.";
        }

        $notifiedAdmins = 0;
        foreach ($adminRecipients as $adminZaloId) {
            try {
                $res = $zalo->sendMessage($adminZaloId, $adminAlert);
                if ($res['ok'] ?? true) {
                    $notifiedAdmins++;
                } else {
                    Log::warning('ProcessZaloBotUpdateJob: admin link-approval DM returned error', [
                        'trace_id' => $this->traceId,
                        'action_id' => $pending->id,
                        'admin_zalo_id' => $adminZaloId,
                        'status' => $res['status'] ?? null,
                    ]);
                }
            } catch (Throwable $e) {
                Log::warning('ProcessZaloBotUpdateJob: admin link-approval DM failed safely', [
                    'trace_id' => $this->traceId,
                    'action_id' => $pending->id,
                    'admin_zalo_id' => $adminZaloId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::info('ProcessZaloBotUpdateJob: /link pending admin approval created', [
            'trace_id' => $this->traceId,
            'action_id' => $pending->id,
            'confirm_code' => $approvalCode,
            'chat_id' => $chatId,
            'chat_type' => $chatType,
            'from_id' => $fromId,
            'display_name' => $displayName !== '' ? $displayName : null,
            'target_user_id' => $targetUser->id,
            'is_conflict' => $isConflict,
            'admin_recipients_count' => count($adminRecipients),
            'notified_admins_count' => $notifiedAdmins,
        ]);
    }

    private function formatRequesterApprovalWaitingMessage(
        string $requesterLabel,
        User $targetUser,
        string $roleLabel,
        string $code,
        int $ttl,
        bool $isConflict,
        string $holderDisplay
    ): string {
        if ($isConflict) {
            return "⏳ Tài khoản ERP {$targetUser->name} hiện đang gắn với Zalo (\"{$holderDisplay}\").\n"
                ."Đã gửi yêu cầu liên kết Zalo \"{$requesterLabel}\" -> ERP {$targetUser->name} ({$roleLabel}) tới Admin duyệt (mã: {$code}, hiệu lực {$ttl} phút).\n"
                ."👉 Admin chỉ cần nhắn: THAY {$code} (đổi sang Zalo mới) hoặc DUYET {$code} (dùng cả 2 Zalo).";
        }

        return "⏳ Đã gửi yêu cầu liên kết Zalo \"{$requesterLabel}\" -> ERP {$targetUser->name} ({$roleLabel}) tới Admin duyệt (mã: {$code}, hiệu lực {$ttl} phút).\n"
            ."👉 Admin chỉ cần nhắn: DUYET {$code} (hoặc nhắn DUYET) là bạn dùng Bot được ngay.";
    }

    private function generateUniqueLinkApprovalCode(): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $candidate = (string) random_int(1000, 9999);
            $exists = ZaloPendingAction::query()
                ->where('confirm_code', $candidate)
                ->where('status', 'pending')
                ->exists();

            if (! $exists) {
                return $candidate;
            }
        }

        return (string) random_int(1000, 9999);
    }

    /**
     * @param  array<int, string>  $excludeIds
     * @return array<int, string>
     */
    private function resolveAdminNotificationZaloIds(array $excludeIds = []): array
    {
        $excluded = array_values(array_filter(
            array_map('trim', $excludeIds),
            static fn (string $v): bool => $v !== ''
        ));

        $adminZaloIds = array_values(array_filter(
            array_map(static fn (mixed $v): string => trim((string) $v), (array) config('zalo_bot.admin_zalo_user_ids', [])),
            static fn (string $v): bool => $v !== ''
        ));

        $activeLinks = ZaloLink::query()
            ->with(['user.roles'])
            ->whereNotNull('zalo_user_id')
            ->where('zalo_user_id', '!=', '')
            ->where('is_active', true)
            ->get();

        foreach ($activeLinks as $row) {
            $zaloId = trim((string) $row->zalo_user_id);
            if ($zaloId !== '' && $row->user instanceof User && $this->isBotAdmin($row->user, $zaloId)) {
                $adminZaloIds[] = $zaloId;
            }
        }

        return array_values(array_unique(array_filter(
            $adminZaloIds,
            static fn (string $id): bool => $id !== '' && ! in_array($id, $excluded, true)
        )));
    }

    private function handleLinkApprovalCommand(
        string $text,
        string $chatId,
        string $fromId,
        ZaloBotApiService $zalo
    ): bool {
        $candidate = trim((string) preg_replace('/^@\S+\s+/u', '', $text));
        $pattern = '/^(DUYET|DUYỆT|THAY|TUCHOI|TỪ\s*CHỐI)(?:\s+([0-9]{4}))?$/iu';

        if (! preg_match($pattern, $text, $matches)) {
            if (! preg_match($pattern, $candidate, $matches)) {
                return false;
            }
        }

        $rawVerb = mb_strtoupper(preg_replace('/\s+/u', '', $matches[1]) ?? $matches[1], 'UTF-8');
        $verb = match ($rawVerb) {
            'DUYET', 'DUYỆT' => 'DUYET',
            'THAY' => 'THAY',
            default => 'TUCHOI',
        };
        $code = isset($matches[2]) && trim($matches[2]) !== '' ? trim($matches[2]) : null;

        $adminUser = $this->resolveBotAdminUser($fromId);

        if (! $adminUser instanceof User) {
            if ($code !== null) {
                $pendingExists = ZaloPendingAction::query()
                    ->where('tool_name', self::LINK_APPROVAL_TOOL_NAME)
                    ->where('confirm_code', $code)
                    ->where('status', 'pending')
                    ->where('expires_at', '>', now())
                    ->exists();

                if ($pendingExists) {
                    $zalo->sendMessage(
                        $chatId,
                        '⛔ Chỉ Admin/Owner mới có quyền duyệt yêu cầu liên kết tài khoản.'
                    );

                    return true;
                }
            }

            // Do NOT hijack normal chat messages from non-admin users.
            return false;
        }

        $activePending = ZaloPendingAction::query()
            ->with(['user.roles'])
            ->where('tool_name', self::LINK_APPROVAL_TOOL_NAME)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->latest('created_at')
            ->get();

        /** @var ZaloPendingAction|null $action */
        $action = null;

        if ($code !== null) {
            $action = $activePending->firstWhere('confirm_code', $code);

            if (! $action instanceof ZaloPendingAction) {
                /** @var ZaloPendingAction|null $expiredPending */
                $expiredPending = ZaloPendingAction::query()
                    ->where('tool_name', self::LINK_APPROVAL_TOOL_NAME)
                    ->where('confirm_code', $code)
                    ->where('status', 'pending')
                    ->latest('created_at')
                    ->first();

                if ($expiredPending instanceof ZaloPendingAction && $expiredPending->isExpired()) {
                    $expiredPending->update([
                        'status' => 'expired',
                        'resolved_at' => now(),
                        'result_summary' => 'Hết hạn duyệt liên kết.',
                    ]);

                    $zalo->sendMessage($chatId, "⏰ Yêu cầu liên kết mã {$code} đã hết hạn duyệt.");

                    return true;
                }

                $zalo->sendMessage($chatId, "❌ Không tìm thấy yêu cầu liên kết mã {$code} (đã xử lý hoặc hết hạn).");

                return true;
            }
        } else {
            if ($activePending->isEmpty()) {
                // Do NOT swallow Admin's normal AI message when nothing is pending.
                return false;
            }

            if ($activePending->count() > 1) {
                $lines = ["⚠️ Hiện có {$activePending->count()} yêu cầu liên kết đang chờ duyệt. Vui lòng nhập kèm mã 4 số:"];
                foreach ($activePending as $row) {
                    $rowArgs = is_array($row->arguments) ? $row->arguments : [];
                    $reqName = trim((string) ($rowArgs['requester_display_name'] ?? ''));
                    $reqFrom = trim((string) ($rowArgs['requester_from_id'] ?? $row->zalo_user_id));
                    $reqLabel = $reqName !== '' ? "{$reqName} ({$reqFrom})" : $reqFrom;
                    $erpName = $row->user instanceof User ? $row->user->name : "User #{$row->user_id}";
                    $lines[] = "• {$row->confirm_code} — Zalo {$reqLabel} -> ERP {$erpName}";
                }
                $lines[] = '👉 Nhắn: DUYET <MÃ> | THAY <MÃ> | TUCHOI <MÃ>';

                $zalo->sendMessage($chatId, implode("\n", $lines));

                return true;
            }

            $action = $activePending->first();
        }

        if (! $action instanceof ZaloPendingAction) {
            return false;
        }

        $this->executeLinkApprovalAction($action, $verb, $adminUser, $chatId, $fromId, $zalo);

        return true;
    }

    private function resolveBotAdminUser(string $fromId): ?User
    {
        /** @var ZaloLink|null $senderLink */
        $senderLink = ZaloLink::query()
            ->with(['user.roles'])
            ->where('zalo_user_id', $fromId)
            ->where('is_active', true)
            ->first();

        if ($senderLink instanceof ZaloLink && $senderLink->user instanceof User && $this->isBotAdmin($senderLink->user, $fromId)) {
            return $senderLink->user;
        }

        return null;
    }

    private function handleDuyetCommand(
        string $argument,
        string $chatId,
        string $fromId,
        ZaloBotApiService $zalo
    ): void {
        $adminUser = $this->resolveBotAdminUser($fromId);
        if (! $adminUser instanceof User) {
            $zalo->sendMessage($chatId, '⛔ Chỉ Admin/Owner mới có quyền sử dụng lệnh /duyet.');

            return;
        }

        $trimmed = trim($argument);

        // 2-token guest selector syntax: /duyet <1|G482> <SĐT|email>
        $tokens = preg_split('/\s+/u', $trimmed, 3) ?: [];
        if (
            count($tokens) === 2
            && (preg_match('/^[1-9][0-9]*$/', $tokens[0]) === 1 || preg_match('/^G[0-9]{3}$/i', $tokens[0]) === 1)
        ) {
            $selector = $tokens[0];
            $identifier = $tokens[1];

            $waitingGuests = ZaloPendingAction::query()
                ->where('tool_name', self::GUEST_ONBOARDING_TOOL_NAME)
                ->where('status', 'pending')
                ->where('expires_at', '>', now())
                ->oldest('created_at')
                ->orderBy('id')
                ->get();

            /** @var ZaloPendingAction|null $selectedGuest */
            $selectedGuest = null;
            if (preg_match('/^G[0-9]{3}$/i', $selector) === 1) {
                $upperSelector = strtoupper($selector);
                $selectedGuest = $waitingGuests->first(
                    static fn (ZaloPendingAction $row): bool => strtoupper((string) $row->confirm_code) === $upperSelector
                );
            } else {
                $selectedGuest = $waitingGuests->get(((int) $selector) - 1);
            }

            if (! $selectedGuest instanceof ZaloPendingAction) {
                $zalo->sendMessage(
                    $chatId,
                    "❌ Không tìm thấy nhân viên đang chờ kích hoạt với mã/số thứ tự \"{$selector}\" (có thể đã được duyệt hoặc hết hạn)."
                );

                return;
            }

            $targetUser = $this->resolveSingleErpUserForAdmin($identifier, $chatId, $zalo);
            if (! $targetUser instanceof User) {
                return;
            }

            $this->bindGuestOnboardingToUser($selectedGuest, $targetUser, $adminUser, $chatId, $fromId, $zalo);

            return;
        }

        // Bare /duyet or 4-digit code /duyet 4821 -> delegate to 1-word approval flow.
        if ($trimmed === '' || preg_match('/^[0-9]{4}$/', $trimmed) === 1) {
            $handled = $this->handleLinkApprovalCommand(
                'DUYET'.($trimmed !== '' ? ' '.$trimmed : ''),
                $chatId,
                $fromId,
                $zalo
            );

            if (! $handled) {
                $waitingGuests = ZaloPendingAction::query()
                    ->where('tool_name', self::GUEST_ONBOARDING_TOOL_NAME)
                    ->where('status', 'pending')
                    ->where('expires_at', '>', now())
                    ->oldest('created_at')
                    ->orderBy('id')
                    ->get();

                if ($waitingGuests->isNotEmpty()) {
                    $zalo->sendMessage($chatId, $this->formatWaitingGuestsListMessage($waitingGuests, '<SĐT>'));

                    return;
                }

                $zalo->sendMessage(
                    $chatId,
                    "ℹ️ Hiện không có yêu cầu chờ duyệt.\n👉 Để chủ động mở trước cho nhân viên, nhắn: /duyet <SĐT hoặc email>"
                );
            }

            return;
        }

        $targetUser = $this->resolveSingleErpUserForAdmin($trimmed, $chatId, $zalo);
        if (! $targetUser instanceof User) {
            return;
        }

        $targetUser->loadMissing('roles');
        $roleLabel = $this->resolveMemberRoleLabel($targetUser);
        $crmScopeSummary = BiFormattingHelper::formatCrmPermissionSummary($targetUser);
        $identifierHint = is_string($targetUser->phone) && trim($targetUser->phone) !== ''
            ? trim($targetUser->phone)
            : (string) $targetUser->email;
        $ttlHours = max(1, (int) config('zalo_bot.link_preapprove_ttl_hours', 24));

        // Priority 1: Pending approval request already exists for this ERP user -> approve immediately!
        /** @var ZaloPendingAction|null $pendingApproval */
        $pendingApproval = ZaloPendingAction::query()
            ->with(['user.roles'])
            ->where('tool_name', self::LINK_APPROVAL_TOOL_NAME)
            ->where('user_id', $targetUser->id)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->latest('created_at')
            ->first();

        if ($pendingApproval instanceof ZaloPendingAction) {
            $this->executeLinkApprovalAction($pendingApproval, 'DUYET', $adminUser, $chatId, $fromId, $zalo);

            return;
        }

        $activeLinks = ZaloLink::query()
            ->where('user_id', $targetUser->id)
            ->whereNotNull('zalo_user_id')
            ->where('zalo_user_id', '!=', '')
            ->where('is_active', true)
            ->orderByDesc('linked_at')
            ->orderByDesc('id')
            ->get();

        $lockedLinksCount = ZaloLink::query()
            ->where('user_id', $targetUser->id)
            ->whereNotNull('zalo_user_id')
            ->where('zalo_user_id', '!=', '')
            ->where('is_active', false)
            ->count();

        $waitingGuests = ZaloPendingAction::query()
            ->where('tool_name', self::GUEST_ONBOARDING_TOOL_NAME)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->oldest('created_at')
            ->orderBy('id')
            ->get();

        // Priority 2: Target ERP user has NO active link and guest(s) are waiting -> bind 1 guest immediately (or list if >= 2).
        if ($activeLinks->isEmpty() && $waitingGuests->isNotEmpty()) {
            if ($waitingGuests->count() === 1) {
                /** @var ZaloPendingAction $onlyGuest */
                $onlyGuest = $waitingGuests->first();
                $this->bindGuestOnboardingToUser($onlyGuest, $targetUser, $adminUser, $chatId, $fromId, $zalo);

                return;
            }

            $zalo->sendMessage($chatId, $this->formatWaitingGuestsListMessage($waitingGuests, $identifierHint));

            return;
        }

        // Priority 3: Locked links exist and no active links (and 0 waiting guests) -> unlock immediately.
        if ($activeLinks->isEmpty() && $lockedLinksCount > 0) {
            DB::transaction(function () use ($targetUser, $adminUser): void {
                ZaloLink::query()
                    ->where('user_id', $targetUser->id)
                    ->whereNotNull('zalo_user_id')
                    ->where('zalo_user_id', '!=', '')
                    ->update(['is_active' => true]);

                ZaloPendingAction::query()
                    ->where('tool_name', self::LINK_PREAPPROVE_TOOL_NAME)
                    ->where('user_id', $targetUser->id)
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'cancelled',
                        'resolved_at' => now(),
                        'result_summary' => "Cleared on /duyet unlock by Admin #{$adminUser->id}",
                    ]);
            });

            Log::info('ProcessZaloBotUpdateJob: /duyet unlocked existing member', [
                'trace_id' => $this->traceId,
                'chat_id' => $chatId,
                'admin_user_id' => $adminUser->id,
                'admin_zalo_user_id' => $fromId,
                'target_user_id' => $targetUser->id,
                'unlocked_count' => $lockedLinksCount,
            ]);

            $zalo->sendMessage(
                $chatId,
                "✅ Đã mở lại quyền sử dụng Bot cho {$targetUser->name} ({$roleLabel})!\n"
                ."🔐 Phạm vi tra cứu CRM: {$crmScopeSummary}"
            );

            return;
        }

        // Priority 4 (Already active link OR 0 waiting guests & unlinked): create/refresh 24h proactive pre-approval.
        $preapprove = $this->upsertPreapproveRequest($targetUser, $adminUser, $chatId, $fromId, $trimmed, $ttlHours);

        if ($activeLinks->isNotEmpty()) {
            $holderNames = $activeLinks
                ->map(static function (ZaloLink $row): string {
                    $name = is_string($row->zalo_display_name) ? trim($row->zalo_display_name) : '';

                    return $name !== '' ? "{$name} ({$row->zalo_user_id})" : (string) $row->zalo_user_id;
                })
                ->unique()
                ->values()
                ->all();
            $holderDisplay = implode(', ', $holderNames);

            Log::info('ProcessZaloBotUpdateJob: /duyet pre-approval created for already-active member', [
                'trace_id' => $this->traceId,
                'action_id' => $preapprove->id,
                'chat_id' => $chatId,
                'admin_user_id' => $adminUser->id,
                'admin_zalo_user_id' => $fromId,
                'target_user_id' => $targetUser->id,
                'ttl_hours' => $ttlHours,
            ]);

            $extraGuestHint = '';
            if ($waitingGuests->isNotEmpty()) {
                $firstGuestCode = (string) $waitingGuests->first()->confirm_code;
                $extraGuestHint = "\n💡 Nếu anh cố ý muốn gắn khách đang chờ ({$firstGuestCode}) vào tài khoản này, hãy dùng: /duyet {$firstGuestCode} {$identifierHint} (hoặc /member unlink {$identifierHint} để gỡ Zalo cũ trước).";
            }

            $zalo->sendMessage(
                $chatId,
                "✅ {$targetUser->name} ({$roleLabel}) đã đang hoạt động (Zalo: {$holderDisplay}).\n"
                ."🔐 Phạm vi tra cứu CRM: {$crmScopeSummary}\n"
                ."Đã mở sẵn quyền thêm/liên kết mới trong {$ttlHours} giờ nếu nhân viên muốn gắn thêm Zalo khác (hoặc dùng /member unlink {$identifierHint} để gỡ Zalo cũ)."
                .$extraGuestHint
            );

            return;
        }

        Log::info('ProcessZaloBotUpdateJob: /duyet proactive pre-approval created', [
            'trace_id' => $this->traceId,
            'action_id' => $preapprove->id,
            'chat_id' => $chatId,
            'admin_user_id' => $adminUser->id,
            'admin_zalo_user_id' => $fromId,
            'target_user_id' => $targetUser->id,
            'ttl_hours' => $ttlHours,
        ]);

        $zalo->sendMessage(
            $chatId,
            "✅ Đã duyệt trước cho {$targetUser->name} ({$roleLabel} - {$identifierHint}), hiệu lực {$ttlHours} giờ.\n"
            ."🔐 Phạm vi tra cứu CRM: {$crmScopeSummary}\n"
            ."👉 Nhân viên chỉ cần nhắn số {$identifierHint} vào Bot là kích hoạt dùng ngay lập tức, anh không cần duyệt lại."
        );
    }

    private function handleHuyCommand(
        string $argument,
        string $chatId,
        string $fromId,
        ZaloBotApiService $zalo
    ): void {
        $adminUser = $this->resolveBotAdminUser($fromId);
        if (! $adminUser instanceof User) {
            $zalo->sendMessage($chatId, '⛔ Chỉ Admin/Owner mới có quyền sử dụng lệnh /huy.');

            return;
        }

        $trimmed = trim($argument);

        // Guest onboarding code cancellation: /huy G482
        if (preg_match('/^G[0-9]{3}$/i', $trimmed) === 1) {
            $upperCode = strtoupper($trimmed);

            /** @var ZaloPendingAction|null $guestRow */
            $guestRow = ZaloPendingAction::query()
                ->where('tool_name', self::GUEST_ONBOARDING_TOOL_NAME)
                ->where('confirm_code', $upperCode)
                ->where('status', 'pending')
                ->latest('created_at')
                ->first();

            if (! $guestRow instanceof ZaloPendingAction) {
                $zalo->sendMessage($chatId, "❌ Không tìm thấy yêu cầu kích hoạt mã {$upperCode} (đã xử lý hoặc hết hạn).");

                return;
            }

            $guestArgs = is_array($guestRow->arguments) ? $guestRow->arguments : [];
            $guestName = trim((string) ($guestArgs['guest_display_name'] ?? ''));
            $guestFromId = trim((string) ($guestArgs['guest_from_id'] ?? $guestRow->zalo_user_id));
            $guestLabel = $guestName !== '' ? "{$guestName} ({$guestFromId})" : $guestFromId;

            $guestRow->update([
                'status' => 'cancelled',
                'resolved_at' => now(),
                'result_summary' => "/huy by Admin #{$adminUser->id} ({$adminUser->name})",
            ]);

            Log::info('ProcessZaloBotUpdateJob: guest onboarding cancelled via /huy', [
                'trace_id' => $this->traceId,
                'action_id' => $guestRow->id,
                'guest_code' => $upperCode,
                'admin_user_id' => $adminUser->id,
                'guest_from_id' => $guestFromId,
            ]);

            $zalo->sendMessage($chatId, "❌ Đã bỏ qua yêu cầu kích hoạt của Zalo {$guestLabel} (mã {$upperCode}).");

            return;
        }

        // Bare /huy or 4-digit code /huy 4821 -> delegate to TUCHOI approval flow.
        if ($trimmed === '' || preg_match('/^[0-9]{4}$/', $trimmed) === 1) {
            $handled = $this->handleLinkApprovalCommand(
                'TUCHOI'.($trimmed !== '' ? ' '.$trimmed : ''),
                $chatId,
                $fromId,
                $zalo
            );

            if (! $handled) {
                $zalo->sendMessage(
                    $chatId,
                    "ℹ️ Hiện không có yêu cầu chờ duyệt.\n👉 Để hủy duyệt hoặc khóa quyền 1 nhân viên, nhắn: /huy <SĐT hoặc email>"
                );
            }

            return;
        }

        $targetUser = $this->resolveSingleErpUserForAdmin($trimmed, $chatId, $zalo);
        if (! $targetUser instanceof User) {
            return;
        }

        if ((int) $targetUser->id === (int) $adminUser->id) {
            $zalo->sendMessage($chatId, '⚠️ Bạn không thể tự khóa quyền hỏi Bot của chính mình.');

            return;
        }

        $targetUser->loadMissing('roles');
        $roleLabel = $this->resolveMemberRoleLabel($targetUser);
        $identifierHint = is_string($targetUser->phone) && trim($targetUser->phone) !== ''
            ? trim($targetUser->phone)
            : (string) $targetUser->email;

        /** @var array<int, array{chat_id: string, confirm_code: string}> $rejectedRequesters */
        $rejectedRequesters = [];
        $cancelledApprovals = 0;
        $cancelledPreapprovals = 0;
        $deactivatedLinks = 0;
        $clearedCodes = 0;

        DB::transaction(function () use (
            $targetUser,
            $adminUser,
            &$rejectedRequesters,
            &$cancelledApprovals,
            &$cancelledPreapprovals,
            &$deactivatedLinks,
            &$clearedCodes
        ): void {
            $pendingApprovals = ZaloPendingAction::query()
                ->where('tool_name', self::LINK_APPROVAL_TOOL_NAME)
                ->where('user_id', $targetUser->id)
                ->where('status', 'pending')
                ->get();

            foreach ($pendingApprovals as $row) {
                $rowArgs = is_array($row->arguments) ? $row->arguments : [];
                $reqChat = trim((string) ($rowArgs['requester_chat_id'] ?? $row->chat_id));
                if ($reqChat !== '') {
                    $rejectedRequesters[] = [
                        'chat_id' => $reqChat,
                        'confirm_code' => (string) $row->confirm_code,
                    ];
                }
            }

            if ($pendingApprovals->isNotEmpty()) {
                $cancelledApprovals = ZaloPendingAction::query()
                    ->whereIn('id', $pendingApprovals->pluck('id')->all())
                    ->update([
                        'status' => 'cancelled',
                        'resolved_at' => now(),
                        'result_summary' => "/huy by Admin #{$adminUser->id} ({$adminUser->name})",
                    ]);
            }

            $cancelledPreapprovals = ZaloPendingAction::query()
                ->where('tool_name', self::LINK_PREAPPROVE_TOOL_NAME)
                ->where('user_id', $targetUser->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'cancelled',
                    'resolved_at' => now(),
                    'result_summary' => "/huy by Admin #{$adminUser->id} ({$adminUser->name})",
                ]);

            $deactivatedLinks = ZaloLink::query()
                ->where('user_id', $targetUser->id)
                ->whereNotNull('zalo_user_id')
                ->where('zalo_user_id', '!=', '')
                ->where('is_active', true)
                ->update([
                    'is_active' => false,
                    'link_code' => null,
                    'link_code_expires_at' => null,
                ]);

            $clearedCodes = ZaloLink::query()
                ->where('user_id', $targetUser->id)
                ->whereNotNull('link_code')
                ->update([
                    'is_active' => false,
                    'link_code' => null,
                    'link_code_expires_at' => null,
                ]);
        });

        if ($cancelledApprovals === 0 && $cancelledPreapprovals === 0 && $deactivatedLinks === 0 && $clearedCodes === 0) {
            $zalo->sendMessage(
                $chatId,
                "ℹ️ {$targetUser->name} ({$roleLabel}) hiện không có yêu cầu chờ duyệt hay liên kết đang hoạt động nào."
            );

            return;
        }

        Log::info('ProcessZaloBotUpdateJob: /huy executed for member', [
            'trace_id' => $this->traceId,
            'chat_id' => $chatId,
            'admin_user_id' => $adminUser->id,
            'admin_zalo_user_id' => $fromId,
            'target_user_id' => $targetUser->id,
            'cancelled_approvals' => $cancelledApprovals,
            'cancelled_preapprovals' => $cancelledPreapprovals,
            'deactivated_links' => $deactivatedLinks,
            'cleared_codes' => $clearedCodes,
        ]);

        $summaryLines = [];
        if ($cancelledApprovals > 0) {
            $summaryLines[] = "• Đã từ chối {$cancelledApprovals} yêu cầu chờ duyệt";
        }
        if ($cancelledPreapprovals > 0) {
            $summaryLines[] = "• Đã hủy {$cancelledPreapprovals} lệnh duyệt trước (/duyet)";
        }
        if ($deactivatedLinks > 0) {
            $summaryLines[] = "• Đã khóa {$deactivatedLinks} liên kết Zalo đang hoạt động";
        }
        if ($clearedCodes > 0) {
            $summaryLines[] = "• Đã vô hiệu hóa {$clearedCodes} mã /link cũ";
        }

        $zalo->sendMessage(
            $chatId,
            "🚫 Đã hủy duyệt & khóa quyền Bot của {$targetUser->name} ({$roleLabel}):\n"
            .implode("\n", $summaryLines)."\n"
            ."👉 Để mở lại sau này, anh chỉ cần nhắn /duyet {$identifierHint}."
        );

        foreach ($rejectedRequesters as $notif) {
            if ($notif['chat_id'] === '' || $notif['chat_id'] === $chatId) {
                continue;
            }

            try {
                $zalo->sendMessage(
                    $notif['chat_id'],
                    "❌ Yêu cầu liên kết tài khoản ERP {$targetUser->name} (mã {$notif['confirm_code']}) đã bị quản trị viên hủy."
                );
            } catch (Throwable $e) {
                Log::warning('ProcessZaloBotUpdateJob: failed to notify requester of /huy cancellation', [
                    'trace_id' => $this->traceId,
                    'requester_chat_id' => $notif['chat_id'],
                    'confirm_code' => $notif['confirm_code'],
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function upsertPreapproveRequest(
        User $targetUser,
        User $adminUser,
        string $chatId,
        string $adminFromId,
        string $identifier,
        int $ttlHours
    ): ZaloPendingAction {
        $args = [
            'approved_by_user_id' => $adminUser->id,
            'approved_by_name' => $adminUser->name,
            'approved_by_zalo_id' => $adminFromId,
            'approved_chat_id' => $chatId,
            'identifier' => $identifier,
        ];

        /** @var ZaloPendingAction|null $existing */
        $existing = ZaloPendingAction::query()
            ->where('tool_name', self::LINK_PREAPPROVE_TOOL_NAME)
            ->where('user_id', $targetUser->id)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->latest('created_at')
            ->first();

        if ($existing instanceof ZaloPendingAction) {
            $existing->update([
                'chat_id' => $chatId,
                'zalo_user_id' => $adminFromId,
                'arguments' => $args,
                'expires_at' => now()->addHours($ttlHours),
            ]);

            return $existing;
        }

        return ZaloPendingAction::query()->create([
            'confirm_code' => 'PRE'.$this->generateUniqueLinkApprovalCode(),
            'chat_id' => $chatId,
            'zalo_user_id' => $adminFromId,
            'user_id' => $targetUser->id,
            'tool_name' => self::LINK_PREAPPROVE_TOOL_NAME,
            'arguments' => $args,
            'preview_text' => "Duyệt trước liên kết ERP {$targetUser->name}",
            'status' => 'pending',
            'expires_at' => now()->addHours($ttlHours),
        ]);
    }

    private function tryAutoActivateViaPreapproval(
        User $targetUser,
        string $chatId,
        string $fromId,
        string $displayName,
        ZaloBotApiService $zalo
    ): bool {
        /** @var ZaloPendingAction|null $preapprove */
        $preapprove = ZaloPendingAction::query()
            ->where('tool_name', self::LINK_PREAPPROVE_TOOL_NAME)
            ->where('user_id', $targetUser->id)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->latest('created_at')
            ->first();

        if (! $preapprove instanceof ZaloPendingAction) {
            return false;
        }

        $executed = DB::transaction(function () use ($preapprove, $targetUser, $fromId, $displayName): bool {
            /** @var ZaloPendingAction|null $locked */
            $locked = ZaloPendingAction::query()
                ->whereKey($preapprove->id)
                ->where('status', 'pending')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof ZaloPendingAction) {
                return false;
            }

            // Release this sender Zalo ID from any other ERP user row (unique constraint).
            ZaloLink::query()
                ->where('zalo_user_id', $fromId)
                ->where('user_id', '!=', $targetUser->id)
                ->update([
                    'zalo_user_id' => null,
                    'zalo_display_name' => null,
                    'is_active' => false,
                ]);

            ZaloLink::query()->updateOrCreate(
                ['zalo_user_id' => $fromId],
                [
                    'user_id' => $targetUser->id,
                    'zalo_display_name' => $displayName !== '' ? $displayName : null,
                    'link_code' => null,
                    'link_code_expires_at' => null,
                    'linked_at' => now(),
                    'is_active' => true,
                ]
            );

            // Clear any leftover unlinked code row for this user.
            ZaloLink::query()
                ->where('user_id', $targetUser->id)
                ->whereNull('zalo_user_id')
                ->whereNotNull('link_code')
                ->update([
                    'link_code' => null,
                    'link_code_expires_at' => null,
                    'is_active' => false,
                ]);

            // Cancel any pending link-approval request from this same sender for this user.
            ZaloPendingAction::query()
                ->where('tool_name', self::LINK_APPROVAL_TOOL_NAME)
                ->where('user_id', $targetUser->id)
                ->where('zalo_user_id', $fromId)
                ->where('status', 'pending')
                ->update([
                    'status' => 'cancelled',
                    'resolved_at' => now(),
                    'result_summary' => "Superseded by /duyet pre-approval #{$locked->id}",
                ]);

            $locked->update([
                'status' => 'confirmed',
                'resolved_at' => now(),
                'result_summary' => "Auto-activated by requester {$fromId} via /duyet pre-approval",
            ]);

            $this->cancelPendingGuestOnboardingForZaloId($fromId, 'Superseded by /duyet pre-approval');

            return true;
        });

        if (! $executed) {
            return false;
        }

        $targetUser->loadMissing('roles');
        $roleLabel = $this->resolveMemberRoleLabel($targetUser);
        $zaloLabel = $displayName !== '' ? "\"{$displayName}\" (Zalo ID: {$fromId})" : "Zalo ID: {$fromId}";
        $requesterLabel = $displayName !== '' ? "{$displayName} ({$fromId})" : $fromId;

        Log::info('ProcessZaloBotUpdateJob: /link auto-activated via /duyet pre-approval', [
            'trace_id' => $this->traceId,
            'action_id' => $preapprove->id,
            'chat_id' => $chatId,
            'from_id' => $fromId,
            'display_name' => $displayName !== '' ? $displayName : null,
            'target_user_id' => $targetUser->id,
        ]);

        $zalo->sendMessage(
            $chatId,
            "✅ Liên kết thành công (đã được Admin duyệt trước)!\n"
            ."• Tài khoản ERP: {$targetUser->name} ({$roleLabel})\n"
            ."• Tài khoản Zalo: {$zaloLabel}\n\n"
            .'Bạn có thể bắt đầu hỏi Bot An Nhà ngay bây giờ.'
        );

        $preArgs = is_array($preapprove->arguments) ? $preapprove->arguments : [];
        $approvedByZaloId = trim((string) ($preArgs['approved_by_zalo_id'] ?? $preapprove->zalo_user_id));
        $adminRecipients = array_values(array_unique(array_filter(
            array_merge(
                $approvedByZaloId !== '' ? [$approvedByZaloId] : [],
                $this->resolveAdminNotificationZaloIds([$chatId, $fromId])
            ),
            static fn (string $id): bool => $id !== '' && $id !== $chatId && $id !== $fromId
        )));

        $confirmNotice = "✅ {$targetUser->name} (Zalo: {$requesterLabel}) đã tự động kích hoạt thành công theo lệnh /duyet trước của anh.";
        foreach ($adminRecipients as $adminZaloId) {
            try {
                $zalo->sendMessage($adminZaloId, $confirmNotice);
            } catch (Throwable $e) {
                Log::warning('ProcessZaloBotUpdateJob: failed to notify admin of pre-approval activation', [
                    'trace_id' => $this->traceId,
                    'action_id' => $preapprove->id,
                    'admin_zalo_id' => $adminZaloId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return true;
    }

    private function handleGuestOnboardingRequest(
        string $pendingQuestion,
        string $chatId,
        string $chatType,
        string $fromId,
        string $displayName,
        string $messageId,
        int $messageDate,
        ZaloBotApiService $zalo
    ): bool {
        $anchorUserId = $this->resolveGuestOnboardingAnchorUserId();
        if ($anchorUserId === null) {
            return false;
        }

        $ttl = max(5, (int) config('zalo_bot.link_approval_ttl_minutes', 30));
        $guestGreeting = $displayName !== '' ? $displayName : 'bạn';
        $guestLabel = $displayName !== '' ? "{$displayName} ({$fromId})" : $fromId;

        $args = [
            'guest_from_id' => $fromId,
            'guest_display_name' => $displayName !== '' ? $displayName : null,
            'guest_chat_id' => $chatId,
            'guest_chat_type' => $chatType,
            'pending_question' => $pendingQuestion,
            'pending_message_id' => $messageId !== '' ? $messageId : null,
            'pending_date' => $messageDate > 0 ? $messageDate : null,
        ];

        /** @var ZaloPendingAction|null $existing */
        $existing = ZaloPendingAction::query()
            ->where('tool_name', self::GUEST_ONBOARDING_TOOL_NAME)
            ->where('zalo_user_id', $fromId)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->latest('created_at')
            ->first();

        if ($existing instanceof ZaloPendingAction) {
            $existing->update([
                'chat_id' => $chatId,
                'arguments' => $args,
                'expires_at' => now()->addMinutes($ttl),
            ]);

            Log::info('ProcessZaloBotUpdateJob: guest onboarding updated (dedup)', [
                'trace_id' => $this->traceId,
                'action_id' => $existing->id,
                'guest_code' => $existing->confirm_code,
                'chat_id' => $chatId,
                'chat_type' => $chatType,
                'from_id' => $fromId,
                'display_name' => $displayName !== '' ? $displayName : null,
            ]);

            $zalo->sendMessage(
                $chatId,
                '⏳ Yêu cầu của bạn đang chờ quản trị viên kích hoạt tài khoản. Ngay khi Admin duyệt xong, Bot sẽ tự trả lời câu hỏi vừa rồi cho bạn!'
            );

            return true;
        }

        $guestCode = $this->generateUniqueGuestOnboardingCode();

        $guestAction = ZaloPendingAction::query()->create([
            'confirm_code' => $guestCode,
            'chat_id' => $chatId,
            'zalo_user_id' => $fromId,
            'user_id' => $anchorUserId,
            'tool_name' => self::GUEST_ONBOARDING_TOOL_NAME,
            'arguments' => $args,
            'preview_text' => "Khách chưa gắn ERP: {$guestLabel}",
            'status' => 'pending',
            'expires_at' => now()->addMinutes($ttl),
        ]);

        $zalo->sendMessage(
            $chatId,
            "👋 Chào {$guestGreeting}! Tài khoản Zalo của bạn chưa được kích hoạt với ERP.\n"
            .'⏳ Bot đã báo cho quản trị viên — ngay khi Admin duyệt xong, Bot sẽ tự trả lời câu hỏi vừa rồi cho bạn (bạn không cần nhắn thêm gì).'
        );

        $adminRecipients = $this->resolveAdminNotificationZaloIds([$chatId, $fromId]);
        $questionPreview = Str::limit($pendingQuestion, 120);
        $adminAlert = "🔔 Nhân viên mới vừa hỏi Bot (chưa gắn ERP - mã {$guestCode}):\n"
            ."• Zalo: {$guestLabel}\n"
            ."• Câu hỏi: \"{$questionPreview}\"\n"
            ."👉 Anh chỉ cần nhắn: /duyet <SĐT của người này> (VD: /duyet 0942129779) — Bot sẽ gắn nick và TỰ TRẢ LỜI luôn câu hỏi trên.\n"
            ."(Nếu có nhiều người chờ: /duyet {$guestCode} <SĐT> | Bỏ qua: /huy {$guestCode})";

        $notifiedAdmins = 0;
        foreach ($adminRecipients as $adminZaloId) {
            try {
                $res = $zalo->sendMessage($adminZaloId, $adminAlert);
                if ($res['ok'] ?? true) {
                    $notifiedAdmins++;
                } else {
                    Log::warning('ProcessZaloBotUpdateJob: admin guest-onboarding DM returned error', [
                        'trace_id' => $this->traceId,
                        'action_id' => $guestAction->id,
                        'guest_code' => $guestCode,
                        'admin_zalo_id' => $adminZaloId,
                        'status' => $res['status'] ?? null,
                    ]);
                }
            } catch (Throwable $e) {
                Log::warning('ProcessZaloBotUpdateJob: admin guest-onboarding DM failed safely', [
                    'trace_id' => $this->traceId,
                    'action_id' => $guestAction->id,
                    'guest_code' => $guestCode,
                    'admin_zalo_id' => $adminZaloId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::info('ProcessZaloBotUpdateJob: guest onboarding created', [
            'trace_id' => $this->traceId,
            'action_id' => $guestAction->id,
            'guest_code' => $guestCode,
            'chat_id' => $chatId,
            'chat_type' => $chatType,
            'from_id' => $fromId,
            'display_name' => $displayName !== '' ? $displayName : null,
            'admin_recipients_count' => count($adminRecipients),
            'notified_admins_count' => $notifiedAdmins,
        ]);

        return true;
    }

    private function resolveGuestOnboardingAnchorUserId(): ?int
    {
        $adminErpIds = array_values(array_filter(
            array_map(static fn (mixed $v): int => (int) $v, (array) config('zalo_bot.admin_erp_user_ids', [])),
            static fn (int $v): bool => $v > 0
        ));

        if ($adminErpIds !== []) {
            $configuredAdminId = User::query()->whereIn('id', $adminErpIds)->orderBy('id')->value('id');
            if ($configuredAdminId !== null) {
                return (int) $configuredAdminId;
            }
        }

        $activeLinks = ZaloLink::query()
            ->with(['user.roles'])
            ->whereNotNull('zalo_user_id')
            ->where('zalo_user_id', '!=', '')
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        foreach ($activeLinks as $row) {
            if ($row->user instanceof User && $this->isBotAdmin($row->user, (string) $row->zalo_user_id)) {
                return (int) $row->user->id;
            }
        }

        $fallbackId = User::query()->orderBy('id')->value('id');

        return $fallbackId !== null ? (int) $fallbackId : null;
    }

    private function generateUniqueGuestOnboardingCode(): string
    {
        for ($attempt = 0; $attempt < 15; $attempt++) {
            $candidate = 'G'.random_int(100, 999);
            $exists = ZaloPendingAction::query()
                ->where('confirm_code', $candidate)
                ->where('status', 'pending')
                ->exists();

            if (! $exists) {
                return $candidate;
            }
        }

        return 'G'.random_int(100, 999);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ZaloPendingAction>  $waitingGuests
     */
    private function formatWaitingGuestsListMessage($waitingGuests, string $phoneHint): string
    {
        $count = $waitingGuests->count();
        $lines = ["⚠️ Hiện có {$count} nhân viên mới đang chờ kích hoạt. Vui lòng chọn đúng người:"];

        foreach ($waitingGuests->values() as $idx => $row) {
            $rowArgs = is_array($row->arguments) ? $row->arguments : [];
            $name = trim((string) ($rowArgs['guest_display_name'] ?? ''));
            $from = trim((string) ($rowArgs['guest_from_id'] ?? $row->zalo_user_id));
            $label = $name !== '' ? "{$name} ({$from})" : $from;
            $q = Str::limit(trim((string) ($rowArgs['pending_question'] ?? '')), 80);
            $qPart = $q !== '' ? " — hỏi: \"{$q}\"" : '';
            $lines[] = ($idx + 1).". {$label} (mã {$row->confirm_code}){$qPart}";
        }

        $firstCode = (string) ($waitingGuests->first()?->confirm_code ?? 'G100');
        $lines[] = "👉 Nhắn: /duyet 1 {$phoneHint} hoặc /duyet {$firstCode} {$phoneHint}";

        return implode("\n", $lines);
    }

    private function bindGuestOnboardingToUser(
        ZaloPendingAction $guestAction,
        User $targetUser,
        User $adminUser,
        string $chatId,
        string $adminFromId,
        ZaloBotApiService $zalo
    ): void {
        $args = is_array($guestAction->arguments) ? $guestAction->arguments : [];
        $guestFromId = trim((string) ($args['guest_from_id'] ?? $guestAction->zalo_user_id));
        $guestDisplayName = trim((string) ($args['guest_display_name'] ?? ''));
        $guestChatId = trim((string) ($args['guest_chat_id'] ?? $guestAction->chat_id));
        $guestChatType = strtoupper(trim((string) ($args['guest_chat_type'] ?? 'PRIVATE')));
        if (! in_array($guestChatType, ['PRIVATE', 'GROUP'], true)) {
            $guestChatType = 'PRIVATE';
        }
        $pendingQuestion = trim((string) ($args['pending_question'] ?? ''));
        $pendingDate = isset($args['pending_date']) && is_numeric($args['pending_date']) ? (int) $args['pending_date'] : 0;
        $guestCode = (string) $guestAction->confirm_code;

        if ($guestFromId === '') {
            $guestAction->update([
                'status' => 'failed',
                'resolved_at' => now(),
                'result_summary' => 'Thiếu Zalo ID của nhân viên mới.',
            ]);
            $zalo->sendMessage($chatId, "❌ Yêu cầu kích hoạt mã {$guestCode} không hợp lệ.");

            return;
        }

        $executed = DB::transaction(function () use (
            $guestAction,
            $targetUser,
            $adminUser,
            $guestFromId,
            $guestDisplayName
        ): bool {
            /** @var ZaloPendingAction|null $locked */
            $locked = ZaloPendingAction::query()
                ->whereKey($guestAction->id)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof ZaloPendingAction) {
                return false;
            }

            // Release this guest Zalo ID from any other ERP user row (unique constraint).
            ZaloLink::query()
                ->where('zalo_user_id', $guestFromId)
                ->where('user_id', '!=', $targetUser->id)
                ->update([
                    'zalo_user_id' => null,
                    'zalo_display_name' => null,
                    'is_active' => false,
                ]);

            ZaloLink::query()->updateOrCreate(
                ['zalo_user_id' => $guestFromId],
                [
                    'user_id' => $targetUser->id,
                    'zalo_display_name' => $guestDisplayName !== '' ? $guestDisplayName : null,
                    'link_code' => null,
                    'link_code_expires_at' => null,
                    'linked_at' => now(),
                    'is_active' => true,
                ]
            );

            // Clear any leftover unlinked code rows for this user.
            ZaloLink::query()
                ->where('user_id', $targetUser->id)
                ->whereNull('zalo_user_id')
                ->whereNotNull('link_code')
                ->update([
                    'link_code' => null,
                    'link_code_expires_at' => null,
                    'is_active' => false,
                ]);

            // Mark any pending /duyet pre-approvals for this target ERP user as confirmed.
            ZaloPendingAction::query()
                ->where('tool_name', self::LINK_PREAPPROVE_TOOL_NAME)
                ->where('user_id', $targetUser->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'confirmed',
                    'resolved_at' => now(),
                    'result_summary' => "Fulfilled by /duyet guest onboarding #{$locked->id}",
                ]);

            $locked->update([
                'user_id' => $targetUser->id,
                'status' => 'confirmed',
                'resolved_at' => now(),
                'result_summary' => "/duyet by Admin #{$adminUser->id} -> ERP #{$targetUser->id}",
            ]);

            return true;
        });

        if (! $executed) {
            $zalo->sendMessage($chatId, "ℹ️ Yêu cầu kích hoạt mã {$guestCode} đã được xử lý trước đó.");

            return;
        }

        $targetUser->loadMissing('roles');
        $roleLabel = $this->resolveMemberRoleLabel($targetUser);
        $guestLabel = $guestDisplayName !== '' ? "{$guestDisplayName} ({$guestFromId})" : $guestFromId;

        Log::info('ProcessZaloBotUpdateJob: guest onboarding bound to ERP user', [
            'trace_id' => $this->traceId,
            'action_id' => $guestAction->id,
            'guest_code' => $guestCode,
            'admin_user_id' => $adminUser->id,
            'admin_zalo_user_id' => $adminFromId,
            'guest_from_id' => $guestFromId,
            'target_user_id' => $targetUser->id,
            'has_pending_question' => $pendingQuestion !== '',
        ]);

        $crmScopeSummary = BiFormattingHelper::formatCrmPermissionSummary($targetUser);
        $adminReply = "✅ Đã kích hoạt Zalo \"{$guestLabel}\" -> ERP {$targetUser->name} ({$roleLabel})!\n"
            ."🔐 Phạm vi tra cứu CRM: {$crmScopeSummary}"
            .($pendingQuestion !== '' ? "\n🔄 Đang tự động trả lời câu hỏi vừa rồi cho nhân viên..." : '');
        $zalo->sendMessage($chatId, $adminReply);

        if ($guestChatId !== '' && $guestChatId !== $chatId) {
            try {
                $guestNotice = "✅ Quản trị viên đã kích hoạt tài khoản {$targetUser->name} ({$roleLabel}) cho {$guestLabel}!"
                    .($pendingQuestion !== ''
                        ? ' Bot đang xử lý câu hỏi vừa rồi của bạn...'
                        : ' Bạn có thể bắt đầu hỏi Bot An Nhà ngay bây giờ.');
                $zalo->sendMessage($guestChatId, $guestNotice);
            } catch (Throwable $e) {
                Log::warning('ProcessZaloBotUpdateJob: failed to notify guest of activation', [
                    'trace_id' => $this->traceId,
                    'action_id' => $guestAction->id,
                    'guest_chat_id' => $guestChatId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($pendingQuestion !== '') {
            $queue = trim((string) config('zalo_bot.queue', 'default'));
            $syntheticPayload = [
                'event_name' => 'message.text.received',
                '_auto_replay' => true,
                'message' => [
                    'message_id' => 'auto_replay_'.$guestAction->id,
                    'text' => $pendingQuestion,
                    'date' => $pendingDate > 0 ? $pendingDate : time(),
                    'from' => [
                        'id' => $guestFromId,
                        'display_name' => $guestDisplayName,
                        'is_bot' => false,
                    ],
                    'chat' => [
                        'id' => $guestChatId !== '' ? $guestChatId : $guestFromId,
                        'chat_type' => $guestChatType,
                    ],
                ],
            ];

            self::dispatch($syntheticPayload)->onQueue($queue !== '' ? $queue : 'default');
        }
    }

    private function cancelPendingGuestOnboardingForZaloId(string $fromId, string $reason): void
    {
        if ($fromId === '') {
            return;
        }

        ZaloPendingAction::query()
            ->where('tool_name', self::GUEST_ONBOARDING_TOOL_NAME)
            ->where('zalo_user_id', $fromId)
            ->where('status', 'pending')
            ->update([
                'status' => 'cancelled',
                'resolved_at' => now(),
                'result_summary' => $reason,
            ]);
    }

    private function executeLinkApprovalAction(
        ZaloPendingAction $action,
        string $verb,
        User $adminUser,
        string $chatId,
        string $fromId,
        ZaloBotApiService $zalo
    ): void {

        $args = is_array($action->arguments) ? $action->arguments : [];
        $requesterFromId = trim((string) ($args['requester_from_id'] ?? $action->zalo_user_id));
        $requesterDisplayName = trim((string) ($args['requester_display_name'] ?? ''));
        $requesterChatId = trim((string) ($args['requester_chat_id'] ?? $action->chat_id));
        $targetUser = $action->user;
        $confirmCode = (string) $action->confirm_code;

        if (! $targetUser instanceof User || $requesterFromId === '') {
            $action->update([
                'status' => 'failed',
                'resolved_at' => now(),
                'result_summary' => 'Thiếu thông tin người dùng hoặc Zalo ID.',
            ]);

            $zalo->sendMessage($chatId, "❌ Yêu cầu liên kết mã {$confirmCode} không hợp lệ (tài khoản ERP không tồn tại).");

            return;
        }

        $targetUser->loadMissing('roles');
        $roleLabel = $this->resolveMemberRoleLabel($targetUser);
        $requesterLabel = $requesterDisplayName !== '' ? "{$requesterDisplayName} ({$requesterFromId})" : $requesterFromId;

        if ($verb === 'TUCHOI') {
            $updated = ZaloPendingAction::query()
                ->whereKey($action->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'cancelled',
                    'resolved_at' => now(),
                    'result_summary' => "TUCHOI by Admin #{$adminUser->id} ({$adminUser->name})",
                ]);

            if ($updated === 0) {
                $zalo->sendMessage($chatId, "ℹ️ Yêu cầu liên kết mã {$confirmCode} đã được xử lý trước đó.");

                return;
            }

            Log::info('ProcessZaloBotUpdateJob: /link approval rejected', [
                'trace_id' => $this->traceId,
                'action_id' => $action->id,
                'confirm_code' => $confirmCode,
                'admin_user_id' => $adminUser->id,
                'admin_zalo_user_id' => $fromId,
                'requester_from_id' => $requesterFromId,
                'target_user_id' => $targetUser->id,
            ]);

            $zalo->sendMessage(
                $chatId,
                "❌ Đã từ chối yêu cầu liên kết mã {$confirmCode} (Zalo {$requesterLabel} -> ERP {$targetUser->name})."
            );

            if ($requesterChatId !== '' && $requesterChatId !== $chatId) {
                try {
                    $zalo->sendMessage(
                        $requesterChatId,
                        "❌ Yêu cầu liên kết tài khoản ERP {$targetUser->name} (mã {$confirmCode}) đã bị quản trị viên từ chối."
                    );
                } catch (Throwable $e) {
                    Log::warning('ProcessZaloBotUpdateJob: failed to notify requester of rejection', [
                        'trace_id' => $this->traceId,
                        'action_id' => $action->id,
                        'requester_chat_id' => $requesterChatId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return;
        }

        // DUYET (Approve & Add) or THAY (Approve & Replace) atomically in a transaction.
        $executed = DB::transaction(function () use (
            $action,
            $verb,
            $adminUser,
            $targetUser,
            $requesterFromId,
            $requesterDisplayName
        ): bool {
            /** @var ZaloPendingAction|null $locked */
            $locked = ZaloPendingAction::query()
                ->whereKey($action->id)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof ZaloPendingAction) {
                return false;
            }

            // Release this requester Zalo ID from any other ERP user row (unique constraint).
            ZaloLink::query()
                ->where('zalo_user_id', $requesterFromId)
                ->where('user_id', '!=', $targetUser->id)
                ->update([
                    'zalo_user_id' => null,
                    'zalo_display_name' => null,
                    'is_active' => false,
                ]);

            if ($verb === 'THAY') {
                // Release all other Zalo IDs currently bound to targetUser without triggering Security Layer 1.
                ZaloLink::query()
                    ->where('user_id', $targetUser->id)
                    ->whereNotNull('zalo_user_id')
                    ->where('zalo_user_id', '!=', $requesterFromId)
                    ->update([
                        'zalo_user_id' => null,
                        'zalo_display_name' => null,
                        'link_code' => null,
                        'link_code_expires_at' => null,
                        'is_active' => false,
                    ]);
            }

            ZaloLink::query()->updateOrCreate(
                ['zalo_user_id' => $requesterFromId],
                [
                    'user_id' => $targetUser->id,
                    'zalo_display_name' => $requesterDisplayName !== '' ? $requesterDisplayName : null,
                    'link_code' => null,
                    'link_code_expires_at' => null,
                    'linked_at' => now(),
                    'is_active' => true,
                ]
            );

            // Clear any leftover unlinked code row for this user.
            ZaloLink::query()
                ->where('user_id', $targetUser->id)
                ->whereNull('zalo_user_id')
                ->whereNotNull('link_code')
                ->update([
                    'link_code' => null,
                    'link_code_expires_at' => null,
                    'is_active' => false,
                ]);

            $locked->update([
                'status' => 'confirmed',
                'resolved_at' => now(),
                'result_summary' => "{$verb} by Admin #{$adminUser->id} ({$adminUser->name})",
            ]);

            return true;
        });

        if (! $executed) {
            $zalo->sendMessage($chatId, "ℹ️ Yêu cầu liên kết mã {$confirmCode} đã được xử lý trước đó.");

            return;
        }

        Log::info('ProcessZaloBotUpdateJob: /link approval confirmed', [
            'trace_id' => $this->traceId,
            'action_id' => $action->id,
            'confirm_code' => $confirmCode,
            'verb' => $verb,
            'admin_user_id' => $adminUser->id,
            'admin_zalo_user_id' => $fromId,
            'requester_from_id' => $requesterFromId,
            'target_user_id' => $targetUser->id,
        ]);

        $crmScopeSummary = BiFormattingHelper::formatCrmPermissionSummary($targetUser);
        $adminReply = $verb === 'THAY'
            ? "✅ Đã duyệt & thay thế liên kết (mã {$confirmCode}):\n"
                ."• Zalo mới: {$requesterLabel}\n"
                ."• ERP: {$targetUser->name} ({$roleLabel})\n"
                ."• Phạm vi tra cứu CRM: {$crmScopeSummary}\n"
                .'• Liên kết Zalo cũ đã được gỡ bỏ.'
            : "✅ Đã duyệt liên kết (mã {$confirmCode}):\n"
                ."• Zalo: {$requesterLabel}\n"
                ."• ERP: {$targetUser->name} ({$roleLabel})\n"
                ."• Phạm vi tra cứu CRM: {$crmScopeSummary}";

        $zalo->sendMessage($chatId, $adminReply);

        if ($requesterChatId !== '' && $requesterChatId !== $chatId) {
            try {
                $zalo->sendMessage(
                    $requesterChatId,
                    "✅ Quản trị viên đã duyệt liên kết tài khoản {$targetUser->name} ({$roleLabel}) cho Zalo {$requesterLabel}! Bạn có thể bắt đầu hỏi Bot An Nhà ngay bây giờ."
                );
            } catch (Throwable $e) {
                Log::warning('ProcessZaloBotUpdateJob: failed to notify requester of approval', [
                    'trace_id' => $this->traceId,
                    'action_id' => $action->id,
                    'requester_chat_id' => $requesterChatId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function handlePrefCommand(
        string $argument,
        string $chatId,
        string $fromId,
        ZaloBotApiService $zalo,
        ZaloUserPreferenceService $userPreferences
    ): void {
        /** @var ZaloLink|null $link */
        $link = ZaloLink::query()
            ->with('user')
            ->where('zalo_user_id', $fromId)
            ->where('is_active', true)
            ->first();

        if (! $link instanceof ZaloLink || $link->user === null) {
            $zalo->sendMessage(
                $chatId,
                '⚠️ Tài khoản Zalo của bạn chưa liên kết ERP. Hãy dùng /link <SĐT | Email | MÃ> trước khi cài đặt tùy chọn cá nhân.'
            );

            return;
        }

        $user = $link->user;
        $usage = "Cú pháp /pref:\n"
            ."- /pref hoặc /pref show : Xem tùy chọn hiện tại\n"
            ."- /pref set unit <vnd|million|billion>\n"
            ."- /pref set style <concise|detailed|executive>\n"
            ."- /pref set scope <all_projects|my_projects|project:<id>>\n"
            ."- /pref set chart <auto|image|text|none>\n"
            ."- /pref set project <id|none|clear>\n"
            ."- /pref note <nội dung ghi chú> : Thêm ghi chú (tối đa 5)\n"
            ."- /pref delnote <1..5> : Xóa ghi chú theo số thứ tự\n"
            .'- /pref reset : Đặt lại về mặc định';

        if ($argument === '') {
            $zalo->sendMessage($chatId, $userPreferences->formatForDisplay($user));

            return;
        }

        if (! preg_match('/^([a-zA-Z]+)(?:\s+(.*))?$/s', $argument, $m)) {
            $zalo->sendMessage($chatId, "⚠️ Cú pháp chưa đúng.\n\n{$usage}");

            return;
        }

        $sub = strtolower($m[1]);
        $rest = trim($m[2] ?? '');

        if ($sub === 'show') {
            $zalo->sendMessage($chatId, $userPreferences->formatForDisplay($user));

            return;
        }

        if ($sub === 'reset') {
            $userPreferences->resetForUser($user);
            $zalo->sendMessage($chatId, "🔄 Đã đặt lại toàn bộ tùy chọn cá nhân về mặc định.\n\n".$userPreferences->formatForDisplay($user));

            return;
        }

        if ($sub === 'set') {
            if (! preg_match('/^([a-zA-Z_]+)\s+(.+)$/s', $rest, $setMatches)) {
                $zalo->sendMessage($chatId, "⚠️ Thiếu khóa hoặc giá trị.\n\n{$usage}");

                return;
            }

            $rawKey = strtolower(trim($setMatches[1]));
            $rawVal = trim($setMatches[2]);

            $aliasMap = [
                'unit' => 'currency_unit',
                'currency_unit' => 'currency_unit',
                'style' => 'response_style',
                'response_style' => 'response_style',
                'scope' => 'default_scope',
                'default_scope' => 'default_scope',
                'chart' => 'chart_preference',
                'chart_preference' => 'chart_preference',
                'project' => 'default_project_id',
                'default_project_id' => 'default_project_id',
            ];

            $mappedKey = $aliasMap[$rawKey] ?? null;
            if ($mappedKey === null) {
                $zalo->sendMessage($chatId, "⚠️ Không hỗ trợ tùy chọn '{$rawKey}'.\n\n{$usage}");

                return;
            }

            try {
                $userPreferences->updateForUser($user, [$mappedKey => $rawVal]);
                $zalo->sendMessage($chatId, "✅ Đã cập nhật tùy chọn '{$rawKey}'.\n\n".$userPreferences->formatForDisplay($user));
            } catch (InvalidArgumentException $e) {
                $zalo->sendMessage($chatId, "⚠️ {$e->getMessage()}\n\n{$usage}");
            }

            return;
        }

        if ($sub === 'note') {
            if ($rest === '') {
                $zalo->sendMessage($chatId, '⚠️ Vui lòng nhập nội dung ghi chú. Cú pháp: /pref note <nội dung>');

                return;
            }

            try {
                $userPreferences->addNote($user, $rest);
                $zalo->sendMessage($chatId, "✅ Đã thêm ghi chú cá nhân.\n\n".$userPreferences->formatForDisplay($user));
            } catch (InvalidArgumentException $e) {
                $zalo->sendMessage($chatId, "⚠️ {$e->getMessage()}");
            }

            return;
        }

        if ($sub === 'delnote') {
            $index = ctype_digit($rest) ? (int) $rest : 0;
            if ($index < 1 || $index > ZaloUserPreferenceService::MAX_CUSTOM_NOTES) {
                $zalo->sendMessage($chatId, '⚠️ Vui lòng nhập số thứ tự ghi chú từ 1 đến 5. Cú pháp: /pref delnote <1..5>');

                return;
            }

            try {
                $userPreferences->deleteNote($user, $index);
                $zalo->sendMessage($chatId, "🗑️ Đã xóa ghi chú số {$index}.\n\n".$userPreferences->formatForDisplay($user));
            } catch (InvalidArgumentException $e) {
                $zalo->sendMessage($chatId, "⚠️ {$e->getMessage()}");
            }

            return;
        }

        $zalo->sendMessage($chatId, "⚠️ Lệnh /pref không hợp lệ.\n\n{$usage}");
    }

    private function handleRuleCommand(
        string $argument,
        string $chatId,
        string $fromId,
        ZaloBotApiService $zalo
    ): void {
        if ($argument === '' || ! preg_match('/^([a-zA-Z]+)(?:\s+(.*))?$/s', $argument, $m)) {
            $zalo->sendMessage(
                $chatId,
                "Cú pháp /rule:\n"
                ."- /rule list\n"
                ."- /rule add <nội dung quy tắc>\n"
                ."- /rule on <id> | /rule off <id> | /rule del <id>"
            );

            return;
        }

        $sub = strtolower($m[1]);
        $rest = trim($m[2] ?? '');

        if ($sub === 'list') {
            $rules = ZaloBotRule::query()
                ->where('type', 'rule')
                ->orderBy('priority')
                ->orderBy('id')
                ->get();

            if ($rules->isEmpty()) {
                $zalo->sendMessage($chatId, '📋 Chưa có quy tắc (rule) nào được thiết lập.');

                return;
            }

            $lines = ['📋 Danh sách Rules của Zalo Bot:'];
            foreach ($rules as $rule) {
                $badge = $rule->is_active ? '[ON]' : '[OFF]';
                $snippet = Str::limit((string) preg_replace('/\s+/u', ' ', (string) $rule->content), 120, '...');
                $lines[] = "#{$rule->id} {$badge} {$snippet}";
            }

            $zalo->sendMessage($chatId, implode("\n", $lines));

            return;
        }

        $admin = $this->requireBotAdmin($fromId, $chatId, $zalo);
        if (! $admin instanceof User) {
            return;
        }

        if ($sub === 'add') {
            if ($rest === '') {
                $zalo->sendMessage($chatId, '⚠️ Vui lòng nhập nội dung quy tắc. Cú pháp: /rule add <nội dung>');

                return;
            }

            $title = Str::limit((string) preg_replace('/\s+/u', ' ', $rest), 60, '...');

            $rule = ZaloBotRule::query()->create([
                'type' => 'rule',
                'title' => $title,
                'content' => $rest,
                'source_url' => null,
                'is_active' => true,
                'priority' => 100,
                'created_by' => $admin->id,
            ]);

            $zalo->sendMessage($chatId, "✅ Đã thêm Rule #{$rule->id}: {$rule->title}");

            return;
        }

        if (in_array($sub, ['on', 'off', 'del'], true)) {
            $id = ctype_digit($rest) ? (int) $rest : 0;
            if ($id <= 0) {
                $zalo->sendMessage($chatId, "⚠️ Vui lòng nhập ID hợp lệ. Cú pháp: /rule {$sub} <id>");

                return;
            }

            /** @var ZaloBotRule|null $rule */
            $rule = ZaloBotRule::query()->where('type', 'rule')->find($id);
            if (! $rule instanceof ZaloBotRule) {
                $zalo->sendMessage($chatId, "❌ Không tìm thấy Rule #{$id}.");

                return;
            }

            if ($sub === 'del') {
                $rule->delete();
                $zalo->sendMessage($chatId, "🗑️ Đã xóa Rule #{$id}.");

                return;
            }

            $active = $sub === 'on';
            $rule->update(['is_active' => $active]);
            $stateText = $active ? 'BẬT [ON]' : 'TẮT [OFF]';
            $zalo->sendMessage($chatId, "✅ Đã {$stateText} Rule #{$id}: {$rule->title}");

            return;
        }

        $zalo->sendMessage($chatId, '⚠️ Lệnh không hợp lệ. Dùng: /rule list | add | on | off | del');
    }

    private function handleSkillCommand(
        string $argument,
        string $chatId,
        string $fromId,
        ZaloBotApiService $zalo,
        ZaloSkillImporterService $skillImporter
    ): void {
        if ($argument === '' || ! preg_match('/^([a-zA-Z]+)(?:\s+(.*))?$/s', $argument, $m)) {
            $zalo->sendMessage(
                $chatId,
                "Cú pháp /skill:\n"
                ."- /skill list\n"
                ."- /skill add <Tiêu đề> | <Nội dung>\n"
                ."- /skill install <GitHub URL> (hoặc /skill import <GitHub URL>)\n"
                ."- /skill route <id> <always|on_demand> [| <trigger1, trigger2> [| <tag1, tag2>]]\n"
                ."- /skill sync <id> | on <id> | off <id> | del <id>"
            );

            return;
        }

        $sub = strtolower($m[1]);
        $rest = trim($m[2] ?? '');

        if ($sub === 'list') {
            $skills = ZaloBotRule::query()
                ->where('type', 'skill')
                ->orderBy('priority')
                ->orderBy('id')
                ->get();

            if ($skills->isEmpty()) {
                $zalo->sendMessage($chatId, '📚 Chưa có kỹ năng (skill) nào được cài đặt.');

                return;
            }

            $lines = ['📚 Danh sách Skills của Zalo Bot:'];
            foreach ($skills as $skill) {
                $badge = $skill->is_active ? '[ON]' : '[OFF]';
                $chars = mb_strlen((string) $skill->content, 'UTF-8');
                $line = "#{$skill->id} {$badge} {$skill->title} ({$chars} ký tự)";
                if (is_string($skill->source_url) && $skill->source_url !== '') {
                    $line .= "\n   Nguồn: {$skill->source_url}";
                }
                $lines[] = $line;
            }

            $zalo->sendMessage($chatId, implode("\n", $lines));

            return;
        }

        $admin = $this->requireBotAdmin($fromId, $chatId, $zalo);
        if (! $admin instanceof User) {
            return;
        }

        if ($sub === 'add') {
            $parts = explode('|', $rest, 2);
            $title = trim($parts[0] ?? '');
            $content = trim($parts[1] ?? '');

            if ($title === '' || $content === '') {
                $zalo->sendMessage($chatId, '⚠️ Cú pháp chưa đúng. Dùng: /skill add <Tiêu đề> | <Nội dung>');

                return;
            }

            $skill = ZaloBotRule::query()->create([
                'type' => 'skill',
                'title' => Str::limit($title, 160, ''),
                'content' => $content,
                'source_url' => null,
                'is_active' => true,
                'priority' => 100,
                'created_by' => $admin->id,
            ]);

            $chars = mb_strlen($skill->content, 'UTF-8');
            $zalo->sendMessage($chatId, "✅ Đã thêm Skill #{$skill->id}: {$skill->title} ({$chars} ký tự).");

            return;
        }

        if ($sub === 'install' || $sub === 'import') {
            if ($rest === '') {
                $zalo->sendMessage($chatId, '⚠️ Vui lòng nhập URL GitHub. Cú pháp: /skill install <https://github.com/...>');

                return;
            }

            $zalo->sendChatAction($chatId, 'typing');

            try {
                $imported = $skillImporter->importFromGithubUrl($rest);
            } catch (Throwable $e) {
                $zalo->sendMessage($chatId, '❌ Không thể cài đặt skill: '.$e->getMessage());

                return;
            }

            /** @var ZaloBotRule|null $existing */
            $existing = ZaloBotRule::query()
                ->where('type', 'skill')
                ->where('source_url', $imported['source_url'])
                ->first();

            $routingAttrs = [
                'scope' => $imported['scope'] ?? 'always',
                'triggers' => $imported['triggers'] ?? null,
                'tags' => $imported['tags'] ?? null,
                'max_chars' => $imported['max_chars'] ?? null,
            ];

            if ($existing instanceof ZaloBotRule) {
                $existing->update(array_merge($routingAttrs, [
                    'title' => $imported['title'],
                    'content' => $imported['content'],
                    'is_active' => true,
                ]));
                $skill = $existing;
                $verb = 'cập nhật';
            } else {
                $skill = ZaloBotRule::query()->create(array_merge($routingAttrs, [
                    'type' => 'skill',
                    'title' => $imported['title'],
                    'content' => $imported['content'],
                    'source_url' => $imported['source_url'],
                    'is_active' => true,
                    'priority' => 100,
                    'created_by' => $admin->id,
                ]));
                $verb = 'cài đặt';
            }

            $chars = mb_strlen($skill->content, 'UTF-8');
            $zalo->sendMessage(
                $chatId,
                "✅ Đã {$verb} Skill #{$skill->id}: {$skill->title} ({$chars} ký tự, scope: {$skill->scope}).\nNguồn: {$imported['source_url']}"
            );

            return;
        }

        if ($sub === 'route') {
            $parts = array_map('trim', explode('|', $rest, 3));
            $head = $parts[0] ?? '';

            if (! preg_match('/^(\d+)\s+(always|on_demand)$/i', $head, $routeMatch)) {
                $zalo->sendMessage(
                    $chatId,
                    '⚠️ Cú pháp chưa đúng. Dùng: /skill route <id> <always|on_demand> [| <trigger1, trigger2> [| <tag1, tag2>]]'
                );

                return;
            }

            $id = (int) $routeMatch[1];
            $scope = strtolower($routeMatch[2]);

            /** @var ZaloBotRule|null $skill */
            $skill = ZaloBotRule::query()->where('type', 'skill')->find($id);
            if (! $skill instanceof ZaloBotRule) {
                $zalo->sendMessage($chatId, "❌ Không tìm thấy Skill #{$id}.");

                return;
            }

            $triggers = $skill->triggers;
            $tags = $skill->tags;

            if (array_key_exists(1, $parts)) {
                $triggers = $this->parseCsvOptionList($parts[1]);
            } elseif ($scope === 'always') {
                $triggers = null;
            }

            if (array_key_exists(2, $parts)) {
                $tags = $this->parseCsvOptionList($parts[2]);
            } elseif ($scope === 'always') {
                $tags = null;
            }

            $skill->update([
                'scope' => $scope,
                'triggers' => $triggers,
                'tags' => $tags,
            ]);

            $triggersLabel = is_array($triggers) && $triggers !== [] ? implode(', ', $triggers) : '(không có)';
            $tagsLabel = is_array($tags) && $tags !== [] ? implode(', ', $tags) : '(không có)';

            $zalo->sendMessage(
                $chatId,
                "✅ Đã cập nhật định tuyến Skill #{$skill->id} ({$skill->title}):\n"
                ."• Scope: {$scope}\n"
                ."• Triggers: {$triggersLabel}\n"
                ."• Tags: {$tagsLabel}"
            );

            return;
        }

        if ($sub === 'sync') {
            $id = ctype_digit($rest) ? (int) $rest : 0;
            if ($id <= 0) {
                $zalo->sendMessage($chatId, '⚠️ Vui lòng nhập ID hợp lệ. Cú pháp: /skill sync <id>');

                return;
            }

            /** @var ZaloBotRule|null $skill */
            $skill = ZaloBotRule::query()->where('type', 'skill')->find($id);
            if (! $skill instanceof ZaloBotRule) {
                $zalo->sendMessage($chatId, "❌ Không tìm thấy Skill #{$id}.");

                return;
            }

            if (! is_string($skill->source_url) || trim($skill->source_url) === '') {
                $zalo->sendMessage($chatId, "⚠️ Skill #{$id} không có source_url GitHub để đồng bộ.");

                return;
            }

            $zalo->sendChatAction($chatId, 'typing');

            try {
                $imported = $skillImporter->importFromGithubUrl($skill->source_url);
            } catch (Throwable $e) {
                $zalo->sendMessage($chatId, "❌ Đồng bộ Skill #{$id} thất bại: ".$e->getMessage());

                return;
            }

            $skill->update([
                'title' => $imported['title'],
                'content' => $imported['content'],
                'scope' => $imported['scope'] ?? $skill->scope ?? 'always',
                'triggers' => $imported['triggers'] ?? null,
                'tags' => $imported['tags'] ?? null,
                'max_chars' => $imported['max_chars'] ?? null,
            ]);

            $chars = mb_strlen($skill->content, 'UTF-8');
            $zalo->sendMessage($chatId, "✅ Đã đồng bộ Skill #{$skill->id}: {$skill->title} ({$chars} ký tự).");

            return;
        }

        if (in_array($sub, ['on', 'off', 'del'], true)) {
            $id = ctype_digit($rest) ? (int) $rest : 0;
            if ($id <= 0) {
                $zalo->sendMessage($chatId, "⚠️ Vui lòng nhập ID hợp lệ. Cú pháp: /skill {$sub} <id>");

                return;
            }

            /** @var ZaloBotRule|null $skill */
            $skill = ZaloBotRule::query()->where('type', 'skill')->find($id);
            if (! $skill instanceof ZaloBotRule) {
                $zalo->sendMessage($chatId, "❌ Không tìm thấy Skill #{$id}.");

                return;
            }

            if ($sub === 'del') {
                $skill->delete();
                $zalo->sendMessage($chatId, "🗑️ Đã xóa Skill #{$id}.");

                return;
            }

            $active = $sub === 'on';
            $skill->update(['is_active' => $active]);
            $stateText = $active ? 'BẬT [ON]' : 'TẮT [OFF]';
            $zalo->sendMessage($chatId, "✅ Đã {$stateText} Skill #{$id}: {$skill->title}");

            return;
        }

        $zalo->sendMessage($chatId, '⚠️ Lệnh không hợp lệ. Dùng: /skill list | add | install | import | route | sync | on | off | del');
    }

    private function handleModelCommand(
        string $argument,
        string $chatId,
        string $fromId,
        ZaloBotApiService $zalo,
        ZaloUserPreferenceService $userPreferences,
        ZaloModelSelectorService $modelSelector
    ): void {
        /** @var ZaloLink|null $link */
        $link = ZaloLink::query()
            ->with('user')
            ->where('zalo_user_id', $fromId)
            ->where('is_active', true)
            ->first();

        if (! $link instanceof ZaloLink || $link->user === null) {
            $zalo->sendMessage(
                $chatId,
                '⚠️ Tài khoản Zalo của bạn chưa liên kết ERP. Hãy dùng /link <SĐT | Email | MÃ> trước khi chọn model AI.'
            );

            return;
        }

        $user = $link->user;

        if ($argument === '') {
            $zalo->sendMessage($chatId, $modelSelector->formatMenuForUser($user));

            return;
        }

        $selection = $argument;
        if (preg_match('/^set\s+(.+)$/is', $argument, $setMatch)) {
            $selection = trim($setMatch[1]);
        }

        try {
            $normalized = $modelSelector->normalizeSelection($selection);
            $userPreferences->updateForUser($user, ['preferred_model' => $normalized]);
        } catch (InvalidArgumentException $e) {
            $zalo->sendMessage(
                $chatId,
                "⚠️ {$e->getMessage()}\nDùng /model để xem danh sách model hỗ trợ."
            );

            return;
        }

        if ($normalized === null) {
            $autoLabel = $modelSelector->describeAlias(null);
            $zalo->sendMessage(
                $chatId,
                "✅ Đã chuyển model AI sang chế độ {$autoLabel}. Hệ thống sẽ tự động chọn model phù hợp nhất theo từng yêu cầu."
            );

            return;
        }

        $modelDescription = $modelSelector->describeAlias($normalized);
        $zalo->sendMessage(
            $chatId,
            "✅ Đã chọn model AI mặc định: {$modelDescription}.\nDùng /model auto để quay về chế độ tự động."
        );
    }

    private function handleReportCommand(
        string $argument,
        string $chatId,
        string $fromId,
        ZaloBotApiService $zalo
    ): void {
        /** @var ZaloLink|null $link */
        $link = ZaloLink::query()
            ->with('user')
            ->where('zalo_user_id', $fromId)
            ->where('is_active', true)
            ->first();

        if (! $link instanceof ZaloLink || $link->user === null) {
            $zalo->sendMessage(
                $chatId,
                '⚠️ Tài khoản Zalo của bạn chưa liên kết ERP. Hãy dùng /link <SĐT | Email | MÃ> trước khi quản lý báo cáo định kỳ.'
            );

            return;
        }

        $user = $link->user;
        $usage = "Cú pháp /report:\n"
            ."- /report hoặc /report list : Xem danh sách lịch báo cáo định kỳ\n"
            ."- /report add <daily_briefing|approval_digest|budget_alert> <cron 5 trường> (VD: /report add daily_briefing 0 8 * * 1-5)\n"
            ."- /report add custom <cron 5 trường> | <yêu cầu báo cáo>\n"
            .'- /report on <id> | /report off <id> | /report toggle <id>';

        if ($argument === '') {
            $sub = 'list';
            $rest = '';
        } elseif (preg_match('/^([a-zA-Z]+)(?:\s+(.*))?$/s', $argument, $m)) {
            $sub = strtolower($m[1]);
            $rest = trim($m[2] ?? '');
        } else {
            $zalo->sendMessage($chatId, "⚠️ Cú pháp chưa đúng.\n\n{$usage}");

            return;
        }

        if ($sub === 'list') {
            $reports = ZaloScheduledReport::query()
                ->where(static function ($query) use ($chatId, $user): void {
                    $query->where('zalo_chat_id', $chatId)
                        ->orWhere('user_id', $user->id);
                })
                ->orderBy('id')
                ->get();

            if ($reports->isEmpty()) {
                $zalo->sendMessage($chatId, "📅 Chưa có lịch báo cáo định kỳ nào.\n\n{$usage}");

                return;
            }

            $lines = ['📅 Danh sách lịch báo cáo định kỳ:'];
            foreach ($reports as $report) {
                $badge = $report->is_active ? '[ON]' : '[OFF]';
                $lines[] = "#{$report->id} {$badge} {$report->name} ({$report->report_type}) — Cron: {$report->cron_expression} ({$report->timezone})";
            }

            $zalo->sendMessage($chatId, implode("\n", $lines));

            return;
        }

        if ($sub === 'add') {
            if (! preg_match('/^([a-zA-Z_]+)\s+(.+)$/s', $rest, $addMatch)) {
                $zalo->sendMessage($chatId, "⚠️ Thiếu loại báo cáo hoặc biểu thức cron.\n\n{$usage}");

                return;
            }

            $rawType = strtolower(trim($addMatch[1]));
            $spec = trim($addMatch[2]);

            $presetMap = [
                ZaloScheduledReport::REPORT_TYPE_DAILY_BRIEFING => 'Báo cáo tổng quan định kỳ',
                ZaloScheduledReport::REPORT_TYPE_APPROVAL_DIGEST => 'Tổng hợp hồ sơ chờ duyệt',
                ZaloScheduledReport::REPORT_TYPE_BUDGET_ALERT => 'Cảnh báo ngân sách dự án',
            ];

            $customPrompt = null;

            if (array_key_exists($rawType, $presetMap)) {
                $reportType = $rawType;
                $name = $presetMap[$rawType];
                $cronExpr = trim($spec);
            } elseif ($rawType === 'custom' || $rawType === ZaloScheduledReport::REPORT_TYPE_CUSTOM_PROMPT) {
                $customParts = explode('|', $spec, 2);
                $cronExpr = trim($customParts[0] ?? '');
                $customPrompt = trim($customParts[1] ?? '');

                if ($cronExpr === '' || $customPrompt === '') {
                    $zalo->sendMessage(
                        $chatId,
                        '⚠️ Cú pháp báo cáo tùy chỉnh chưa đúng. Dùng: /report add custom <cron 5 trường> | <yêu cầu báo cáo>'
                    );

                    return;
                }

                $reportType = ZaloScheduledReport::REPORT_TYPE_CUSTOM_PROMPT;
                $name = Str::limit((string) preg_replace('/\s+/u', ' ', $customPrompt), 80, '...');
            } else {
                $zalo->sendMessage(
                    $chatId,
                    "⚠️ Loại báo cáo '{$rawType}' không hợp lệ. Chấp nhận: daily_briefing, approval_digest, budget_alert, custom.\n\n{$usage}"
                );

                return;
            }

            if (! CronExpression::isValidExpression($cronExpr)) {
                $zalo->sendMessage(
                    $chatId,
                    "⚠️ Biểu thức cron '{$cronExpr}' không hợp lệ (cần đúng 5 trường, VD: 0 8 * * 1-5)."
                );

                return;
            }

            $timezone = trim((string) config('app.timezone', 'Asia/Ho_Chi_Minh'));
            if ($timezone === '') {
                $timezone = 'Asia/Ho_Chi_Minh';
            }

            $report = ZaloScheduledReport::query()->create([
                'user_id' => $user->id,
                'zalo_chat_id' => $chatId,
                'name' => $name,
                'report_type' => $reportType,
                'custom_prompt' => $customPrompt,
                'cron_expression' => $cronExpr,
                'timezone' => $timezone,
                'is_active' => true,
            ]);

            $zalo->sendMessage(
                $chatId,
                "✅ Đã tạo lịch báo cáo #{$report->id}: {$report->name}\n"
                ."• Loại: {$report->report_type}\n"
                ."• Lịch (cron): {$report->cron_expression} ({$report->timezone})\n"
                ."• Trạng thái: BẬT [ON]"
            );

            return;
        }

        if (in_array($sub, ['toggle', 'on', 'off'], true)) {
            $id = ctype_digit($rest) ? (int) $rest : 0;
            if ($id <= 0) {
                $zalo->sendMessage($chatId, "⚠️ Vui lòng nhập ID hợp lệ. Cú pháp: /report {$sub} <id>");

                return;
            }

            /** @var ZaloScheduledReport|null $report */
            $report = ZaloScheduledReport::query()->find($id);
            if (! $report instanceof ZaloScheduledReport) {
                $zalo->sendMessage($chatId, "❌ Không tìm thấy lịch báo cáo #{$id}.");

                return;
            }

            if ((int) $report->user_id !== (int) $user->id && ! $this->isBotAdmin($user, $fromId)) {
                $zalo->sendMessage(
                    $chatId,
                    '❌ Bạn chỉ có quyền bật/tắt lịch báo cáo do chính mình tạo (hoặc là Quản trị viên).'
                );

                return;
            }

            $newState = match ($sub) {
                'on' => true,
                'off' => false,
                default => ! $report->is_active,
            };

            $report->update(['is_active' => $newState]);
            $stateText = $newState ? 'BẬT [ON]' : 'TẮT [OFF]';
            $zalo->sendMessage($chatId, "✅ Đã {$stateText} lịch báo cáo #{$report->id}: {$report->name}");

            return;
        }

        $zalo->sendMessage($chatId, "⚠️ Lệnh /report không hợp lệ.\n\n{$usage}");
    }

    /**
     * @return array<int, string>|null
     */
    private function parseCsvOptionList(string $raw): ?array
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || in_array(strtolower($trimmed), ['none', '-', 'clear'], true)) {
            return null;
        }

        $items = array_values(array_unique(array_filter(
            array_map('trim', explode(',', $trimmed)),
            static fn (string $v): bool => $v !== ''
        )));

        return $items !== [] ? $items : null;
    }

    private function handleMemberCommand(
        string $argument,
        string $chatId,
        string $fromId,
        ZaloBotApiService $zalo
    ): void {
        // Strict Admin/Owner role guard: reject unlinked, locked, or non-admin users immediately.
        /** @var ZaloLink|null $actorLink */
        $actorLink = ZaloLink::query()
            ->with('user')
            ->where('zalo_user_id', $fromId)
            ->where('is_active', true)
            ->first();

        if (! $actorLink instanceof ZaloLink || $actorLink->user === null || ! $this->isBotAdmin($actorLink->user, $fromId)) {
            $zalo->sendMessage(
                $chatId,
                '⛔ Bạn không có quyền quản lý thành viên Bot (chỉ dành cho Admin/Owner).'
            );

            return;
        }

        $actor = $actorLink->user;
        $trimmed = trim($argument);

        if ($trimmed === '') {
            $sub = 'help';
            $rest = '';
        } else {
            $parts = preg_split('/\s+/u', $trimmed, 2) ?: [$trimmed];
            $sub = strtolower(trim($parts[0] ?? 'help'));
            $rest = trim($parts[1] ?? '');
        }

        if ($sub === 'help') {
            $zalo->sendMessage(
                $chatId,
                "👥 Quản lý thành viên hỏi Bot (Admin/Owner):\n"
                ."- /duyet <SĐT|email|MÃ> : Duyệt nhân viên mới (tự gắn & trả lời luôn) hoặc duyệt trước 24h (nhiều người chờ: /duyet 1 <SĐT>)\n"
                ."- /huy <SĐT|email|MÃ> : Bỏ qua/từ chối yêu cầu, hủy duyệt trước hoặc khóa quyền hỏi Bot của nhân viên\n"
                ."- /member list : Xem danh sách thành viên đã liên kết\n"
                ."- /member code <SĐT|email> : Tạo mã /link <MÃ> (hiệu lực 15 phút) gửi nhân viên\n"
                ."- /member link <SĐT|email> <zalo_user_id> : Gắn trực tiếp Zalo ID vào tài khoản ERP\n"
                ."- /member unlink <SĐT|email> [zalo_user_id] : Gỡ liên kết Zalo (nhân viên có thể tự /link lại ngay, không bị khóa)\n"
                ."- /member off <SĐT|email> : Khóa quyền hỏi Bot & vô hiệu mã /link cũ (alias: lock, disable)\n"
                ."- /member on <SĐT|email> : Mở lại quyền hỏi Bot cho tài khoản đã liên kết (alias: unlock, enable)\n"
                .'- DUYET / THAY / TUCHOI [MÃ] : Duyệt nhanh 1 chạm, thay thế hoặc từ chối yêu cầu liên kết Zalo mới'
            );

            return;
        }

        if ($sub === 'list') {
            $links = ZaloLink::query()
                ->with(['user.roles'])
                ->whereNotNull('zalo_user_id')
                ->where('zalo_user_id', '!=', '')
                ->orderByDesc('is_active')
                ->orderByDesc('linked_at')
                ->orderByDesc('id')
                ->get();

            if ($links->isEmpty()) {
                $zalo->sendMessage(
                    $chatId,
                    '📋 Chưa có thành viên nào liên kết Zalo với ERP. Nhân viên có thể tự nhắn /link <SĐT> hoặc Admin dùng /member code <SĐT|email>.'
                );

                return;
            }

            $lines = ["👥 Danh sách thành viên Bot ({$links->count()} liên kết):"];
            foreach ($links as $idx => $row) {
                $target = $row->user;
                $name = $target instanceof User ? $target->name : '(User đã xóa)';
                $email = $target instanceof User ? $target->email : '-';
                $phone = ($target instanceof User && is_string($target->phone) && trim($target->phone) !== '')
                    ? ' | SĐT: '.trim($target->phone)
                    : '';
                $roleLabel = $target instanceof User ? $this->resolveMemberRoleLabel($target) : '-';
                $crmScope = $target instanceof User ? BiFormattingHelper::formatCrmPermissionSummary($target) : '-';
                $status = $row->is_active ? '🟢 Hoạt động' : '🔴 Đã khóa';
                $zaloDisplayName = is_string($row->zalo_display_name) ? trim($row->zalo_display_name) : '';
                $zaloInfo = $zaloDisplayName !== ''
                    ? "Zalo: {$zaloDisplayName} ({$row->zalo_user_id})"
                    : "Zalo ID: {$row->zalo_user_id}";
                $entry = ($idx + 1).". {$name} ({$email}{$phone}) | Role: {$roleLabel} | Quyền CRM: {$crmScope} | {$status} | {$zaloInfo}";

                if (mb_strlen(implode("\n", $lines)."\n".$entry, 'UTF-8') > 1750) {
                    $remaining = $links->count() - $idx;
                    $lines[] = "... và còn {$remaining} liên kết khác.";
                    break;
                }

                $lines[] = $entry;
            }

            $zalo->sendMessage($chatId, implode("\n", $lines));

            return;
        }

        if ($sub === 'code') {
            $identifier = trim($rest);
            if ($identifier === '') {
                $zalo->sendMessage($chatId, '⚠️ Cú pháp: /member code <SĐT hoặc email>');

                return;
            }

            $targetUser = $this->resolveSingleErpUserForAdmin($identifier, $chatId, $zalo);
            if (! $targetUser instanceof User) {
                return;
            }

            $code = strtoupper(Str::random(8));
            $expiresAt = now()->addMinutes(15);

            ZaloLink::query()->updateOrCreate(
                [
                    'user_id' => $targetUser->id,
                    'zalo_user_id' => null,
                ],
                [
                    'link_code' => $code,
                    'link_code_expires_at' => $expiresAt,
                    'is_active' => true,
                ]
            );

            $expiresDisplay = $expiresAt->copy()->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y');
            $zalo->sendMessage(
                $chatId,
                "🔑 Đã tạo mã liên kết cho {$targetUser->name} ({$targetUser->email}):\n\n"
                ."/link {$code}\n\n"
                ."⏳ Hiệu lực 15 phút (đến {$expiresDisplay}).\n"
                ."Hãy gửi dòng /link {$code} cho nhân viên nhắn vào Bot để kích hoạt."
            );

            return;
        }

        if ($sub === 'link') {
            $args = preg_split('/\s+/u', $rest, 2) ?: [];
            $identifier = trim($args[0] ?? '');
            $targetZaloId = trim($args[1] ?? '');

            if ($identifier === '' || $targetZaloId === '') {
                $zalo->sendMessage($chatId, '⚠️ Cú pháp: /member link <SĐT hoặc email> <zalo_user_id>');

                return;
            }

            $targetUser = $this->resolveSingleErpUserForAdmin($identifier, $chatId, $zalo);
            if (! $targetUser instanceof User) {
                return;
            }

            ZaloLink::query()->updateOrCreate(
                ['zalo_user_id' => $targetZaloId],
                [
                    'user_id' => $targetUser->id,
                    'link_code' => null,
                    'link_code_expires_at' => null,
                    'is_active' => true,
                    'linked_at' => now(),
                ]
            );

            // Clear any leftover unlinked code row for this user.
            ZaloLink::query()
                ->where('user_id', $targetUser->id)
                ->whereNull('zalo_user_id')
                ->whereNotNull('link_code')
                ->update([
                    'link_code' => null,
                    'link_code_expires_at' => null,
                    'is_active' => false,
                ]);

            $roleLabel = $this->resolveMemberRoleLabel($targetUser);
            $zalo->sendMessage(
                $chatId,
                "✅ Đã liên kết trực tiếp thành viên Bot:\n"
                ."- Tài khoản ERP: {$targetUser->name} ({$targetUser->email})\n"
                ."- Quyền ERP: {$roleLabel}\n"
                ."- Zalo ID: {$targetZaloId}\n"
                .'- Trạng thái: 🟢 Hoạt động'
            );

            return;
        }

        if (in_array($sub, ['unlink', 'release', 'detach'], true)) {
            $args = preg_split('/\s+/u', $rest, 2) ?: [];
            $identifier = trim($args[0] ?? '');
            $targetZaloId = trim($args[1] ?? '');

            if ($identifier === '' || ($targetZaloId !== '' && preg_match('/\s/u', $targetZaloId) === 1)) {
                $zalo->sendMessage($chatId, '⚠️ Cú pháp: /member unlink <SĐT hoặc email> [zalo_user_id]');

                return;
            }

            $targetUser = $this->resolveSingleErpUserForAdmin($identifier, $chatId, $zalo);
            if (! $targetUser instanceof User) {
                return;
            }

            $query = ZaloLink::query()
                ->where('user_id', $targetUser->id)
                ->whereNotNull('zalo_user_id')
                ->where('zalo_user_id', '!=', '');

            if ($targetZaloId !== '') {
                $query->where('zalo_user_id', $targetZaloId);
            }

            $rowsToRelease = $query->orderByDesc('linked_at')->orderByDesc('id')->get();

            if ($rowsToRelease->isEmpty()) {
                $msg = $targetZaloId !== ''
                    ? "ℹ️ Tài khoản {$targetUser->name} ({$targetUser->email}) không có liên kết với Zalo ID {$targetZaloId}."
                    : "ℹ️ Tài khoản {$targetUser->name} ({$targetUser->email}) hiện chưa có liên kết Zalo nào để gỡ.";
                $zalo->sendMessage($chatId, $msg);

                return;
            }

            $releasedLabels = $rowsToRelease
                ->map(static function (ZaloLink $row): string {
                    $name = is_string($row->zalo_display_name) ? trim($row->zalo_display_name) : '';

                    return $name !== '' ? "{$name} ({$row->zalo_user_id})" : (string) $row->zalo_user_id;
                })
                ->values()
                ->all();

            $releasedZaloIds = $rowsToRelease->pluck('zalo_user_id')->map(static fn ($id): string => (string) $id)->values()->all();

            // Clear zalo_user_id = null & is_active = false so Security Layer 1's whereNotNull('zalo_user_id')
            // does NOT treat this unlinked ERP account as admin-locked.
            ZaloLink::query()
                ->whereIn('id', $rowsToRelease->pluck('id')->all())
                ->update([
                    'zalo_user_id' => null,
                    'zalo_display_name' => null,
                    'link_code' => null,
                    'link_code_expires_at' => null,
                    'is_active' => false,
                ]);

            if ($targetZaloId === '') {
                // Also clear any leftover pending link_code rows for this ERP user.
                ZaloLink::query()
                    ->where('user_id', $targetUser->id)
                    ->whereNull('zalo_user_id')
                    ->whereNotNull('link_code')
                    ->update([
                        'link_code' => null,
                        'link_code_expires_at' => null,
                        'is_active' => false,
                    ]);
            }

            Log::info('ProcessZaloBotUpdateJob: /member unlink executed', [
                'trace_id' => $this->traceId,
                'chat_id' => $chatId,
                'actor_user_id' => $actor->id,
                'actor_zalo_user_id' => $fromId,
                'target_user_id' => $targetUser->id,
                'scope' => $targetZaloId !== '' ? 'single' : 'all',
                'released_zalo_user_ids' => $releasedZaloIds,
                'released_count' => count($releasedZaloIds),
            ]);

            $identifierHint = is_string($targetUser->phone) && trim($targetUser->phone) !== ''
                ? trim($targetUser->phone)
                : (string) $targetUser->email;
            $releasedText = implode(', ', $releasedLabels);

            $zalo->sendMessage(
                $chatId,
                "🔓 Đã gỡ liên kết Zalo cho {$targetUser->name} ({$targetUser->email}):\n"
                ."- Đã gỡ: {$releasedText}\n"
                ."- Bước tiếp theo: {$targetUser->name} có thể tự nhắn trực tiếp \"/link {$identifierHint}\" từ Zalo của họ để liên kết lại ngay trong 1 bước."
            );

            return;
        }

        if (in_array($sub, ['off', 'lock', 'disable'], true)) {
            $identifier = trim($rest);
            if ($identifier === '') {
                $zalo->sendMessage($chatId, '⚠️ Cú pháp: /member off <SĐT hoặc email>');

                return;
            }

            $targetUser = $this->resolveSingleErpUserForAdmin($identifier, $chatId, $zalo);
            if (! $targetUser instanceof User) {
                return;
            }

            if ((int) $targetUser->id === (int) $actor->id) {
                $zalo->sendMessage($chatId, '⚠️ Bạn không thể tự khóa quyền hỏi Bot của chính mình.');

                return;
            }

            $affected = ZaloLink::query()
                ->where('user_id', $targetUser->id)
                ->update([
                    'is_active' => false,
                    'link_code' => null,
                    'link_code_expires_at' => null,
                ]);

            if ($affected === 0) {
                $zalo->sendMessage(
                    $chatId,
                    "ℹ️ Tài khoản {$targetUser->name} ({$targetUser->email}) chưa có liên kết Zalo nào để khóa."
                );

                return;
            }

            $zalo->sendMessage(
                $chatId,
                "🔒 Đã khóa quyền hỏi Bot của {$targetUser->name} ({$targetUser->email}) và vô hiệu hóa toàn bộ mã /link cũ."
            );

            return;
        }

        if (in_array($sub, ['on', 'unlock', 'enable'], true)) {
            $identifier = trim($rest);
            if ($identifier === '') {
                $zalo->sendMessage($chatId, '⚠️ Cú pháp: /member on <SĐT hoặc email>');

                return;
            }

            $targetUser = $this->resolveSingleErpUserForAdmin($identifier, $chatId, $zalo);
            if (! $targetUser instanceof User) {
                return;
            }

            $affected = ZaloLink::query()
                ->where('user_id', $targetUser->id)
                ->whereNotNull('zalo_user_id')
                ->update([
                    'is_active' => true,
                ]);

            if ($affected === 0) {
                $zalo->sendMessage(
                    $chatId,
                    "ℹ️ Tài khoản {$targetUser->name} ({$targetUser->email}) chưa từng liên kết Zalo ID nào. Hãy dùng /member code {$targetUser->email} hoặc /member link {$targetUser->email} <zalo_user_id>."
                );

                return;
            }

            $zalo->sendMessage(
                $chatId,
                "🔓 Đã mở lại quyền hỏi Bot cho {$targetUser->name} ({$targetUser->email})."
            );

            return;
        }

        $zalo->sendMessage(
            $chatId,
            "⚠️ Lệnh không hợp lệ: /member {$sub}. Gõ /member help để xem hướng dẫn."
        );
    }

    private function normalizeVietnamesePhone(string $raw): ?string
    {
        $clean = preg_replace('/[\s.\-()]+/', '', trim($raw)) ?? '';
        if ($clean === '') {
            return null;
        }

        if (str_starts_with($clean, '+84')) {
            $clean = '0'.substr($clean, 3);
        } elseif (str_starts_with($clean, '84') && strlen($clean) >= 10) {
            $clean = '0'.substr($clean, 2);
        }

        if (preg_match('/^0\d{8,11}$/', $clean) !== 1) {
            return null;
        }

        return $clean;
    }

    /**
     * Find ERP users matching either an email (case-insensitive) or a normalized Vietnamese phone number.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    private function findErpUsersByIdentifier(string $identifier)
    {
        $clean = trim($identifier);
        if ($clean === '') {
            return collect();
        }

        if (str_contains($clean, '@')) {
            return User::query()
                ->whereRaw('LOWER(email) = ?', [strtolower($clean)])
                ->get();
        }

        $normalizedPhone = $this->normalizeVietnamesePhone($clean);
        if ($normalizedPhone === null) {
            return collect();
        }

        $tail = substr($normalizedPhone, -3);

        return User::query()
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->where('phone', 'like', '%'.$tail.'%')
            ->get()
            ->filter(fn (User $u): bool => $this->normalizeVietnamesePhone((string) $u->phone) === $normalizedPhone)
            ->values();
    }

    private function resolveSingleErpUserForAdmin(string $identifier, string $chatId, ZaloBotApiService $zalo): ?User
    {
        $matched = $this->findErpUsersByIdentifier($identifier);
        if ($matched->isEmpty()) {
            $zalo->sendMessage($chatId, "❌ Không tìm thấy tài khoản ERP với SĐT/Email: {$identifier}");

            return null;
        }

        if ($matched->count() > 1) {
            $zalo->sendMessage($chatId, "⚠️ Có {$matched->count()} tài khoản trùng SĐT {$identifier}. Vui lòng dùng Email để xác định chính xác.");

            return null;
        }

        /** @var User $user */
        $user = $matched->first();

        return $user;
    }

    private function resolveMemberRoleLabel(User $user): string
    {
        if ((bool) ($user->owner ?? false)) {
            return 'Owner';
        }

        $roleNames = $user->roles->pluck('name')->filter()->values()->all();
        if ($roleNames !== []) {
            return implode(', ', array_map('strval', $roleNames));
        }

        if (is_string($user->role ?? null) && trim((string) $user->role) !== '') {
            return trim((string) $user->role);
        }

        return 'Nhân viên';
    }

    private function requireBotAdmin(string $fromId, string $chatId, ZaloBotApiService $zalo): ?User
    {
        /** @var ZaloLink|null $link */
        $link = ZaloLink::query()
            ->with('user')
            ->where('zalo_user_id', $fromId)
            ->where('is_active', true)
            ->first();

        if (! $link instanceof ZaloLink || $link->user === null) {
            $zalo->sendMessage(
                $chatId,
                '⚠️ Tài khoản Zalo của bạn chưa liên kết ERP. Hãy dùng /link <SĐT | Email | MÃ> trước khi thực hiện lệnh quản trị.'
            );

            return null;
        }

        if (! $this->isBotAdmin($link->user, $fromId)) {
            $zalo->sendMessage(
                $chatId,
                '❌ Chỉ Quản trị viên / Chủ hệ thống (Admin/Owner) mới có quyền thêm, sửa, xóa Rules & Skills.'
            );

            return null;
        }

        return $link->user;
    }

    private function isBotAdmin(User $user, string $zaloUserId = ''): bool
    {
        $adminZaloIds = array_values(array_filter(
            array_map(static fn (mixed $v): string => trim((string) $v), (array) config('zalo_bot.admin_zalo_user_ids', [])),
            static fn (string $v): bool => $v !== ''
        ));

        if ($zaloUserId !== '' && in_array($zaloUserId, $adminZaloIds, true)) {
            return true;
        }

        $adminErpIds = array_values(array_filter(
            array_map(static fn (mixed $v): int => (int) $v, (array) config('zalo_bot.admin_erp_user_ids', [])),
            static fn (int $v): bool => $v > 0
        ));

        if (in_array((int) $user->id, $adminErpIds, true)) {
            return true;
        }

        if ((bool) ($user->owner ?? false)) {
            return true;
        }

        if ($user->isSuperAdmin() || $user->isAdmin()) {
            return true;
        }

        return $user->roles()->whereIn('name', ['super_admin', 'admin'])->exists();
    }

    private function handlePendingActionConfirmation(
        string $text,
        string $chatId,
        string $fromId,
        ZaloBotApiService $zalo,
        ZaloMcpToolBridgeService $toolBridge
    ): bool {
        // Also strip a single generic @Mention token if bot_name didn't match exact mention format.
        $candidate = trim((string) preg_replace('/^@\S+\s+/u', '', $text));
        if (! preg_match('/^(XN|XACNHAN|HUY)\s+([A-Z0-9]{4,12})$/iu', $text, $matches)) {
            if (! preg_match('/^(XN|XACNHAN|HUY)\s+([A-Z0-9]{4,12})$/iu', $candidate, $matches)) {
                return false;
            }
        }

        $verb = strtoupper($matches[1]);
        $code = strtoupper($matches[2]);

        /** @var ZaloPendingAction|null $action */
        $action = ZaloPendingAction::query()
            ->with('user')
            ->where('chat_id', $chatId)
            ->where('confirm_code', $code)
            ->whereNotIn('tool_name', [
                self::LINK_APPROVAL_TOOL_NAME,
                self::LINK_PREAPPROVE_TOOL_NAME,
                self::GUEST_ONBOARDING_TOOL_NAME,
            ])
            ->where('status', 'pending')
            ->latest('created_at')
            ->first();

        if (! $action instanceof ZaloPendingAction) {
            $zalo->sendMessage(
                $chatId,
                "❌ Không tìm thấy lệnh chờ xác nhận với mã {$code} trong cuộc trò chuyện này (có thể đã được xử lý hoặc hết hạn)."
            );

            return true;
        }

        if ($action->isExpired() || ! $action->isPending()) {
            $action->update([
                'status' => 'expired',
                'resolved_at' => now(),
                'result_summary' => 'Hết hạn xác nhận.',
            ]);

            $zalo->sendMessage(
                $chatId,
                "⏰ Yêu cầu thao tác ({$action->tool_name}, mã {$code}) đã hết hạn xác nhận."
            );

            return true;
        }

        // Strict ownership check: only the creator can confirm or cancel.
        if ((string) $action->zalo_user_id !== $fromId) {
            $zalo->sendMessage(
                $chatId,
                'Chỉ người tạo yêu cầu mới có quyền xác nhận hoặc hủy lệnh này.'
            );

            return true;
        }

        if ($verb === 'HUY') {
            $action->update([
                'status' => 'cancelled',
                'resolved_at' => now(),
                'result_summary' => 'Người dùng đã hủy thao tác.',
            ]);

            $zalo->sendMessage(
                $chatId,
                "❌ Đã hủy thao tác {$action->tool_name} (mã {$code})."
            );

            return true;
        }

        // XN or XACNHAN -> execute live tool.
        $user = $action->user;
        if ($user === null) {
            $action->update([
                'status' => 'failed',
                'resolved_at' => now(),
                'result_summary' => 'Không tìm thấy tài khoản ERP liên kết.',
            ]);

            $zalo->sendMessage(
                $chatId,
                '❌ Không tìm thấy tài khoản ERP liên kết cho yêu cầu này.'
            );

            return true;
        }

        $zalo->sendChatAction($chatId, 'typing');

        try {
            $result = $toolBridge->executeTool(
                user: $user,
                toolName: (string) $action->tool_name,
                input: is_array($action->arguments) ? $action->arguments : [],
                chatId: (string) $action->chat_id,
                zaloUserId: (string) $action->zalo_user_id,
                confirmedByHuman: true
            );

            $status = $result['is_error'] ? 'failed' : 'confirmed';
            $summary = Str::limit($result['content'], 1600, '...');

            $action->update([
                'status' => $status,
                'resolved_at' => now(),
                'result_summary' => Str::limit($result['content'], 3500, '...'),
            ]);

            $displayText = $result['is_error']
                ? "❌ Thực thi {$action->tool_name} (mã {$code}) thất bại:\n\n{$summary}"
                : "✅ Đã thực thi {$action->tool_name} (mã {$code}) thành công:\n\n{$summary}";

            $zalo->sendMessage($chatId, $displayText);
        } catch (Throwable $e) {
            Log::error('ProcessZaloBotUpdateJob confirm execution failed', [
                'trace_id' => $this->traceId,
                'action_id' => $action->id,
                'confirm_code' => $code,
                'error' => $e->getMessage(),
            ]);

            $action->update([
                'status' => 'failed',
                'resolved_at' => now(),
                'result_summary' => Str::limit($e->getMessage(), 1000),
            ]);

            $zalo->sendMessage(
                $chatId,
                "❌ Lỗi hệ thống khi thực thi {$action->tool_name} (mã {$code}): {$e->getMessage()}"
            );
        }

        return true;
    }

    private function stripLeadingBotMention(string $text): string
    {
        $clean = trim($text);
        $botName = ltrim(trim((string) config('zalo_bot.bot_name', '')), '@');

        if ($botName !== '') {
            $pattern = '/^@'.preg_quote($botName, '/').'(?:\b|[\s,:-])+/iu';
            $clean = trim((string) preg_replace($pattern, '', $clean));
        }

        return $clean;
    }

    private function stripCrmPrefix(string $text): string
    {
        $clean = trim($text);

        if (preg_match('/^\/crm(?:\s+|$)/i', $clean)) {
            $clean = trim((string) preg_replace('/^\/crm\s*/i', '', $clean));
        }

        return $clean;
    }
}
