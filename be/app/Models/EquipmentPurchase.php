<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Str;

class EquipmentPurchase extends Model
{
    use \App\Traits\Approvable, \App\Traits\NotifiesUsers;

    protected $fillable = [
        'uuid', 'project_id', 'supplier_id', 'purchase_date', 'total_amount', 'expense_category', 'status', 'rejection_reason',
        'notes', 'created_by', 'approved_by', 'approved_at',
        'confirmed_by', 'confirmed_at',
    ];

    protected $casts = [
        'total_amount' => 'decimal:2',
        'purchase_date'=> 'date',
        'approved_at'  => 'datetime',
        'confirmed_at' => 'datetime',
    ];

    // ─── Relationships ───
    public function project(): BelongsTo { return $this->belongsTo(Project::class); }
    public function supplier(): BelongsTo { return $this->belongsTo(Supplier::class); }
    public function items(): HasMany { return $this->hasMany(EquipmentPurchaseItem::class, 'purchase_id'); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function approver(): BelongsTo { return $this->belongsTo(User::class, 'approved_by'); }
    public function confirmer(): BelongsTo { return $this->belongsTo(User::class, 'confirmed_by'); }
    public function attachments(): MorphMany { return $this->morphMany(Attachment::class, 'attachable'); }

    const STATUS_LABELS = [
        'draft'                     => 'Nháp',
        'pending_management'        => 'Chờ BĐH duyệt',
        'pending_accountant'        => 'Chờ Kế toán',
        'pending_management_revert' => 'Chờ BĐH duyệt hiệu chỉnh',
        'completed'                 => 'Hoàn tất',
        'rejected'                  => 'Từ chối',
    ];

    /**
     * Tính lại tổng tiền từ items
     */
    public function recalculateTotal(): void
    {
        $this->update([
            'total_amount' => $this->items()->sum('total_price'),
        ]);
    }

    public function isPendingApproval(): bool
    {
        return in_array($this->status, ['pending_management', 'pending_accountant', 'pending_management_revert']);
    }

    /**
     * Đồng bộ hóa dữ liệu sang bản ghi Chi phí liên kết
     */
    public function syncToCostTable(): void
    {
        $costGroupId = \App\Models\CostGroup::whereIn('code', ['TBMM', 'equipment', 'TB'])
            ->orWhere('name', 'LIKE', '%Thiết bị%')
            ->value('id');

        $costStatus = match($this->status) {
            'draft'                     => 'draft',
            'pending_management'        => 'pending_management_approval',
            'pending_accountant'        => 'pending_accountant_approval',
            'pending_management_revert' => 'pending_management_revert',
            'completed'                 => 'approved',
            'rejected'                  => 'rejected',
            default                     => 'draft'
        };

        $itemNames = $this->items()->pluck('name')->implode(', ');
        if ($itemNames) {
            if (strlen($itemNames) > 100) {
                $itemNames = substr($itemNames, 0, 97) . '...';
            }
            $costName = "Mua thiết bị: {$itemNames}";
        } else {
            $costName = "Mua thiết bị mới #" . ($this->id);
        }

        $cost = Cost::updateOrCreate(
            ['equipment_purchase_id' => $this->id],
            [
                'project_id'               => $this->project_id,
                'supplier_id'              => $this->supplier_id,
                'name'                     => $costName,
                'amount'                   => $this->total_amount ?? 0,
                'cost_date'                => $this->purchase_date ?: $this->created_at ?: now(),
                'category'                 => 'equipment',
                'cost_group_id'            => $costGroupId,
                'expense_category'         => $this->expense_category ?: 'capex',
                'description'              => $this->notes ?: "Đồng bộ từ phiếu mua thiết bị #" . ($this->uuid),
                'status'                   => $costStatus,
                'created_by'               => $this->created_by,
                'management_approved_by'   => $this->approved_by,
                'management_approved_at'   => $this->approved_at,
                'accountant_approved_by'   => $this->confirmed_by,
                'accountant_approved_at'   => $this->confirmed_at,
                'rejected_reason'          => $this->rejection_reason,
            ]
        );

        // Synchronize attachments to the Cost record
        if ($this->attachments()->count() > 0) {
            foreach ($this->attachments as $att) {
                $exists = $cost->attachments()
                    ->where('original_name', $att->original_name)
                    ->where('file_size', $att->file_size)
                    ->exists();

                if (!$exists) {
                    $cost->attachments()->create([
                        'file_path'     => $att->file_path,
                        'file_name'     => $att->file_name,
                        'original_name' => $att->original_name,
                        'file_url'      => $att->file_url,
                        'mime_type'     => $att->mime_type,
                        'file_size'     => $att->file_size,
                        'description'   => $att->description ?: 'sync_from_purchase',
                        'type'          => $att->type,
                        'uploaded_by'   => $att->uploaded_by,
                    ]);
                }
            }
        }
    }

    protected static function boot()
    {
        parent::boot();
        static::creating(function ($model) {
            $model->uuid = $model->uuid ?: Str::uuid();
        });

        static::saved(function ($model) {
            $model->syncToCostTable();
        });

        static::deleted(function ($model) {
            Cost::where('equipment_purchase_id', $model->id)->delete();
            Equipment::where('notes', 'like', "Nhập từ phiếu mua #{$model->id}%")->forceDelete();
        });
    }

    protected function getApprovalSummary(): string
    {
        return "Yêu cầu mua thiết bị mới" . ($this->project ? " [Dự án: " . $this->project->name . "]" : "") . " - Tổng: " . number_format($this->total_amount, 0, ',', '.') . "đ";
    }

    protected function getApprovalMetadata(): array
    {
        return [
            'project_name' => $this->project?->name,
            'total_amount' => $this->total_amount,
            'items_count' => $this->items()->count(),
            'notes' => $this->notes,
            'type_label' => 'Mua thiết bị',
        ];
    }

    // ───── Notification Helpers (NotifiesUsers) ─────
    public function getNotificationProject(): ?\App\Models\Project { return $this->project; }
    public function getNotificationLabel(): string { return "mua thiết bị mới #" . $this->id; }

    protected function notificationMap(): array
    {
        return [
            'submitted' => [
                'title'    => 'Yêu cầu mua thiết bị mới cần duyệt',
                'body'     => 'Yêu cầu mua thiết bị cho dự án "{project}" đang chờ duyệt.',
                'target'   => ['management', 'pm'],
                'tab'      => 'equipment',
                'priority' => 'high',
                'category' => 'workflow_approval',
            ],
            'approved_management' => [
                'title'    => 'BĐH đã duyệt mua thiết bị',
                'body'     => 'Yêu cầu mua thiết bị cho dự án "{project}" đã được BĐH duyệt, chờ Kế toán xác nhận.',
                'target'   => ['creator', 'accountant', 'pm'],
                'tab'      => 'equipment',
                'priority' => 'medium',
                'category' => 'workflow_approval',
            ],
            'completed' => [
                'title'    => 'KT đã xác nhận mua thiết bị',
                'body'     => 'Yêu cầu mua thiết bị cho dự án "{project}" đã được xác nhận hoàn tất.',
                'target'   => ['creator', 'pm'],
                'tab'      => 'equipment',
                'priority' => 'medium',
                'category' => 'status_change',
            ],
            'rejected' => [
                'title'    => 'Yêu cầu mua thiết bị bị từ chối',
                'body'     => 'Yêu cầu mua thiết bị cho dự án "{project}" bị từ chối: {reason}',
                'target'   => ['creator', 'pm'],
                'tab'      => 'equipment',
                'priority' => 'high',
                'category' => 'workflow_approval',
            ],
        ];
    }
}
