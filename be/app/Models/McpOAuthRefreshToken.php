<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class McpOAuthRefreshToken extends Model
{
    protected $table = 'mcp_oauth_refresh_tokens';

    protected $fillable = [
        'token_hash',
        'client_id',
        'user_id',
        'personal_access_token_id',
        'scopes',
        'expires_at',
        'revoked_at',
    ];

    protected $casts = [
        'scopes' => 'array',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(McpOAuthClient::class, 'client_id', 'id');
    }
}
