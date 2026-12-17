<?php

use Illuminate\Support\Facades\Schedule;

// Proactive Zalo Bot scheduled reports (every 5 minutes)
Schedule::command('zalo-bot:send-scheduled-reports')->everyFiveMinutes()->withoutOverlapping(10);
