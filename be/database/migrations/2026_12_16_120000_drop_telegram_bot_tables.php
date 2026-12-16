<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('telegram_pending_actions');
        Schema::dropIfExists('telegram_messages');
        Schema::dropIfExists('telegram_links');
    }

    public function down(): void
    {
        // No-op: Telegram Bot tables were permanently replaced by Zalo Bot tables.
    }
};
