<?php

use Illuminate\Support\Facades\Schedule;

// Reset demo environment daily at midnight
Schedule::command('migrate:fresh --seed --force')->dailyAt('00:00');

// Proactive Zalo Bot scheduled reports (every 5 minutes)
Schedule::command('zalo-bot:send-scheduled-reports')->everyFiveMinutes()->withoutOverlapping(10);
