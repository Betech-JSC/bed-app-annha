<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Projects;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuditLogger;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpDryRunSandbox;
use App\Mcp\Support\McpFieldWhitelist;
use App\Models\MonthlyPlan;
use App\Models\MonthlyTask;
use App\Models\Project;
use App\Services\MonthlyPlanService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class MonthlyPlanUpsertTool extends Tool
{
    protected string $name = 'monthly_plan_upsert';

    protected string $title = 'Tạo hoặc cập nhật kế hoạch tháng & đầu việc tháng';

    protected string $description = 'Tạo mới hoặc cập nhật kế hoạch tháng (MonthlyPlan) cùng danh sách đầu việc (MonthlyTask) qua MonthlyPlanService, hỗ trợ dry_run và ghi nhận mcp_audit.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('ID dự án dùng để kiểm tra phân quyền và gắn ngữ cảnh audit (bắt buộc).')->required(),
            'month' => $schema->integer()->description('Tháng của kế hoạch (1-12, bắt buộc).')->min(1)->max(12)->required(),
            'year' => $schema->integer()->description('Năm của kế hoạch (>= 2020, bắt buộc).')->min(2020)->required(),
            'title' => $schema->string()->description('Tiêu đề kế hoạch tháng (tùy chọn; mặc định "Kế hoạch tháng MM/YYYY").'),
            'tasks' => $schema->array()->items(
                $schema->object([
                    'title' => $schema->string()->description('Tên đầu việc tháng (bắt buộc).')->required(),
                    'assigned_to' => $schema->integer()->description('ID người phụ trách (tùy chọn).'),
                    'due_date' => $schema->string()->description('Hạn hoàn thành YYYY-MM-DD (tùy chọn).'),
                    'priority' => $schema->string()->enum(['low', 'medium', 'high', 'urgent'])->description('Mức độ ưu tiên (tùy chọn).'),
                    'status' => $schema->string()->enum(['todo', 'in_progress', 'under_review', 'done'])->description('Trạng thái công việc (mặc định todo).'),
                ])
            )->description('Danh sách đầu việc cần thêm/cập nhật vào kế hoạch tháng.'),
            'dry_run' => $schema->boolean()->description('Nếu true, mô phỏng ghi và rollback toàn bộ DB.'),
        ];
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        MonthlyPlanService $monthlyPlanService,
        McpDryRunSandbox $sandbox
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:write');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $allowedFields = [
            'project_id',
            'month',
            'year',
            'title',
            'tasks',
            'dry_run',
        ];

        $rules = [
            'project_id' => ['required', 'integer', 'min:1'],
            'month' => ['required', 'integer', 'between:1,12'],
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'title' => ['nullable', 'string', 'max:255'],
            'tasks' => ['nullable', 'array'],
            'dry_run' => ['nullable', 'boolean'],
        ];

        try {
            $validated = McpFieldWhitelist::validateAndFilter($request->all(), $rules, $allowedFields, true);
        } catch (ValidationException $e) {
            return Response::error('Dữ liệu đầu vào không hợp lệ: '.$e->getMessage());
        }

        $allowedTaskFields = ['title', 'assigned_to', 'due_date', 'priority', 'status'];
        $taskRules = [
            'title' => ['required', 'string', 'max:255'],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'priority' => ['nullable', 'string', 'in:low,medium,high,urgent'],
            'status' => ['nullable', 'string', 'in:todo,in_progress,under_review,done'],
        ];

        $validatedTasks = [];
        if (isset($validated['tasks']) && is_array($validated['tasks'])) {
            foreach ($validated['tasks'] as $idx => $taskItem) {
                if (! is_array($taskItem)) {
                    return Response::error("Phần tử tasks[{$idx}] phải là object.");
                }

                try {
                    $validatedTasks[] = McpFieldWhitelist::validateAndFilter($taskItem, $taskRules, $allowedTaskFields, true);
                } catch (ValidationException $e) {
                    return Response::error("Dữ liệu tasks[{$idx}] không hợp lệ: ".$e->getMessage());
                }
            }
        }

        $projectId = (int) $validated['project_id'];
        $project = Project::find($projectId);

        if (! $project instanceof Project) {
            return Response::error("Không tìm thấy dự án #{$projectId}.");
        }

        $month = (int) $validated['month'];
        $year = (int) $validated['year'];

        $existingPlan = MonthlyPlan::query()
            ->where('month', $month)
            ->where('year', $year)
            ->first();

        $permission = $existingPlan instanceof MonthlyPlan
            ? Permissions::PROJECT_TASK_UPDATE
            : Permissions::PROJECT_TASK_CREATE;

        try {
            $authorizer->authorize($ctx, 'mcp:write', $permission, $project);
        } catch (McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);

        $planPayload = [
            'month' => $month,
            'year' => $year,
        ];
        if (array_key_exists('title', $validated) && $validated['title'] !== null) {
            $planPayload['title'] = $validated['title'];
        }

        $oldValues = $existingPlan instanceof MonthlyPlan ? [
            'month' => $existingPlan->month,
            'year' => $existingPlan->year,
            'title' => $existingPlan->title,
            'status' => $existingPlan->status,
        ] : null;

        $execute = function () use ($monthlyPlanService, $planPayload, $validatedTasks, $ctx): array {
            $result = $monthlyPlanService->upsertPlanWithTasks($planPayload, $validatedTasks, $ctx->user);
            /** @var MonthlyPlan $plan */
            $plan = $result['plan'];

            return [
                'model' => $plan,
                'data' => $this->formatPlan($plan, $result['tasks']),
            ];
        };

        $actionLabel = $existingPlan instanceof MonthlyPlan ? 'update' : 'create';

        try {
            if ($dryRun) {
                $sandboxResult = $sandbox->run(function () use ($execute): array {
                    $outcome = $execute();

                    return $outcome['data'];
                });

                return Response::json([
                    'dry_run' => true,
                    'action' => $actionLabel,
                    'preview' => $sandboxResult['result'],
                    'notifications_suppressed' => $sandboxResult['notifications_suppressed'],
                    'suppressed_events' => $sandboxResult['suppressed_events'],
                ]);
            }

            $outcome = $execute();
            /** @var MonthlyPlan $plan */
            $plan = $outcome['model'];
            $formatted = $outcome['data'];

            McpAuditLogger::record(
                ctx: $ctx,
                toolName: $this->name,
                subject: $plan,
                arguments: $validated,
                oldValues: $oldValues,
                newValues: $formatted,
                description: "MCP {$actionLabel} kế hoạch tháng {$month}/{$year} (#{$plan->id})",
                projectId: $project->id,
            );

            return Response::json([
                'dry_run' => false,
                'action' => $actionLabel,
                'plan' => $formatted,
            ]);
        } catch (\Throwable $e) {
            return Response::error($e->getMessage());
        }
    }

    /**
     * @param  array<int, MonthlyTask>  $upsertedTasks
     * @return array<string, mixed>
     */
    protected function formatPlan(MonthlyPlan $plan, array $upsertedTasks): array
    {
        return [
            'id' => $plan->id,
            'month' => (int) $plan->month,
            'year' => (int) $plan->year,
            'title' => $plan->title,
            'status' => $plan->status,
            'created_by' => $plan->created_by,
            'upserted_tasks_count' => count($upsertedTasks),
            'tasks' => array_map(fn (MonthlyTask $task): array => [
                'id' => $task->id,
                'monthly_plan_id' => $task->monthly_plan_id,
                'title' => $task->title,
                'assigned_to' => $task->assigned_to,
                'due_date' => $task->due_date,
                'status' => $task->status,
            ], $upsertedTasks),
        ];
    }
}
