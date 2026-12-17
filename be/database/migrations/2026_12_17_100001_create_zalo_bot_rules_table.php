<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('zalo_bot_rules')) {
            Schema::create('zalo_bot_rules', function (Blueprint $table) {
                $table->id();
                $table->string('type', 16)->default('rule');
                $table->string('title', 160);
                $table->longText('content');
                $table->string('source_url', 500)->nullable();
                $table->boolean('is_active')->default(true);
                $table->integer('priority')->default(100);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['is_active', 'type', 'priority']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('zalo_bot_rules');
    }
};
