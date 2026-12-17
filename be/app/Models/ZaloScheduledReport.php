<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ZaloScheduledReport extends Model
{
    public const REPORT_TYPE_DAILY_BRIEFING = 'daily_briefing';

    public const REPORT_TYPE_APPROVAL_DIGEST = 'approval_digest';

    public const REPORT_TYPE_BUDGET_ALERT = 'budget_alert';

    public const REPORT_TYPE_CUSTOM_PROMPT = 'custom_prompt';

    protected $table = 'zalo_scheduled_reports';

    protected $fillable = [
        'user_id',
        'zalo_chat_id',
        'name',
        'report_type',
        'custom_prompt',
        'cron_expression',
        'timezone',
        'is_active',
        'last_run_at',
        'last_status',
        'last_error',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'is_active' => 'boolean',
        'last_run_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
