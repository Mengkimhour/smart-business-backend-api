<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Who asked to cancel an order, who decided, and what happened to the money and the stock. */
class OrderCancellation extends Model
{
    use BelongsToBranch;
    use BelongsToBusiness;

    protected $fillable = [
        'business_id', 'branch_id', 'sale_id', 'status', 'reason', 'requested_by', 'decided_by', 'decided_at', 'decision_note',
        'status_before', 'payment_status_before', 'status_after', 'payment_status_after', 'refund_id', 'stock_returned',
    ];

    protected $casts = ['decided_at' => 'datetime', 'stock_returned' => 'array'];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function refund(): BelongsTo
    {
        return $this->belongsTo(Refund::class);
    }
}
