<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE costs MODIFY COLUMN status ENUM('draft', 'pending', 'pending_management_approval', 'pending_accountant_approval', 'pending_management_revert', 'approved', 'rejected', 'cancelled') NOT NULL DEFAULT 'draft'");
            DB::statement("ALTER TABLE subcontractor_payments MODIFY COLUMN status ENUM('draft', 'pending_management_approval', 'pending_accountant_confirmation', 'pending_management_revert', 'approved', 'paid', 'rejected', 'cancelled') DEFAULT 'draft'");
            DB::statement("ALTER TABLE material_bills MODIFY COLUMN status ENUM('draft', 'pending_management', 'pending_accountant', 'pending_management_revert', 'approved', 'rejected', 'cancelled') NOT NULL DEFAULT 'draft'");
            DB::statement("ALTER TABLE equipment_purchases MODIFY COLUMN status ENUM('draft', 'pending_management', 'pending_accountant', 'pending_management_revert', 'completed', 'rejected') NOT NULL DEFAULT 'draft'");
            DB::statement("ALTER TABLE project_payments MODIFY COLUMN status ENUM('draft', 'pending', 'customer_pending_approval', 'customer_approved', 'customer_paid', 'pending_management_revert', 'confirmed', 'paid', 'overdue', 'rejected', 'customer_rejected') DEFAULT 'draft'");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE costs MODIFY COLUMN status ENUM('draft', 'pending', 'pending_management_approval', 'pending_accountant_approval', 'approved', 'rejected', 'cancelled') NOT NULL DEFAULT 'draft'");
            DB::statement("ALTER TABLE subcontractor_payments MODIFY COLUMN status ENUM('draft', 'pending_management_approval', 'pending_accountant_confirmation', 'approved', 'paid', 'rejected', 'cancelled') DEFAULT 'draft'");
            DB::statement("ALTER TABLE material_bills MODIFY COLUMN status ENUM('draft', 'pending_management', 'pending_accountant', 'approved', 'rejected', 'cancelled') NOT NULL DEFAULT 'draft'");
            DB::statement("ALTER TABLE equipment_purchases MODIFY COLUMN status ENUM('draft', 'pending_management', 'pending_accountant', 'completed', 'rejected') NOT NULL DEFAULT 'draft'");
            DB::statement("ALTER TABLE project_payments MODIFY COLUMN status ENUM('draft', 'pending', 'customer_pending_approval', 'customer_approved', 'customer_paid', 'confirmed', 'paid', 'overdue', 'rejected', 'customer_rejected') DEFAULT 'draft'");
        }
    }
};
