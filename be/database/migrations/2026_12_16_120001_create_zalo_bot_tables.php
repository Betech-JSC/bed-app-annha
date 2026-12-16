<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zalo_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('zalo_user_id', 80)->nullable()->unique();
            $table->string('zalo_display_name', 150)->nullable();
            $table->string('link_code', 32)->nullable()->unique();
            $table->timestamp('link_code_expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('linked_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });

        Schema::create('zalo_messages', function (Blueprint $table) {
            $table->id();
            $table->string('chat_id', 80);
            $table->string('chat_type', 20)->default('PRIVATE');
            $table->string('zalo_message_id', 100)->nullable()->unique();
            $table->string('zalo_user_id', 80)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('role', 20);
            $table->string('sender_name', 150)->nullable();
            $table->longText('content');
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['chat_id', 'id']);
        });

        Schema::create('zalo_pending_actions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('confirm_code', 12);
            $table->string('chat_id', 80);
            $table->string('zalo_user_id', 80);
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('tool_name', 120);
            $table->json('arguments');
            $table->longText('preview_text')->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamp('expires_at');
            $table->timestamp('resolved_at')->nullable();
            $table->longText('result_summary')->nullable();
            $table->timestamps();

            $table->index(['chat_id', 'confirm_code', 'status']);
            $table->index(['zalo_user_id', 'status']);
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zalo_pending_actions');
        Schema::dropIfExists('zalo_messages');
        Schema::dropIfExists('zalo_links');
    }
};
