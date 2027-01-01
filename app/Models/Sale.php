<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Sale extends Model
{
    use BelongsToBranch;
    use BelongsToBusiness;

    protected $table = 'sales';

    protected $fillable = ['business_id', 'branch_id', 'customer_id', 'user_id', 'number', 'mode', 'subtotal', 'discount', 'discount_percent', 'tax', 'tax_rate', 'total', 'currency', 'exchange_rate', 'total_in_currency', 'status', 'payment_status', 'idempotency_key', 'idempotency_fingerprint', 'note',
        'paid_at', 'completed_at', 'recognized_at', 'cancelled_at', 'cancelled_by', 'cancel_reason', 'customer_name', 'customer_phone',
        'archived_at', 'archived_by', 'cash_rounding', 'rounding_increment', 'rounding_method'];

    protected $casts = ['subtotal' => 'decimal:2', 'discount' => 'decimal:2', 'discount_percent' => 'decimal:2', 'tax' => 'decimal:2', 'tax_rate' => 'decimal:2', 'total' => 'decimal:2', 'exchange_rate' => 'decimal:6', 'total_in_currency' => 'decimal:2',
        'paid_at' => 'datetime', 'completed_at' => 'datetime', 'recognized_at' => 'datetime', 'cancelled_at' => 'datetime', 'archived_at' => 'datetime',
        'cash_rounding' => 'decimal:2'];

    /**
     * Writes the time of each event when it happens for the first time. It is done here, so no
     * part of the application can forget it.
     */
    protected static function booted(): void
    {
        static::saving(function (self $sale) {
            $now = $sale->exists ? now() : ($sale->created_at ?? now());
            $paid = in_array($sale->payment_status ?? 'paid', ['paid', 'partially_refunded'], true);
            $completed = ($sale->status ?? 'completed') === 'completed';

            if ($paid) {
                $sale->paid_at ??= $now;
            }

            if ($completed) {
                $sale->completed_at ??= $now;
            }

            if ($sale->status === 'cancelled') {
                $sale->cancelled_at ??= $now;
            }

            // Revenue counts on the day of the payment, and never moves to another day.
            if ($paid && $completed) {
                $sale->recognized_at ??= $sale->exists ? $now : $sale->paid_at;
            }
        });
    }

    /** Everything that the receipt needs, in a fixed number of queries. */
    public function scopeForReceipt(Builder $query): void
    {
        $query->with([
            'customer:id,name', 'user:id,name', 'branch:id,name', 'payments', 'approval.approver:id,name',
            'items:id,sale_id,product_id,name,sku,quantity,unit_price,unit_cost,line_total',
            'openCancellation.requester:id,name', 'canceller:id,name',
        ])->withSum('refunds', 'total')->withExists(['refunds as refund_unconfirmed' => fn ($q) => $q->where('status', 'recorded')]);
    }

    public function cancellations(): HasMany
    {
        return $this->hasMany(OrderCancellation::class);
    }

    public function openCancellation(): HasOne
    {
        return $this->hasOne(OrderCancellation::class)->where('status', 'pending');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function approval(): HasOne
    {
        return $this->hasOne(SaleApproval::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function payments(): MorphMany
    {
        return $this->morphMany(Payment::class, 'payable');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    /**
     * The one rule for revenue: the order was completed AND paid. It counts on "recognized_at".
     *
     * Refunded orders, and paid orders that were cancelled later, stay in this list. The money
     * that went back is a refund record, which is subtracted on its own day. An order marked
     * "refunded" or "cancelled" without such a record is old data, so it is not revenue.
     */
    public function scopeRecognized(Builder $query): void
    {
        $query->whereNotNull('sales.recognized_at')->where(fn (Builder $q) => $q
            ->where(fn (Builder $w) => $w->where('sales.status', 'completed')->whereIn('sales.payment_status', ['paid', 'partially_refunded']))
            ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('refunds')->whereColumn('refunds.sale_id', 'sales.id')));
    }
}
