<?php

namespace App\Models;

use App\Models\Cost;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Str;

use App\Traits\NotifiesUsers;
use App\Traits\Approvable;
use App\Traits\Auditable;

class EquipmentRental extends Model
{
    use SoftDeletes, NotifiesUsers, Approvable, Auditable;

    protected $fillable = [
        'uuid', 'project_id', 'equipment_name', 'equipment_id',
        'quantity', 'unit_price',
        'supplier_id', 'budget_item_id', 'rental_start_date', 'rental_end_date', 'total_cost',
        'status', 'rejection_reason', 'notes', 'created_by',
        'approved_by', 'approved_at', 'confirmed_by', 'confirmed_at', 'cost_id',
    ];

    protected $casts = [
        'quantity'          => 'integer',
        'unit_price'        => 'decimal:2',
        'total_cost'        => 'decimal:2',
        'budget_item_id'    => 'integer',
        'rental_start_date' => 'date',
        'rental_end_date'   => 'date',
        'approved_at'       => 'datetime',
        'confirmed_at'      => 'datetime',
    ];

    // ─── Relationships ───
    public function getApprovalSummary(): string
    {
        return "Yêu cầu thuê thiết bị: " . ($this->equipment_name ?: ($this->equipment->name ?? 'N/A')) . 
               ($this->project ? " [Dự án: " . $this->project->name . "]" : "");
    }

    public function getApprovalMetadata(): array
    {
        return [
            'total_cost' => $this->total_cost,
            'equipment_name' => $this->equipment_name ?: ($this->equipment->name ?? 'N/A'),
            'type_label' => 'Thuê thiết bị',
            'notes' => $this->notes,
        ];
    }

    public function isPendingApproval(): bool
    {
        return in_array($this->status, ['pending_management', 'pending_accountant', 'pending_return', 'pending_management_revert']);
    }

