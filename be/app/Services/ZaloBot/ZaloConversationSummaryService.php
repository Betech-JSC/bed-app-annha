<?php

declare(strict_types=1);

namespace App\Services\ZaloBot;

use App\Models\ZaloChatSummary;
use App\Models\ZaloMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ZaloConversationSummaryService
{
    private const API_URL = 'https://api.anthropic.com/v1/messages';

    private const TIMEOUT_SECONDS = 25;

    private const MAX_SUMMARY_CHARS = 600;

    private const MAX_MESSAGE_SNIPPET_CHARS = 500;

    public function getSummary(string $chatId): ?ZaloChatSummary
    {
        return ZaloChatSummary::query()
            ->where('chat_id', $chatId)
            ->first();
    }

    public function clearSummary(string $chatId): void
    {
        ZaloChatSummary::query()
            ->where('chat_id', $chatId)
            ->delete();
    }

    public function formatForSystemPrompt(string $chatId): string
    {
        $record = $this->getSummary($chatId);
        if (! $record instanceof ZaloChatSummary) {
            return '';
        }

        $summary = $this->sanitizeSummaryText((string) $record->summary);
        if ($summary === '') {
            return '';
        }

        $count = max(0, (int) $record->message_count);

        return "TÓM TẮT HỘI THOẠI TRƯỚC ĐÓ ({$count} tin nhắn cũ):\n{$summary}";
    }

    /**
     * Summarize older unsummarized messages when unsummarized count exceeds
     * `history_limit + summary_batch_size`, always keeping the latest `history_limit` messages raw.
     * Fails safely (logs warning and returns existing summary) if API key is missing or Anthropic call fails.
     */
    public function maybeSummarize(string $chatId): ?ZaloChatSummary
    {
        $lock = Cache::lock("zalo_bot:summarize:{$chatId}", 35);
        $result = $lock->get(fn (): ?ZaloChatSummary => $this->runSummarize($chatId));

        if ($result === false) {
            return $this->getSummary($chatId);
        }

        return $result;
    }

    private function runSummarize(string $chatId): ?ZaloChatSummary
    {
        $existing = $this->getSummary($chatId);
        $lastSummarizedId = (int) ($existing?->summarized_up_to_message_id ?? 0);

        $historyLimit = max(1, (int) config('zalo_bot.history_limit', 16));
        $batchSize = max(1, (int) config('zalo_bot.summary_batch_size', 10));

        $unsummarizedQuery = ZaloMessage::query()
            ->where('chat_id', $chatId)
            ->when($lastSummarizedId > 0, static fn ($q) => $q->where('id', '>', $lastSummarizedId));

        $unsummarizedCount = (clone $unsummarizedQuery)->count();
        if ($unsummarizedCount <= $historyLimit + $batchSize) {
            return $existing;
        }

        $apiKey = trim((string) config('zalo_bot.anthropic_api_key', ''));
        if ($apiKey === '') {
            Log::warning('Zalo Bot conversation summarization skipped: missing ANTHROPIC_API_KEY', [
                'chat_id' => $chatId,
            ]);

            return $existing;
        }

        // Summarize older unsummarized messages while keeping the latest $historyLimit messages raw.
        $toSummarizeCount = min($unsummarizedCount - $historyLimit, max($batchSize * 3, 50));
        if ($toSummarizeCount <= 0) {
            return $existing;
        }

        $batch = (clone $unsummarizedQuery)
            ->orderBy('id')
            ->limit($toSummarizeCount)
            ->get();

        if ($batch->isEmpty()) {
            return $existing;
        }

        $summaryModel = trim((string) config('zalo_bot.summary_model', ''));
        $model = $summaryModel !== ''
            ? $summaryModel
            : (string) config('zalo_bot.anthropic_model', 'claude-sonnet-4-5');
        $version = (string) config('zalo_bot.anthropic_version', '2023-06-01');

        $transcriptLines = [];
        foreach ($batch as $message) {
            $content = trim((string) $message->content);
            if ($content === '') {
                continue;
            }

            if (mb_strlen($content, 'UTF-8') > self::MAX_MESSAGE_SNIPPET_CHARS) {
                $content = rtrim(mb_substr($content, 0, self::MAX_MESSAGE_SNIPPET_CHARS, 'UTF-8')).'...';
            }

            $label = $message->role === 'assistant'
                ? 'Bot'
                : ('User'.(is_string($message->sender_name) && trim($message->sender_name) !== '' ? " ({$message->sender_name})" : ''));

            $transcriptLines[] = "[{$label}]: {$content}";
        }

        if ($transcriptLines === []) {
            return $existing;
        }

        $existingSummary = trim((string) ($existing?->summary ?? ''));
        $userPromptParts = [];
        if ($existingSummary !== '') {
            $userPromptParts[] = "Tóm tắt hiện có:\n{$existingSummary}";
        }
        $userPromptParts[] = "Các tin nhắn cũ cần gộp vào tóm tắt:\n".implode("\n", $transcriptLines);
        $userPromptParts[] = 'Hãy viết lại bản tóm tắt tiếng Việt ngắn gọn (tối đa 600 ký tự, plain text, không bảng Markdown).';

        $payload = [
            'model' => $model,
            'max_tokens' => 2048,
            'system' => 'Bạn là trợ lý tóm tắt hội thoại ERP nội bộ bằng tiếng Việt. Gộp bản tóm tắt cũ (nếu có) với các tin nhắn tiếp theo thành 1 đoạn tóm tắt súc tích tối đa 600 ký tự, chỉ giữ lại mã/tên dự án, quyết định, yêu cầu đang theo dõi và số liệu quan trọng. Không bịa đặt, không dùng bảng Markdown.',
            'messages' => [
                [
                    'role' => 'user',
                    'content' => implode("\n\n", $userPromptParts),
                ],
            ],
        ];

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->withHeaders([
                    'x-api-key' => $apiKey,
                    'anthropic-version' => $version,
                    'content-type' => 'application/json',
                ])
                ->post(self::API_URL, $payload);
        } catch (Throwable $e) {
            Log::warning('Zalo Bot conversation summarization request failed', [
                'chat_id' => $chatId,
                'model' => $model,
                'error' => $e->getMessage(),
            ]);

            return $existing;
        }

        if (! $response->successful()) {
            Log::warning('Zalo Bot conversation summarization returned error status', [
                'chat_id' => $chatId,
                'model' => $model,
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 300, 'UTF-8'),
            ]);

            return $existing;
        }

        $data = $response->json();
        $contentBlocks = is_array($data['content'] ?? null) ? $data['content'] : [];
        $summaryText = $this->sanitizeSummaryText($this->extractTextBlocks($contentBlocks));

        if ($summaryText === '') {
            Log::warning('Zalo Bot conversation summarization returned empty text', [
                'chat_id' => $chatId,
                'model' => $model,
            ]);

            return $existing;
        }

        if (mb_strlen($summaryText, 'UTF-8') > self::MAX_SUMMARY_CHARS) {
            $summaryText = rtrim(mb_substr($summaryText, 0, self::MAX_SUMMARY_CHARS - 3, 'UTF-8')).'...';
        }

        /** @var ZaloMessage $lastMessage */
        $lastMessage = $batch->last();

        // Re-verify $lastMessage->id still exists so a concurrent /clear cannot be resurrected.
        $lastMessageStillExists = ZaloMessage::query()
            ->where('chat_id', $chatId)
            ->where('id', (int) $lastMessage->id)
            ->exists();

        if (! $lastMessageStillExists) {
            Log::info('Zalo Bot conversation summarization skipped save: messages cleared concurrently', [
                'chat_id' => $chatId,
                'last_message_id' => (int) $lastMessage->id,
            ]);

            return null;
        }

        $newMessageCount = (int) ($existing?->message_count ?? 0) + $batch->count();

        return ZaloChatSummary::query()->updateOrCreate(
            ['chat_id' => $chatId],
            [
                'summary' => $summaryText,
                'summarized_up_to_message_id' => (int) $lastMessage->id,
                'message_count' => $newMessageCount,
            ]
        );
    }

    private function sanitizeSummaryText(string $text): string
    {
        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? $text;

        return trim(preg_replace('/\s+/u', ' ', $cleaned) ?? $cleaned);
    }

    /**
     * @param  array<int, mixed>  $blocks
     */
    private function extractTextBlocks(array $blocks): string
    {
        $parts = [];

        foreach ($blocks as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $parts[] = $block['text'];
            }
        }

        return trim(implode("\n", $parts));
    }
}
