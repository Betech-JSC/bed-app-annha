<?php

declare(strict_types=1);

namespace Tests\Feature\ZaloBot;

use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Mcp\McpTestCase;

class ZaloBotEvalCommandTest extends McpTestCase
{
    public function test_eval_command_mock_mode_passes_all_twelve_cases_and_exports_json(): void
    {
        $jsonPath = sys_get_temp_dir().'/zalo_bot_eval_test_report.json';

        $exitCode = Artisan::call('zalo-bot:eval', [
            '--mode' => 'mock',
            '--json' => $jsonPath,
        ]);

        $output = Artisan::output();

        $this->assertSame(0, $exitCode, "Expected exit code 0, got {$exitCode}. Output:\n{$output}");
        $this->assertStringContainsString('12/12', $output);

        $this->assertFileExists($jsonPath);
        $raw = file_get_contents($jsonPath);
        $this->assertIsString($raw);

        $decoded = json_decode($raw, true);
        $this->assertIsArray($decoded);
        $this->assertSame('mock', $decoded['mode'] ?? null);
        $this->assertSame(12, $decoded['total'] ?? null);
        $this->assertSame(12, $decoded['passed'] ?? null);
        $this->assertSame(0, $decoded['failed'] ?? null);
        $this->assertCount(12, $decoded['cases'] ?? []);

        foreach ($decoded['cases'] as $caseResult) {
            $this->assertSame('PASS', $caseResult['status'] ?? null, 'Case failed: '.json_encode($caseResult));
        }
    }
}
