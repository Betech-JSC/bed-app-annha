<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Str;

use App\Traits\NotifiesUsers;
use App\Traits\HasAutoCode;
use App\Traits\Approvable;

class ProjectPayment extends Model
{
    use NotifiesUsers, HasAutoCode, Approvable;

    public function getCodeColumn(): string
    {
        return 'payment_number';
    }
    protected $fillable = [
        'uuid',
        'project_id',
        'contract_id',
        'payment_number',
        'amount',
        'notes',
        'due_date',
        'paid_date',
        'status',
        'confirmed_by',
        'confirmed_at',
        'customer_approved_by',
        'customer_approved_at',
        'payment_proof_uploaded_at',
        'reminder_sent_at',
        'reminder_count',
        'actual_amount',
        'rejected_reason',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'due_date' => 'date',
        'paid_date' => 'date',
        'confirmed_at' => 'datetime',
        'customer_approved_at' => 'datetime',
        'payment_proof_uploaded_at' => 'datetime',
        'reminder_sent_at' => 'datetime',
        'reminder_count' => 'integer',
    ];

    protected $appends = [
        'is_overdue',
        'is_paid',
    ];

    // ==================================================================
    // QUAN HỆ
    // ==================================================================

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function customerApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_approved_by');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    // ==================================================================
    // ACCESSOR
    // ==================================================================

    public function getIsOverdueAttribute(): bool
    {
        return $this->status === 'overdue' || (in_array($this->status, ['draft', 'pending']) && $this->due_date < now()->toDateString());
    }

    public function getIsPaidAttribute(): bool
    {
        return in_array($this->status, ['customer_paid', 'confirmed', 'paid']); // customer_paid = đã thanh toán, chờ kế toán xác nhận
    }

    // ==================================================================
    // METHODS
    // ==================================================================

    /**
     * Gửi yêu cầu thanh toán cho khách hàng duyệt (Nhân viên thực hiện)
     */
    public function submit(): bool
    {
        if (!in_array($this->status, ['draft', 'pending', 'overdue'])) {
            return false;
        }

        $this->status = 'customer_pending_approval';
        return $this->save();
    }

    /**
     * Khách hàng duyệt thanh toán (sau khi upload hình xác nhận)
     */
    public function approveByCustomer(?User $user = null): bool
    {
        if ($this->status !== 'customer_pending_approval') {
            return false;
        }

        $this->status = 'customer_approved';
        if ($user) {
            $this->customer_approved_by = $user->id;
            $this->customer_approved_at = now();
        }
        return $this->save();
    }

