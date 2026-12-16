<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Redirect Domains (laravel/mcp OAuth)
    |--------------------------------------------------------------------------
    */
    'redirect_domains' => [
        '*',
    ],

    /*
    |--------------------------------------------------------------------------
    | BED CRM MCP Feature Flags & Safety Controls
    |--------------------------------------------------------------------------
    */
    'enabled' => (bool) env('MCP_ENABLED', false),

    'allow_write' => (bool) env('MCP_ALLOW_WRITE', false),

    'allow_approve' => (bool) env('MCP_ALLOW_APPROVE', false),

    'rate_limit' => (int) env('MCP_RATE_LIMIT', 60),

    'actor_user_id' => env('MCP_ACTOR_USER_ID') !== null && env('MCP_ACTOR_USER_ID') !== ''
        ? (int) env('MCP_ACTOR_USER_ID')
        : null,

    'token_expiration_minutes' => (int) env('MCP_TOKEN_EXPIRATION_MINUTES', 10080),

    'valid_abilities' => [
        'mcp:read',
        'mcp:write',
        'mcp:approve',
    ],

    /*
    |--------------------------------------------------------------------------
    | Native MCP OAuth 2.1 + PKCE + Dynamic Client Registration (RFC 7591)
    |--------------------------------------------------------------------------
    */
    'oauth' => [
        'enabled' => (bool) env('MCP_OAUTH_ENABLED', true),
        'access_token_ttl_minutes' => (int) env('MCP_OAUTH_ACCESS_TOKEN_TTL_MINUTES', 10080),
        'refresh_token_ttl_days' => (int) env('MCP_OAUTH_REFRESH_TOKEN_TTL_DAYS', 180),
        'auth_code_ttl_minutes' => (int) env('MCP_OAUTH_AUTH_CODE_TTL_MINUTES', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Redaction & Allowlist Policies
    |--------------------------------------------------------------------------
    */
    'public_setting_allowlist' => [
        'app_name',
        'company_name',
        'company_address',
        'company_phone',
        'company_email',
        'company_tax_code',
        'company_logo',
        'currency',
        'timezone',
        'date_format',
        'default_locale',
        'working_hours_per_day',
        'working_days_per_month',
    ],

    'redacted_setting_patterns' => [
        '*key*',
        '*secret*',
        '*token*',
        '*password*',
        '*credential*',
        '*private*',
        '*webhook*',
        '*smtp*',
        '*auth*',
    ],

    'redacted_user_fields' => [
        'password',
        'remember_token',
        'fcm_token',
        'kyc_documents',
        'provider_id',
    ],

];
