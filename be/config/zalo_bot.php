<?php

return [

    /*
    |--------------------------------------------------------------------------
    | BED CRM Zalo Bot Manager + Claude (bot.zaloplatforms.com)
    |--------------------------------------------------------------------------
    */

    'enabled' => (bool) env('ZALO_BOT_ENABLED', false),

    'api_base_url' => rtrim((string) env('ZALO_BOT_API_BASE_URL', 'https://bot-api.zaloplatforms.com'), '/'),

    'bot_token' => (string) env('ZALO_BOT_TOKEN', ''),

    'bot_name' => (string) env('ZALO_BOT_NAME', ''),

    'webhook_secret' => (string) env('ZALO_BOT_WEBHOOK_SECRET', ''),

    'allowed_chat_ids' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('ZALO_BOT_ALLOWED_CHAT_IDS', ''))),
        static fn ($v) => $v !== ''
    )),

    'admin_zalo_user_ids' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('ZALO_BOT_ADMIN_USER_IDS', ''))),
        static fn ($v) => $v !== ''
    )),

    'admin_erp_user_ids' => array_values(array_filter(
        array_map('intval', array_filter(
            array_map('trim', explode(',', (string) env('ZALO_BOT_ADMIN_ERP_USER_IDS', ''))),
            static fn ($v) => $v !== ''
        ))
    )),

    'allow_write' => (bool) env('ZALO_BOT_ALLOW_WRITE', false),

    'allow_approve' => (bool) env('ZALO_BOT_ALLOW_APPROVE', false),

    'require_admin_approval' => filter_var(env('ZALO_BOT_REQUIRE_ADMIN_APPROVAL', true), FILTER_VALIDATE_BOOLEAN),

    'link_approval_ttl_minutes' => max(5, (int) env('ZALO_BOT_LINK_APPROVAL_TTL_MINUTES', 30)),

    'link_preapprove_ttl_hours' => max(1, (int) env('ZALO_BOT_LINK_PREAPPROVE_TTL_HOURS', 24)),

    /*
    |--------------------------------------------------------------------------
    | Anthropic Claude Settings
    |--------------------------------------------------------------------------
    */

    'anthropic_api_key' => (string) env('ANTHROPIC_API_KEY', ''),

    'anthropic_model' => (string) env('ANTHROPIC_MODEL', 'claude-sonnet-4-5'),

    'anthropic_fallback_model' => (string) env('ANTHROPIC_FALLBACK_MODEL', ''),

    'anthropic_fallback_on_empty' => (bool) env('ANTHROPIC_FALLBACK_ON_EMPTY', true),

    'anthropic_version' => (string) env('ANTHROPIC_VERSION', '2023-06-01'),

    'anthropic_max_tokens' => (int) env('ANTHROPIC_MAX_TOKENS', 2048),

    'anthropic_timeout' => (int) env('ANTHROPIC_TIMEOUT', 75),

    /*
    |--------------------------------------------------------------------------
    | Orchestrator & Queue Settings
    |--------------------------------------------------------------------------
    */

    'max_tool_rounds' => (int) env('ZALO_BOT_MAX_TOOL_ROUNDS', 6),

    'turn_time_budget_seconds' => (int) env('ZALO_BOT_TURN_TIME_BUDGET_SECONDS', 150),

    'max_tool_result_chars' => max(2000, (int) env('ZALO_BOT_MAX_TOOL_RESULT_CHARS', 24000)),

    'history_limit' => (int) env('ZALO_BOT_HISTORY_LIMIT', 16),

    'pending_action_ttl_minutes' => (int) env('ZALO_BOT_PENDING_ACTION_TTL_MINUTES', 10),

    'queue' => (string) env('ZALO_BOT_QUEUE_NAME', 'default'),

    /*
    |--------------------------------------------------------------------------
    | Charts & Memory Settings (Phase 2)
    |--------------------------------------------------------------------------
    */

    'charts_enabled' => filter_var(env('ZALO_BOT_CHARTS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    'bi_enabled' => filter_var(env('ZALO_BOT_BI_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    'chart_driver' => (string) env('ZALO_BOT_CHART_DRIVER', 'gd'),

    'bi_renderer' => [
        'driver' => (string) env('ZALO_BOT_BI_RENDERER_DRIVER', 'playwright'),
        'theme' => (string) env('ZALO_BOT_BI_THEME', 'executive_light'),
        'node_binary' => (string) env('ZALO_BOT_NODE_BINARY', 'node'),
        'script_path' => (string) env('ZALO_BOT_BI_RENDERER_SCRIPT', base_path('zalo-bi-renderer/render.mjs')),
        'playwright_browsers_path' => (string) env('PLAYWRIGHT_BROWSERS_PATH', ''),
        'timeout_seconds' => (int) env('ZALO_BOT_BI_RENDERER_TIMEOUT', 25),
        'default_layout' => (string) env('ZALO_BOT_BI_DEFAULT_LAYOUT', 'mobile_portrait'),
    ],

    'photo_upload_mode' => (string) env('ZALO_BOT_PHOTO_UPLOAD_MODE', 'url'),

    'summary_model' => (string) env('ZALO_BOT_SUMMARY_MODEL', ''),

    'summary_batch_size' => (int) env('ZALO_BOT_SUMMARY_BATCH_SIZE', 10),

    /*
    |--------------------------------------------------------------------------
    | Intent Routing, Skills & Model Selection Settings (Phase 3)
    |--------------------------------------------------------------------------
    */

    'intent_routing_enabled' => filter_var(env('ZALO_BOT_INTENT_ROUTING', true), FILTER_VALIDATE_BOOLEAN),

    'fast_ack_enabled' => filter_var(env('ZALO_BOT_FAST_ACK', true), FILTER_VALIDATE_BOOLEAN),

    'max_skill_prompt_chars' => (int) env('ZALO_BOT_MAX_SKILL_PROMPT_CHARS', 12000),

    'models' => [
        'fast' => (string) env('ANTHROPIC_MODEL_FAST', 'claude-haiku-4-5'),
        'reasoning' => (string) env('ANTHROPIC_MODEL_REASONING', (string) env('ANTHROPIC_MODEL', 'claude-sonnet-4-5')),
        'premium' => (string) env('ANTHROPIC_MODEL_PREMIUM', 'claude-opus-4-1'),
    ],

    'model_selection_enabled' => filter_var(env('ZALO_BOT_MODEL_SELECTION_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    'available_models' => [
        'auto' => [
            'id' => null,
            'label' => 'Tự động (Auto)',
            'description' => 'Tự động chọn model nhanh cho tra cứu và model mạnh cho phân tích/báo cáo',
        ],
        'haiku' => [
            'id' => (string) env('ANTHROPIC_MODEL_FAST', 'claude-haiku-4-5'),
            'label' => 'Claude Haiku 4.5 (Nhanh)',
            'description' => 'Phản hồi nhanh nhất, tiết kiệm, phù hợp tra cứu số liệu ngắn',
        ],
        'sonnet' => [
            'id' => (string) env('ANTHROPIC_MODEL_REASONING', (string) env('ANTHROPIC_MODEL', 'claude-sonnet-4-5')),
            'label' => 'Claude Sonnet 4.5 (Cân bằng)',
            'description' => 'Phân tích báo cáo, tổng hợp doanh thu & biểu đồ chuẩn xác',
        ],
        'opus' => [
            'id' => (string) env('ANTHROPIC_MODEL_PREMIUM', 'claude-opus-4-1'),
            'label' => 'Claude Opus 4.1 (Chuyên sâu)',
            'description' => 'Suy luận phức tạp, đối chiếu sâu nhiều dự án',
        ],
    ],

];
