<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('telegram_user_id', 64)->nullable()->unique();
            $table->string('telegram_username', 100)->nullable();
            $table->string('telegram_display_name', 150)->nullable();
            $table->string('link_code', 32)->nullable()->unique();
            $table->timestamp('link_code_expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('linked_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });

        Schema::create('telegram_messages', function (Blueprint $table) {
            $table->id();
            $table->string('chat_id', 64);
            $table->string('thread_id', 64)->nullable();
            $table->string('telegram_message_id', 64)->nullable();
            $table->string('telegram_user_id', 64)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('role', 20);
            $table->string('sender_name', 150)->nullable();
            $table->longText('content');
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['chat_id', 'thread_id', 'id']);
        });

        Schema::create('telegram_pending_actions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('chat_id', 64);
            $table->string('thread_id', 64)->nullable();
            $table->string('telegram_user_id', 64);
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('tool_name', 120);
            $table->json('arguments');
            $table->longText('preview_text')->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamp('expires_at');
            $table->timestamp('resolved_at')->nullable();
            $table->longText('result_summary')->nullable();
            $table->timestamps();

            $table->index(['status', 'expires_at']);
            $table->index(['telegram_user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_pending_actions');
        Schema::dropIfExists('telegram_messages');
        Schema::dropIfExists('telegram_links');
    }
};
