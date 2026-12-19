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

        if ($chatId === '' || $fromId === '') {
            return;
        }

        // Idempotency / Retry Deduplication: only skip if a reply was already completed for this message_id.
        if ($messageId !== '' && $this->isMessageAlreadyCompleted($chatId, $messageId)) {
            return;
        }

        $strippedText = $this->stripLeadingBotMention($rawText);

        // 1. Handle built-in commands (/chatid, /start, /help, /clear, /link, /pref, /model, /report, /rule, /skill).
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

        // 2. Handle text confirmation for ZaloPendingAction (XN <CODE>, XACNHAN <CODE>, HUY <CODE>).
        if ($this->handlePendingActionConfirmation($strippedText, $chatId, $fromId, $zalo, $toolBridge)) {
            return;
        }

        // 3. Normal message: strip optional leading @<bot_name> or /crm prefix.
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
            } else {
                $zalo->sendMessage(
                    $chatId,
                    "👋 Chào bạn! Để bắt đầu hỏi Bot An Nhà, hãy nhập số điện thoại (hoặc email) tài khoản CRM của bạn:\n"
                    ."/link 0912345678\n"
                    .'(Trong nhóm nhắn: @Bot An Nhà /link 0912345678)'
                );
            }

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

        $sendRes = $zalo->sendMessage($chatId, $reply);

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
                ? 'Cú pháp: /bc [taichinh | congno | dongtien | duan | kpi | chiphi]'
                : '⚠️ Không thể xử lý lệnh báo cáo Power BI. Gõ /bc help để xem hướng dẫn.';
        }

        $sendRes = $zalo->sendMessage($chatId, $text);
        if ($messageId !== '' && ($sendRes['ok'] ?? true)) {
            Cache::put("zalo_bot:completed:{$messageId}", true, now()->addHours(24));
        }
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
        if (! preg_match('/^\/([a-zA-Z0-9_]+)(?:\s+(.*))?$/s', $text, $matches)) {
            return false;
        }

        $command = strtolower($matches[1]);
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
                ."- /bc [taichinh | congno | dongtien | duan | kpi | chiphi] : Xuất nhanh Power BI Dashboard (/bc help để xem chi tiết)\n"
                ."- /link <SĐT | Email | MÃ> : Liên kết tài khoản Zalo với CRM trong 1 bước\n"
                ."- /model [auto | haiku | sonnet | opus | <số>] : Chọn model AI xử lý\n"
                ."- /pref [show | set <unit|style|scope|chart|project> <giá_trị> | note <nội_dung> | delnote <1..5> | reset] : Tùy chọn cá nhân\n"
                ."- /report [list | add <daily_briefing|approval_digest|budget_alert|custom> <cron> | on/off/toggle <id>] : Quản lý báo cáo định kỳ\n"
                ."- /clear : Xóa lịch sử & tóm tắt hội thoại hiện tại\n"
                ."- /chatid : Xem Chat ID và loại hội thoại\n"
                ."- /rule list | add <nội dung> | on/off/del <id> : Quản lý quy tắc bot\n"
                ."- /skill list | add <Tiêu đề> | <Nội dung> | install/import <GitHub URL> | route <id> <always|on_demand> | <triggers> | <tags> | sync/on/off/del <id> : Quản lý kỹ năng bot\n"
                ."- /member [list | code <SĐT|email> | link <SĐT|email> <zalo_id> | on/off <SĐT|email>] : Quản lý thành viên hỏi Bot (chỉ Admin/Owner)\n"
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
                    '⚠️ Tài khoản Zalo của bạn chưa liên kết ERP. Hãy dùng /link <MÃ> trước khi xóa lịch sử hội thoại.'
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
            if ($argument === '') {
                $zalo->sendMessage(
                    $chatId,
                    "⚠️ Vui lòng nhập số điện thoại, email CRM hoặc mã liên kết.\nVí dụ: /link 0912345678"
                );

                return true;
            }

            $code = strtoupper($argument);

            // Branch 1 (backward compatible): one-time 8-char /link <CODE> issued by Admin/CLI.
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
                ZaloLink::query()
                    ->where('zalo_user_id', $fromId)
                    ->where('id', '!=', $link->id)
                    ->update([
                        'zalo_user_id' => null,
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

                $zalo->sendMessage(
                    $chatId,
                    "✅ Liên kết thành công!\n"
                    ."- Tài khoản ERP: {$link->user->name} ({$link->user->email})\n"
                    ."- Zalo ID: {$fromId}\n\n"
                    .'Bạn đã có thể hỏi dữ liệu ERP ngay bây giờ.'
                );

                return true;
            }

            // Branch 2 (1-step self-link): employee enters their CRM phone number or email.
            $isEmail = str_contains($argument, '@');
            $normalizedPhone = $isEmail ? null : $this->normalizeVietnamesePhone($argument);

            if (! $isEmail && $normalizedPhone === null) {
                $zalo->sendMessage(
                    $chatId,
                    '❌ Mã liên kết không hợp lệ hoặc đã hết hạn. Bạn có thể liên kết nhanh bằng SĐT hoặc Email CRM: /link 0912345678'
                );

                return true;
            }

            $matchedUsers = $this->findErpUsersByIdentifier($argument);

            if ($matchedUsers->isEmpty()) {
                $zalo->sendMessage(
                    $chatId,
                    '❌ Không tìm thấy tài khoản CRM khớp với thông tin bạn nhập. Vui lòng kiểm tra lại SĐT/Email hoặc liên hệ Admin.'
                );

                return true;
            }

            if ($matchedUsers->count() > 1) {
                $zalo->sendMessage(
                    $chatId,
                    '⚠️ Có nhiều tài khoản CRM trùng số điện thoại này. Vui lòng nhập Email tài khoản CRM để xác định chính xác: /link <email>'
                );

                return true;
            }

            /** @var User $targetUser */
            $targetUser = $matchedUsers->first();

            // Security Layer 1: Do NOT allow self-unlock if Admin previously locked this user.
            $isLockedByAdmin = ZaloLink::query()
                ->where('user_id', $targetUser->id)
                ->whereNotNull('zalo_user_id')
                ->where('is_active', false)
                ->exists();

            if ($isLockedByAdmin) {
                $zalo->sendMessage(
                    $chatId,
                    '⛔ Tài khoản của bạn đang bị quản trị viên khóa quyền dùng Bot. Vui lòng liên hệ Admin để mở lại.'
                );

                return true;
            }

            // Security Layer 2: Do NOT allow hijacking an ERP account already actively linked to another Zalo ID.
            $linkedToAnotherZalo = ZaloLink::query()
                ->where('user_id', $targetUser->id)
                ->where('is_active', true)
                ->whereNotNull('zalo_user_id')
                ->where('zalo_user_id', '!=', $fromId)
                ->exists();

            if ($linkedToAnotherZalo) {
                $zalo->sendMessage(
                    $chatId,
                    '⚠️ Tài khoản ERP này đã được liên kết với một tài khoản Zalo khác. Vui lòng liên hệ Admin để hỗ trợ chuyển đổi.'
                );

                return true;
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

            $targetUser->loadMissing('roles');
            $roleLabel = $this->resolveMemberRoleLabel($targetUser);

            $zalo->sendMessage(
                $chatId,
                "✅ Đã liên kết thành công tài khoản {$targetUser->name} ({$roleLabel})! Bạn có thể bắt đầu hỏi Bot An Nhà ngay bây giờ."
            );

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
                "⚠️ Tài khoản Zalo của bạn chưa liên kết ERP. Hãy dùng /link <MÃ> trước khi cài đặt tùy chọn cá nhân."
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
                '⚠️ Tài khoản Zalo của bạn chưa liên kết ERP. Hãy dùng /link <MÃ> trước khi chọn model AI.'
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
                '⚠️ Tài khoản Zalo của bạn chưa liên kết ERP. Hãy dùng /link <MÃ> trước khi quản lý báo cáo định kỳ.'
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
                ."- /member list : Xem danh sách thành viên đã liên kết\n"
                ."- /member code <SĐT|email> : Tạo mã /link <MÃ> (hiệu lực 15 phút) gửi nhân viên\n"
                ."- /member link <SĐT|email> <zalo_user_id> : Gắn trực tiếp Zalo ID vào tài khoản ERP\n"
                ."- /member off <SĐT|email> : Khóa quyền hỏi Bot & vô hiệu mã /link cũ (alias: lock, disable)\n"
                .'- /member on <SĐT|email> : Mở lại quyền hỏi Bot cho tài khoản đã liên kết (alias: unlock, enable)'
            );

            return;
        }

        if ($sub === 'list') {
            $links = ZaloLink::query()
                ->with(['user.roles'])
                ->whereNotNull('zalo_user_id')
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
                $status = $row->is_active ? '🟢 Hoạt động' : '🔴 Đã khóa';
                $entry = ($idx + 1).". {$name} ({$email}{$phone}) | Role: {$roleLabel} | {$status} | Zalo ID: {$row->zalo_user_id}";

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
                '⚠️ Tài khoản Zalo của bạn chưa liên kết ERP. Hãy dùng /link <MÃ> trước khi thực hiện lệnh quản trị.'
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