    public function project(): BelongsTo { return $this->belongsTo(Project::class); }
    public function equipment(): BelongsTo { return $this->belongsTo(Equipment::class, 'equipment_id'); }
    public function supplier(): BelongsTo { return $this->belongsTo(Supplier::class); }
    public function budgetItem(): BelongsTo { return $this->belongsTo(BudgetItem::class, 'budget_item_id'); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function approver(): BelongsTo { return $this->belongsTo(User::class, 'approved_by'); }
    public function confirmer(): BelongsTo { return $this->belongsTo(User::class, 'confirmed_by'); }
    public function cost(): BelongsTo { return $this->belongsTo(Cost::class); }
    public function attachments(): MorphMany { return $this->morphMany(Attachment::class, 'attachable'); }

    // ─── Status Labels ───
    const STATUS_LABELS = [
        'draft'                     => 'Nháp',
        'pending_management'        => 'Chờ BĐH duyệt',
        'pending_accountant'        => 'Chờ Kế toán',
        'pending_management_revert' => 'Chờ BĐH duyệt hiệu chỉnh',
        'completed'                 => 'Hoàn tất thanh toán',
        'in_use'                    => 'Đang sử dụng',
        'pending_return'            => 'Chờ xác nhận trả',
        'returned'                  => 'Đã hoàn trả',
        'rejected'                  => 'Từ chối',
    ];

    // ─── Methods ───
    public function approveByManagement(?User $user = null): bool
    {
        if ($this->status === 'pending_management_revert') {
            return app(\App\Services\EquipmentService::class)->revertRentalToDraft($this, $user);
        }
        if ($this->status !== 'pending_management') return false;
        $this->status = 'pending_accountant';
        if ($user) {
            $this->approved_by = $user->id;
            $this->approved_at = now();
        }
        return $this->save();
    }

    public function confirmByAccountant(?User $user = null): bool
    {
        if ($this->status !== 'pending_accountant') return false;
        $this->status = 'in_use';
        if ($user) {
            $this->confirmed_by = $user->id;
            $this->confirmed_at = now();
        }
        return $this->save();
    }

    public function confirmReturn(?User $user = null): bool
    {
        if ($this->status !== 'pending_return') return false;
        $this->status = 'returned';
        if ($user) {
            $this->confirmed_by = $user->id; // Using same field for return confirm
            $this->confirmed_at = now();
        }
        return $this->save();
    }

    public function reject(?User $user = null, ?string $reason = null): bool
    {
        if ($this->status === 'pending_management_revert') {
            // Khôi phục đúng trạng thái trước khi xin hiệu chỉnh ('in_use', 'returned' hoặc 'completed')
            $lastLog = \App\Models\ActivityLog::where('subject_type', self::class)
                ->where('subject_id', $this->id)
                ->where('action', 'request_revert')
                ->latest('id')
                ->first();
            $restored = $lastLog->old_values['status'] ?? 'in_use';
            $this->status = $restored;
            if ($reason) {
                $this->notes = trim(($this->notes ?? '') . "\n[Từ chối hiệu chỉnh]: " . $reason);
            }
            $saved = $this->save();
            \App\Services\ActivityLogService::log('rejected', $this, ['status' => 'pending_management_revert'], ['status' => $restored, 'reason' => $reason]);
            return $saved;
        }
        if (!in_array($this->status, ['pending_management', 'pending_accountant', 'pending_return'])) return false;
        $this->status = 'rejected';
        $this->rejection_reason = $reason;
        if ($user) {
            $this->approved_by = $user->id; // Unified logic
        }
        return $this->save();
    }

    /**
     * Synchronize rental data to Cost table
     */
    public function syncToCostTable(): void
    {
        if ($this->status === 'rejected') {
            Cost::where('equipment_rental_id', $this->id)->delete();
            return;
        }

        // Only sync if in a state that represents an active or confirmed rental
        if ($this->status === 'pending_management_revert') {
            $costStatus = 'pending_management_revert';
        } elseif (!in_array($this->status, ['in_use', 'returned', 'completed'])) {
            $costStatus = 'draft';
        } else {
            $costStatus = 'approved';
        }

        $costGroupId = \App\Models\CostGroup::whereIn('code', ['TBMM', 'equipment', 'TB'])
            ->orWhere('name', 'LIKE', '%Thiết bị%')
            ->value('id');

        Cost::updateOrCreate(
            ['equipment_rental_id' => $this->id],
            [
                'project_id'               => $this->project_id,
                'equipment_id'             => $this->equipment_id,
                'name'                     => "Thuê thiết bị: " . ($this->equipment_name ?: ($this->equipment->name ?? 'N/A')),
                'amount'                   => $this->total_cost ?? 0,
                'cost_date'                => $this->rental_start_date ?: now(),
                'category'                 => 'other',
                'cost_group_id'            => $costGroupId,
                'budget_item_id'           => $this->budget_item_id,
                'expense_category'         => 'opex',
                'supplier_id'              => $this->supplier_id,
                'description'              => $this->notes ?: "Đồng bộ từ phiếu thuê thiết bị #" . ($this->uuid),
                'status'                   => $costStatus,
                'created_by'               => $this->created_by,
                'management_approved_by'   => $this->approved_by,
                'management_approved_at'   => $this->approved_at,
                'accountant_approved_by'   => $this->confirmed_by,
                'accountant_approved_at'   => $this->confirmed_at,
            ]
        );
    }

    // ─── Boot ───
    protected static function boot()
    {
        parent::boot();
        static::creating(function ($model) {
            $model->uuid = $model->uuid ?: Str::uuid();
        });

        static::saving(function ($model) {
            // Auto-calculate total cost if quantity and unit_price are provided
            if ($model->quantity && $model->unit_price) {
                $model->total_cost = $model->quantity * $model->unit_price;
            } elseif (!$model->total_cost && ($model->quantity || $model->unit_price)) {
                $model->total_cost = ($model->quantity ?: 0) * ($model->unit_price ?: 0);
            }
        });

        static::saved(function ($model) {
            $model->syncToCostTable();
        });

        static::deleted(function ($model) {
            Cost::where('equipment_rental_id', $model->id)->delete();
        });
    }
    // ==================================================================
    // NotifiesUsers Implementation
    // ==================================================================

    public function getNotificationProject(): ?Project
    {
        return $this->project;
    }

    public function getNotificationLabel(): string
    {
        return $this->equipment_name ?? ($this->equipment->name ?? "Thiết bị #{$this->id}");
    }

    protected function notificationMap(): array
    {
        return [
            'submitted' => [
                'title'    => 'Yêu cầu thuê thiết bị cần duyệt',
                'body'     => 'Yêu cầu thuê thiết bị "{name}" đang chờ duyệt.',
                'target'   => ['management', 'pm'],
                'tab'      => 'equipment',
                'priority' => 'high',
                'category' => 'workflow_approval',
            ],
            'approved_management' => [
                'title'    => 'BĐH đã duyệt thuê thiết bị',
                'body'     => 'Yêu cầu thuê thiết bị "{name}" đã được BĐH duyệt, chờ Kế toán xác nhận.',
                'target'   => ['creator', 'accountant', 'pm'],
                'tab'      => 'equipment',
                'priority' => 'medium',
                'category' => 'workflow_approval',
            ],
            'confirmed' => [
                'title'    => 'KT đã xác nhận hồ sơ thuê thiết bị',
                'body'     => 'Yêu cầu thuê thiết bị "{name}" đã được xác nhận hoàn tất.',
                'target'   => ['creator', 'pm'],
                'tab'      => 'equipment',
                'priority' => 'medium',
                'category' => 'status_change',
            ],
            'rejected' => [
                'title'    => 'Yêu cầu thuê thiết bị bị từ chối',
                'body'     => 'Yêu cầu thuê thiết bị "{name}" bị từ chối: {reason}',
                'target'   => ['creator', 'pm'],
                'tab'      => 'equipment',
                'priority' => 'high',
                'category' => 'workflow_approval',
            ],
        ];
    }
}
