<?php

namespace Database\Seeders;

use App\Models\Supplier;
use Illuminate\Database\Seeder;

class SupplierSeeder extends Seeder
{
    public function run(): void
    {
        $suppliers = [
            [
                'name' => 'Công ty Thép Pomina Miền Nam',
                'category' => 'Vật liệu xây dựng',
                'contact_person' => 'Nguyễn Văn Thép',
                'phone' => '0901234567',
                'email' => 'contact@pomina.vn',
                'address' => 'KCN Sóng Thần, Bình Dương',
                'tax_code' => '0301234567',
                'status' => 'active',
                'bank_name' => 'Vietcombank',
                'bank_account' => '0071001234567',
                'bank_account_holder' => 'CTY THEP POMINA MIEN NAM',
            ],
            [
                'name' => 'Công ty Xi măng Hà Tiên',
                'category' => 'Vật liệu xây dựng',
                'contact_person' => 'Trần Xi Măng',
                'phone' => '0912345678',
                'email' => 'sales@hatien.vn',
                'address' => 'Quận 2, TP. Hồ Chí Minh',
                'tax_code' => '0307654321',
                'status' => 'active',
                'bank_name' => 'Techcombank',
                'bank_account' => '1903007654321',
                'bank_account_holder' => 'CTY XI MANG HA TIEN',
            ],
            [
                'name' => 'Công ty VLXD Bê Tông Hòa Phát',
                'category' => 'Bê tông & Cát đá',
                'contact_person' => 'Lê Bê Tông',
                'phone' => '0923456789',
                'email' => 'betong@hoaphat.com.vn',
                'address' => 'Quận 9, TP. Thủ Đức',
                'tax_code' => '0309988776',
                'status' => 'active',
                'bank_name' => 'MB Bank',
                'bank_account' => '0888999888',
                'bank_account_holder' => 'CTY VLXD HOA PHAT',
            ],
            [
                'name' => 'Công ty Thiết bị An Phát',
                'category' => 'Thiết bị & Phụ liệu',
                'contact_person' => 'Phạm An Phát',
                'phone' => '0934567890',
                'email' => 'sales@anphat.vn',
                'address' => 'Quận Tân Bình, TP.HCM',
                'tax_code' => '0305544332',
                'status' => 'active',
                'bank_name' => 'ACB',
                'bank_account' => '24681012',
                'bank_account_holder' => 'CTY AN PHAT',
            ],
        ];

        foreach ($suppliers as $s) {
            Supplier::firstOrCreate(['name' => $s['name']], $s);
        }

        $this->command->info('✅ Đã tạo ' . count($suppliers) . ' nhà cung cấp.');
    }
}
