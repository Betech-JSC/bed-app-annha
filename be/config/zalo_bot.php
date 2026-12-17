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

    /*
    |--------------------------------------------------------------------------
    | Anthropic Claude Settings
    |--------------------------------------------------------------------------
    */

    'anthropic_api_key' => (string) env('ANTHROPIC_API_KEY', ''),

    'anthropic_model' => (string) env('ANTHROPIC_MODEL', 'claude-sonnet-4-5'),

    'anthropic_version' => (string) env('ANTHROPIC_VERSION', '2023-06-01'),

    'anthropic_max_tokens' => (int) env('ANTHROPIC_MAX_TOKENS', 2048),

    /*
    |--------------------------------------------------------------------------
    | Orchestrator & Queue Settings
    |--------------------------------------------------------------------------
    */

    'max_tool_rounds' => (int) env('ZALO_BOT_MAX_TOOL_ROUNDS', 6),

    'history_limit' => (int) env('ZALO_BOT_HISTORY_LIMIT', 16),

    'pending_action_ttl_minutes' => (int) env('ZALO_BOT_PENDING_ACTION_TTL_MINUTES', 10),

    'queue' => (string) env('ZALO_BOT_QUEUE_NAME', 'default'),

];
