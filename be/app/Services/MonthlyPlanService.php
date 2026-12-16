<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\MonthlyPlan;
use App\Models\MonthlyTask;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class MonthlyPlanService
{
    /**
     * Create or update a MonthlyPlan keyed by (month, year).
     *
     * @param  array<string, mixed>  $data
     */
    public function upsertPlan(array $data, ?User $actor = null): MonthlyPlan
    {
        return DB::transaction(function () use ($data, $actor): MonthlyPlan {
            $month = (int) $data['month'];
            $year = (int) $data['year'];

            $plan = MonthlyPlan::query()
                ->where('month', $month)
                ->where('year', $year)
                ->first();

            $defaultTitle = sprintf('Kế hoạch tháng %02d/%d', $month, $year);

            if (! $plan instanceof MonthlyPlan) {
                $payload = [
                    'month' => $month,
                    'year' => $year,
                    'title' => isset($data['title']) && is_string($data['title']) && trim($data['title']) !== ''
                        ? trim($data['title'])
                        : $defaultTitle,
                    'general_goal' => $data['general_goal'] ?? null,
                    'meeting_notes' => $data['meeting_notes'] ?? null,
                    'status' => $data['status'] ?? 'draft',
                    'created_by' => $actor?->id,
                ];

                $plan = MonthlyPlan::create($payload);
            } else {
                $updates = [];

                if (isset($data['title']) && is_string($data['title']) && trim($data['title']) !== '') {
                    $updates['title'] = trim($data['title']);
                }
                if (array_key_exists('general_goal', $data)) {
                    $updates['general_goal'] = $data['general_goal'];
                }
                if (array_key_exists('meeting_notes', $data)) {
                    $updates['meeting_notes'] = $data['meeting_notes'];
                }
                if (isset($data['status']) && is_string($data['status']) && $data['status'] !== '') {
                    $updates['status'] = $data['status'];
                }

                if ($updates !== []) {
                    $plan->update($updates);
                }
            }

            /** @var MonthlyPlan $fresh */
            $fresh = $plan->fresh(['tasks.assignee', 'creator']);

            return $fresh;
        });
    }

    /**
     * Create or update a MonthlyTask belonging to a MonthlyPlan.
     *
     * Only real monthly_tasks columns are persisted (safe under global Model::unguard()).
     *
     * @param  array<string, mixed>  $data
     */
    public function upsertTask(
        MonthlyPlan $plan,
        array $data,
        ?User $actor = null,
        ?MonthlyTask $task = null
    ): MonthlyTask {
        return DB::transaction(function () use ($plan, $data, $actor, $task): MonthlyTask {
            if (! $task instanceof MonthlyTask && ! empty($data['id'])) {
                $task = MonthlyTask::query()
                    ->where('monthly_plan_id', $plan->id)
                    ->find((int) $data['id']);
            }

            if (! $task instanceof MonthlyTask) {
                $payload = [
                    'monthly_plan_id' => $plan->id,
                    'title' => (string) $data['title'],
                    'description' => $data['description'] ?? null,
                    'assigned_to' => $data['assigned_to'] ?? null,
                    'status' => $data['status'] ?? 'todo',
                    'evaluation' => $data['evaluation'] ?? 'none',
                    'evaluation_reason' => $data['evaluation_reason'] ?? null,
                    'due_date' => $data['due_date'] ?? null,
                    'created_by' => $actor?->id,
                ];

                $task = MonthlyTask::create($payload);
            } else {
                $updates = [];

                if (isset($data['title']) && is_string($data['title'])) {
                    $updates['title'] = $data['title'];
                }
                if (array_key_exists('description', $data)) {
                    $updates['description'] = $data['description'];
                }
                if (array_key_exists('assigned_to', $data)) {
                    $updates['assigned_to'] = $data['assigned_to'];
                }
                if (isset($data['status']) && is_string($data['status'])) {
                    $updates['status'] = $data['status'];
                }
                if (isset($data['evaluation']) && is_string($data['evaluation'])) {
                    $updates['evaluation'] = $data['evaluation'];
                }
                if (array_key_exists('evaluation_reason', $data)) {
                    $updates['evaluation_reason'] = $data['evaluation_reason'];
                }
                if (array_key_exists('due_date', $data)) {
                    $updates['due_date'] = $data['due_date'];
                }

                if ($updates !== []) {
                    $task->update($updates);
                }
            }

            /** @var MonthlyTask $fresh */
            $fresh = $task->fresh(['assignee', 'creator']);

            return $fresh;
        });
    }

    /**
     * Atomically upsert a MonthlyPlan and an optional list of MonthlyTask items.
     *
     * @param  array<string, mixed>  $planData
     * @param  array<int, array<string, mixed>>  $tasksData
     * @return array{plan: MonthlyPlan, tasks: array<int, MonthlyTask>}
     */
    public function upsertPlanWithTasks(array $planData, array $tasksData = [], ?User $actor = null): array
    {
        return DB::transaction(function () use ($planData, $tasksData, $actor): array {
            $plan = $this->upsertPlan($planData, $actor);

            $tasks = [];
            foreach ($tasksData as $taskItem) {
                $tasks[] = $this->upsertTask($plan, $taskItem, $actor);
            }

            /** @var MonthlyPlan $freshPlan */
            $freshPlan = $plan->fresh(['tasks.assignee', 'creator']);

            return [
                'plan' => $freshPlan,
                'tasks' => $tasks,
            ];
        });
    }

    /**
     * Update a task's workflow status.
     */
    public function updateTaskStatus(MonthlyTask $task, string $status): MonthlyTask
    {
        $task->update(['status' => $status]);

        /** @var MonthlyTask $fresh */
        $fresh = $task->fresh(['assignee', 'creator']);

        return $fresh;
    }

    /**
     * Evaluate a task (none | top | flop).
     */
    public function evaluateTask(MonthlyTask $task, string $evaluation, ?string $reason = null): MonthlyTask
    {
        $task->update([
            'evaluation' => $evaluation,
            'evaluation_reason' => $reason,
        ]);

        /** @var MonthlyTask $fresh */
        $fresh = $task->fresh(['assignee', 'creator']);

        return $fresh;
    }
}
