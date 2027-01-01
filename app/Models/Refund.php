<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Money returned for a completed sale. Amounts are in USD.
 *
 * recorded  = saved here, but nobody has confirmed the transfer at the bank yet
 * confirmed = cash was handed over, or the bank transfer was confirmed
 */
class Refund extends Model
{
    use BelongsToBranch;
    use BelongsToBusiness;

    protected $fillable = [
        'business_id', 'branch_id', 'sale_id', 'payment_id', 'user_id', 'number', 'method', 'status',
        'net', 'tax', 'total', 'currency', 'exchange_rate', 'total_in_currency',
        'reason', 'external_reference', 'confirmed_at', 'confirmed_by', 'idempotency_key', 'kind', 'cash_rounding',
    ];

    protected $casts = [
        'net' => 'decimal:2', 'tax' => 'decimal:2', 'total' => 'decimal:2',
        'exchange_rate' => 'decimal:6', 'total_in_currency' => 'decimal:2', 'confirmed_at' => 'datetime', 'cash_rounding' => 'decimal:2',
    ];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(RefundItem::class);
    }
}
