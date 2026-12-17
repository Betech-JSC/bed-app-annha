<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('zalo_user_preferences')) {
            Schema::create('zalo_user_preferences', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
                $table->json('preferences');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('zalo_chat_summaries')) {
            Schema::create('zalo_chat_summaries', function (Blueprint $table) {
                $table->id();
                $table->string('chat_id', 80)->unique();
                $table->text('summary');
                $table->unsignedBigInteger('summarized_up_to_message_id')->nullable();
                $table->unsignedInteger('message_count')->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('zalo_chat_summaries');
        Schema::dropIfExists('zalo_user_preferences');
    }
};
