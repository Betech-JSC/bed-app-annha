<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Servers\ErpMcpServer;
use App\Mcp\Support\McpContext;
use App\Models\TelegramPendingAction;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Response as McpResponse;
use Laravel\Mcp\ResponseFactory as McpResponseFactory;
use Laravel\Mcp\Server\Tool;
use Throwable;

class McpToolBridgeService
{
    /**
     * Build Anthropic Messages API `tools` definitions available for the given user.
     *
     * @return array<int, array<string, mixed>>
     */
    public function anthropicToolsForUser(User $user): array
    {
        $allowWrite = (bool) config('telegram.allow_write', false);
        $allowApprove = (bool) config('telegram.allow_approve', false);

        $tools = [];

        foreach (ErpMcpServer::toolClasses() as $toolClass) {
            /** @var Tool $tool */
            $tool = app()->make($toolClass);
            $toolArray = $tool->toArray();
            $annotations = $tool->annotations();

            $isReadOnly = (bool) ($annotations['readOnlyHint'] ?? false);
            $properties = $this->schemaPropertyNames($toolArray);
            $supportsConfirmedByHuman = in_array('confirmed_by_human', $properties, true);
            $toolName = (string) ($toolArray['name'] ?? $tool->name());

            if (! $isReadOnly) {
                $isApproveOnly = $toolName === 'approval_transition';

                if ($isApproveOnly && ! $allowApprove) {
                    continue;
                }

                if ($supportsConfirmedByHuman && ! $allowWrite && ! $allowApprove) {
                    continue;
                }

                if (! $supportsConfirmedByHuman && ! $allowWrite) {
                    continue;
                }
            }

            $inputSchema = $toolArray['inputSchema'] ?? [];
            if (! is_array($inputSchema)) {
                $inputSchema = [];
            }

            $inputSchema['type'] = 'object';
            if (! isset($inputSchema['properties']) || $inputSchema['properties'] === []) {
                $inputSchema['properties'] = (object) [];
            }

            $description = (string) ($toolArray['description'] ?? $toolArray['title'] ?? $toolName);

            $tools[] = [
                'name' => $toolName,
                'description' => $description,
                'input_schema' => $inputSchema,
            ];
        }

        return $tools;
    }

