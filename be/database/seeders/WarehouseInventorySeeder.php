<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use App\Models\Material;
use App\Models\MaterialInventory;
use App\Models\MaterialBill;
use App\Models\MaterialBillItem;
use App\Models\MaterialTransaction;
use App\Models\Supplier;
use App\Models\Project;
use App\Models\User;

class WarehouseInventorySeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::first() ?? User::create([
            'name' => 'Super Admin',
            'email' => 'admin@betech.vn',
            'password' => bcrypt('password'),
        ]);

        $project1 = Project::find(1) ?? Project::first();
        $project2 = Project::find(2) ?? Project::first();
        $project3 = Project::find(3) ?? Project::first();

        $supplier1 = Supplier::where('code', 'NCC-001')->first() ?? Supplier::find(1);
        $supplier2 = Supplier::where('code', 'NCC-002')->first() ?? Supplier::find(2);
        $supplier3 = Supplier::where('code', 'NCC-003')->first() ?? Supplier::find(3);

        // 1. Cấu hình danh sách 15 loại vật tư phổ biến để nạp tồn kho
        $materialStocks = [
            'VT-0002' => ['stock' => 250, 'min' => 50],   // Sắt phi 18 (Cây)
            'VT-0003' => ['stock' => 300, 'min' => 50],   // Sắt phi 16 (Cây)
            'VT-0004' => ['stock' => 450, 'min' => 60],   // Sắt phi 12 (Cây)
            'VT-0005' => ['stock' => 1800, 'min' => 300], // Sắt phi 8 (Kg)
            'VT-0006' => ['stock' => 1500, 'min' => 200], // Sắt phi 6 (Kg)
            'VT-0007' => ['stock' => 400, 'min' => 50],   // Kẽm buộc (Kg)
            'VT-0008' => ['stock' => 12000, 'min' => 2000], // Gạch ống (Viên)
        ];

        // Lấy thêm 8 vật tư khác trong danh mục để đủ 15 loại
        $otherMaterials = Material::whereNotIn('code', array_keys($materialStocks))->take(8)->get();
        foreach ($otherMaterials as $om) {
            $materialStocks[$om->code] = ['stock' => rand(50, 300), 'min' => 20];
        }

        // Cập nhật tồn kho vào MaterialInventory (project_id = null)
        foreach ($materialStocks as $code => $cfg) {
            $mat = Material::where('code', $code)->first();
            if ($mat) {
                MaterialInventory::updateOrCreate(
                    ['project_id' => null, 'material_id' => $mat->id],
                    [
                        'current_stock' => $cfg['stock'],
                        'min_stock_level' => $cfg['min'],
                        'last_updated_at' => now(),
                    ]
                );
            }
        }

        // 2. Tạo 4 phiếu mua nhập kho tổng (PVT-KHO-001 -> PVT-KHO-004)
        $m18 = Material::where('code', 'VT-0002')->first();
        $m16 = Material::where('code', 'VT-0003')->first();
        $m12 = Material::where('code', 'VT-0004')->first();
        $m8  = Material::where('code', 'VT-0005')->first();
        $m6  = Material::where('code', 'VT-0006')->first();
        $mKem = Material::where('code', 'VT-0007')->first();
        $mGach = Material::where('code', 'VT-0008')->first();

        // Phiếu 1: PVT-KHO-001 (Đã duyệt nhập kho)
        $bill1 = MaterialBill::updateOrCreate(
            ['bill_number' => 'PVT-KHO-001', 'project_id' => null],
            [
                'uuid' => (string) Str::uuid(),
                'supplier_id' => $supplier1?->id,
                'bill_date' => now()->subDays(12)->format('Y-m-d'),
                'total_amount' => 178950000,
                'status' => 'approved',
                'created_by' => $admin->id,
                'management_approved_by' => $admin->id,
                'management_approved_at' => now()->subDays(11),
                'accountant_approved_by' => $admin->id,
                'accountant_approved_at' => now()->subDays(10),
                'notes' => 'Nhập lô thép chính về kho tổng công ty dự trữ quý 3',
            ]
        );

        MaterialBillItem::where('material_bill_id', $bill1->id)->delete();
        if ($m18) MaterialBillItem::create(['material_bill_id' => $bill1->id, 'material_id' => $m18->id, 'quantity' => 200, 'unit_price' => 390000, 'total_price' => 78000000]);
        if ($m16) MaterialBillItem::create(['material_bill_id' => $bill1->id, 'material_id' => $m16->id, 'quantity' => 200, 'unit_price' => 309000, 'total_price' => 61800000]);
        if ($m8)  MaterialBillItem::create(['material_bill_id' => $bill1->id, 'material_id' => $m8->id, 'quantity' => 1500, 'unit_price' => 17400, 'total_price' => 26100000]);
        if ($mKem) MaterialBillItem::create(['material_bill_id' => $bill1->id, 'material_id' => $mKem->id, 'quantity' => 522, 'unit_price' => 25000, 'total_price' => 13050000]);

        // Phiếu 2: PVT-KHO-002 (Đã duyệt nhập kho)
        $bill2 = MaterialBill::updateOrCreate(
            ['bill_number' => 'PVT-KHO-002', 'project_id' => null],
            [
                'uuid' => (string) Str::uuid(),
                'supplier_id' => $supplier3?->id,
                'bill_date' => now()->subDays(8)->format('Y-m-d'),
                'total_amount' => 52400000,
                'status' => 'approved',
                'created_by' => $admin->id,
                'management_approved_by' => $admin->id,
                'management_approved_at' => now()->subDays(7),
                'accountant_approved_by' => $admin->id,
                'accountant_approved_at' => now()->subDays(6),
                'notes' => 'Nhập gạch tuynel và kẽm buộc bổ sung kho tổng',
            ]
        );
        MaterialBillItem::where('material_bill_id', $bill2->id)->delete();
        if ($mGach) MaterialBillItem::create(['material_bill_id' => $bill2->id, 'material_id' => $mGach->id, 'quantity' => 20000, 'unit_price' => 2200, 'total_price' => 44000000]);
        if ($mKem)  MaterialBillItem::create(['material_bill_id' => $bill2->id, 'material_id' => $mKem->id, 'quantity' => 336, 'unit_price' => 25000, 'total_price' => 8400000]);

        // Phiếu 3: PVT-KHO-003 (Chờ kế toán duyệt)
        $bill3 = MaterialBill::updateOrCreate(
            ['bill_number' => 'PVT-KHO-003', 'project_id' => null],
            [
                'uuid' => (string) Str::uuid(),
                'supplier_id' => $supplier2?->id,
                'bill_date' => now()->subDays(3)->format('Y-m-d'),
                'total_amount' => 65200000,
                'status' => 'pending_accountant',
                'created_by' => $admin->id,
                'management_approved_by' => $admin->id,
                'management_approved_at' => now()->subDays(2),
                'notes' => 'Nhập sắt phi 12 và thép cuộn phi 6 kho tổng',
            ]
        );
        MaterialBillItem::where('material_bill_id', $bill3->id)->delete();
        if ($m12) MaterialBillItem::create(['material_bill_id' => $bill3->id, 'material_id' => $m12->id, 'quantity' => 250, 'unit_price' => 175000, 'total_price' => 43750000]);
        if ($m6)  MaterialBillItem::create(['material_bill_id' => $bill3->id, 'material_id' => $m6->id, 'quantity' => 1232, 'unit_price' => 17400, 'total_price' => 21450000]);

        // Phiếu 4: PVT-KHO-004 (Nháp)
        MaterialBill::updateOrCreate(
            ['bill_number' => 'PVT-KHO-004', 'project_id' => null],
            [
                'uuid' => (string) Str::uuid(),
                'supplier_id' => $supplier1?->id,
                'bill_date' => now()->format('Y-m-d'),
                'total_amount' => 35000000,
                'status' => 'draft',
                'created_by' => $admin->id,
                'notes' => 'Phiếu nháp dự kiến nhập thiết bị phụ kiện kho tổng',
            ]
        );

        // 3. Tạo lịch sử giao dịch (MaterialTransaction)
        MaterialTransaction::whereNull('project_id')->delete();

        // Giao dịch nhập kho (Đã hoàn thành)
        if ($m18) {
            MaterialTransaction::create([
                'uuid' => (string) Str::uuid(),
                'material_id' => $m18->id,
                'project_id' => null,
                'type' => 'import',
                'quantity' => 200,
                'unit_price' => 390000,
                'total_amount' => 78000000,
                'transaction_date' => now()->subDays(10)->format('Y-m-d'),
                'status' => 'approved',
                'notes' => 'Nhập kho tổng theo phiếu PVT-KHO-001',
                'created_by' => $admin->id,
                'approved_by' => $admin->id,
                'approved_at' => now()->subDays(10),
            ]);
        }

        if ($m16) {
            MaterialTransaction::create([
                'uuid' => (string) Str::uuid(),
                'material_id' => $m16->id,
                'project_id' => null,
                'type' => 'import',
                'quantity' => 200,
                'unit_price' => 309000,
                'total_amount' => 61800000,
                'transaction_date' => now()->subDays(10)->format('Y-m-d'),
                'status' => 'approved',
                'notes' => 'Nhập kho tổng theo phiếu PVT-KHO-001',
                'created_by' => $admin->id,
                'approved_by' => $admin->id,
                'approved_at' => now()->subDays(10),
            ]);
        }

        if ($mGach) {
            MaterialTransaction::create([
                'uuid' => (string) Str::uuid(),
                'material_id' => $mGach->id,
                'project_id' => null,
                'type' => 'import',
                'quantity' => 20000,
                'unit_price' => 2200,
                'total_amount' => 44000000,
                'transaction_date' => now()->subDays(6)->format('Y-m-d'),
                'status' => 'approved',
                'notes' => 'Nhập kho tổng theo phiếu PVT-KHO-002',
                'created_by' => $admin->id,
                'approved_by' => $admin->id,
                'approved_at' => now()->subDays(6),
            ]);
        }

        // Giao dịch xuất kho điều chuyển đã hoàn thành sang dự án
        if ($m18 && $project1) {
            MaterialTransaction::create([
                'uuid' => (string) Str::uuid(),
                'material_id' => $m18->id,
                'project_id' => null,
                'target_project_id' => $project1->id,
                'type' => 'export',
                'quantity' => 40,
                'unit_price' => 390000,
                'total_amount' => 15600000,
                'transaction_date' => now()->subDays(5)->format('Y-m-d'),
                'status' => 'approved',
                'notes' => 'Xuất điều chuyển sắt phi 18 sang công trình ' . $project1->name,
                'created_by' => $admin->id,
                'approved_by' => $admin->id,
                'approved_at' => now()->subDays(5),
            ]);
        }

        if ($mGach && $project2) {
            MaterialTransaction::create([
                'uuid' => (string) Str::uuid(),
                'material_id' => $mGach->id,
                'project_id' => null,
                'target_project_id' => $project2->id,
                'type' => 'export',
                'quantity' => 5000,
                'unit_price' => 2200,
                'total_amount' => 11000000,
                'transaction_date' => now()->subDays(3)->format('Y-m-d'),
                'status' => 'approved',
                'notes' => 'Xuất gạch ống sang công trình ' . $project2->name,
                'created_by' => $admin->id,
                'approved_by' => $admin->id,
                'approved_at' => now()->subDays(3),
            ]);
        }

        // 4. Hai yêu cầu xuất kho ĐANG CHỜ DUYỆT (pending)
        if ($m18 && $project3) {
            MaterialTransaction::create([
                'uuid' => (string) Str::uuid(),
                'material_id' => $m18->id,
                'project_id' => null,
                'target_project_id' => $project3->id,
                'type' => 'export',
                'quantity' => 50,
                'unit_price' => 390000,
                'total_amount' => 19500000,
                'transaction_date' => now()->subDay()->format('Y-m-d'),
                'status' => 'pending',
                'notes' => 'Yêu cầu xuất thép dầm móng công trình ' . $project3->name,
                'created_by' => $admin->id,
            ]);
        }

        if ($mGach && $project1) {
            MaterialTransaction::create([
                'uuid' => (string) Str::uuid(),
                'material_id' => $mGach->id,
                'project_id' => null,
                'target_project_id' => $project1->id,
                'type' => 'export',
                'quantity' => 3000,
                'unit_price' => 2200,
                'total_amount' => 6600000,
                'transaction_date' => now()->format('Y-m-d'),
                'status' => 'pending',
                'notes' => 'Yêu cầu cấp gạch xây tường bao công trình ' . $project1->name,
                'created_by' => $admin->id,
            ]);
        }

        echo "Seeded Warehouse Inventory successfully!\n";
    }
}
