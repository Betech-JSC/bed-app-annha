<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TelegramPendingAction extends Model
{
    use HasUuids;

    protected $fillable = [
        'chat_id',
        'thread_id',
        'telegram_user_id',
        'user_id',
        'tool_name',
        'arguments',
        'preview_text',
        'status',
        'expires_at',
        'resolved_at',
        'result_summary',
    ];

    protected $casts = [
        'arguments' => 'array',
        'expires_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isPending(): bool
    {
        return $this->status === 'pending' && ! $this->isExpired();
    }
}
