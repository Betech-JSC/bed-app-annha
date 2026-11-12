<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Project;
use App\Models\Material;
use App\Models\Cost;
use App\Models\CostGroup;
use App\Models\User;
use App\Models\Subcontractor;
use App\Models\SubcontractorPayment;
use App\Models\ProjectPayment;
use App\Models\Equipment;
use App\Models\EquipmentRental;
use App\Models\EquipmentPurchase;
use App\Models\EquipmentPurchaseItem;
use App\Models\AssetUsage;
use App\Models\ProjectWarranty;
use App\Models\ProjectMaintenance;
use App\Models\Payroll;
use App\Services\MaterialBillService;

class ApprovedBillsSampleSeeder extends Seeder
{
    public function run(): void
    {
        $project = Project::find(9) ?? Project::first();
        $user = User::first();
        $groups = CostGroup::take(2)->get();
        $materials = Material::take(2)->get();
        if ($materials->count() >= 2 && $groups->count() >= 2) {
            $materials[0]->update(['cost_group_id' => $groups[0]->id]);
            $materials[1]->update(['cost_group_id' => $groups[1]->id]);
        }
        $m1 = $materials[0] ?? null;
        $m2 = $materials[1] ?? null;

        // 1. Phiếu vật tư (MaterialBill - approved)
        if ($m1 && $m2) {
            $service = app(MaterialBillService::class);
            $bill = $service->upsert([
                'project_id' => $project->id,
                'bill_date'  => now()->toDateString(),
                'notes'      => '[TEST HIỆU CHỈNH] Phiếu nhập vật tư đã duyệt',
                'items'      => [
                    ['material_id' => $m1->id, 'quantity' => 10, 'unit_price' => 250000],
                    ['material_id' => $m2->id, 'quantity' => 20, 'unit_price' => 150000],
                ]
            ], null, $user);

            $approveData = [
                'status' => 'approved',
                'management_approved_by' => $user->id,
                'management_approved_at' => now(),
                'accountant_approved_by' => $user->id,
                'accountant_approved_at' => now(),
            ];
            $bill->update($approveData);
            Cost::where('material_bill_id', $bill->id)->update($approveData);
            $this->command->info("✅ 1. Đã tạo Phiếu vật tư đã duyệt #{$bill->bill_number} (Dự án: {$project->code})");
        }

        // 2. Chi phí dự án (Project Cost - approved)
        $projectCost = Cost::create([
            'project_id' => $project->id,
            'cost_group_id' => $groups[0]->id ?? null,
            'name' => '[TEST HIỆU CHỈNH] Chi phí vận chuyển vật tư công trình',
            'amount' => 3500000,
            'cost_date' => now()->toDateString(),
            'category' => 'other',
            'status' => 'approved',
            'created_by' => $user->id,
            'management_approved_by' => $user->id,
            'management_approved_at' => now(),
            'accountant_approved_by' => $user->id,
            'accountant_approved_at' => now(),
        ]);
        $this->command->info("✅ 2. Đã tạo Chi phí dự án đã duyệt #{$projectCost->id}");

        // 3. Chi phí công ty (Company Cost - approved)
        $companyCost = Cost::create([
            'project_id' => null,
            'cost_group_id' => $groups[0]->id ?? null,
            'name' => '[TEST HIỆU CHỈNH] Chi phí văn phòng phẩm & điện nước tháng ' . now()->format('m/Y'),
            'amount' => 4200000,
            'cost_date' => now()->toDateString(),
            'category' => 'other',
            'status' => 'approved',
            'created_by' => $user->id,
            'management_approved_by' => $user->id,
            'management_approved_at' => now(),
            'accountant_approved_by' => $user->id,
            'accountant_approved_at' => now(),
        ]);
        $this->command->info("✅ 3. Đã tạo Chi phí công ty đã duyệt #{$companyCost->id}");

        // 4. Phiếu thanh toán thầu phụ (SubcontractorPayment - paid)
        $sub = Subcontractor::where('project_id', $project->id)->first();
        if ($sub) {
            $subPay = SubcontractorPayment::create([
                'subcontractor_id' => $sub->id,
                'project_id' => $project->id,
                'payment_stage' => '[TEST HIỆU CHỈNH] Thanh toán đợt 2',
                'amount' => 12000000,
                'payment_date' => now()->toDateString(),
                'payment_method' => 'bank_transfer',
                'status' => 'paid',
                'created_by' => $user->id,
                'approved_by' => $user->id,
                'approved_at' => now(),
                'paid_by' => $user->id,
                'paid_at' => now(),
            ]);
            $this->command->info("✅ 4. Đã tạo Phiếu thanh toán thầu phụ đã chi #{$subPay->id} (NTP: {$sub->name})");
        }

        // 5. Đợt thanh toán từ Khách hàng (ProjectPayment - paid)
        $projPay = ProjectPayment::create([
            'project_id' => $project->id,
            'contract_id' => $project->contract?->id,
            'payment_number' => 'TT-KH-' . rand(100, 999),
            'amount' => 50000000,
            'actual_amount' => 50000000,
            'notes' => '[TEST HIỆU CHỈNH] Khách hàng thanh toán đợt nghiệm thu',
            'due_date' => now()->toDateString(),
            'paid_date' => now()->toDateString(),
            'status' => 'paid',
            'customer_approved_by' => $user->id,
            'customer_approved_at' => now(),
            'confirmed_by' => $user->id,
            'confirmed_at' => now(),
        ]);
        $this->command->info("✅ 5. Đã tạo Đợt thanh toán KH đã thu #{$projPay->payment_number}");

        // 6. Phiếu thuê thiết bị (EquipmentRental - in_use)
        $rental = EquipmentRental::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'project_id' => $project->id,
            'equipment_name' => '[TEST HIỆU CHỈNH] Máy xúc Komatsu PC200',
            'quantity' => 1,
            'unit_price' => 8000000,
            'total_cost' => 8000000,
            'rental_start_date' => now()->subDays(5)->toDateString(),
            'rental_end_date' => now()->addDays(10)->toDateString(),
            'status' => 'in_use',
            'notes' => 'Thuê phục vụ san lấp mặt bằng',
            'created_by' => $user->id,
            'approved_by' => $user->id,
            'approved_at' => now(),
            'confirmed_by' => $user->id,
            'confirmed_at' => now(),
        ]);
        $this->command->info("✅ 6. Đã tạo Phiếu thuê thiết bị hoàn tất #{$rental->id}");

        // 7. Phiếu mua thiết bị (EquipmentPurchase - completed)
        $purchase = EquipmentPurchase::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'project_id' => $project->id,
            'purchase_date' => now()->toDateString(),
            'total_amount' => 6500000,
            'status' => 'completed',
            'notes' => '[TEST HIỆU CHỈNH] Mua máy cắt sắt công trường',
            'created_by' => $user->id,
            'approved_by' => $user->id,
            'approved_at' => now(),
            'confirmed_by' => $user->id,
            'confirmed_at' => now(),
        ]);
        $this->command->info("✅ 7. Đã tạo Phiếu mua thiết bị hoàn tất #{$purchase->id}");

        // 8. Phiếu mượn / sử dụng thiết bị kho (AssetUsage - in_use)
        $equipment = Equipment::first() ?? Equipment::create([
            'name' => 'Máy hàn điện tử Jasic 200A',
            'code' => 'TB-MH-' . rand(10, 99),
            'quantity' => 5,
            'status' => 'available',
        ]);
        $usage = AssetUsage::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'project_id' => $project->id,
            'equipment_id' => $equipment->id,
            'quantity' => 1,
            'receiver_id' => $user->id,
            'received_date' => now()->toDateString(),
            'status' => 'in_use',
            'notes' => '[TEST HIỆU CHỈNH] Mượn máy hàn phục vụ thi công',
            'created_by' => $user->id,
            'approved_by' => $user->id,
            'approved_at' => now(),
            'confirmed_by' => $user->id,
            'confirmed_at' => now(),
        ]);
        $this->command->info("✅ 8. Đã tạo Phiếu mượn thiết bị kho #{$usage->id}");

        // 9. Phiếu bảo hành & 10. Phiếu bảo trì (ProjectWarranty & ProjectMaintenance - approved)
        $warranty = ProjectWarranty::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'project_id' => $project->id,
            'handover_date' => now()->toDateString(),
            'warranty_start_date' => now()->toDateString(),
            'warranty_end_date' => now()->addMonths(12)->toDateString(),
            'warranty_content' => '[TEST HIỆU CHỈNH] Bảo hành kết cấu & chống thấm 12 tháng',
            'status' => 'approved',
            'created_by' => $user->id,
            'approved_by' => $user->id,
        ]);
        $maintenance = ProjectMaintenance::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'project_id' => $project->id,
            'maintenance_date' => now()->toDateString(),
            'next_maintenance_date' => now()->addMonths(6)->toDateString(),
            'notes' => '[TEST HIỆU CHỈNH] Bảo trì hệ thống điện nước định kỳ lần 1',
            'status' => 'approved',
            'created_by' => $user->id,
            'approved_by' => $user->id,
        ]);
        $this->command->info("✅ 9 & 10. Đã tạo Phiếu bảo hành #{$warranty->id} & Phiếu bảo trì #{$maintenance->id}");

        // 11. Bảng lương nhân sự (Payroll - approved)
        $payroll = Payroll::updateOrCreate(
            [
                'user_id' => $user->id,
                'period_type' => 'monthly',
                'period_start' => now()->startOfMonth()->toDateString(),
            ],
            [
                'uuid' => (string) \Illuminate\Support\Str::uuid(),
                'project_id' => $project->id,
                'period_end' => now()->endOfMonth()->toDateString(),
                'base_salary' => 15000000,
                'allowance_amount' => 1500000,
                'bonus_amount' => 1000000,
                'gross_salary' => 17500000,
                'net_salary' => 16000000,
                'status' => 'approved',
                'notes' => '[TEST HIỆU CHỈNH] Bảng lương mẫu đã duyệt',
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]
        );
        $this->command->info("✅ 11. Đã tạo Bảng lương đã duyệt #{$payroll->payroll_number}");
    }
}
