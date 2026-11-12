<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use App\Traits\HasAutoCode;

class Supplier extends Model
{
    use SoftDeletes, HasAutoCode;

    protected $fillable = [
        'uuid',
        'name',
        'code',
        'category',
        'contact_person',
        'phone',
        'email',
        'address',
        'tax_code',
        'bank_name',
        'bank_account',
        'bank_account_holder',
        'description',
        'status',
        'total_debt',
        'total_paid',
    ];

    protected $casts = [
        'total_debt' => 'decimal:2',
        'total_paid' => 'decimal:2',
    ];

    protected $appends = [
        'remaining_debt',
    ];

    // ==================================================================
    // QUAN HỆ
    // ==================================================================

    public function contracts(): HasMany
    {
        return $this->hasMany(SupplierContract::class);
    }

    public function acceptances(): HasMany
    {
        return $this->hasMany(SupplierAcceptance::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    // ==================================================================
    // ACCESSOR
    // ==================================================================

    public function getRemainingDebtAttribute(): float
    {
        return max(0, (float) ($this->total_debt - $this->total_paid));
    }

    // ==================================================================
    // METHODS
    // ==================================================================

    public function recordPayment(float $amount): bool
    {
        $this->total_paid += $amount;
        return $this->save();
    }

    public function recordDebt(float $amount): bool
    {
        $this->total_debt += $amount;
        return $this->save();
    }

    public function reverseDebt(float $amount): bool
    {
        $this->total_debt -= $amount;
        return $this->save();
    }

    public function recalculateFinancials(): void
    {
        // Không cộng phiếu nháp, bị từ chối hoặc đã hủy vào công nợ nhà cung cấp
        $excluded = ['draft', 'rejected', 'cancelled'];
        $bills = (float) (\App\Models\MaterialBill::where('supplier_id', $this->id)->whereNotIn('status', $excluded)->sum('total_amount') ?: 0);
        $acceptances = (float) (\App\Models\SupplierAcceptance::where('supplier_id', $this->id)->whereNotIn('status', $excluded)->sum('accepted_amount') ?: 0);
        $directCosts = (float) (\App\Models\Cost::where('supplier_id', $this->id)->whereNull('material_bill_id')->whereNotIn('status', $excluded)->sum('amount') ?: 0);

        // Cộng cả phiếu vật tư đã duyệt (bao gồm phiếu nhập kho tổng project_id = null) và chi phí trực tiếp đã duyệt
        $paidBills = (float) (\App\Models\MaterialBill::where('supplier_id', $this->id)->where('status', 'approved')->sum('total_amount') ?: 0);
        $paidDirectCosts = (float) (\App\Models\Cost::where('supplier_id', $this->id)->whereNull('material_bill_id')->where('status', 'approved')->sum('amount') ?: 0);

        $this->total_paid = $paidBills + $paidDirectCosts;

        $this->total_debt = max($bills + $acceptances + $directCosts, $this->total_paid);

        $this->save();
    }

    // ==================================================================
    // BOOT
    // ==================================================================

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($supplier) {
            if (empty($supplier->uuid)) {
                $supplier->uuid = Str::uuid();
            }
        });
    }
}
