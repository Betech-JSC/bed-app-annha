<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TelegramLink extends Model
{
    protected $fillable = [
        'user_id',
        'telegram_user_id',
        'telegram_username',
        'telegram_display_name',
        'link_code',
        'link_code_expires_at',
        'is_active',
        'linked_at',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'link_code_expires_at' => 'datetime',
        'linked_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
