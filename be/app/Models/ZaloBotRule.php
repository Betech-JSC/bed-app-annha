<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ZaloBotRule extends Model
{
    protected $fillable = [
        'type',
        'title',
        'content',
        'source_url',
        'is_active',
        'priority',
        'scope',
        'triggers',
        'tags',
        'max_chars',
        'created_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'priority' => 'integer',
        'triggers' => 'array',
        'tags' => 'array',
        'max_chars' => 'integer',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
