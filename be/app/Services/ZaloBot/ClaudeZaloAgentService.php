<?php

declare(strict_types=1);

namespace App\Services\ZaloBot;

use App\Mcp\Servers\ErpMcpServer;
use App\Models\User;
use App\Models\ZaloBotRule;
use App\Models\ZaloMessage;
use App\Models\ZaloPendingAction;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ClaudeZaloAgentService
{
    private const API_URL = 'https://api.anthropic.com/v1/messages';

    private const TIMEOUT_SECONDS = 60;

    public function __construct(
        private readonly ZaloMcpToolBridgeService $toolBridge
    ) {
    }

    /**
     * Process an incoming Zalo message through Claude + MCP tools.
     *
     * @return array{reply: string, pending_actions: array<int, ZaloPendingAction>}
     */
    public function handleMessage(
        User $user,
        string $chatId,
        string $chatType,
        string $zaloUserId,
        string $senderName,
        string $text,
        ?string $zaloMessageId = null
    ): array {
        $apiKey = trim((string) config('zalo_bot.anthropic_api_key', ''));

        if ($apiKey === '') {
            return [
                'reply' => '⚠️ Hệ thống chưa cấu hình ANTHROPIC_API_KEY. Vui lòng liên hệ quản trị viên.',
                'pending_actions' => [],
            ];
        }

        $normalizedChatType = strtoupper(trim($chatType)) === 'GROUP' ? 'GROUP' : 'PRIVATE';
        $historyLimit = max(0, (int) config('zalo_bot.history_limit', 16));
        $history = $this->loadConversationHistory($chatId, $historyLimit);

        // Persist incoming user message.
        ZaloMessage::query()->create([
            'chat_id' => $chatId,
            'chat_type' => $normalizedChatType,
            'zalo_message_id' => $zaloMessageId !== null && $zaloMessageId !== '' ? $zaloMessageId : null,
            'zalo_user_id' => $zaloUserId,
            'user_id' => $user->id,
            'role' => 'user',
            'sender_name' => $senderName,
            'content' => $text,
            'meta' => null,
        ]);

        $messages = $this->buildAnthropicMessages($history, $senderName, $text);
        $tools = $this->toolBridge->anthropicToolsForUser($user);
        if ($tools !== []) {
            $tools[count($tools) - 1]['cache_control'] = ['type' => 'ephemeral'];
        }
        $systemPrompt = $this->buildSystemPrompt($user);

        $model = (string) config('zalo_bot.anthropic_model', 'claude-sonnet-4-20250514');
        $version = (string) config('zalo_bot.anthropic_version', '2023-06-01');
        $maxTokens = max(256, (int) config('zalo_bot.anthropic_max_tokens', 2048));
        $maxToolRounds = max(1, (int) config('zalo_bot.max_tool_rounds', 6));

        /** @var array<int, ZaloPendingAction> $pendingActions */
        $pendingActions = [];
        $usedTools = [];
        $replyText = '';

        for ($round = 0; $round <= $maxToolRounds; $round++) {
            $payload = [
                'model' => $model,
                'max_tokens' => $maxTokens,
                'system' => [
                    [
                        'type' => 'text',
                        'text' => $systemPrompt,
                        'cache_control' => ['type' => 'ephemeral'],
                    ],
                ],
                'messages' => $messages,
            ];

            if ($tools !== []) {
                $payload['tools'] = $tools;
            }

            try {
                $response = Http::timeout(self::TIMEOUT_SECONDS)
                    ->withHeaders([
                        'x-api-key' => $apiKey,
                        'anthropic-version' => $version,
                        'content-type' => 'application/json',
                    ])
                    ->post(self::API_URL, $payload);
            } catch (Throwable $e) {
                Log::error('Anthropic API request failed (Zalo Bot)', [
                    'chat_id' => $chatId,
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);

                $replyText = '⚠️ Không thể kết nối tới AI lúc này. Vui lòng thử lại sau ít phút.';
                break;
            }

            if (! $response->successful()) {
                Log::error('Anthropic API returned error response (Zalo Bot)', [
                    'chat_id' => $chatId,
                    'user_id' => $user->id,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                $replyText = '⚠️ AI trả về lỗi (HTTP '.$response->status().'). Vui lòng thử lại sau.';
                break;
            }

            /** @var array<string, mixed> $data */
            $data = $response->json() ?? [];
            /** @var array<int, array<string, mixed>> $contentBlocks */
            $contentBlocks = is_array($data['content'] ?? null) ? $data['content'] : [];
            $stopReason = (string) ($data['stop_reason'] ?? '');

            $textParts = $this->extractTextBlocks($contentBlocks);
            if ($textParts !== '') {
                $replyText = $textParts;
            }

            if ($stopReason !== 'tool_use') {
                break;
            }

            if ($round >= $maxToolRounds) {
                $replyText = $replyText !== ''
                    ? $replyText."\n\n(Đã đạt giới hạn vòng gọi công cụ cho một lượt hỏi.)"
                    : '⚠️ Đã đạt giới hạn số vòng tra cứu công cụ. Vui lòng thu hẹp câu hỏi và thử lại.';
                break;
            }

            $normalizedContentBlocks = array_map(
                static function (array $block): array {
                    if (($block['type'] ?? null) === 'tool_use') {
                        $input = $block['input'] ?? null;
                        if (! is_array($input) || $input === []) {
                            $block['input'] = new \stdClass();
                        }
                    }

                    return $block;
                },
                $contentBlocks
            );

            $messages[] = [
                'role' => 'assistant',
                'content' => $normalizedContentBlocks,
            ];

            $toolResults = [];
            foreach ($contentBlocks as $block) {
                if (($block['type'] ?? null) !== 'tool_use') {
                    continue;
                }

                $toolUseId = (string) ($block['id'] ?? '');
                $toolName = (string) ($block['name'] ?? '');
                /** @var array<string, mixed> $toolInput */
                $toolInput = is_array($block['input'] ?? null) ? $block['input'] : [];

                $usedTools[] = $toolName;

                $execution = $this->toolBridge->executeTool(
                    user: $user,
                    toolName: $toolName,
                    input: $toolInput,
                    chatId: $chatId,
                    zaloUserId: $zaloUserId,
                    confirmedByHuman: false
                );

                if ($execution['pending_action'] instanceof ZaloPendingAction) {
                    $pendingActions[] = $execution['pending_action'];
                }

                $toolResults[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $toolUseId,
                    'content' => $execution['content'],
                    'is_error' => $execution['is_error'],
                ];
            }

            if ($toolResults === []) {
                break;
            }

            $messages[] = [
                'role' => 'user',
                'content' => $toolResults,
            ];
        }

        $replyText = trim($replyText);
        if ($replyText === '') {
            $replyText = $pendingActions !== []
                ? 'Đã chuẩn bị bản xem trước thao tác. Vui lòng xác nhận bằng cú pháp XN <MÃ> hoặc hủy bằng HUY <MÃ>.'
                : 'Xin lỗi, tôi chưa có câu trả lời phù hợp cho yêu cầu này.';
        }

        // Persist assistant reply.
        ZaloMessage::query()->create([
            'chat_id' => $chatId,
            'chat_type' => $normalizedChatType,
            'zalo_message_id' => null,
            'zalo_user_id' => null,
            'user_id' => $user->id,
            'role' => 'assistant',
            'sender_name' => 'Bot',
            'content' => $replyText,
            'meta' => [
                'tools' => array_values(array_unique($usedTools)),
                'pending_action_ids' => array_map(
                    static fn (ZaloPendingAction $action): string => (string) $action->id,
                    $pendingActions
                ),
            ],
        ]);

        return [
            'reply' => $replyText,
            'pending_actions' => $pendingActions,
        ];
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, ZaloMessage>
     */
    private function loadConversationHistory(string $chatId, int $limit)
    {
        if ($limit <= 0) {
            return ZaloMessage::query()->whereRaw('1 = 0')->get();
        }

        return ZaloMessage::query()
            ->where('chat_id', $chatId)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();
    }

    /**
     * Build valid alternating user/assistant messages array for Anthropic Messages API.
     *
     * @param  \Illuminate\Support\Collection<int, ZaloMessage>  $history
     * @return array<int, array{role: string, content: string}>
     */
    private function buildAnthropicMessages($history, string $senderName, string $currentText): array
    {
        $messages = [];

        foreach ($history as $row) {
            $role = $row->role === 'assistant' ? 'assistant' : 'user';
            $content = trim((string) $row->content);
            if ($content === '') {
                continue;
            }

            if ($role === 'user' && is_string($row->sender_name) && trim($row->sender_name) !== '') {
                $content = "[{$row->sender_name}]: {$content}";
            }

            // Anthropic requires the first message to have role "user".
            if ($messages === [] && $role !== 'user') {
                continue;
            }

            $lastIndex = count($messages) - 1;
            if ($lastIndex >= 0 && $messages[$lastIndex]['role'] === $role) {
                $messages[$lastIndex]['content'] .= "\n\n".$content;
            } else {
                $messages[] = [
                    'role' => $role,
                    'content' => $content,
                ];
            }
        }

        $incomingContent = $senderName !== '' ? "[{$senderName}]: {$currentText}" : $currentText;
        $lastIndex = count($messages) - 1;

        if ($lastIndex >= 0 && $messages[$lastIndex]['role'] === 'user') {
            $messages[$lastIndex]['content'] .= "\n\n".$incomingContent;
        } else {
            $messages[] = [
                'role' => 'user',
                'content' => $incomingContent,
            ];
        }

        return $messages;
    }

    private function buildSystemPrompt(User $user): string
    {
        $baseInstructions = trim(ErpMcpServer::instructionsText());
        $today = now()->format('Y-m-d H:i');

        $prompt = <<<PROMPT
{$baseInstructions}

---
NGỮ CẢNH ZALO BOT:
- Thời gian hiện tại: {$today}
- Người dùng ERP hiện tại: {$user->name} (ID: {$user->id}, Email: {$user->email})

QUY TẮC TRẢ LỜI TRÊN ZALO:
1. Luôn trả lời bằng tiếng Việt ngắn gọn, rõ ràng, tổng độ dài dưới 1.800 ký tự để hiển thị trọn vẹn trong 1 tin nhắn Zalo.
2. Dùng văn bản thuần (plain text) hoặc danh sách gạch đầu dòng đơn giản (- hoặc •) và xuống dòng rõ ràng. KHÔNG dùng bảng Markdown (| col | col |) hay định dạng Markdown phức tạp vì Zalo không hiển thị bảng.
3. Định dạng số tiền theo chuẩn Việt Nam (VD: 120.000.000 đ) và nêu rõ mã/ID dự án, hồ sơ khi trả lời.
4. Không bịa đặt số liệu. Luôn gọi công cụ MCP để tra cứu dữ liệu thật trước khi kết luận.
5. Khi gọi công cụ thay đổi dữ liệu hoặc phê duyệt và nhận kết quả `awaiting_human_confirmation`, hãy tóm tắt rõ nội dung chạy thử (dry-run) và nhắc người tạo lệnh nhắn `XN <MÃ>` để thực thi hoặc `HUY <MÃ>` để hủy.
PROMPT;

        $activeItems = ZaloBotRule::query()
            ->where('is_active', true)
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        $rules = $activeItems->where('type', 'rule')->values();
        $skills = $activeItems->where('type', 'skill')->values();

        if ($rules->isNotEmpty()) {
            $ruleLines = ["\n\n---\n## QUY TẮC BẮT BUỘC (RULES)"];
            foreach ($rules as $index => $rule) {
                $num = $index + 1;
                $ruleLines[] = "{$num}. {$rule->content}";
            }
            $prompt .= implode("\n", $ruleLines);
        }

        if ($skills->isNotEmpty()) {
            $skillBlocks = ["\n\n---\n## KỸ NĂNG CHUYÊN BIỆT (SKILLS)"];
            foreach ($skills as $skill) {
                $skillBlocks[] = "### {$skill->title}\n{$skill->content}";
            }
            $prompt .= implode("\n\n", $skillBlocks);
        }

        return $prompt;
    }

    /**
     * @param  array<int, array<string, mixed>>  $blocks
     */
    private function extractTextBlocks(array $blocks): string
    {
        $parts = [];

        foreach ($blocks as $block) {
            if (($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $parts[] = $block['text'];
            }
        }

        return trim(implode("\n", $parts));
    }
}
