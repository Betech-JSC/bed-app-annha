<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

use App\Traits\NotifiesUsers;
use App\Traits\Approvable;
use App\Traits\Auditable;

class Cost extends Model
{
    use SoftDeletes, NotifiesUsers, Approvable, Auditable;

    protected $fillable = [
        'uuid',
        'project_id',
        'supplier_id', // Nhà cung cấp
        'task_id',
        'acceptance_stage_id',
        'category',
        'cost_group_id',
        'expense_category',
        'budget_item_id',
        'payroll_id',
        'subcontractor_id',
        'subcontractor_payment_id',
        'input_invoice_id',
        'receipt_id',
        'material_id',
        'material_bill_id',
        'equipment_purchase_id',
        'equipment_id', // Liên kết mua thiết bị
        'equipment_rental_id',
        'additional_cost_id',
        'equipment_allocation_id',
        'attendance_id',
        'quantity',
        'unit',
        'name',
        'amount',
        'description',
        'cost_date',
        'status',
        'created_by',
        'management_approved_by',
        'management_approved_at',
        'accountant_approved_by',
        'accountant_approved_at',
        'rejected_reason',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'quantity' => 'decimal:2',
        'cost_date' => 'date',
        'management_approved_at' => 'datetime',
        'accountant_approved_at' => 'datetime',
    ];

    protected $appends = [
        'is_approved',
        'is_pending',
        'category_label',
    ];

