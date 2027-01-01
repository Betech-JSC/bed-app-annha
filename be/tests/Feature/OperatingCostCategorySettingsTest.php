<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\Permissions;
use App\Models\Cost;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\OperatingCostCategoryService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class OperatingCostCategorySettingsTest extends TestCase
{
    use DatabaseTransactions;

    private User $superAdmin;

    private User $financeStaff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdmin = User::factory()->create(['owner' => true]);
        $superAdminRole = Role::firstOrCreate(['name' => 'super_admin']);
        $this->superAdmin->roles()->syncWithoutDetaching([$superAdminRole->id]);

        $this->financeStaff = User::factory()->create(['owner' => false]);
        $staffRole = Role::create(['name' => 'opex_tester_' . uniqid()]);
        $permIds = [];
        foreach ([
            Permissions::COMPANY_COST_VIEW,
            Permissions::COMPANY_COST_CREATE,
            Permissions::COMPANY_COST_UPDATE,
        ] as $permName) {
            $permIds[] = Permission::firstOrCreate(['name' => $permName])->id;
        }
        $staffRole->permissions()->sync($permIds);
        $this->financeStaff->roles()->sync([$staffRole->id]);
    }

    public function test_super_admin_can_crud_operating_cost_categories_and_non_admin_is_forbidden(): void
    {
        // Non-super-admin bị chặn 403
        $forbidden = $this->actingAs($this->financeStaff, 'admin')
            ->put('/settings/operating-cost-categories', [
                'categories' => [
                    ['key' => 'opex', 'label' => 'Vận hành', 'color' => '#F97316', 'active' => true, 'sort_order' => 1],
                ],
            ]);
        $forbidden->assertStatus(403);

        // Super Admin thêm danh mục mới & sửa danh mục cũ
        $response = $this->actingAs($this->superAdmin, 'admin')
            ->put('/settings/operating-cost-categories', [
                'categories' => [
                    ['key' => 'opex', 'label' => 'Vận hành chung', 'color' => '#2563EB', 'active' => true, 'sort_order' => 1],
                    ['key' => 'capex', 'label' => 'Mua sắm thiết bị', 'color' => '#10B981', 'active' => true, 'sort_order' => 2],
                    ['key' => 'office_rent', 'label' => 'Thuê văn phòng', 'color' => '#EA580C', 'active' => true, 'sort_order' => 3],
                    ['key' => 'marketing', 'label' => 'Marketing & Truyền thông', 'color' => '#9333EA', 'active' => false, 'sort_order' => 4],
                ],
            ]);

        $response->assertStatus(302);
        $response->assertSessionHasNoErrors();

        /** @var OperatingCostCategoryService $service */
        $service = app(OperatingCostCategoryService::class);
        $this->assertSame(['opex', 'capex', 'office_rent'], $service->activeKeys());
        $this->assertSame('Thuê văn phòng', $service->labelFor('office_rent'));
        $this->assertSame('#EA580C', $service->colorFor('office_rent'));
        $this->assertSame('Marketing & Truyền thông', $service->labelFor('marketing'));

        // Chặn tạo mã 'payroll' trong danh mục chi phí vận hành
        $payrollResp = $this->actingAs($this->superAdmin, 'admin')
            ->put('/settings/operating-cost-categories', [
                'categories' => [
                    ['key' => 'opex', 'label' => 'Vận hành', 'color' => '#2563EB', 'active' => true, 'sort_order' => 1],
                    ['key' => 'payroll', 'label' => 'Lương', 'color' => '#3B82F6', 'active' => true, 'sort_order' => 2],
                ],
            ]);
        $payrollResp->assertStatus(302);
        $payrollResp->assertSessionHasErrors('categories.1.key');
    }

    public function test_used_category_cannot_be_hard_deleted_and_is_preserved_as_inactive(): void
    {
        /** @var OperatingCostCategoryService $service */
        $service = app(OperatingCostCategoryService::class);
        $service->save([
            ['key' => 'opex', 'label' => 'Vận hành', 'color' => '#F97316', 'active' => true, 'sort_order' => 1],
            ['key' => 'office_rent', 'label' => 'Thuê văn phòng', 'color' => '#EA580C', 'active' => true, 'sort_order' => 2],
            ['key' => 'unused_cat', 'label' => 'Chưa dùng', 'color' => '#64748B', 'active' => true, 'sort_order' => 3],
        ]);

        // Tạo 1 bản ghi Cost công ty sử dụng 'office_rent'
        Cost::create([
            'project_id' => null,
            'name' => 'Thuê VP tháng 4',
            'amount' => 25000000,
            'expense_category' => 'office_rent',
            'cost_date' => now()->toDateString(),
            'status' => 'approved',
            'created_by' => $this->superAdmin->id,
        ]);

        // Gửi PUT bỏ cả 'office_rent' và 'unused_cat'
        $response = $this->actingAs($this->superAdmin, 'admin')
            ->put('/settings/operating-cost-categories', [
                'categories' => [
                    ['key' => 'opex', 'label' => 'Vận hành', 'color' => '#F97316', 'active' => true, 'sort_order' => 1],
                ],
            ]);
        $response->assertStatus(302);
        $response->assertSessionHasNoErrors();

        $all = collect($service->all())->keyBy('key');

        // 'unused_cat' chưa có chứng từ -> được xóa khỏi danh sách
        $this->assertFalse($all->has('unused_cat'));

        // 'office_rent' đã có bản ghi Cost -> KHÔNG bị xóa cứng, tự chuyển sang active = false
        $this->assertTrue($all->has('office_rent'));
        $this->assertFalse($all['office_rent']['active']);
        $this->assertNotContains('office_rent', $service->activeKeys());
    }

    public function test_dynamic_validation_on_crm_and_api_company_cost_controllers_accepts_new_category_and_blocks_payroll(): void
    {
        /** @var OperatingCostCategoryService $service */
        $service = app(OperatingCostCategoryService::class);
        $service->save([
            ['key' => 'opex', 'label' => 'Vận hành', 'color' => '#F97316', 'active' => true, 'sort_order' => 1],
            ['key' => 'office_rent', 'label' => 'Thuê văn phòng', 'color' => '#EA580C', 'active' => true, 'sort_order' => 2],
        ]);

        // 1. CRM Controller: chấp nhận danh mục mới 'office_rent' & không cần cost_group_id
        $crmOk = $this->actingAs($this->financeStaff, 'admin')
            ->post('/finance/company-costs', [
                'name' => 'Tiền thuê VP Q2',
                'amount' => 30000000,
                'expense_category' => 'office_rent',
                'cost_date' => now()->toDateString(),
            ]);
        $crmOk->assertStatus(302);
        $crmOk->assertSessionHasNoErrors();
        $this->assertDatabaseHas('costs', [
            'project_id' => null,
            'name' => 'Tiền thuê VP Q2',
            'expense_category' => 'office_rent',
            'cost_group_id' => null,
        ]);

        // 2. CRM Controller: chặn 'payroll'
        $crmPayroll = $this->actingAs($this->financeStaff, 'admin')
            ->post('/finance/company-costs', [
                'name' => 'Lương cố chèn vào chi phí công ty',
                'amount' => 15000000,
                'expense_category' => 'payroll',
                'cost_date' => now()->toDateString(),
            ]);
        $crmPayroll->assertStatus(302);
        $crmPayroll->assertSessionHasErrors('expense_category');

        // 3. API Controller: chấp nhận 'office_rent' & không cần cost_group_id
        $apiOk = $this->actingAs($this->financeStaff)
            ->postJson('/api/company-costs', [
                'name' => 'Tiền thuê VP API',
                'amount' => 28000000,
                'expense_category' => 'office_rent',
                'cost_date' => now()->toDateString(),
            ]);
        $apiOk->assertStatus(201);
        $apiOk->assertJsonPath('data.expense_category', 'office_rent');

        // 4. API Controller: chặn 'payroll' (422)
        $apiPayroll = $this->actingAs($this->financeStaff)
            ->postJson('/api/company-costs', [
                'name' => 'Lương qua API',
                'amount' => 10000000,
                'expense_category' => 'payroll',
                'cost_date' => now()->toDateString(),
            ]);
        $apiPayroll->assertStatus(422);
        $apiPayroll->assertJsonValidationErrors(['expense_category']);

        // 5. Danh sách API /api/company-costs loại trừ hoàn toàn các bản ghi lương
        Cost::create([
            'project_id' => null,
            'name' => 'Phiếu lương lịch sử ẩn khỏi chi phí công ty',
            'amount' => 20000000,
            'expense_category' => 'payroll',
            'cost_date' => now()->toDateString(),
            'status' => 'approved',
            'created_by' => $this->superAdmin->id,
        ]);

        $listResp = $this->actingAs($this->financeStaff)->getJson('/api/company-costs');
        $listResp->assertOk();
        $names = collect($listResp->json('data.data'))->pluck('name')->all();
        $this->assertContains('Tiền thuê VP API', $names);
        $this->assertNotContains('Phiếu lương lịch sử ẩn khỏi chi phí công ty', $names);
    }
}
