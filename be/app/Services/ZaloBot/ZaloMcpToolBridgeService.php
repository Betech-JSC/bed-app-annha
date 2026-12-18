<?php

declare(strict_types=1);

namespace App\Services\ZaloBot;

use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Servers\ErpMcpServer;
use App\Mcp\Support\McpContext;
use App\Models\User;
use App\Models\ZaloPendingAction;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Response as McpResponse;
use Laravel\Mcp\ResponseFactory as McpResponseFactory;
use Laravel\Mcp\Server\Tool;
use Throwable;

class ZaloMcpToolBridgeService
{
    public const VIRTUAL_TOOL_RENDER_CHART = 'zalo_render_chart';

    public const VIRTUAL_TOOL_SAVE_PREFERENCE = 'zalo_save_user_preference';

    public function __construct(
        private readonly ?ZaloChartGeneratorService $chartGenerator = null,
        private readonly ?ZaloUserPreferenceService $userPreferenceService = null
    ) {
    }
    /**
     * Build Anthropic Messages API `tools` definitions available for the given user.
     *
     * @param  array<int, string>|null  $allowedToolNames  Optional tool allowlist (null = all user-authorized tools).
     * @return array<int, array<string, mixed>>
     */
    public function anthropicToolsForUser(User $user, ?array $allowedToolNames = null): array
    {
        $readOnlyLock = self::readOnlyLockEnabled();
        $allowWrite = ! $readOnlyLock && (bool) config('zalo_bot.allow_write', false);
        $allowApprove = ! $readOnlyLock && (bool) config('zalo_bot.allow_approve', false);

        $allowedLookup = null;
        if ($allowedToolNames !== null) {
            $allowedLookup = array_fill_keys(
                array_values(array_filter(
                    array_map(static fn (mixed $name): string => is_string($name) ? trim($name) : '', $allowedToolNames),
                    static fn (string $name): bool => $name !== ''
                )),
                true
            );
        }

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

            if ($allowedLookup !== null && ! isset($allowedLookup[$toolName])) {
                continue;
            }

            if (! $isReadOnly) {
                if ($readOnlyLock) {
                    continue;
                }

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

        if (
            config('zalo_bot.charts_enabled', false) === true
            && $this->shouldExposeRenderChartTool($user)
            && ($allowedLookup === null || isset($allowedLookup[self::VIRTUAL_TOOL_RENDER_CHART]))
        ) {
            $tools[] = $this->renderChartToolDefinition();
        }

        if ($allowedLookup === null || isset($allowedLookup[self::VIRTUAL_TOOL_SAVE_PREFERENCE])) {
            $tools[] = $this->saveUserPreferenceToolDefinition();
        }

        return $tools;
    }

    /**
     * Execute an MCP tool (or Zalo virtual tool) on behalf of a Zalo-linked ERP user.
     *
     * @param  array<string, mixed>  $input
     * @return array{is_error: bool, content: string, pending_action: ?ZaloPendingAction, attachment?: ?array<string, mixed>}
     */
    public function executeTool(
        User $user,
        string $toolName,
        array $input,
        string $chatId,
        string $zaloUserId,
        bool $confirmedByHuman = false
    ): array {
        if ($toolName === self::VIRTUAL_TOOL_RENDER_CHART) {
            return $this->executeRenderChartTool($input);
        }

        if ($toolName === self::VIRTUAL_TOOL_SAVE_PREFERENCE) {
            return $this->executeSaveUserPreferenceTool($user, $input);
        }

        $tool = $this->resolveToolByName($toolName);

        if (! $tool instanceof Tool) {
            return [
                'is_error' => true,
                'content' => "Không tìm thấy công cụ MCP '{$toolName}'.",
                'pending_action' => null,
                'attachment' => null,
            ];
        }

        $abilities = $this->zaloAbilities();
        $toolArray = $tool->toArray();
        $annotations = $tool->annotations();
        $properties = $this->schemaPropertyNames($toolArray);

        $isReadOnly = (bool) ($annotations['readOnlyHint'] ?? false);
        $supportsDryRun = in_array('dry_run', $properties, true);
        $supportsConfirmedByHuman = in_array('confirmed_by_human', $properties, true);
        $isMutating = ! $isReadOnly || $supportsDryRun || $supportsConfirmedByHuman;

        // Read-only lock: refuse every mutating tool, before any preview and at the "XN" confirmation stage.
        if ($isMutating && self::readOnlyLockEnabled()) {
            return [
                'is_error' => true,
                'content' => "Bot đang ở chế độ chỉ đọc (ZALO_BOT_READ_ONLY=true), không được chạy công cụ ghi '{$toolName}'. "
                    .'Hãy trả lời bằng số liệu đọc được và đề nghị người dùng thao tác trực tiếp trên CRM.',
                'pending_action' => null,
                'attachment' => null,
            ];
        }

        // First phase for mutating/approval tools: preview via dry_run and create a pending confirmation action.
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

            $ttlMinutes = max(1, (int) config('zalo_bot.pending_action_ttl_minutes', 10));
            $confirmCode = $this->generateUniqueConfirmCode($chatId);

            $pendingAction = ZaloPendingAction::query()->create([
                'confirm_code' => $confirmCode,
                'chat_id' => $chatId,
                'zalo_user_id' => $zaloUserId,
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
                'confirm_code' => $confirmCode,
                'tool' => $toolName,
                'expires_in_minutes' => $ttlMinutes,
                'dry_run_preview' => $previewText,
                'instruction' => "Đã tạo mã xác nhận {$confirmCode} trên Zalo (hiệu lực {$ttlMinutes} phút). Hãy tóm tắt kết quả chạy thử (dry-run) ngắn gọn và nhắc người tạo lệnh nhắn 'XN {$confirmCode}' để thực thi hoặc 'HUY {$confirmCode}' để hủy.",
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
            'attachment' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function renderChartToolDefinition(): array
    {
        return [
            'name' => self::VIRTUAL_TOOL_RENDER_CHART,
            'description' => 'Tạo ảnh biểu đồ PNG (bar, grouped_bar, pie, line) cục bộ để gửi trực tiếp qua Zalo. Chỉ dùng sau khi đã tra cứu số liệu thật từ công cụ ERP.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'chart_type' => [
                        'type' => 'string',
                        'enum' => ZaloChartGeneratorService::SUPPORTED_TYPES,
                        'description' => 'Loại biểu đồ: bar, grouped_bar, pie hoặc line.',
                    ],
                    'title' => [
                        'type' => 'string',
                        'description' => 'Tiêu đề biểu đồ tiếng Việt ngắn gọn.',
                    ],
                    'subtitle' => [
                        'type' => 'string',
                        'description' => 'Phụ đề bổ sung (tùy chọn).',
                    ],
                    'unit' => [
                        'type' => 'string',
                        'description' => 'Đơn vị hiển thị (VD: tỷ đ, tr đ, %).',
                    ],
                    'labels' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Danh sách nhãn trục X hoặc từng phần (tối đa 16 nhãn).',
                    ],
                    'series' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'name' => ['type' => 'string'],
                                'values' => [
                                    'type' => 'array',
                                    'items' => ['type' => 'number'],
                                ],
                            ],
                            'required' => ['name', 'values'],
                        ],
                        'description' => 'Danh sách chuỗi dữ liệu (mỗi chuỗi gồm name và mảng values khớp theo labels).',
                    ],
                    'caption' => [
                        'type' => 'string',
                        'description' => 'Chú thích ngắn đi kèm ảnh gửi Zalo (tùy chọn).',
                    ],
                ],
                'required' => ['chart_type', 'title', 'labels', 'series'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function saveUserPreferenceToolDefinition(): array
    {
        return [
            'name' => self::VIRTUAL_TOOL_SAVE_PREFERENCE,
            'description' => 'Lưu tùy chọn cá nhân dài hạn cho chính người dùng Zalo hiện tại (đơn vị tiền tệ, phong cách trả lời, phạm vi mặc định, ưu tiên biểu đồ, dự án mặc định, model AI ưu tiên, ghi chú cá nhân). Thực thi ngay không cần mã xác nhận XN.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'default_scope' => [
                        'type' => 'string',
                        'description' => 'Phạm vi mặc định: all_projects, my_projects, hoặc project:<id>.',
                    ],
                    'response_style' => [
                        'type' => 'string',
                        'enum' => ZaloUserPreferenceService::ALLOWED_RESPONSE_STYLES,
                        'description' => 'Phong cách trả lời: concise, detailed, hoặc executive.',
                    ],
                    'currency_unit' => [
                        'type' => 'string',
                        'enum' => ZaloUserPreferenceService::ALLOWED_CURRENCY_UNITS,
                        'description' => 'Đơn vị tiền tệ ưu tiên: vnd, million, hoặc billion.',
                    ],
                    'chart_preference' => [
                        'type' => 'string',
                        'enum' => ZaloUserPreferenceService::ALLOWED_CHART_PREFERENCES,
                        'description' => 'Ưu tiên biểu đồ: auto, image, text, hoặc none.',
                    ],
                    'default_project_id' => [
                        'type' => ['integer', 'null'],
                        'description' => 'ID dự án mặc định (số nguyên dương hoặc null để bỏ).',
                    ],
                    'preferred_model' => [
                        'type' => 'string',
                        'description' => 'Model AI ưu tiên cho người dùng: auto (tự động chọn theo ngữ cảnh), haiku, sonnet, opus, hoặc mã model nằm trong danh sách hỗ trợ.',
                    ],
                    'add_note' => [
                        'type' => 'string',
                        'description' => 'Thêm 1 ghi chú cá nhân (tối đa 5 ghi chú, mỗi ghi chú <= 160 ký tự).',
                    ],
                    'delete_note_index' => [
                        'type' => 'integer',
                        'description' => 'Xóa ghi chú cá nhân theo số thứ tự 1..5.',
                    ],
                    'reset' => [
                        'type' => 'boolean',
                        'description' => 'Đặt lại toàn bộ tùy chọn cá nhân về mặc định nếu true.',
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{is_error: bool, content: string, pending_action: null, attachment: ?array<string, mixed>}
     */
    private function executeRenderChartTool(array $input): array
    {
        if (config('zalo_bot.charts_enabled', false) !== true) {
            return [
                'is_error' => true,
                'content' => 'Tính năng vẽ ảnh biểu đồ hiện đang tắt (ZALO_BOT_CHARTS_ENABLED=false). Hãy sử dụng biểu đồ cột ngang Unicode.',
                'pending_action' => null,
                'attachment' => null,
            ];
        }

        try {
            $spec = [
                'type' => (string) ($input['chart_type'] ?? $input['type'] ?? 'bar'),
                'title' => (string) ($input['title'] ?? ''),
                'subtitle' => (string) ($input['subtitle'] ?? ''),
                'unit' => (string) ($input['unit'] ?? ''),
                'labels' => is_array($input['labels'] ?? null) ? $input['labels'] : [],
                'series' => is_array($input['series'] ?? null) ? $input['series'] : [],
            ];

            if (is_array($input['values'] ?? null)) {
                $spec['values'] = $input['values'];
            }

            $chart = $this->chartGenerator()->generate($spec);
            $caption = trim((string) ($input['caption'] ?? ''));
            if ($caption === '' && trim($spec['title']) !== '') {
                $caption = trim($spec['title']);
            }

            $attachment = [
                'type' => 'photo',
                'uuid' => $chart['uuid'],
                'url' => $chart['url'],
                'path' => $chart['path'],
                'caption' => $caption !== '' ? $caption : null,
            ];

            $publicAttachment = [
                'type' => $attachment['type'],
                'uuid' => $attachment['uuid'],
                'url' => $attachment['url'],
                'caption' => $attachment['caption'],
            ];

            $payload = [
                'ok' => true,
                'attachment' => $publicAttachment,
                'width' => $chart['width'],
                'height' => $chart['height'],
                'note' => 'Ảnh biểu đồ đã được tạo và sẽ tự động gửi qua Zalo. Hãy viết thêm 2-3 dòng nhận xét ngắn gọn từ số liệu thật.',
            ];

            $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

            return [
                'is_error' => false,
                'content' => is_string($encoded) ? $encoded : '{"ok":true}',
                'pending_action' => null,
                'attachment' => $attachment,
            ];
        } catch (InvalidArgumentException|Throwable $e) {
            return [
                'is_error' => true,
                'content' => 'Không thể tạo ảnh biểu đồ: '.$e->getMessage(),
                'pending_action' => null,
                'attachment' => null,
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{is_error: bool, content: string, pending_action: null, attachment: null}
     */
    private function executeSaveUserPreferenceTool(User $user, array $input): array
    {
        try {
            $service = $this->userPreferenceService();

            if (($input['reset'] ?? false) === true) {
                $service->resetForUser($user);
                $updated = $service->getForUser($user);
            } else {
                $patch = [];
                foreach (['default_scope', 'response_style', 'currency_unit', 'chart_preference', 'default_project_id', 'preferred_model'] as $key) {
                    if (array_key_exists($key, $input)) {
                        $patch[$key] = $input[$key];
                    }
                }

                if ($patch !== []) {
                    $service->updateForUser($user, $patch);
                }

                if (isset($input['delete_note_index']) && is_numeric($input['delete_note_index'])) {
                    $service->deleteNote($user, (int) $input['delete_note_index']);
                }

                if (isset($input['add_note']) && is_string($input['add_note']) && trim($input['add_note']) !== '') {
                    $service->addNote($user, $input['add_note']);
                }

                $updated = $service->getForUser($user);
            }

            $payload = [
                'ok' => true,
                'preferences' => $updated,
                'display' => $service->formatForDisplay($user),
            ];

            $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

            return [
                'is_error' => false,
                'content' => is_string($encoded) ? $encoded : '{"ok":true}',
                'pending_action' => null,
                'attachment' => null,
            ];
        } catch (InvalidArgumentException|Throwable $e) {
            return [
                'is_error' => true,
                'content' => 'Không thể lưu tùy chọn cá nhân: '.$e->getMessage(),
                'pending_action' => null,
                'attachment' => null,
            ];
        }
    }

    private function chartGenerator(): ZaloChartGeneratorService
    {
        return $this->chartGenerator ?? app(ZaloChartGeneratorService::class);
    }

    private function userPreferenceService(): ZaloUserPreferenceService
    {
        return $this->userPreferenceService ?? app(ZaloUserPreferenceService::class);
    }

    private function shouldExposeRenderChartTool(User $user): bool
    {
        if ($user->getKey() === null) {
            return true;
        }

        try {
            $prefs = $this->userPreferenceService()->getForUser($user);
            $chartPref = $prefs['chart_preference'] ?? null;

            if (is_string($chartPref) && in_array($chartPref, ['none', 'text'], true)) {
                return false;
            }
        } catch (Throwable) {
            // Gracefully allow chart tool when preference table/service is unavailable.
        }

        return true;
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
                transport: 'zalo',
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
     * True while the Zalo bot must stay read only (config zalo_bot.read_only, default true).
     */
    public static function readOnlyLockEnabled(): bool
    {
        return filter_var(config('zalo_bot.read_only', true), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @return array<int, string>
     */
    private function zaloAbilities(): array
    {
        $abilities = ['mcp:read'];

        if (self::readOnlyLockEnabled()) {
            return $abilities;
        }

        if ((bool) config('zalo_bot.allow_write', false)) {
            $abilities[] = 'mcp:write';
        }

        if ((bool) config('zalo_bot.allow_approve', false)) {
            $abilities[] = 'mcp:approve';
        }

        return $abilities;
    }

    /**
     * Generate a 4-digit confirmation code unique among pending actions in the same chat.
     */
    private function generateUniqueConfirmCode(string $chatId): string
    {
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $code = str_pad((string) random_int(1000, 9999), 4, '0', STR_PAD_LEFT);

            $exists = ZaloPendingAction::query()
                ->where('chat_id', $chatId)
                ->where('confirm_code', $code)
                ->where('status', 'pending')
                ->exists();

            if (! $exists) {
                return $code;
            }
        }

        return str_pad((string) random_int(1000, 9999), 4, '0', STR_PAD_LEFT);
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
