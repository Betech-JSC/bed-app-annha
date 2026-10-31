<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Xóa mềm các bản ghi chi phí ảo từng được đồng bộ nhầm từ bảng additional_costs.
     */
    public function up(): void
    {
        if (Schema::hasTable('costs') && Schema::hasColumn('costs', 'additional_cost_id')) {
            DB::table('costs')
                ->whereNotNull('additional_cost_id')
                ->whereNull('deleted_at')
                ->update(['deleted_at' => now()]);
        }
    }

    /**
     * Hoàn tác: khôi phục các bản ghi đã xóa mềm có liên kết additional_cost_id.
     */
    public function down(): void
    {
        if (Schema::hasTable('costs') && Schema::hasColumn('costs', 'additional_cost_id')) {
            DB::table('costs')
                ->whereNotNull('additional_cost_id')
                ->update(['deleted_at' => null]);
        }
    }
};
