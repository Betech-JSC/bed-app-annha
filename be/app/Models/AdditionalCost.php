<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Str;

use App\Traits\Approvable;
use App\Traits\Auditable;

class AdditionalCost extends Model
{
    use SoftDeletes, Approvable, Auditable;

    protected $fillable = [
        'uuid',
        'project_id',
        'defect_id',
        'task_id',
        'amount',
        'description',
        'status',
        'proposed_by',
        'approved_by',
        'approved_at',
        'rejected_reason',
        'paid_date',
        'actual_amount',
        'confirmed_by',
        'confirmed_at',
        'customer_paid_by',
        'customer_paid_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'actual_amount' => 'decimal:2',
        'approved_at' => 'datetime',
        'paid_date' => 'date',
        'confirmed_at' => 'datetime',
        'customer_paid_at' => 'datetime',
    ];

    protected $appends = [
        'is_approved',
        'is_pending',
    ];

    // ==================================================================
    // QUAN HỆ
    // ==================================================================

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function customerPaidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_paid_by');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function defect(): BelongsTo
    {
        return $this->belongsTo(Defect::class, 'defect_id');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(ProjectTask::class, 'task_id');
    }

    // ==================================================================
    // ACCESSOR
    // ==================================================================

    public function getIsApprovedAttribute(): bool
    {
        return in_array($this->status, ['approved', 'confirmed']); // Backward compatible
    }

    public function getIsPendingAttribute(): bool
    {
        return $this->status === 'pending' || $this->status === 'pending_approval'; // Backward compatible
    }

    // ==================================================================
    // METHODS
    // ==================================================================

    /**
     * Khách hàng đánh dấu đã thanh toán (upload chứng từ + nhập thông tin)
     */
    public function markAsPaidByCustomer(?User $user = null, ?string $paidDate = null, ?float $actualAmount = null): bool
    {
        if ($this->status !== 'pending') {
            return false;
        }

        $this->status = 'customer_paid';
        if ($paidDate) {
            $this->paid_date = $paidDate;
        } else {
            $this->paid_date = now()->toDateString();
        }
        
        // Nếu có số tiền thực tế khác với số tiền ban đầu
        if ($actualAmount !== null && floatval($actualAmount) > 0) {
            $this->actual_amount = $actualAmount;
        } else if (empty($this->actual_amount) || floatval($this->actual_amount) == 0) {
            $this->actual_amount = $this->amount;
        }

        if ($user) {
            $this->customer_paid_by = $user->id;
            $this->customer_paid_at = now();
        }
        
        return $this->save();
    }

    /**
     * Kế toán xác nhận đã nhận tiền (sau khi khách hàng đã thanh toán)
     */
    public function confirm(?User $user = null): bool
    {
        // Chỉ cho phép nếu khách hàng đã thanh toán
        if ($this->status !== 'customer_paid') {
            return false;
        }

        $this->status = 'confirmed';
        if ($user) {
            $this->confirmed_by = $user->id;
            $this->confirmed_at = now();
        }

        if (empty($this->actual_amount) || floatval($this->actual_amount) == 0) {
            $this->actual_amount = $this->amount;
        }
        if (empty($this->paid_date)) {
            $this->paid_date = now()->toDateString();
        }

        return $this->save();
    }

    /**
     * Duyệt chi phí phát sinh (backward compatible - giữ lại cho workflow cũ)
     */
    public function approve(?User $user = null): bool
    {
        // Nếu đang ở customer_paid, chuyển thành confirmed
        if ($this->status === 'customer_paid') {
            return $this->confirm($user);
        }

        // FIX BUG 5: Handle 'pending' status directly (from Approval Center)
        // Workflow: pending → approved (skip pending_approval intermediate step)
        if (in_array($this->status, ['pending', 'pending_approval'])) {
            $this->status = 'approved';
            if ($user) {
                $this->approved_by = $user->id;
            }
            $this->approved_at = now();
            return $this->save();
        }

        return false;
    }

    public function reject(string $reason, ?User $user = null): bool
    {
        $this->status = 'rejected';
        $this->rejected_reason = $reason;
        // FIX BUG 7: Record who rejected for audit trail
        if ($user) {
            $this->approved_by = $user->id;
            $this->approved_at = now();
        }
        return $this->save();
    }

    // ==================================================================
    // APPROVABLE OVERRIDES
    // ==================================================================

    protected function getApprovalSummary(): string
    {
        return "Chi phí phát sinh " . ($this->project ? $this->project->name : "dự án") . " - " . number_format($this->amount, 0, ',', '.') . "đ";
    }

    protected function getApprovalMetadata(): array
    {
        return [
            'project_name' => $this->project?->name,
            'project_code' => $this->project?->code,
            'amount' => $this->amount,
            'description' => $this->description,
            'type_label' => 'Chi phí phát sinh',
            'proposer' => $this->proposer?->name,
        ];
    }

    // ==================================================================
    // SCOPE
    // ==================================================================

    public function scopePending($query)
    {
        return $query->whereIn('status', ['pending', 'pending_approval']); // Backward compatible
    }

    public function scopeApproved($query)
    {
        return $query->whereIn('status', ['approved', 'confirmed']); // Backward compatible
    }

    /**
     * Đồng bộ hóa dữ liệu sang bản ghi Chi phí liên kết
     */
    public function syncToCostTable(): void
    {
        $costGroup = \App\Models\CostGroup::where('code', 'additional')
            ->orWhere('name', 'LIKE', '%Phát sinh%')
            ->first();

        if (!$costGroup) {
            $costGroup = \App\Models\CostGroup::where('code', 'CPK')
                ->orWhere('name', 'LIKE', '%Khác%')
                ->first();
        }

        $costGroupId = $costGroup?->id;

        $costStatus = match($this->status) {
            'pending', 'pending_approval' => 'pending_management_approval',
            'approved', 'confirmed', 'customer_paid' => 'approved',
            'rejected'                    => 'rejected',
            'cancelled'                   => 'cancelled',
            default                       => 'draft'
        };

        Cost::updateOrCreate(
            ['additional_cost_id' => $this->id],
            [
                'project_id'               => $this->project_id,
                'name'                     => "CP Phát sinh: " . ($this->description ?: "Không tên") . " (#" . $this->id . ")",
                'amount'                   => $this->amount ?? 0,
                'cost_date'                => $this->created_at ?: now(),
                'category'                 => 'other',
                'cost_group_id'            => $costGroupId,
                'expense_category'         => 'opex',
                'description'              => $this->description ?: "Đồng bộ từ phiếu chi phí phát sinh #" . ($this->uuid),
                'status'                   => $costStatus,
                'created_by'               => $this->proposed_by,
                'management_approved_by'   => $this->approved_by,
                'management_approved_at'   => $this->approved_at,
                'accountant_approved_by'   => $this->confirmed_by,
                'accountant_approved_at'   => $this->confirmed_at,
                'rejected_reason'          => $this->rejected_reason,
            ]
        );
    }

    // ==================================================================
    // BOOT
    // ==================================================================

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($cost) {
            if (empty($cost->uuid)) {
                $cost->uuid = Str::uuid();
            }
        });

        // Không đồng bộ sang bảng costs vì phát sinh hợp đồng thuộc doanh thu dự án, không phải chi phí đầu vào

        static::deleted(function ($model) {
            Cost::withoutGlobalScopes()->where('additional_cost_id', $model->id)->delete();
        });
    }
}
