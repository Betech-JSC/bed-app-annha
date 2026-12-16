<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\TelegramLink;
use App\Models\TelegramMessage;
use App\Models\TelegramPendingAction;
use App\Services\Telegram\ClaudeTelegramAgentService;
use App\Services\Telegram\McpToolBridgeService;
use App\Services\Telegram\TelegramApiService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ProcessTelegramUpdateJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $timeout = 120;

    /**
     * @param  array<string, mixed>  $update
     */
    public function __construct(
        public readonly array $update
    ) {
    }

    public function handle(
        TelegramApiService $telegram,
        ClaudeTelegramAgentService $agent,
        McpToolBridgeService $toolBridge
    ): void {
        if (isset($this->update['callback_query']) && is_array($this->update['callback_query'])) {
            $this->handleCallbackQuery($this->update['callback_query'], $telegram, $toolBridge);

            return;
        }

        if (isset($this->update['message']) && is_array($this->update['message'])) {
            $this->handleMessage($this->update['message'], $telegram, $agent);
        }
    }

    /**
     * @param  array<string, mixed>  $callback
     */
    private function handleCallbackQuery(
        array $callback,
        TelegramApiService $telegram,
        McpToolBridgeService $toolBridge
    ): void {
        $callbackQueryId = (string) ($callback['id'] ?? '');
        $data = trim((string) ($callback['data'] ?? ''));
        $fromId = isset($callback['from']['id']) ? (string) $callback['from']['id'] : '';
        $message = is_array($callback['message'] ?? null) ? $callback['message'] : [];
        $chatId = isset($message['chat']['id']) ? (string) $message['chat']['id'] : '';
        $messageId = $message['message_id'] ?? null;

        if ($callbackQueryId === '' || $data === '') {
            return;
        }

        if (! preg_match('/^(confirm|cancel):([0-9a-fA-F-]{36})$/', $data, $matches)) {
            $telegram->answerCallbackQuery($callbackQueryId, 'Dữ liệu nút bấm không hợp lệ.', true);

            return;
        }

        $decision = $matches[1];
        $actionId = $matches[2];

        /** @var TelegramPendingAction|null $action */
        $action = TelegramPendingAction::query()->with('user')->find($actionId);

        if (! $action instanceof TelegramPendingAction) {
            $telegram->answerCallbackQuery($callbackQueryId, 'Không tìm thấy yêu cầu xác nhận này.', true);

            return;
        }

        if ((string) $action->telegram_user_id !== $fromId) {
            $telegram->answerCallbackQuery(
                $callbackQueryId,
                'Chỉ người tạo yêu cầu mới có quyền xác nhận.',
                true
            );

            return;
        }

        if ($action->status !== 'pending') {
            $telegram->answerCallbackQuery($callbackQueryId, "Yêu cầu này đã ở trạng thái: {$action->status}.", true);

            return;
        }

        if ($action->isExpired() || ! $action->isPending()) {
            $action->update([
                'status' => 'expired',
                'resolved_at' => now(),
                'result_summary' => 'Hết hạn xác nhận.',
            ]);

            $telegram->answerCallbackQuery($callbackQueryId, 'Yêu cầu xác nhận đã hết hạn.', true);

            if ($chatId !== '' && $messageId !== null) {
                $telegram->editMessageText(
                    $chatId,
                    $messageId,
                    "⏰ Yêu cầu thao tác ({$action->tool_name}) đã hết hạn xác nhận."
                );
            }

            return;
        }

        if ($decision === 'cancel') {
            $action->update([
                'status' => 'cancelled',
                'resolved_at' => now(),
                'result_summary' => 'Người dùng đã hủy thao tác.',
            ]);

            $telegram->answerCallbackQuery($callbackQueryId, 'Đã hủy thao tác.');

            if ($chatId !== '' && $messageId !== null) {
                $telegram->editMessageText(
                    $chatId,
                    $messageId,
                    "❌ Đã hủy thao tác `{$action->tool_name}`."
                );
            }

            return;
        }

        // Decision === 'confirm'
        $user = $action->user;
        if ($user === null) {
            $action->update([
                'status' => 'failed',
                'resolved_at' => now(),
                'result_summary' => 'Không tìm thấy tài khoản ERP liên kết.',
            ]);

            $telegram->answerCallbackQuery($callbackQueryId, 'Không tìm thấy tài khoản ERP liên kết.', true);

            return;
        }

        $telegram->answerCallbackQuery($callbackQueryId, 'Đang thực thi yêu cầu...');

        try {
            $result = $toolBridge->executeTool(
                user: $user,
                toolName: (string) $action->tool_name,
                input: is_array($action->arguments) ? $action->arguments : [],
                chatId: (string) $action->chat_id,
                threadId: $action->thread_id !== null ? (string) $action->thread_id : null,
                telegramUserId: (string) $action->telegram_user_id,
                confirmedByHuman: true
            );

            $status = $result['is_error'] ? 'failed' : 'confirmed';
            $summary = Str::limit($result['content'], 3500, '...');

            $action->update([
                'status' => $status,
                'resolved_at' => now(),
                'result_summary' => $summary,
            ]);

            $displayText = $result['is_error']
                ? "❌ Thực thi `{$action->tool_name}` thất bại:\n\n{$summary}"
                : "✅ Đã thực thi `{$action->tool_name}` thành công:\n\n{$summary}";

            if ($chatId !== '' && $messageId !== null) {
                $telegram->editMessageText($chatId, $messageId, $displayText);
            }
        } catch (Throwable $e) {
            Log::error('ProcessTelegramUpdateJob confirm execution failed', [
                'action_id' => $action->id,
                'error' => $e->getMessage(),
            ]);

            $action->update([
                'status' => 'failed',
                'resolved_at' => now(),
                'result_summary' => Str::limit($e->getMessage(), 1000),
            ]);

            if ($chatId !== '' && $messageId !== null) {
                $telegram->editMessageText(
                    $chatId,
                    $messageId,
                    "❌ Lỗi hệ thống khi thực thi `{$action->tool_name}`: {$e->getMessage()}"
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function handleMessage(
        array $message,
        TelegramApiService $telegram,
        ClaudeTelegramAgentService $agent
    ): void {
        $from = is_array($message['from'] ?? null) ? $message['from'] : [];

        if (($from['is_bot'] ?? false) === true) {
            return;
        }

        $rawText = trim((string) ($message['text'] ?? ''));
        if ($rawText === '') {
            return;
        }

        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        $chatId = isset($chat['id']) ? (string) $chat['id'] : '';
        $chatType = (string) ($chat['type'] ?? 'private');
        $threadId = isset($message['message_thread_id']) ? (string) $message['message_thread_id'] : null;
        $messageId = isset($message['message_id']) ? (int) $message['message_id'] : null;
        $telegramUserId = isset($from['id']) ? (string) $from['id'] : '';

        if ($chatId === '' || $telegramUserId === '') {
            return;
        }

        $replyOptions = array_filter([
            'reply_to_message_id' => $messageId,
            'message_thread_id' => $threadId,
        ], static fn (mixed $v): bool => $v !== null && $v !== '');

        // Handle built-in commands in both private and group chats.
        if ($this->handleBuiltInCommand($rawText, $chatId, $threadId, $telegramUserId, $from, $replyOptions, $telegram)) {
            return;
        }

        // Group gating: only respond if mentioned, prefixed with /crm, or replying to the bot.
        $cleanText = $rawText;
        $isGroup = in_array($chatType, ['group', 'supergroup'], true);

        if ($isGroup) {
            $botUsername = ltrim(trim((string) config('telegram.bot_username', '')), '@');
            $isMentioned = $botUsername !== '' && stripos($rawText, '@'.$botUsername) !== false;
            $hasCrmPrefix = (bool) preg_match('/^\/crm(?:@[A-Za-z0-9_]+)?(?:\s+|$)/i', $rawText);
            $isReplyToBot = $this->isReplyToThisBot($message, $botUsername);

            if (! $isMentioned && ! $hasCrmPrefix && ! $isReplyToBot) {
                return;
            }

            if ($hasCrmPrefix) {
                $cleanText = trim((string) preg_replace('/^\/crm(?:@[A-Za-z0-9_]+)?\s*/i', '', $cleanText));
            }
            if ($botUsername !== '') {
                $cleanText = trim((string) preg_replace('/@'.preg_quote($botUsername, '/').'\b/i', '', $cleanText));
            }

            if ($cleanText === '') {
                $telegram->sendMessage(
                    $chatId,
                    'Bạn muốn tra cứu thông tin ERP nào? Hãy nhập câu hỏi kèm theo (VD: /crm danh sách dự án đang thi công).',
                    $replyOptions
                );

                return;
            }
        }

        // Look up linked ERP user.
        /** @var TelegramLink|null $link */
        $link = TelegramLink::query()
            ->with('user')
            ->where('telegram_user_id', $telegramUserId)
            ->where('is_active', true)
            ->first();

        if (! $link instanceof TelegramLink || $link->user === null) {
            $telegram->sendMessage(
                $chatId,
                "⚠️ Tài khoản Telegram của bạn (ID: {$telegramUserId}) chưa được liên kết với hệ thống ERP.\n"
                ."Vui lòng nhờ quản trị viên cấp mã liên kết (`php artisan telegram:link-user <email> --code`) và gửi lệnh:\n"
                .'/link <MÃ_LIÊN_KẾT>',
                $replyOptions
            );

            return;
        }

        $senderName = $this->formatSenderName($from, (string) $link->user->name);

        $telegram->sendChatAction($chatId, 'typing', $threadId);

        $result = $agent->handleMessage(
            user: $link->user,
            chatId: $chatId,
            threadId: $threadId,
            telegramUserId: $telegramUserId,
            senderName: $senderName,
            text: $cleanText,
            telegramMessageId: $messageId
        );

        $sendOptions = $replyOptions;
        $pendingActions = $result['pending_actions'];

        if ($pendingActions !== []) {
            $keyboardRows = [];
            $multiple = count($pendingActions) > 1;

            foreach ($pendingActions as $action) {
                $suffix = $multiple ? " ({$action->tool_name})" : '';
                $keyboardRows[] = [
                    [
                        'text' => "✅ Xác nhận{$suffix}",
                        'callback_data' => "confirm:{$action->id}",
                    ],
                    [
                        'text' => '❌ Hủy',
                        'callback_data' => "cancel:{$action->id}",
                    ],
                ];
            }

            $sendOptions['reply_markup'] = [
                'inline_keyboard' => $keyboardRows,
            ];
        }

        $telegram->sendMessage($chatId, $result['reply'], $sendOptions);
    }

    /**
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $replyOptions
     */
    private function handleBuiltInCommand(
        string $rawText,
        string $chatId,
        ?string $threadId,
        string $telegramUserId,
        array $from,
        array $replyOptions,
        TelegramApiService $telegram
    ): bool {
        if (! preg_match('/^\/([a-zA-Z0-9_]+)(?:@([A-Za-z0-9_]+))?(?:\s+(.*))?$/s', $rawText, $matches)) {
            return false;
        }

        $command = strtolower($matches[1]);
        $targetBot = $matches[2] ?? '';
        $argument = trim($matches[3] ?? '');

        $botUsername = ltrim(trim((string) config('telegram.bot_username', '')), '@');
        if ($targetBot !== '' && $botUsername !== '' && strcasecmp($targetBot, $botUsername) !== 0) {
            return false;
        }

        if ($command === 'chatid') {
            $lines = [
                "🆔 Chat ID: {$chatId}",
                "👤 Telegram User ID: {$telegramUserId}",
            ];

            if ($threadId !== null && $threadId !== '') {
                $lines[] = "🧵 Thread (Topic) ID: {$threadId}";
            }

            $telegram->sendMessage($chatId, implode("\n", $lines), $replyOptions);

            return true;
        }

        if ($command === 'start' || $command === 'help') {
            $botMention = $botUsername !== '' ? "@{$botUsername}" : '@Bot';
            $helpText = "🤖 Trợ lý AI ERP BED An Nha\n\n"
                ."Cách sử dụng:\n"
                ."• Chat riêng: nhắn câu hỏi trực tiếp.\n"
                ."• Trong nhóm: tag {$botMention}, bắt đầu bằng `/crm <câu hỏi>`, hoặc reply tin nhắn của bot.\n\n"
                ."Các lệnh hỗ trợ:\n"
                ."• `/link <MÃ>` — Liên kết tài khoản Telegram với ERP\n"
                ."• `/clear` — Xóa lịch sử hội thoại hiện tại\n"
                ."• `/chatid` — Xem Chat ID / Topic ID\n"
                ."• `/help` — Xem hướng dẫn này";

            $telegram->sendMessage($chatId, $helpText, $replyOptions);

            return true;
        }

        if ($command === 'clear') {
            $query = TelegramMessage::query()->where('chat_id', $chatId);
            if ($threadId === null || $threadId === '') {
                $query->whereNull('thread_id');
            } else {
                $query->where('thread_id', $threadId);
            }

            $deleted = $query->delete();
            $telegram->sendMessage(
                $chatId,
                "🧹 Đã xóa lịch sử hội thoại ({$deleted} tin nhắn) cho cuộc trò chuyện này.",
                $replyOptions
            );

            return true;
        }

        if ($command === 'link') {
            if ($argument === '') {
                $telegram->sendMessage(
                    $chatId,
                    '⚠️ Vui lòng nhập mã liên kết. Cú pháp: `/link <MÃ_LIÊN_KẾT>`',
                    $replyOptions
                );

                return true;
            }

            $code = strtoupper($argument);

            /** @var TelegramLink|null $link */
            $link = TelegramLink::query()
                ->with('user')
                ->where('link_code', $code)
                ->where('is_active', true)
                ->where('link_code_expires_at', '>', now())
                ->first();

            if (! $link instanceof TelegramLink || $link->user === null) {
                $telegram->sendMessage(
                    $chatId,
                    '❌ Mã liên kết không hợp lệ hoặc đã hết hạn. Vui lòng yêu cầu quản trị viên cấp mã mới.',
                    $replyOptions
                );

                return true;
            }

            // Ensure no other active link is bound to this telegram_user_id.
            TelegramLink::query()
                ->where('telegram_user_id', $telegramUserId)
                ->where('id', '!=', $link->id)
                ->update(['is_active' => false]);

            $displayName = trim(((string) ($from['first_name'] ?? '')).' '.((string) ($from['last_name'] ?? '')));

            $link->update([
                'telegram_user_id' => $telegramUserId,
                'telegram_username' => isset($from['username']) ? (string) $from['username'] : null,
                'telegram_display_name' => $displayName !== '' ? $displayName : null,
                'link_code' => null,
                'link_code_expires_at' => null,
                'linked_at' => now(),
                'is_active' => true,
            ]);

            $telegram->sendMessage(
                $chatId,
                "✅ Liên kết thành công!\n"
                ."• Tài khoản ERP: {$link->user->name} ({$link->user->email})\n"
                ."• Telegram ID: {$telegramUserId}\n\n"
                .'Bạn đã có thể hỏi dữ liệu ERP ngay bây giờ.',
                $replyOptions
            );

            return true;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function isReplyToThisBot(array $message, string $botUsername): bool
    {
        $replyFrom = $message['reply_to_message']['from'] ?? null;

        if (! is_array($replyFrom) || ($replyFrom['is_bot'] ?? false) !== true) {
            return false;
        }

        $replyUsername = trim((string) ($replyFrom['username'] ?? ''));

        if ($botUsername !== '' && $replyUsername !== '') {
            return strcasecmp($replyUsername, $botUsername) === 0;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $from
     */
    private function formatSenderName(array $from, string $fallbackName): string
    {
        $fullName = trim(((string) ($from['first_name'] ?? '')).' '.((string) ($from['last_name'] ?? '')));

        if ($fullName !== '') {
            return $fullName;
        }

        if (! empty($from['username'])) {
            return '@'.(string) $from['username'];
        }

        return $fallbackName;
    }
}