    // ==================================================================
    // QUAN HỆ
    // ==================================================================

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class, 'equipment_id');
    }

    /**
     * Check if this is a company cost (not tied to any project)
     */
    public function isCompanyCost(): bool
    {
        return is_null($this->project_id);
    }

    /**
     * Check if this is a project cost
     */
    public function isProjectCost(): bool
    {
        return $this->project_id !== null;
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function managementApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'management_approved_by');
    }

    public function accountantApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accountant_approved_by');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function costGroup(): BelongsTo
    {
        return $this->belongsTo(CostGroup::class, 'cost_group_id');
    }

    public function budgetItem(): BelongsTo
    {
        return $this->belongsTo(BudgetItem::class, 'budget_item_id');
    }

    // Payroll relationship removed - HR module deleted

    public function subcontractor(): BelongsTo
    {
        return $this->belongsTo(Subcontractor::class, 'subcontractor_id');
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_id');
    }

    public function materialTransactions(): HasMany
    {
        return $this->hasMany(MaterialTransaction::class, 'cost_id');
    }

    public function equipmentAllocation(): BelongsTo
    {
        return $this->belongsTo(EquipmentAllocation::class, 'equipment_allocation_id');
    }

    public function attendance(): BelongsTo
    {
        return $this->belongsTo(Attendance::class, 'attendance_id');
    }

    public function equipmentRental(): BelongsTo
    {
        return $this->belongsTo(EquipmentRental::class, 'equipment_rental_id');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(ProjectTask::class, 'task_id');
    }

    public function acceptanceStage(): BelongsTo
    {
        return $this->belongsTo(AcceptanceStage::class, 'acceptance_stage_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function materialBill(): BelongsTo
    {
        return $this->belongsTo(MaterialBill::class, 'material_bill_id');
    }

    public function inputInvoice(): BelongsTo
    {
        return $this->belongsTo(InputInvoice::class, 'input_invoice_id');
    }

    public function subcontractorPayment(): BelongsTo
    {
        return $this->belongsTo(SubcontractorPayment::class, 'subcontractor_payment_id');
    }

    public function additionalCost(): BelongsTo
    {
        return $this->belongsTo(AdditionalCost::class, 'additional_cost_id');
    }

    // ==================================================================
    // ACCESSOR
    // ==================================================================

    /**
     * Get combined attachments from the cost itself and its linked parent entities (MaterialBill, SubcontractorPayment, etc.)
     */
    public function getAttachmentsAttribute()
    {
        $ownAttachments = $this->relationLoaded('attachments') 
            ? $this->getRelation('attachments') 
            : $this->attachments()->get();

        $parentAttachments = collect([]);

        // 1. Linked Material Bill
        if ($this->material_bill_id) {
            $bill = $this->relationLoaded('materialBill') ? $this->getRelation('materialBill') : $this->materialBill;
            if ($bill) {
                $parentAttachments = $parentAttachments->concat(
                    $bill->relationLoaded('attachments') ? $bill->getRelation('attachments') : $bill->attachments()->get()
                );
            }
        }

        // 2. Linked Subcontractor Payment
        if ($this->subcontractor_payment_id) {
            $subPay = $this->relationLoaded('subcontractorPayment') ? $this->getRelation('subcontractorPayment') : $this->subcontractorPayment;
            if ($subPay) {
                $parentAttachments = $parentAttachments->concat(
                    $subPay->relationLoaded('attachments') ? $subPay->getRelation('attachments') : $subPay->attachments()->get()
                );
            }
        }

        // 3. Linked Additional Cost
        if ($this->additional_cost_id) {
            $addCost = $this->relationLoaded('additionalCost') ? $this->getRelation('additionalCost') : $this->additionalCost;
            if ($addCost) {
                $parentAttachments = $parentAttachments->concat(
                    $addCost->relationLoaded('attachments') ? $addCost->getRelation('attachments') : $addCost->attachments()->get()
                );
            }
        }

        // 4. Linked Equipment Rental
        if ($this->equipment_rental_id) {
            $rental = $this->relationLoaded('equipmentRental') ? $this->getRelation('equipmentRental') : $this->equipmentRental;
            if ($rental) {
                $parentAttachments = $parentAttachments->concat(
                    $rental->relationLoaded('attachments') ? $rental->getRelation('attachments') : $rental->attachments()->get()
                );
            }
        }

        // 5. Linked Input Invoice (for company costs)
        if ($this->input_invoice_id) {
            $invoice = $this->relationLoaded('inputInvoice') ? $this->getRelation('inputInvoice') : $this->inputInvoice;
            if ($invoice) {
                $parentAttachments = $parentAttachments->concat(
                    $invoice->relationLoaded('attachments') ? $invoice->getRelation('attachments') : $invoice->attachments()->get()
                );
            }
        }

        // Return combined list without duplicates
        return $ownAttachments->concat($parentAttachments)->unique('id')->values();
    }

    /**
     * Check if this cost has any attachments — either its own or from linked parent entities.
     * Used for validation before submitting/approving to avoid false negatives
     * when attachments are stored on the parent (MaterialBill, SubcontractorPayment, etc.)
     */
    public function hasAnyAttachments(): bool
    {
        // 1. Own attachments
        if ($this->attachments()->count() > 0) {
            return true;
        }

        // 2. Linked Material Bill
        if ($this->material_bill_id) {
            $bill = $this->materialBill;
            if ($bill && $bill->attachments()->count() > 0) {
                return true;
            }
        }

        // 3. Linked Subcontractor Payment
        if ($this->subcontractor_payment_id) {
            $subPay = $this->subcontractorPayment;
            if ($subPay && $subPay->attachments()->count() > 0) {
                return true;
            }
        }

        // 4. Linked Additional Cost
        if ($this->additional_cost_id) {
            $addCost = $this->additionalCost;
            if ($addCost && $addCost->attachments()->count() > 0) {
                return true;
            }
        }

        // 5. Linked Equipment Rental
        if ($this->equipment_rental_id) {
            $rental = $this->equipmentRental;
            if ($rental && $rental->attachments()->count() > 0) {
                return true;
            }
        }

        // 6. Linked Input Invoice
        if ($this->input_invoice_id) {
            $invoice = $this->inputInvoice;
            if ($invoice && $invoice->attachments()->count() > 0) {
                return true;
            }
        }

        return false;
    }

    public function getIsApprovedAttribute(): bool
    {
        return $this->status === 'approved';
    }

    public function getIsPendingAttribute(): bool
    {
        return in_array($this->status, [
            'pending_management_approval',
            'pending_accountant_approval',
            'pending_management_revert'
        ]);
    }

    public function getCategoryLabelAttribute(): string
    {
        // Always try to get from CostGroup relationship first
        if ($this->costGroup) {
            return $this->costGroup->name;
        }

        // Return the raw category if it's not mapped to a group, or 'Khác' as final fallback
        return $this->category ?? 'Khác';
    }

    public function toArray()
    {
        $array = parent::toArray();
        $array['attachments'] = $this->attachments->toArray();
        return $array;
    }

    /**
     * Get system categories dynamically from the database.
     * These are groups that the system recognizes for special filtering logic.
     */
    public static function getSystemCategories(): array
    {
        return \App\Models\CostGroup::active()
            ->whereIn('code', ['labor', 'construction_materials', 'equipment', 'subcontractor', 'other'])
            ->get(['id', 'name', 'code'])
            ->map(function($group) {
                // Prefix ID with underscore for frontend logic compatibility if needed
                // or just return the DB data. Show.vue uses underscores for system groups.
                $prefixMap = [
                    'labor' => '_labor',
                    'construction_materials' => '_vatlieu',
                    'equipment' => '_thietbi',
                    'subcontractor' => '_ntp',
                    'other' => '_other'
                ];
                
                return [
                    'id' => $prefixMap[$group->code] ?? $group->id,
                    'name' => $group->name,
                    'db_id' => $group->id
                ];
            })
            ->toArray();
    }

    // ==================================================================
    // METHODS
    // ==================================================================

    /**
     * Submit để Ban điều hành duyệt (từ draft)
     */
    public function submitForManagementApproval(): bool
    {
        if ($this->status !== 'draft') {
            return false;
        }

        $this->status = 'pending_management_approval';
        return $this->save();
    }

    /**
     * Ban điều hành duyệt
     */
    public function approveByManagement(?User $user = null): bool
    {
        if ($this->status !== 'pending_management_approval') {
            return false;
        }

        $this->status = 'pending_accountant_approval';
        if ($user) {
            $this->management_approved_by = $user->id;
            $this->management_approved_at = now();
        }
        return $this->save();
    }

    /**
     * Kế toán xác nhận (final approval)
     */
    public function approveByAccountant(?User $user = null): bool
    {
        if ($this->status !== 'pending_accountant_approval') {
            return false;
        }

        $this->status = 'approved';
        if ($user) {
            $this->accountant_approved_by = $user->id;
            $this->accountant_approved_at = now();
        }
        $saved = $this->save();
        
        // Side effects are now triggered in the saved hook via triggerApprovalSideEffects
        
        return $saved;
    }

    /**
     * Trigger side effects when cost is approved
     */
    public function triggerApprovalSideEffects(): void
    {
        // 1. Cập nhật trạng thái và tiến độ của nhà thầu phụ nếu có
        if ($this->subcontractor_id) {
            $this->updateSubcontractorStatus();
        }

        // 2. Tự động tạo MaterialTransaction nếu Cost có material_id
        if ($this->material_id) {
            $inventoryService = app(\App\Services\MaterialInventoryService::class);
            $inventoryService->createTransactionFromCost($this);
        }

        // 3. Cập nhật actual_amount trong BudgetItem
        if ($this->project_id) {
            $this->updateBudgetItems();
        }
    }

    /**
     * Cập nhật trạng thái và tiến độ của nhà thầu phụ khi chi phí được duyệt
     */
    protected function updateSubcontractorStatus(): void
    {
        if (!$this->subcontractor_id) {
            return;
        }

        $subcontractor = $this->subcontractor;
        if (!$subcontractor) {
            return;
        }

        // Tính tổng số tiền đã thanh toán từ các chi phí đã được duyệt
        $totalPaidFromCosts = Cost::where('subcontractor_id', $subcontractor->id)
            ->where('status', 'approved')
            ->sum('amount');

        // Cập nhật total_paid
        $subcontractor->total_paid = $totalPaidFromCosts;

        // Cập nhật payment_status dựa trên total_paid
        if ($subcontractor->total_paid >= $subcontractor->total_quote) {
            $subcontractor->payment_status = 'completed';
        } elseif ($subcontractor->total_paid > 0) {
            $subcontractor->payment_status = 'partial';
        } else {
            $subcontractor->payment_status = 'pending';
        }

        // Cập nhật progress_status
        // Nếu chưa có progress_status hoặc đang ở not_started, chuyển sang in_progress khi có chi phí được duyệt
        if ($subcontractor->progress_status === 'not_started' || !$subcontractor->progress_status) {
            $subcontractor->progress_status = 'in_progress';
        }

        // Nếu đã thanh toán đủ (>= 100%), có thể đánh dấu là completed
        // Nhưng cần kiểm tra thêm progress_end_date để chắc chắn
        if ($subcontractor->payment_status === 'completed' && 
            $subcontractor->progress_status !== 'completed' &&
            $subcontractor->progress_end_date && 
            now()->toDateString() >= $subcontractor->progress_end_date->toDateString()) {
            $subcontractor->progress_status = 'completed';
        }

        $subcontractor->save();
    }

    /**
     * Cập nhật actual_amount trong BudgetItem khi chi phí được xác nhận
     */
    protected function updateBudgetItems(): void
    {
        if (!$this->project_id) {
            return;
        }

        $project = $this->project;
        if (!$project) {
            return;
        }

        // Sử dụng BudgetSyncService để đồng bộ budget
        $syncService = app(\App\Services\BudgetSyncService::class);
        $syncService->syncProjectBudgets($project);
    }

    /**
     * Từ chối (có thể từ bất kỳ bước nào)
     */
    public function reject(string $reason, ?User $user = null): bool
    {
        $wasApproved = $this->status === 'approved';
        
        $this->status = 'rejected';
        $this->rejected_reason = $reason;

        // Xác định ai từ chối dựa trên status hiện tại
        if ($this->getOriginal('status') === 'pending_management_approval') {
            if ($user) {
                $this->management_approved_by = $user->id;
                $this->management_approved_at = now();
            }
        } elseif ($this->getOriginal('status') === 'pending_accountant_approval') {
            if ($user) {
                $this->accountant_approved_by = $user->id;
                $this->accountant_approved_at = now();
            }
        }

        $saved = $this->save();
        
        // Nếu chi phí trước đó đã được approved và có subcontractor_id, cần tính lại total_paid
        if ($saved && $wasApproved && $this->subcontractor_id) {
            $this->updateSubcontractorStatus();
        }

        // Xóa MaterialTransaction nếu Cost bị reject và đã có transaction
        if ($saved && $wasApproved && $this->material_id) {
            $inventoryService = app(\App\Services\MaterialInventoryService::class);
            $inventoryService->deleteTransactionFromCost($this);
        }

        // Cập nhật lại budget items khi cost bị reject sau khi đã được approve
        if ($saved && $wasApproved) {
            $this->updateBudgetItems();
        }
        
        return $saved;
    }

    /**
     * Determine if this Cost should trigger an approval record.
     * We exclude costs that are mirrors of other approvable entities
     * (MaterialBill, SubcontractorPayment, EquipmentPurchase, etc.)
     * because those parents handle their own approval workflow.
     */
    public function isPendingApproval(): bool
    {
        // If this cost is linked to a parent entity that has its own approval flow, 
        // we return false to prevent duplication in the Approvals table.
        if ($this->material_bill_id || 
            $this->subcontractor_payment_id || 
            $this->equipment_id || 
            $this->equipment_rental_id ||
            $this->additional_cost_id ||
            $this->equipment_purchase_id) {
            return false;
        }

        return $this->getModelStatusValue() === 'pending_management_approval' || 
               $this->getModelStatusValue() === 'pending_accountant_approval' ||
               $this->getModelStatusValue() === 'pending_management_revert';
    }

    // ==================================================================
    // APPROVABLE OVERRIDES
    // ==================================================================

    protected function getApprovalSummary(): string
    {
        $prefix = $this->project_id ? "Chi phí dự án - " : "Chi phí công ty - ";
        return $prefix . ($this->name ?? "Không có tiêu đề") . " (" . number_format($this->amount, 0, ',', '.') . "đ)";
    }

    protected function getApprovalMetadata(): array
    {
        return [
            'project_name' => $this->project?->name ?? 'Chi phí công ty',
            'project_code' => $this->project?->code,
            'amount' => $this->amount,
            'category' => $this->costGroup?->name ?? $this->category,
            'name' => $this->name,
            'cost_date' => $this->cost_date?->format('d/m/Y'),
            'description' => $this->description,
            'type_label' => $this->project_id ? 'Chi phí dự án' : 'Chi phí công ty',
            'creator' => $this->creator?->name,
        ];
    }

    // ==================================================================
    // SCOPE
    // ==================================================================

    public function scopeByCategory($query, string $category)
    {
        return $query->where('category', $category);
    }

    public function scopeApproved($query)
    {
        return $query->where('status', 'approved');
    }

    public function scopePending($query)
    {
        return $query->whereIn('status', [
            'pending_management_approval',
            'pending_accountant_approval',
            'pending_management_revert'
        ]);
    }

    public function scopeDraft($query)
    {
        return $query->where('status', 'draft');
    }

    /**
     * Scope for company costs (costs not tied to any project)
     */
    public function scopeCompanyCosts($query)
    {
        return $query->whereNull('project_id');
    }

    /**
     * Scope for project costs (costs tied to a project)
     */
    public function scopeProjectCosts($query)
    {
        return $query->whereNotNull('project_id');
    }

    // ==================================================================
    // BOOT
    // ==================================================================

    protected static function boot()
    {
        parent::boot();

        // Loại trừ các bản ghi phát sinh hợp đồng cũ khỏi mọi truy vấn chi phí (vì thuộc doanh thu)
        static::addGlobalScope('exclude_additional_costs', function ($builder) {
            $builder->whereNull($builder->qualifyColumn('additional_cost_id'));
        });

        static::creating(function ($cost) {
            if (empty($cost->uuid)) {
                $cost->uuid = (string) Str::uuid();
            }
        });

        static::saved(function ($cost) {
            // Cập nhật budget và side effects khi trạng thái thay đổi
            if ($cost->wasChanged('status') || ($cost->wasRecentlyCreated && $cost->status === 'approved')) {
                if ($cost->status === 'approved') {
                    $cost->triggerApprovalSideEffects();
                } elseif ($cost->getOriginal('status') === 'approved') {
                    // Reverted or rejected from approved status - clean up side effects
                    if ($cost->subcontractor_id) {
                        $cost->updateSubcontractorStatus();
                    }
                    if ($cost->material_id || $cost->material_bill_id) {
                        $inventoryService = app(\App\Services\MaterialInventoryService::class);
                        $inventoryService->deleteTransactionFromCost($cost);
                    }
                    if ($cost->project_id) {
                        $cost->updateBudgetItems();
                    }
                }
            } elseif ($cost->project_id && $cost->wasChanged('amount')) {
                $cost->updateBudgetItems();
            }

            // Đồng bộ trạng thái về Phiếu vật tư nếu có liên kết
            if ($cost->material_bill_id) {
                $cost->syncToMaterialBill();
            }

            // Đồng bộ trạng thái về Phiếu thanh toán thầu phụ nếu có liên kết
            if ($cost->subcontractor_payment_id) {
                $cost->syncToSubcontractorPayment();
            }

            // Ngắt đồng bộ ngược về AdditionalCost vì hai luồng Chi phí và Phát sinh hợp đồng tách biệt hoàn toàn

            // Recalculate Supplier Financials if supplier_id is set
            if ($cost->supplier_id) {
                $cost->supplier->recalculateFinancials();
            }
            if ($cost->wasChanged('supplier_id') && $cost->getOriginal('supplier_id')) {
                $oldSupplier = \App\Models\Supplier::find($cost->getOriginal('supplier_id'));
                if ($oldSupplier) {
                    $oldSupplier->recalculateFinancials();
                }
            }
        });

        static::deleted(function ($cost) {
            if ($cost->status === 'approved') {
                if ($cost->subcontractor_id) {
                    $cost->updateSubcontractorStatus();
                }
                if ($cost->material_id || $cost->material_bill_id) {
                    $inventoryService = app(\App\Services\MaterialInventoryService::class);
                    $inventoryService->deleteTransactionFromCost($cost);
                }
                if ($cost->project_id) {
                    $cost->updateBudgetItems();
                }
            }
            if ($cost->supplier_id) {
                $cost->supplier->recalculateFinancials();
            }
        });
    }

    /**
     * Đồng bộ trạng thái và các tác vụ liên quan khi Cost thay đổi trạng thái
     */
    public function syncToMaterialBill(): void
    {
        $bill = $this->materialBill;
        if (!$bill) return;

        $newBillStatus = match ($this->status) {
            'approved' => 'approved',
            'pending_management_approval' => 'pending_management',
            'pending_accountant_approval' => 'pending_accountant',
            'pending_management_revert' => 'pending_management_revert',
            'rejected' => 'rejected',
            'cancelled' => 'cancelled',
            default => 'draft',
        };

        if ($bill->status !== $newBillStatus) {
            // Cập nhật trạng thái
            $bill->status = $newBillStatus;
            
            // Nếu cost được duyệt, cập nhật thông tin người duyệt cho Bill
            if ($this->status === 'approved') {
                $bill->management_approved_by = $bill->management_approved_by ?: $this->management_approved_by;
                $bill->management_approved_at = $bill->management_approved_at ?: $this->management_approved_at;
                $bill->accountant_approved_by = $this->accountant_approved_by;
                $bill->accountant_approved_at = $this->accountant_approved_at;
            } elseif ($this->status === 'rejected') {
                $bill->rejected_reason = $this->rejected_reason;
            }
            
            $bill->save();

            // QUAN TRỌNG: Nếu hóa đơn được duyệt từ màn hình Chi phí, 
            // cần kích hoạt tạo MaterialTransaction (nhập kho) và công nợ NCC
            if ($newBillStatus === 'approved') {
                $bill->triggerApprovalSideEffects();
            }
        }
    }

    /**
     * Đồng bộ trạng thái về Phiếu thanh toán thầu phụ nếu có liên kết
     */
    public function syncToSubcontractorPayment(): void
    {
        $payment = SubcontractorPayment::find($this->subcontractor_payment_id);
        if (!$payment) return;

        $newPaymentStatus = match ($this->status) {
            'approved' => 'paid',
            'pending_management_approval' => 'pending_management_approval',
            'pending_accountant_approval' => 'pending_accountant_confirmation',
            'pending_management_revert' => 'pending_management_revert',
            'rejected' => 'rejected',
            'cancelled' => 'cancelled',
            default => 'draft',
        };

        if ($payment->status !== $newPaymentStatus) {
            $payment->status = $newPaymentStatus;
            
            if ($this->status === 'approved') {
                $payment->approved_by = $payment->approved_by ?: $this->management_approved_by;
                $payment->approved_at = $payment->approved_at ?: $this->management_approved_at;
                $payment->paid_by = $this->accountant_approved_by;
                $payment->paid_at = $this->accountant_approved_at;
                
                // Cập nhật công nợ nhà thầu phụ (nếu có logic recordPayment)
                if ($payment->subcontractor && method_exists($payment->subcontractor, 'recordPayment')) {
                    $payment->subcontractor->recordPayment($payment->amount);
                }
            } elseif ($this->status === 'rejected') {
                $payment->rejected_by = $this->management_approved_by ?: $this->accountant_approved_by;
                $payment->rejected_at = now();
                $payment->rejection_reason = $this->rejected_reason;
            }
            
            $payment->save(['timestamps' => false]);
        }
    }

    /**
     * Đồng bộ trạng thái về Chi phí phát sinh nếu có liên kết
     */
    public function syncToAdditionalCost(): void
    {
        $additionalCost = AdditionalCost::find($this->additional_cost_id);
        if (!$additionalCost) return;

        $newStatus = match ($this->status) {
            'approved' => 'approved',
            'pending_management_approval' => 'pending',
            'pending_accountant_approval' => 'approved',
            'rejected' => 'rejected',
            'cancelled' => 'cancelled',
            default => 'draft',
        };

        if ($additionalCost->status !== $newStatus) {
            $additionalCost->status = $newStatus;
            
            if ($this->status === 'approved') {
                $additionalCost->approved_by = $additionalCost->approved_by ?: $this->management_approved_by;
                $additionalCost->approved_at = $additionalCost->approved_at ?: $this->management_approved_at;
                $additionalCost->confirmed_by = $this->accountant_approved_by;
                $additionalCost->confirmed_at = $this->accountant_approved_at;
            } elseif ($this->status === 'rejected') {
                $additionalCost->rejected_reason = $this->rejected_reason;
            }
            
            $additionalCost->save(['timestamps' => false]);
        }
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
        return $this->name ?? "Chi phí #{$this->id}";
    }

    protected function notificationMap(): array
    {
        return [
            'submitted' => [
                'title'    => 'Phiếu chi cần duyệt',
                'body'     => 'Phiếu chi "{name}" cần BĐH duyệt.',
                'target'   => ['management', 'pm'],
                'tab'      => 'costs',
                'priority' => 'high',
                'category' => 'workflow_approval',
            ],
            'approved_management' => [
                'title'    => 'BĐH đã duyệt phiếu chi',
                'body'     => 'Phiếu chi "{name}" đã được BĐH duyệt, chờ KT xác nhận.',
                'target'   => ['creator', 'accountant', 'pm'],
                'tab'      => 'costs',
                'priority' => 'high',
                'category' => 'workflow_approval',
            ],
            'approved_accountant' => [
                'title'    => 'KT đã xác nhận phiếu chi',
                'body'     => 'Phiếu chi "{name}" đã được KT xác nhận thanh toán.',
                'target'   => ['creator', 'pm'],
                'tab'      => 'costs',
                'priority' => 'medium',
                'category' => 'status_change',
            ],
            'rejected' => [
                'title'    => 'Phiếu chi bị từ chối',
                'body'     => 'Phiếu chi "{name}" bị từ chối: {reason}',
                'target'   => ['creator', 'pm'],
                'tab'      => 'costs',
                'priority' => 'high',
                'category' => 'workflow_approval',
            ],
        ];
    }
}
