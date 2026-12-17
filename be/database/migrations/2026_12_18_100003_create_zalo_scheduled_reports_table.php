<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('zalo_scheduled_reports')) {
            Schema::create('zalo_scheduled_reports', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('zalo_chat_id');
                $table->string('name');
                $table->string('report_type');
                $table->text('custom_prompt')->nullable();
                $table->string('cron_expression');
                $table->string('timezone')->default('Asia/Ho_Chi_Minh');
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_run_at')->nullable();
                $table->string('last_status')->nullable();
                $table->text('last_error')->nullable();
                $table->timestamps();

                $table->index(['is_active', 'last_run_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('zalo_scheduled_reports');
    }
};
