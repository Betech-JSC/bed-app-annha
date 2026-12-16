<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ZaloMessage extends Model
{
    protected $fillable = [
        'chat_id',
        'chat_type',
        'zalo_message_id',
        'zalo_user_id',
        'user_id',
        'role',
        'sender_name',
        'content',
        'meta',
    ];

    protected $casts = [
        'meta' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
