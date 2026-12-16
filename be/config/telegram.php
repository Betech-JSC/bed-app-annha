<?php

return [

    /*
    |--------------------------------------------------------------------------
    | BED CRM Native 2-Way Telegram Bot + Claude (Option A)
    |--------------------------------------------------------------------------
    */

    'enabled' => (bool) env('TELEGRAM_BOT_ENABLED', false),

    'bot_token' => (string) env('TELEGRAM_BOT_TOKEN', ''),

    'bot_username' => ltrim((string) env('TELEGRAM_BOT_USERNAME', ''), '@'),

    'webhook_secret' => (string) env('TELEGRAM_WEBHOOK_SECRET', ''),

    'allowed_chat_ids' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('TELEGRAM_ALLOWED_CHAT_IDS', ''))),
        static fn ($v) => $v !== ''
    )),

    'allow_write' => (bool) env('TELEGRAM_ALLOW_WRITE', false),

    'allow_approve' => (bool) env('TELEGRAM_ALLOW_APPROVE', false),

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

    'max_tool_rounds' => (int) env('TELEGRAM_MAX_TOOL_ROUNDS', 6),

    'history_limit' => (int) env('TELEGRAM_HISTORY_LIMIT', 16),

    'pending_action_ttl_minutes' => (int) env('TELEGRAM_PENDING_ACTION_TTL_MINUTES', 10),

    'queue' => (string) env('TELEGRAM_QUEUE_NAME', 'default'),

];
