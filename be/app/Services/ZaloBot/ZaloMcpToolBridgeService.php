<?php

declare(strict_types=1);

namespace App\Services\ZaloBot;

use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Servers\ErpMcpServer;
use App\Mcp\Support\McpContext;
use App\Models\User;
use App\Models\ZaloPendingAction;
use App\Services\ZaloBot\Reports\ZaloBiCommentaryService;
use App\Services\ZaloBot\Reports\ZaloBiReportDispatcher;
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

    public const VIRTUAL_TOOL_RENDER_BI_DASHBOARD = 'zalo_render_bi_dashboard';

    public const VIRTUAL_TOOL_SAVE_PREFERENCE = 'zalo_save_user_preference';

    public function __construct(
        private readonly ?ZaloChartGeneratorService $chartGenerator = null,
        private readonly ?ZaloUserPreferenceService $userPreferenceService = null,
        private readonly ?ZaloBiRendererService $biRenderer = null,
        private readonly ?ZaloBiReportDispatcher $biReportDispatcher = null,
        private readonly ?ZaloBiCommentaryService $biCommentaryService = null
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
        $allowWrite = (bool) config('zalo_bot.allow_write', false);
        $allowApprove = (bool) config('zalo_bot.allow_approve', false);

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
            config('zalo_bot.bi_enabled', true) !== false
            && $this->shouldExposeRenderChartTool($user)
            && ($allowedLookup === null || isset($allowedLookup[self::VIRTUAL_TOOL_RENDER_BI_DASHBOARD]))
        ) {
            $tools[] = $this->renderBiDashboardToolDefinition();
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
        if ($toolName === self::VIRTUAL_TOOL_RENDER_BI_DASHBOARD) {
            return $this->executeRenderBiDashboardTool($user, $input);
        }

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
                        'content' => $this->truncateToolResult($dryRunResult['content'], $toolName),
                        'pending_action' => null,
                    ];
                }

                $previewText = $this->truncateToolResult($dryRunResult['content'], $toolName);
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
            'content' => $this->truncateToolResult($result['content'], $toolName),
            'pending_action' => null,
            'attachment' => null,
        ];
    }

    public function truncateToolResult(string $content, string $toolName = ''): string
    {
        $maxChars = max(1000, (int) config('zalo_bot.max_tool_result_chars', 24000));
        $originalLength = mb_strlen($content, 'UTF-8');

        if ($originalLength <= $maxChars) {
            return $content;
        }

        $omittedChars = $originalLength - $maxChars;
        $notice = "\n\n... [Dữ liệu từ công cụ"
            .($toolName !== '' ? " `{$toolName}`" : '')
            ." đã được rút gọn bớt {$omittedChars} ký tự (tổng {$originalLength} ký tự, giới hạn {$maxChars} ký tự) để tránh quá tải ngữ cảnh. Hãy tóm tắt theo các hạng mục tiêu biểu hoặc gọi lại với bộ lọc hẹp hơn.]";

        $headBudget = max(500, $maxChars - mb_strlen($notice, 'UTF-8'));
        $head = rtrim(mb_substr($content, 0, $headBudget, 'UTF-8'));

        $lastNewline = mb_strrpos($head, "\n", 0, 'UTF-8');
        if ($lastNewline !== false && $lastNewline >= (int) ($headBudget * 0.85)) {
            $head = rtrim(mb_substr($head, 0, $lastNewline, 'UTF-8'));
        }

        return $head.$notice;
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
                        'description' => 'Đơn vị hiển thị (mặc định: "VNĐ"; truyền số tiền VNĐ đầy đủ, KHÔNG chia sang triệu/tỷ).',
                    ],
                    'labels' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Danh sách nhãn trục X hoặc từng phần (tối đa 16 nhãn). BẮT BUỘC giữ TÊN DỰ ÁN / NCC / NTP ĐẦY ĐỦ, không viết tắt hay cắt cụt.',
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
                        'description' => 'Danh sách chuỗi dữ liệu (mỗi chuỗi gồm name và mảng values khớp theo labels; với tiền tệ phải truyền số tiền VNĐ đầy đủ VD: 10630000, KHÔNG chia sang triệu/tỷ).',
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

            $useExecutiveBi = config('zalo_bot.bi_enabled', true) !== false
                && strtolower(trim((string) config('zalo_bot.bi_renderer.driver', 'playwright'))) !== 'gd';

            $caption = trim((string) ($input['caption'] ?? ''));
            if ($caption === '' && trim($spec['title']) !== '') {
                $caption = trim($spec['title']);
            }

            $commentarySpec = [
                'title' => $spec['title'] !== '' ? $spec['title'] : 'Biểu đồ báo cáo',
                'subtitle' => $spec['subtitle'],
                'period_label' => $spec['subtitle'] !== '' ? $spec['subtitle'] : ('Tính đến '.now('Asia/Ho_Chi_Minh')->format('d/m/Y')),
                'kpis' => $this->deriveKpisFromSimpleChartSpec($spec),
                'charts' => [
                    [
                        'type' => $spec['type'],
                        'title' => $spec['title'] !== '' ? $spec['title'] : 'Biểu đồ số liệu',
                        'unit' => $spec['unit'],
                        'labels' => $spec['labels'],
                        'series' => $this->normalizeSeriesForBiDashboard($spec),
                    ],
                ],
            ];

            $driver = 'gd';
            $width = null;
            $height = null;

            if ($useExecutiveBi) {
                $biSpec = array_merge($commentarySpec, [
                    'layout' => (string) config('zalo_bot.bi_renderer.default_layout', 'mobile_portrait'),
                    'theme' => (string) config('zalo_bot.bi_renderer.theme', 'executive_light'),
                ]);

                $render = $this->biRenderer()->renderDashboard($biSpec);
                if (! ($render['success'] ?? false)) {
                    throw new InvalidArgumentException((string) ($render['error'] ?? 'Không thể kết xuất biểu đồ Power BI.'));
                }

                $driver = (string) ($render['driver'] ?? 'playwright');
                if ($caption === '') {
                    $caption = trim((string) ($render['caption'] ?? $spec['title']));
                }

                $attachment = [
                    'type' => 'photo',
                    'uuid' => (string) ($render['uuid'] ?? ''),
                    'url' => (string) ($render['url'] ?? ''),
                    'path' => (string) ($render['path'] ?? ''),
                    'caption' => $caption !== '' ? $caption : null,
                    'commentary' => $this->biCommentaryService()->buildGenericFromSpec($commentarySpec),
                ];
            } else {
                $chart = $this->chartGenerator()->generate($spec);
                $width = $chart['width'];
                $height = $chart['height'];

                $attachment = [
                    'type' => 'photo',
                    'uuid' => $chart['uuid'],
                    'url' => $chart['url'],
                    'path' => $chart['path'],
                    'caption' => $caption !== '' ? $caption : null,
                    'commentary' => $this->biCommentaryService()->buildGenericFromSpec($commentarySpec),
                ];
            }

            $publicAttachment = [
                'type' => $attachment['type'],
                'uuid' => $attachment['uuid'],
                'url' => $attachment['url'],
                'caption' => $attachment['caption'],
            ];

            $payload = [
                'ok' => true,
                'driver' => $driver,
                'attachment' => $publicAttachment,
                'note' => 'Ảnh biểu đồ đã được tạo và sẽ tự động gửi kèm chú thích ảnh qua Zalo. Bây giờ hãy viết phần PHÂN TÍCH & NHẬN XÉT ĐIỀU HÀNH ngắn gọn bên dưới (văn bản thuần, KHÔNG dùng bảng Markdown, <= 1.200 ký tự) gồm: 📌 Điểm nhấn chính, 📊 Phân tích trọng tâm, ⚠️ Cảnh báo rủi ro, 🎯 Đề xuất hành động. TUYỆT ĐỐI KHÔNG lặp lại dòng tiêu đề/chú thích ảnh.',
            ];
            if ($width !== null && $height !== null) {
                $payload['width'] = $width;
                $payload['height'] = $height;
            }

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

    /**
     * @return array<string, mixed>
     */
    private function renderBiDashboardToolDefinition(): array
    {
        return [
            'name' => self::VIRTUAL_TOOL_RENDER_BI_DASHBOARD,
            'description' => 'Tạo ảnh Power BI Dashboard chất lượng cao gửi trực tiếp qua Zalo. Hỗ trợ 2 chế độ: (1) Preset nhanh & chính xác 100% từ DB live qua `report_type` (`taichinh`, `congno`, `dongtien`, `duan`, `kpi`, `chiphi`) kèm tùy chọn `period`, `project_code` (CHỈ dùng cho `taichinh` hoặc `duan`), `include_payables` (cho `taichinh`); hoặc (2) `custom_spec` cho yêu cầu báo cáo/biểu đồ tùy chỉnh theo ngôn ngữ tự nhiên sau khi đã tra cứu dữ liệu thật từ ERP MCP.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'report_type' => [
                        'type' => 'string',
                        'enum' => ['taichinh', 'congno', 'dongtien', 'duan', 'kpi', 'chiphi'],
                        'description' => 'Chế độ 1 (khuyến nghị): loại báo cáo Power BI có sẵn lấy trực tiếp từ DB live.',
                    ],
                    'period' => [
                        'type' => 'string',
                        'description' => 'Tùy chọn kỳ báo cáo cho chế độ preset (VD: "thang_nay", "quy_nay", "nam_nay", "2026-12", "Q4-2026").',
                    ],
                    'project_code' => [
                        'type' => 'string',
                        'description' => 'Tùy chọn mã dự án cần lọc (VD: "DA-2026-006"). CHỈ dùng cho `report_type="taichinh"` hoặc `report_type="duan"`. Các preset khác (`congno`, `dongtien`, `kpi`, `chiphi`) chỉ hỗ trợ toàn công ty.',
                    ],
                    'include_payables' => [
                        'type' => 'boolean',
                        'description' => 'Đặt true khi người dùng yêu cầu tính luôn khoản tương lai phải chi như nợ phải trả nhà cung cấp và nợ phải trả nhà thầu phụ vào lợi nhuận dự kiến (áp dụng cho report_type="taichinh").',
                    ],
                    'custom_spec' => [
                        'type' => 'object',
                        'description' => 'Chế độ 2: đặc tả Power BI Dashboard điều hành tùy chỉnh cho yêu cầu ad-hoc không thuộc 6 preset.',
                        'properties' => [
                            'title' => [
                                'type' => 'string',
                                'description' => 'Tiêu đề chính của dashboard.',
                            ],
                            'subtitle' => [
                                'type' => 'string',
                                'description' => 'Phụ đề ngắn gọn (tùy chọn).',
                            ],
                            'period_label' => [
                                'type' => 'string',
                                'description' => 'Nhãn kỳ báo cáo hiển thị trên header (VD: "Tháng 12/2026" hoặc "Lũy kế đến 23/12/2026").',
                            ],
                            'theme' => [
                                'type' => 'string',
                                'enum' => ['executive_light', 'executive_dark'],
                                'description' => 'Giao diện hiển thị: "executive_light" (mặc định) hoặc "executive_dark".',
                            ],
                            'scope_badge' => [
                                'type' => 'string',
                                'description' => 'Nhãn phạm vi ngắn hiển thị trên header (VD: "Dự án DA-2026-002" hoặc "Toàn công ty").',
                            ],
                            'layout' => [
                                'type' => 'string',
                                'enum' => ['mobile_portrait', 'landscape'],
                                'description' => 'Bố cục dashboard: "mobile_portrait" (mặc định, tối ưu xem trên điện thoại) hoặc "landscape".',
                            ],
                            'callout' => [
                                'type' => 'object',
                                'description' => 'Hộp kết luận điều hành nổi bật đầu dashboard.',
                                'properties' => [
                                    'tone' => [
                                        'type' => 'string',
                                        'enum' => ['info', 'positive', 'warning', 'negative'],
                                    ],
                                    'title' => ['type' => 'string'],
                                    'text' => ['type' => 'string'],
                                ],
                                'required' => ['text'],
                            ],
                            'kpis' => [
                                'type' => 'array',
                                'description' => 'Danh sách 2–6 thẻ KPI nổi bật.',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'label' => ['type' => 'string'],
                                        'value' => ['type' => 'string'],
                                        'unit' => ['type' => 'string'],
                                        'subvalue' => ['type' => 'string'],
                                        'delta' => ['type' => 'string'],
                                        'delta_pct' => ['type' => 'number'],
                                        'trend' => ['type' => 'string', 'enum' => ['up', 'down', 'neutral']],
                                        'good_direction' => ['type' => 'string', 'enum' => ['up', 'down']],
                                        'highlight' => ['type' => 'boolean'],
                                        'status_label' => ['type' => 'string'],
                                        'status_tone' => ['type' => 'string', 'enum' => ['positive', 'warning', 'negative', 'neutral']],
                                        'progress' => ['type' => 'number'],
                                        'target_label' => ['type' => 'string'],
                                    ],
                                    'required' => ['label', 'value'],
                                ],
                            ],
                            'charts' => [
                                'type' => 'array',
                                'description' => 'Danh sách 1–2 biểu đồ executive. Dùng waterfall cho cầu lợi nhuận/P&L, bullet cho KPI/dự toán vs mục tiêu, donut_kpi cho cơ cấu chi phí, combo cho xu hướng, horizontal_bar cho xếp hạng Top.',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'type' => [
                                            'type' => 'string',
                                            'enum' => ['waterfall', 'bullet', 'donut_kpi', 'combo', 'grouped_bar', 'stacked_bar', 'horizontal_bar', 'bar', 'line', 'donut', 'pie', 'gauge'],
                                        ],
                                        'title' => ['type' => 'string'],
                                        'unit' => ['type' => 'string'],
                                        'labels' => [
                                            'type' => 'array',
                                            'items' => ['type' => 'string'],
                                        ],
                                        'series' => [
                                            'type' => 'array',
                                            'items' => [
                                                'type' => 'object',
                                                'properties' => [
                                                    'name' => ['type' => 'string'],
                                                    'type' => ['type' => 'string', 'enum' => ['bar', 'line']],
                                                    'color' => ['type' => 'string'],
                                                    'data' => [
                                                        'type' => 'array',
                                                        'items' => ['type' => 'number'],
                                                    ],
                                                ],
                                                'required' => ['name', 'data'],
                                            ],
                                        ],
                                        'items' => [
                                            'type' => 'array',
                                            'description' => 'Dùng cho waterfall ({label, value, kind: start|increase|decrease|total}) hoặc bullet ({label, actual, target, max, unit, thresholds}).',
                                            'items' => ['type' => 'object'],
                                        ],
                                        'center_label' => ['type' => 'string'],
                                        'center_value' => ['type' => 'string'],
                                        'benchmark' => [
                                            'type' => 'object',
                                            'properties' => [
                                                'value' => ['type' => 'number'],
                                                'label' => ['type' => 'string'],
                                            ],
                                        ],
                                    ],
                                    'required' => ['type', 'title'],
                                ],
                            ],
                            'table' => [
                                'type' => 'object',
                                'description' => 'Bảng số liệu chính xác VNĐ.',
                                'properties' => [
                                    'title' => ['type' => 'string'],
                                    'headers' => ['type' => 'array', 'items' => ['type' => 'string']],
                                    'alignments' => ['type' => 'array', 'items' => ['type' => 'string']],
                                    'rows' => [
                                        'type' => 'array',
                                        'items' => ['type' => 'array', 'items' => ['type' => 'string']],
                                    ],
                                    'summary_row' => ['type' => 'array', 'items' => ['type' => 'string']],
                                ],
                                'required' => ['headers', 'rows'],
                            ],
                        ],
                    ],
                    'caption' => [
                        'type' => 'string',
                        'description' => 'Chú thích 1 dòng ngắn gọn đi kèm ảnh gửi Zalo (tùy chọn).',
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{is_error: bool, content: string, pending_action: null, attachment: ?array<string, mixed>, _zalo_attachment?: ?array<string, mixed>}
     */
    private function executeRenderBiDashboardTool(User $user, array $input): array
    {
        if (config('zalo_bot.bi_enabled', true) === false) {
            return [
                'is_error' => true,
                'content' => 'Tính năng Power BI Dashboard hiện đang tắt (ZALO_BOT_BI_ENABLED=false).',
                'pending_action' => null,
                'attachment' => null,
            ];
        }

        $reportType = is_string($input['report_type'] ?? null) ? strtolower(trim($input['report_type'])) : '';
        $customSpec = is_array($input['custom_spec'] ?? null) ? $input['custom_spec'] : null;

        if ($reportType === '' && ($customSpec === null || $customSpec === [])) {
            return [
                'is_error' => true,
                'content' => 'Thiếu tham số: cần cung cấp `report_type` (taichinh|congno|dongtien|duan|kpi|chiphi) hoặc `custom_spec`.',
                'pending_action' => null,
                'attachment' => null,
            ];
        }

        try {
            $driver = '';
            $caption = trim((string) ($input['caption'] ?? ''));

            if ($reportType !== '') {
                $params = [];
                if (is_string($input['period'] ?? null) && trim($input['period']) !== '') {
                    $params['period'] = trim($input['period']);
                }

                $projectCode = is_string($input['project_code'] ?? null) ? trim($input['project_code']) : '';
                if ($projectCode !== '') {
                    if (! in_array($reportType, ['taichinh', 'duan'], true)) {
                        return [
                            'is_error' => true,
                            'content' => "Preset report_type=\"{$reportType}\" chỉ hỗ trợ phạm vi toàn công ty, không hỗ trợ lọc theo project_code=\"{$projectCode}\". Hãy dùng report_type=\"taichinh\" hoặc report_type=\"duan\" kèm project_code=\"{$projectCode}\", hoặc tra cứu dữ liệu dự án rồi dựng custom_spec.",
                            'pending_action' => null,
                            'attachment' => null,
                        ];
                    }
                    $params['project_code'] = $projectCode;
                }

                if (array_key_exists('include_payables', $input)) {
                    $params['include_payables'] = filter_var($input['include_payables'], FILTER_VALIDATE_BOOLEAN);
                }

                $preset = $this->biReportDispatcher()->renderPresetDashboard($reportType, $user, $params);
                if (! empty($preset['error'])) {
                    return [
                        'is_error' => true,
                        'content' => 'Không thể tạo Power BI Dashboard ('.$reportType.'): '.(string) $preset['error'],
                        'pending_action' => null,
                        'attachment' => null,
                    ];
                }

                $render = is_array($preset['render'] ?? null) ? $preset['render'] : [];
                $rawAttachment = is_array($preset['attachment'] ?? null) ? $preset['attachment'] : [];

                if (($render['success'] ?? true) === false) {
                    return [
                        'is_error' => true,
                        'content' => 'Không thể tạo Power BI Dashboard ('.$reportType.'): '.(string) ($render['error'] ?? 'Lỗi không xác định'),
                        'pending_action' => null,
                        'attachment' => null,
                    ];
                }

                $driver = (string) ($render['driver'] ?? $rawAttachment['driver'] ?? '');
                $presetCaption = trim((string) ($preset['caption'] ?? $rawAttachment['caption'] ?? $render['caption'] ?? ''));
                $specTitle = is_array($preset['spec'] ?? null) ? trim((string) ($preset['spec']['title'] ?? '')) : '';

                if ($projectCode === '') {
                    // Company-wide preset: prevent LLM-supplied project-code captions from misleading the user.
                    if ($presetCaption !== '') {
                        $caption = $presetCaption;
                    } elseif ($specTitle !== '' && ($caption === '' || preg_match('/\bDA-[A-Z0-9-]+\b/i', $caption) === 1)) {
                        $caption = $specTitle;
                    }
                } elseif ($caption === '') {
                    $caption = $presetCaption !== '' ? $presetCaption : $specTitle;
                }

                $spec = is_array($preset['spec'] ?? null) ? $preset['spec'] : [];
                $commentary = trim((string) ($preset['commentary'] ?? ''));
                if ($commentary === '' && $spec !== []) {
                    $commentary = $this->biCommentaryService()->buildForSpec($reportType, $spec);
                }
                $reportSummary = $this->buildCompactReportSummary($spec);

                $attachment = [
                    'type' => 'photo',
                    'uuid' => (string) ($rawAttachment['uuid'] ?? $render['uuid'] ?? ''),
                    'url' => (string) ($rawAttachment['url'] ?? $render['url'] ?? ''),
                    'path' => (string) ($rawAttachment['path'] ?? $render['path'] ?? ''),
                    'caption' => $caption !== '' ? $caption : null,
                    'commentary' => $commentary !== '' ? $commentary : null,
                ];
            } else {
                if (! isset($customSpec['theme']) || trim((string) $customSpec['theme']) === '') {
                    $customSpec['theme'] = (string) config('zalo_bot.bi_renderer.theme', 'executive_light');
                }
                $render = $this->biRenderer()->renderDashboard($customSpec);
                if (! ($render['success'] ?? false)) {
                    return [
                        'is_error' => true,
                        'content' => 'Không thể render Power BI Dashboard tùy chỉnh: '.(string) ($render['error'] ?? 'Lỗi không xác định'),
                        'pending_action' => null,
                        'attachment' => null,
                    ];
                }

                $driver = (string) ($render['driver'] ?? '');
                if ($caption === '') {
                    $caption = trim((string) ($render['caption'] ?? $customSpec['title'] ?? 'Báo cáo Power BI'));
                }

                $commentary = $this->biCommentaryService()->buildGenericFromSpec($customSpec);
                $reportSummary = $this->buildCompactReportSummary($customSpec);

                $attachment = [
                    'type' => 'photo',
                    'uuid' => (string) ($render['uuid'] ?? ''),
                    'url' => (string) ($render['url'] ?? ''),
                    'path' => (string) ($render['path'] ?? ''),
                    'caption' => $caption !== '' ? $caption : null,
                    'commentary' => $commentary !== '' ? $commentary : null,
                ];
            }

            if ($attachment['url'] === '' && $attachment['path'] === '') {
                return [
                    'is_error' => true,
                    'content' => 'Power BI Dashboard không tạo được đường dẫn ảnh hợp lệ.',
                    'pending_action' => null,
                    'attachment' => null,
                ];
            }

            $publicAttachment = [
                'type' => $attachment['type'],
                'uuid' => $attachment['uuid'],
                'url' => $attachment['url'],
                'caption' => $attachment['caption'],
            ];

            $payload = [
                'ok' => true,
                'mode' => $reportType !== '' ? 'preset:'.$reportType : 'custom_spec',
                'driver' => $driver,
                '_zalo_attachment' => $publicAttachment,
                'caption' => $caption,
                'report_summary' => $reportSummary,
                'note' => 'Ảnh Power BI Dashboard đã được tạo và sẽ tự động gửi kèm chú thích ảnh qua Zalo. Dựa trên `report_summary` và dữ liệu ERP, hãy viết phần PHÂN TÍCH & NHẬN XÉT ĐIỀU HÀNH súc tích ngay bên dưới (văn bản thuần, KHÔNG dùng bảng Markdown, <= 1.200 ký tự) gồm 4 phần: 📌 Điểm nhấn chính, 📊 Phân tích trọng tâm, ⚠️ Cảnh báo rủi ro, 🎯 Đề xuất hành động. TUYỆT ĐỐI KHÔNG lặp lại dòng tiêu đề/chú thích ảnh.',
            ];

            $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

            return [
                'is_error' => false,
                'content' => is_string($encoded) ? $encoded : '{"ok":true}',
                'pending_action' => null,
                'attachment' => $attachment,
                '_zalo_attachment' => $attachment,
            ];
        } catch (InvalidArgumentException|Throwable $e) {
            return [
                'is_error' => true,
                'content' => 'Không thể tạo Power BI Dashboard: '.$e->getMessage(),
                'pending_action' => null,
                'attachment' => null,
            ];
        }
    }

    private function chartGenerator(): ZaloChartGeneratorService
    {
        return $this->chartGenerator ?? app(ZaloChartGeneratorService::class);
    }

    private function biRenderer(): ZaloBiRendererService
    {
        return $this->biRenderer ?? app(ZaloBiRendererService::class);
    }

    private function biReportDispatcher(): ZaloBiReportDispatcher
    {
        return $this->biReportDispatcher ?? app(ZaloBiReportDispatcher::class);
    }

    private function biCommentaryService(): ZaloBiCommentaryService
    {
        return $this->biCommentaryService ?? app(ZaloBiCommentaryService::class);
    }

    /**
     * Extract compact verified metrics from a BI spec so Claude has live numbers for analytical commentary.
     *
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private function buildCompactReportSummary(array $spec): array
    {
        $summary = [
            'title' => (string) ($spec['title'] ?? ''),
            'period_label' => (string) ($spec['period_label'] ?? ''),
        ];

        if (is_array($spec['callout'] ?? null) && trim((string) ($spec['callout']['text'] ?? '')) !== '') {
            $summary['callout'] = [
                'tone' => (string) ($spec['callout']['tone'] ?? 'info'),
                'text' => (string) $spec['callout']['text'],
            ];
        }

        if (is_array($spec['kpis'] ?? null) && $spec['kpis'] !== []) {
            $summary['kpis'] = array_values(array_map(
                static function (mixed $kpi): array {
                    if (! is_array($kpi)) {
                        return [];
                    }

                    return array_filter([
                        'label' => (string) ($kpi['label'] ?? ''),
                        'value' => (string) ($kpi['value'] ?? ''),
                        'unit' => isset($kpi['unit']) ? (string) $kpi['unit'] : null,
                        'delta' => isset($kpi['delta']) ? (string) $kpi['delta'] : null,
                        'status_label' => isset($kpi['status_label']) ? (string) $kpi['status_label'] : null,
                    ], static fn (mixed $v): bool => $v !== null && $v !== '');
                },
                array_slice($spec['kpis'], 0, 8)
            ));
        }

        if (is_array($spec['table'] ?? null)) {
            $table = $spec['table'];
            $summary['table'] = [
                'headers' => is_array($table['headers'] ?? null) ? $table['headers'] : [],
                'rows' => is_array($table['rows'] ?? null) ? array_slice($table['rows'], 0, 8) : [],
                'summary_row' => is_array($table['summary_row'] ?? null) ? $table['summary_row'] : null,
            ];
        }

        return $summary;
    }

    /**
     * Normalize flat `zalo_render_chart` series/values into ECharts `series[].data` format.
     *
     * @param  array<string, mixed>  $spec
     * @return array<int, array<string, mixed>>
     */
    private function normalizeSeriesForBiDashboard(array $spec): array
    {
        $rawSeries = is_array($spec['series'] ?? null) ? $spec['series'] : [];
        if ($rawSeries !== []) {
            $normalized = [];
            foreach ($rawSeries as $idx => $s) {
                if (! is_array($s)) {
                    continue;
                }
                $vals = is_array($s['data'] ?? null)
                    ? $s['data']
                    : (is_array($s['values'] ?? null) ? $s['values'] : []);
                $normalized[] = [
                    'name' => (string) ($s['name'] ?? ('Chuỗi '.($idx + 1))),
                    'data' => array_values(array_map(static fn (mixed $v): float => is_numeric($v) ? (float) $v : 0.0, $vals)),
                ];
            }

            return $normalized;
        }

        $values = is_array($spec['values'] ?? null) ? $spec['values'] : [];

        return [
            [
                'name' => (string) ($spec['title'] ?? 'Giá trị'),
                'data' => array_values(array_map(static fn (mixed $v): float => is_numeric($v) ? (float) $v : 0.0, $values)),
            ],
        ];
    }

    /**
     * Synthesize 2–3 clean executive KPI cards when upgrading a legacy `zalo_render_chart` spec to Power BI.
     *
     * @param  array<string, mixed>  $spec
     * @return array<int, array<string, mixed>>
     */
    private function deriveKpisFromSimpleChartSpec(array $spec): array
    {
        $labels = is_array($spec['labels'] ?? null) ? array_values($spec['labels']) : [];
        $series = $this->normalizeSeriesForBiDashboard($spec);
        $firstData = $series[0]['data'] ?? [];
        if ($firstData === []) {
            return [];
        }

        $unit = trim((string) ($spec['unit'] ?? ''));
        $isVnd = $unit === '' || preg_match('/vn[dđ]|đồng|^đ$/iu', $unit) === 1;
        $fmt = static function (float $val) use ($isVnd, $unit): string {
            if ($isVnd) {
                return number_format(round($val), 0, ',', '.').' đ';
            }

            $decimals = abs($val - round($val)) < 0.01 ? 0 : 1;

            return number_format($val, $decimals, ',', '.').($unit !== '' ? ' '.$unit : '');
        };

        $maxVal = max($firstData);
        $maxIdx = array_search($maxVal, $firstData, true);
        $maxLabel = is_int($maxIdx) && isset($labels[$maxIdx]) ? (string) $labels[$maxIdx] : 'Cao nhất';
        $sumVal = array_sum($firstData);

        return [
            [
                'label' => 'Tổng cộng',
                'value' => $fmt($sumVal),
                'unit' => count($firstData).' hạng mục',
            ],
            [
                'label' => 'Cao nhất',
                'value' => $fmt($maxVal),
                'unit' => $maxLabel,
                'highlight' => true,
            ],
        ];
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
     * @return array<int, string>
     */
    private function zaloAbilities(): array
    {
        $abilities = ['mcp:read'];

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
