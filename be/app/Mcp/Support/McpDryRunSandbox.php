<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use App\Events\NotificationSent;
use App\Jobs\SendNotificationJob;
use App\Models\Cost;
use App\Models\Equipment;
use App\Models\EquipmentAllocation;
use App\Models\EquipmentPurchase;
use App\Models\EquipmentRental;
use App\Observers\CostObserver;
use App\Services\ExpoPushService;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

class McpDryRunSandbox
{
    /**
     * Execute a mutation callback inside a rolled-back DB transaction while suppressing
     * NotificationService, ExpoPushService, SendNotificationJob, and NotificationSent broadcasts.
     *
     * @return array{
     *     dry_run: bool,
     *     result: mixed,
     *     notifications_suppressed: int,
     *     suppressed_events: array<int, array<string, mixed>>,
     *     jobs_suppressed: int,
     *     broadcasts_suppressed: int
     * }
     */
    public function run(callable $callback): array
    {
        $hadNotificationBinding = app()->bound(NotificationService::class);
        $originalNotification = $hadNotificationBinding ? app()->make(NotificationService::class) : null;

        $hadExpoBinding = app()->bound(ExpoPushService::class);
        $originalExpo = $hadExpoBinding ? app()->make(ExpoPushService::class) : null;

        $originalQueue = Queue::getFacadeRoot();
        $originalEvent = Event::getFacadeRoot();

        $nullNotification = new NullNotificationService;
        $nullExpo = new NullExpoPushService;
        NullExpoPushService::reset();

        $transactionStarted = false;
        $jobsSuppressed = 0;
        $broadcastsSuppressed = 0;

        try {
            app()->instance(NotificationService::class, $nullNotification);
            app()->instance(ExpoPushService::class, $nullExpo);
            app()->forgetInstance(CostObserver::class);

            $queueFake = Queue::fake([SendNotificationJob::class]);
            $eventFake = Event::fake([NotificationSent::class]);

            DB::beginTransaction();
            $transactionStarted = true;

            $result = $callback();

            $jobsSuppressed = $queueFake->pushed(SendNotificationJob::class)->count();
            $broadcastsSuppressed = $eventFake->dispatched(NotificationSent::class)->count();

            return [
                'dry_run' => true,
                'result' => $result,
                'notifications_suppressed' => $nullNotification->suppressedCount()
                    + NullExpoPushService::suppressedCount()
                    + $jobsSuppressed
                    + $broadcastsSuppressed,
                'suppressed_events' => array_merge(
                    $nullNotification->suppressedEvents(),
                    NullExpoPushService::suppressedEvents()
                ),
                'jobs_suppressed' => $jobsSuppressed,
                'broadcasts_suppressed' => $broadcastsSuppressed,
            ];
        } finally {
            if ($transactionStarted) {
                DB::rollBack();
            }

            if ($originalQueue !== null) {
                Queue::swap($originalQueue);
            }

            if ($originalEvent !== null) {
                Event::swap($originalEvent);
            }

            if ($hadNotificationBinding && $originalNotification !== null) {
                app()->instance(NotificationService::class, $originalNotification);
            } else {
                app()->forgetInstance(NotificationService::class);
                unset(app()[NotificationService::class]);
            }

            if ($hadExpoBinding && $originalExpo !== null) {
                app()->instance(ExpoPushService::class, $originalExpo);
            } else {
                app()->forgetInstance(ExpoPushService::class);
                unset(app()[ExpoPushService::class]);
            }

            app()->forgetInstance(CostObserver::class);
        }
    }

    /**
     * Preview records that CostObserver::deleted(Cost) would cascade-delete
     * without actually performing any deletion.
     *
     * @return array{
     *     cost_id: int,
     *     will_cascade_delete: bool,
     *     total_affected: int,
     *     affected_records: array<int, array{model: string, id: int, label: string|null}>
     * }
     */
    public function previewCostDeleteCascade(Cost $cost): array
    {
        $affected = [];

        if ($cost->equipment_purchase_id) {
            $purchase = EquipmentPurchase::find($cost->equipment_purchase_id);
            if ($purchase !== null) {
                $affected[] = [
                    'model' => EquipmentPurchase::class,
                    'id' => (int) $purchase->id,
                    'label' => $purchase->getAttribute('code') ?? $purchase->getAttribute('name') ?? "#{$purchase->id}",
                ];
            }
        }

        if ($cost->equipment_id) {
            $equipment = Equipment::find($cost->equipment_id);
            if ($equipment !== null) {
                $affected[] = [
                    'model' => Equipment::class,
                    'id' => (int) $equipment->id,
                    'label' => $equipment->getAttribute('name') ?? $equipment->getAttribute('code') ?? "#{$equipment->id}",
                ];
            }
        }

        if ($cost->equipment_rental_id) {
            $rental = EquipmentRental::find($cost->equipment_rental_id);
            if ($rental !== null) {
                $affected[] = [
                    'model' => EquipmentRental::class,
                    'id' => (int) $rental->id,
                    'label' => $rental->getAttribute('code') ?? $rental->getAttribute('equipment_name') ?? "#{$rental->id}",
                ];
            }
        }

        if ($cost->equipment_allocation_id) {
            $allocation = EquipmentAllocation::find($cost->equipment_allocation_id);
            if ($allocation !== null) {
                $affected[] = [
                    'model' => EquipmentAllocation::class,
                    'id' => (int) $allocation->id,
                    'label' => $allocation->getAttribute('code') ?? "#{$allocation->id}",
                ];
            }
        }

        return [
            'cost_id' => (int) $cost->id,
            'will_cascade_delete' => count($affected) > 0,
            'total_affected' => count($affected),
            'affected_records' => $affected,
        ];
    }
}
