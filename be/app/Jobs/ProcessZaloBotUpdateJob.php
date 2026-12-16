<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ZaloLink;
use App\Models\ZaloMessage;
use App\Models\ZaloPendingAction;
use App\Services\ZaloBot\ClaudeZaloAgentService;
use App\Services\ZaloBot\ZaloBotApiService;
use App\Services\ZaloBot\ZaloMcpToolBridgeService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ProcessZaloBotUpdateJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $timeout = 120;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly array $payload
    ) {
    }

    public function handle(
        ZaloBotApiService $zalo,
        ClaudeZaloAgentService $agent,
        ZaloMcpToolBridgeService $toolBridge
    ): void {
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

        // Idempotency / Retry Deduplication.
        if ($messageId !== '' && ZaloMessage::query()->where('zalo_message_id', $messageId)->exists()) {
            return;
        }

        $strippedText = $this->stripLeadingBotMention($rawText);

        // 1. Handle built-in commands (/chatid, /start, /help, /clear, /link <CODE>).
        if ($this->handleBuiltInCommand($strippedText, $chatId, $chatType, $fromId, $displayName, $zalo)) {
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
            $zalo->sendMessage(
                $chatId,
                "⚠️ Tài khoản Zalo của bạn (ID: {$fromId}) chưa được liên kết với hệ thống ERP.\n"
                ."Vui lòng nhờ quản trị viên cấp mã liên kết (php artisan zalo-bot:link-user <email> --code) và gửi lệnh:\n"
                .'/link <MÃ_LIÊN_KẾT>'
            );

            return;
        }

        $senderName = $displayName !== '' ? $displayName : (string) $link->user->name;

        $zalo->sendChatAction($chatId, 'typing');

        $result = $agent->handleMessage(
            user: $link->user,
            chatId: $chatId,
            chatType: $chatType,
            zaloUserId: $fromId,
            senderName: $senderName,
            text: $cleanText,
            zaloMessageId: $messageId !== '' ? $messageId : null
        );

        $reply = $result['reply'];
        $pendingActions = $result['pending_actions'];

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

        $zalo->sendMessage($chatId, $reply);
    }

    private function handleBuiltInCommand(
        string $text,
        string $chatId,
        string $chatType,
        string $fromId,
        string $displayName,
        ZaloBotApiService $zalo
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
                ."- /link <MÃ> : Liên kết tài khoản Zalo với ERP\n"
                ."- /clear : Xóa lịch sử hội thoại hiện tại\n"
                ."- /chatid : Xem Chat ID và loại hội thoại\n"
                ."- XN <MÃ> / HUY <MÃ> : Xác nhận hoặc hủy thao tác ghi/duyệt\n"
                .'- /help : Xem hướng dẫn này';

            $zalo->sendMessage($chatId, $helpText);

            return true;
        }

        if ($command === 'clear') {
            $deleted = ZaloMessage::query()->where('chat_id', $chatId)->delete();

            $zalo->sendMessage(
                $chatId,
                "🧹 Đã xóa lịch sử hội thoại ({$deleted} tin nhắn) cho cuộc trò chuyện này."
            );

            return true;
        }

        if ($command === 'link') {
            if ($argument === '') {
                $zalo->sendMessage(
                    $chatId,
                    '⚠️ Vui lòng nhập mã liên kết. Cú pháp: /link <MÃ_LIÊN_KẾT>'
                );

                return true;
            }

            $code = strtoupper($argument);

            /** @var ZaloLink|null $link */
            $link = ZaloLink::query()
                ->with('user')
                ->where('link_code', $code)
                ->where('is_active', true)
                ->where('link_code_expires_at', '>', now())
                ->first();

            if (! $link instanceof ZaloLink || $link->user === null) {
                $zalo->sendMessage(
                    $chatId,
                    '❌ Mã liên kết không hợp lệ hoặc đã hết hạn. Vui lòng yêu cầu quản trị viên cấp mã mới.'
                );

                return true;
            }

            // Ensure no other active link is bound to this zalo_user_id.
            ZaloLink::query()
                ->where('zalo_user_id', $fromId)
                ->where('id', '!=', $link->id)
                ->update(['is_active' => false]);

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

        return false;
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
