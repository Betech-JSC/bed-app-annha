<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use App\Models\AcceptanceStage;
use App\Models\AdditionalCost;
use App\Models\Notification;
use App\Models\Project;
use App\Models\ProjectPayment;
use App\Services\NotificationService;
use Carbon\Carbon;

class NullNotificationService extends NotificationService
{
    protected int $suppressedCount = 0;

    /**
     * @var array<int, array<string, mixed>>
     */
    protected array $suppressedEvents = [];

    public function suppressedCount(): int
    {
        return $this->suppressedCount;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function suppressedEvents(): array
    {
        return $this->suppressedEvents;
    }

    public function reset(): void
    {
        $this->suppressedCount = 0;
        $this->suppressedEvents = [];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    protected function recordSuppressed(string $method, array $context = []): void
    {
        $this->suppressedCount++;
        $this->suppressedEvents[] = array_merge([
            'service' => 'NotificationService',
            'method' => $method,
        ], $context);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createNotification(
        int $userId,
        string $type,
        string $category,
        string $title,
        string $body,
        array $data = [],
        string $priority = Notification::PRIORITY_MEDIUM,
        ?string $actionUrl = null,
        ?string $notifiableType = null,
        ?int $notifiableId = null,
        ?Carbon $expiresAt = null,
        bool $sendPush = true
    ): Notification {
        $this->recordSuppressed('createNotification', [
            'user_id' => $userId,
            'type' => $type,
            'category' => $category,
            'title' => $title,
            'send_push' => $sendPush,
        ]);

        return new Notification([
            'user_id' => $userId,
            'type' => $type,
            'category' => $category,
            'title' => $title,
            'body' => $body,
            'message' => $body,
            'data' => $data,
            'priority' => $priority,
            'action_url' => $actionUrl,
            'status' => 'unread',
            'notifiable_type' => $notifiableType,
            'notifiable_id' => $notifiableId,
            'expires_at' => $expiresAt,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function sendToUser(
        int $userId,
        string $type,
        string $category,
        string $title,
        string $body,
        array $data = [],
        string $priority = Notification::PRIORITY_MEDIUM,
        ?string $actionUrl = null,
        ?string $notifiableType = null,
        ?int $notifiableId = null,
        bool $sendPush = true
    ): Notification {
        return $this->createNotification(
            $userId,
            $type,
            $category,
            $title,
            $body,
            $data,
            $priority,
            $actionUrl,
            $notifiableType,
            $notifiableId,
            null,
            $sendPush
        );
    }

    /**
     * @param  array<int, int|null>  $userIds
     * @param  array<string, mixed>  $data
     * @return array<int, mixed>
     */
    public function sendToUsers(
        array $userIds,
        string $type,
        string $category,
        string $title,
        string $body,
        array $data = [],
        string $priority = Notification::PRIORITY_MEDIUM,
        ?string $actionUrl = null,
        ?string $notifiableType = null,
        ?int $notifiableId = null,
        bool $sendPush = true
    ): array {
        $this->recordSuppressed('sendToUsers', [
            'user_ids' => array_values(array_unique(array_filter($userIds))),
            'type' => $type,
            'category' => $category,
            'title' => $title,
            'send_push' => $sendPush,
        ]);

        return [];
    }

    /**
     * @param  array<int, int>  $userIds
     * @param  array<string, mixed>  $data
     */
    public function sendBatchPushNotifications(array $userIds, string $title, string $body, array $data = []): void
    {
        $this->recordSuppressed('sendBatchPushNotifications', [
            'user_ids' => $userIds,
            'title' => $title,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, int|null>|null  $excludeUserIds
     * @return array<int, mixed>
     */
    public function sendToPermissionUsers(
        string $permission,
        ?int $projectId,
        string $type,
        string $category,
        string $title,
        string $body,
        array $data = [],
        string $priority = Notification::PRIORITY_MEDIUM,
        ?string $actionUrl = null,
        bool $sendPush = true,
        ?array $excludeUserIds = null
    ): array {
        $this->recordSuppressed('sendToPermissionUsers', [
            'permission' => $permission,
            'project_id' => $projectId,
            'type' => $type,
            'category' => $category,
            'title' => $title,
        ]);

        return [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, int|null>|null  $excludeUserIds
     * @return array<int, mixed>
     */
    public function sendToProjectTeam(
        int $projectId,
        string $type,
        string $category,
        string $title,
        string $body,
        array $data = [],
        string $priority = Notification::PRIORITY_MEDIUM,
        ?string $actionUrl = null,
        bool $sendPush = true,
        ?array $excludeUserIds = null
    ): array {
        $this->recordSuppressed('sendToProjectTeam', [
            'project_id' => $projectId,
            'type' => $type,
            'category' => $category,
            'title' => $title,
        ]);

        return [];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function sendPushNotification(int $userId, string $title, string $body, array $data = []): bool
    {
        $this->recordSuppressed('sendPushNotification', [
            'user_id' => $userId,
            'title' => $title,
        ]);

        return false;
    }

    public function notifyDelayRisk(Project $project, float $progressGap, string $severity): void
    {
        $this->recordSuppressed('notifyDelayRisk', [
            'project_id' => $project->id,
            'progress_gap' => $progressGap,
            'severity' => $severity,
        ]);
    }

    public function notifyBudgetOverrun(Project $project, float $overrunAmount, float $overrunPercentage): void
    {
        $this->recordSuppressed('notifyBudgetOverrun', [
            'project_id' => $project->id,
            'overrun_amount' => $overrunAmount,
            'overrun_percentage' => $overrunPercentage,
        ]);
    }

    public function notifyDeadlineApproaching(Project $project, int $daysRemaining): void
    {
        $this->recordSuppressed('notifyDeadlineApproaching', [
            'project_id' => $project->id,
            'days_remaining' => $daysRemaining,
        ]);
    }

    public function notifyOverdueTask($task, int $overdueDays): void
    {
        $this->recordSuppressed('notifyOverdueTask', [
            'task_id' => is_object($task) ? ($task->id ?? null) : null,
            'overdue_days' => $overdueDays,
        ]);
    }

    public function notifyUserAssigned(int $userId, Project $project): void
    {
        $this->recordSuppressed('notifyUserAssigned', [
            'user_id' => $userId,
            'project_id' => $project->id,
        ]);
    }

    public function notifyWorkflowApproval(
        int $userId,
        string $workflowType,
        string $itemName,
        ?int $projectId = null,
        ?string $itemType = null,
        ?int $itemId = null
    ): void {
        $this->recordSuppressed('notifyWorkflowApproval', [
            'user_id' => $userId,
            'workflow_type' => $workflowType,
            'item_name' => $itemName,
            'project_id' => $projectId,
        ]);
    }

    public function notifyApprovalResult(
        int $submitterId,
        string $itemLabel,
        string $status,
        ?string $reason = null,
        ?string $itemType = null,
        ?int $itemId = null,
        ?int $projectId = null
    ): void {
        $this->recordSuppressed('notifyApprovalResult', [
            'submitter_id' => $submitterId,
            'item_label' => $itemLabel,
            'status' => $status,
        ]);
    }

    public function notifyPaymentConfirmed(ProjectPayment $payment): void
    {
        $this->recordSuppressed('notifyPaymentConfirmed', [
            'payment_id' => $payment->id,
        ]);
    }

    public function notifyPaymentRejected(ProjectPayment $payment, string $reason): void
    {
        $this->recordSuppressed('notifyPaymentRejected', [
            'payment_id' => $payment->id,
            'reason' => $reason,
        ]);
    }

    public function notifyCostConfirmed(AdditionalCost $cost): void
    {
        $this->recordSuppressed('notifyCostConfirmed', [
            'additional_cost_id' => $cost->id,
        ]);
    }

    public function notifyCostRejected(AdditionalCost $cost, string $reason): void
    {
        $this->recordSuppressed('notifyCostRejected', [
            'additional_cost_id' => $cost->id,
            'reason' => $reason,
        ]);
    }

    public function notifyAcceptanceStageApproved(AcceptanceStage $stage, string $levelName): void
    {
        $this->recordSuppressed('notifyAcceptanceStageApproved', [
            'acceptance_stage_id' => $stage->id,
            'level_name' => $levelName,
        ]);
    }
}