    /**
     * Kế toán xác nhận thanh toán (sau khi khách hàng đã thanh toán)
     */
    public function markAsPaid(?User $user = null): bool
    {
        // Chỉ cho phép nếu khách hàng đã thanh toán
        if ($this->status !== 'customer_paid') {
            return false;
        }

        // Copy customer's original files as confirmation receipt files ('after' files) ONLY if no 'after' files exist
        $hasAfterAttachments = $this->attachments()->where('description', 'after')->exists();
        if (!$hasAfterAttachments) {
            $originalAttachments = $this->attachments()
                ->where(function($query) {
                    $query->where('description', '!=', 'after')
                          ->orWhereNull('description');
                })->get();

            foreach ($originalAttachments as $att) {
                $exists = $this->attachments()
                    ->where('description', 'after')
                    ->where('file_path', $att->file_path)
                    ->exists();
                if (!$exists) {
                    $newAtt = $att->replicate();
                    $newAtt->description = 'after';
                    $newAtt->save();
                }
            }
        }

        $this->status = 'paid';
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
     * Khách hàng đánh dấu đã thanh toán (upload chứng từ + nhập thông tin)
     */
    public function markAsPaidByCustomer(?User $user = null, ?string $paidDate = null, ?float $actualAmount = null): bool
    {
        // Only allow marking as paid after customer has been notified and approved
        if (!in_array($this->status, ['customer_pending_approval', 'customer_approved'])) {
            return false;
        }

        $this->status = 'customer_paid';
        if ($paidDate) {
            $this->paid_date = $paidDate;
        } else {
            $this->paid_date = now()->toDateString();
        }
        
        // Nếu có số tiền thực tế khác với số tiền ban đầu, lưu vào notes và cập nhật column thực tế
        if ($actualAmount !== null && floatval($actualAmount) > 0) {
            $this->actual_amount = $actualAmount;
            if ($actualAmount != $this->amount) {
                $this->notes = ($this->notes ? $this->notes . "\n" : '') . 
                    "Số tiền thực tế: " . number_format($actualAmount, 0, ',', '.') . " VND";
            }
        } else if (empty($this->actual_amount) || floatval($this->actual_amount) == 0) {
            $this->actual_amount = $this->amount;
        }

        if ($user) {
            $this->customer_approved_by = $user->id;
            $this->customer_approved_at = now();
        }
        $this->payment_proof_uploaded_at = now();
        
        return $this->save();
    }

    /**
     * Đánh dấu đã upload hình xác nhận chuyển khoản
     */
    public function markPaymentProofUploaded(): bool
    {
        if (in_array($this->status, ['draft', 'pending'])) {
            $this->status = 'customer_pending_approval';
            $this->payment_proof_uploaded_at = now();
            return $this->save();
        }
        return false;
    }

    public function markAsOverdue(): bool
    {
        if (in_array($this->status, ['draft', 'pending']) && $this->due_date < now()->toDateString()) {
            $this->status = 'overdue';
            return $this->save();
        }
        return false;
    }

    public function incrementReminder(): bool
    {
        $this->reminder_count++;
        $this->reminder_sent_at = now();
        return $this->save();
    }

    // ==================================================================
    // APPROVABLE OVERRIDES
    // ==================================================================

    public function isPendingApproval(): bool
    {
        return in_array($this->status, ['customer_pending_approval', 'customer_paid', 'pending_management_revert']);
    }

    public function getApprovalResolvedStatus(): string
    {
        if (in_array($this->status, ['customer_approved', 'confirmed', 'paid'])) {
            return 'approved';
        }
        if (in_array($this->status, ['rejected', 'customer_rejected'])) {
            return 'rejected';
        }
        return 'done';
    }

    protected function getApprovalSummary(): string
    {
        return "Yêu cầu thanh toán " . ($this->project ? $this->project->name : "dự án") . " - Đợt " . $this->payment_number;
    }

    protected function getApprovalMetadata(): array
    {
        return [
            'project_name' => $this->project?->name,
            'project_code' => $this->project?->code,
            'amount' => $this->amount,
            'actual_amount' => $this->actual_amount,
            'payment_number' => $this->payment_number,
            'due_date' => $this->due_date?->format('d/m/Y'),
            'notes' => $this->notes,
            'type_label' => 'Thanh toán dự án',
        ];
    }

    // ==================================================================
    // SCOPE
    // ==================================================================

    public function scopePending($query)
    {
        return $query->whereIn('status', ['draft', 'pending']);
    }

    public function scopeOverdue($query)
    {
        return $query->where('status', 'overdue')
            ->orWhere(function ($q) {
                $q->whereIn('status', ['draft', 'pending'])
                    ->where('due_date', '<', now()->toDateString());
            });
    }

    public function scopeDueSoon($query, $days = 7)
    {
        return $query->whereIn('status', ['draft', 'pending'])
            ->whereBetween('due_date', [now()->toDateString(), now()->addDays($days)->toDateString()]);
    }

    // ==================================================================
    // BOOT
    // ==================================================================

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($payment) {
            if (empty($payment->uuid)) {
                $payment->uuid = Str::uuid();
            }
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
        return "Đợt #{$this->payment_number}";
    }

    protected function notificationMap(): array
    {
        return [
            'proof_uploaded' => [
                'title'    => 'Hình xác nhận thanh toán',
                'body'     => 'Hình xác nhận thanh toán {name} đã được upload, chờ KH duyệt.',
                'target'   => ['customer', 'pm'],
                'tab'      => 'payments',
                'priority' => 'high',
                'category' => 'workflow_approval',
            ],
            'customer_approved' => [
                'title'    => 'KH đã duyệt thanh toán',
                'body'     => 'Thanh toán {name} đã được KH duyệt.',
                'target'   => ['pm', 'accountant'],
                'tab'      => 'payments',
                'priority' => 'medium',
                'category' => 'status_change',
            ],
            'customer_rejected' => [
                'title'    => 'KH từ chối thanh toán',
                'body'     => 'Thanh toán {name} bị KH từ chối: {reason}',
                'target'   => ['pm', 'accountant'],
                'tab'      => 'payments',
                'priority' => 'high',
                'category' => 'workflow_approval',
            ],
            'paid' => [
                'title'    => 'Kế toán xác nhận thanh toán',
                'body'     => 'Thanh toán {name} đã được kế toán xác nhận.',
                'target'   => ['pm', 'customer'],
                'tab'      => 'payments',
                'priority' => 'medium',
                'category' => 'status_change',
            ],
            'customer_paid' => [
                'title'    => 'KH đã thanh toán',
                'body'     => 'KH đã thanh toán {name}, chờ KT xác nhận.',
                'target'   => ['pm', 'accountant'],
                'tab'      => 'payments',
                'priority' => 'high',
                'category' => 'workflow_approval',
            ],
        ];
    }
}
