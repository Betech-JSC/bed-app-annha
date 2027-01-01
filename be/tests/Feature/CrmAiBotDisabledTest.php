<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mcp\Support\McpRedactor;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class CrmAiBotDisabledTest extends TestCase
{
    use DatabaseTransactions;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdmin = User::factory()->create(['owner' => true]);
        $role = Role::firstOrCreate(['name' => 'super_admin']);
        $this->superAdmin->roles()->syncWithoutDetaching([$role->id]);
    }

    public function test_crm_ai_chat_and_ai_settings_routes_are_disabled(): void
    {
        $sendResp = $this->actingAs($this->superAdmin, 'admin')
            ->postJson('/ai-chat/send', [
                'message' => 'Xin chào AI CRM',
            ]);
        $this->assertContains(
            $sendResp->status(),
            [404, 405],
            'Expected POST /ai-chat/send to be disabled (404/405), got ' . $sendResp->status()
        );

        $configResp = $this->actingAs($this->superAdmin, 'admin')
            ->putJson('/settings/ai-config', [
                'api_key' => 'test-key',
                'model' => 'gemini-2.0-flash',
            ]);
        $this->assertContains(
            $configResp->status(),
            [404, 405],
            'Expected PUT /settings/ai-config to be disabled (404/405), got ' . $configResp->status()
        );

        $testResp = $this->actingAs($this->superAdmin, 'admin')
            ->postJson('/settings/ai-config/test');
        $this->assertContains(
            $testResp->status(),
            [404, 405],
            'Expected POST /settings/ai-config/test to be disabled (404/405), got ' . $testResp->status()
        );
    }

    public function test_mcp_redactor_still_blocks_ai_api_keys_after_crm_ai_bot_disabled(): void
    {
        $this->assertFalse(McpRedactor::isSettingAllowed('gemini_api_key'));
        $this->assertFalse(McpRedactor::isSettingAllowed('openai_api_key'));
    }
}