    /**
     * Execute an MCP tool on behalf of a Telegram-linked ERP user.
     *
     * @param  array<string, mixed>  $input
     * @return array{is_error: bool, content: string, pending_action: ?TelegramPendingAction}
     */
    public function executeTool(
        User $user,
        string $toolName,
        array $input,
        string $chatId,
        ?string $threadId,
        string $telegramUserId,
        bool $confirmedByHuman = false
    ): array {
        $tool = $this->resolveToolByName($toolName);

        if (! $tool instanceof Tool) {
            return [
                'is_error' => true,
                'content' => "Không tìm thấy công cụ MCP '{$toolName}'.",
                'pending_action' => null,
            ];
        }

        $abilities = $this->telegramAbilities();
        $toolArray = $tool->toArray();
        $annotations = $tool->annotations();
        $properties = $this->schemaPropertyNames($toolArray);

        $isReadOnly = (bool) ($annotations['readOnlyHint'] ?? false);
        $supportsDryRun = in_array('dry_run', $properties, true);
        $supportsConfirmedByHuman = in_array('confirmed_by_human', $properties, true);
        $isMutating = ! $isReadOnly || $supportsDryRun || $supportsConfirmedByHuman;

        // First phase for mutating tools: preview via dry_run and create a pending confirmation action.
        if ($isMutating && ! $confirmedByHuman) {
            $previewText = '';

            if ($supportsDryRun) {
                $dryRunInput = $input;
                $dryRunInput['dry_run'] = true;
                if ($supportsConfirmedByHuman) {
                    $dryRunInput['confirmed_by_human'] = false;
                }

                $dryRunResult = $this->invokeTool($tool, $user, $abilities, $dryRunInput);

                if ($dryRunResult['is_error']) {
                    return [
                        'is_error' => true,
                        'content' => $dryRunResult['content'],
                        'pending_action' => null,
                    ];
                }

                $previewText = $dryRunResult['content'];
            } else {
                $previewText = 'Xem trước thao tác (công cụ không hỗ trợ dry_run): '
                    .json_encode($input, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            }

            $liveInput = $input;
            if ($supportsDryRun) {
                $liveInput['dry_run'] = false;
            }
            if ($supportsConfirmedByHuman) {
                $liveInput['confirmed_by_human'] = true;
            }

            $ttlMinutes = max(1, (int) config('telegram.pending_action_ttl_minutes', 10));

            $pendingAction = TelegramPendingAction::query()->create([
                'chat_id' => $chatId,
                'thread_id' => $threadId,
                'telegram_user_id' => $telegramUserId,
                'user_id' => $user->id,
                'tool_name' => $toolName,
                'arguments' => $liveInput,
                'preview_text' => Str::limit($previewText, 3500, '...'),
                'status' => 'pending',
                'expires_at' => now()->addMinutes($ttlMinutes),
            ]);

            $claudeContent = json_encode([
                'status' => 'awaiting_human_confirmation',
                'pending_action_id' => (string) $pendingAction->id,
                'tool' => $toolName,
                'expires_in_minutes' => $ttlMinutes,
                'dry_run_preview' => $previewText,
                'instruction' => 'Đã tạo nút bấm Xác nhận / Hủy trên Telegram cho người dùng. Hãy tóm tắt kết quả chạy thử (dry-run) ngắn gọn và nhắc người dùng bấm nút Xác nhận để thực thi.',
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

            return [
                'is_error' => false,
                'content' => is_string($claudeContent) ? $claudeContent : $previewText,
                'pending_action' => $pendingAction,
            ];
        }

        // Read-only execution or human-confirmed live execution.
        $execInput = $input;
        if ($confirmedByHuman) {
            if ($supportsDryRun) {
                $execInput['dry_run'] = false;
            }
            if ($supportsConfirmedByHuman) {
                $execInput['confirmed_by_human'] = true;
            }
        }

        $result = $this->invokeTool($tool, $user, $abilities, $execInput);

        return [
            'is_error' => $result['is_error'],
            'content' => $result['content'],
            'pending_action' => null,
        ];
    }

    /**
     * @param  array<int, string>  $abilities
     * @param  array<string, mixed>  $arguments
     * @return array{is_error: bool, content: string}
     */
    private function invokeTool(Tool $tool, User $user, array $abilities, array $arguments): array
    {
        app()->instance(
            'mcp.context_override',
            new McpContext(
                user: $user,
                transport: 'telegram',
                tokenId: null,
                abilities: $abilities
            )
        );

        try {
            $response = app()->call([$tool, 'handle'], [
                'request' => new McpRequest(arguments: $arguments),
            ]);

            return $this->extractResponse($response);
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return [
                'is_error' => true,
                'content' => $e->getMessage(),
            ];
        } catch (Throwable $e) {
            return [
                'is_error' => true,
                'content' => 'Lỗi thực thi công cụ MCP: '.$e->getMessage(),
            ];
        } finally {
            app()->forgetInstance('mcp.context_override');
        }
    }

    /**
     * @return array{is_error: bool, content: string}
     */
    private function extractResponse(mixed $response): array
    {
        if ($response instanceof McpResponse) {
            return [
                'is_error' => $response->isError(),
                'content' => (string) $response->content(),
            ];
        }

        if ($response instanceof McpResponseFactory) {
            $isError = false;
            $parts = [];

            foreach ($response->responses() as $item) {
                if ($item->isError()) {
                    $isError = true;
                }
                $parts[] = (string) $item->content();
            }

            return [
                'is_error' => $isError,
                'content' => implode("\n", $parts),
            ];
        }

        if (is_string($response)) {
            return [
                'is_error' => false,
                'content' => $response,
            ];
        }

        $encoded = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        return [
            'is_error' => false,
            'content' => is_string($encoded) ? $encoded : '',
        ];
    }

    private function resolveToolByName(string $toolName): ?Tool
    {
        foreach (ErpMcpServer::toolClasses() as $toolClass) {
            /** @var Tool $tool */
            $tool = app()->make($toolClass);
            if ($tool->name() === $toolName) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function telegramAbilities(): array
    {
        $abilities = ['mcp:read'];

        if ((bool) config('telegram.allow_write', false)) {
            $abilities[] = 'mcp:write';
        }

        if ((bool) config('telegram.allow_approve', false)) {
            $abilities[] = 'mcp:approve';
        }

        return $abilities;
    }

    /**
     * @param  array<string, mixed>  $toolArray
     * @return array<int, string>
     */
    private function schemaPropertyNames(array $toolArray): array
    {
        $properties = $toolArray['inputSchema']['properties'] ?? null;

        if (is_array($properties)) {
            return array_keys($properties);
        }

        if (is_object($properties)) {
            return array_keys(get_object_vars($properties));
        }

        return [];
    }
}
