<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Update costs table status enum to support 'pending' without dropping 'pending_management_revert'
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE costs MODIFY COLUMN status ENUM('draft', 'pending', 'pending_management_approval', 'pending_accountant_approval', 'pending_management_revert', 'approved', 'rejected', 'cancelled') NOT NULL DEFAULT 'draft'");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement("ALTER TABLE costs MODIFY COLUMN status ENUM('draft', 'pending_management_approval', 'pending_accountant_approval', 'approved', 'rejected', 'cancelled') NOT NULL DEFAULT 'draft'");
    }
};
