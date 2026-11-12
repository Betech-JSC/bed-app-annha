<?php

namespace Database\Seeders;

use App\Models\Project;
use App\Models\Subcontractor;
use App\Models\GlobalSubcontractor;
use App\Models\User;
use Illuminate\Database\Seeder;

class SubcontractorSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::first();
        $subsData = [
            ['Nhà thầu điện - Cơ Điện Đại Phát', 'Hệ thống điện', 850000000, '0901234567'],
            ['Nhà thầu nước - Bình Minh', 'Cấp thoát nước', 420000000, '0912345678'],
            ['Nhà thầu sơn - Jotun Pro', 'Sơn nước & Hoàn thiện', 280000000, '0923456789'],
            ['Nhà thầu nhôm kính - Xingfa Sài Gòn', 'Cửa & Vách kính', 550000000, '0934567890'],
        ];

        foreach ($subsData as [$name, $cat, $quote, $phone]) {
            GlobalSubcontractor::firstOrCreate(['name' => $name], [
                'name' => $name, 'category' => $cat, 'phone' => $phone
            ]);
        }

        $projects = Project::limit(3)->get();
        foreach ($projects as $project) {
            foreach ($subsData as [$name, $cat, $quote, $phone]) {
                Subcontractor::firstOrCreate([
                    'project_id' => $project->id,
                    'name' => $name,
                ], [
                    'category' => $cat,
                    'total_quote' => $quote,
                    'advance_payment' => $quote * 0.2,
                    'total_paid' => $quote * 0.3,
                    'progress_status' => 'in_progress',
                    'payment_status' => 'partial',
                    'created_by' => $admin?->id,
                ]);
            }
        }
        $this->command->info('✅ Đã tạo nhà thầu phụ cho các dự án thành công.');
    }
}
