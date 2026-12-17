<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ZaloChatSummary extends Model
{
    protected $fillable = [
        'chat_id',
        'summary',
        'summarized_up_to_message_id',
        'message_count',
    ];

    protected $casts = [
        'summarized_up_to_message_id' => 'integer',
        'message_count' => 'integer',
    ];
}
