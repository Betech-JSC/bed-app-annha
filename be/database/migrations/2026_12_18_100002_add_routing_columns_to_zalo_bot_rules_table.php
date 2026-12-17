<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('zalo_bot_rules')) {
            return;
        }

        Schema::table('zalo_bot_rules', function (Blueprint $table): void {
            if (! Schema::hasColumn('zalo_bot_rules', 'scope')) {
                $table->string('scope', 20)->default('always')->after('priority');
            }

            if (! Schema::hasColumn('zalo_bot_rules', 'triggers')) {
                $table->json('triggers')->nullable()->after('scope');
            }

            if (! Schema::hasColumn('zalo_bot_rules', 'tags')) {
                $table->json('tags')->nullable()->after('triggers');
            }

            if (! Schema::hasColumn('zalo_bot_rules', 'max_chars')) {
                $table->unsignedInteger('max_chars')->nullable()->after('tags');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('zalo_bot_rules')) {
            return;
        }

        $columnsToDrop = array_values(array_filter(
            ['scope', 'triggers', 'tags', 'max_chars'],
            static fn (string $column): bool => Schema::hasColumn('zalo_bot_rules', $column)
        ));

        if ($columnsToDrop === []) {
            return;
        }

        Schema::table('zalo_bot_rules', function (Blueprint $table) use ($columnsToDrop): void {
            $table->dropColumn($columnsToDrop);
        });
    }
};
