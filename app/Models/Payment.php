<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Payment extends Model
{
    use BelongsToBusiness;

    protected $table = 'payments';

    protected $fillable = [
        'business_id',
        'payable_type',
        'payable_id',
        'user_id',

        'method',
        'amount',
        'received',
        'change_given',
        'currency',
        'exchange_rate',
        'reference',
        'transaction_hash',

        'status',
        'paid_at',
        'reviewed_at',
        'reviewed_by',
        'review_notes',

        // The columns qr_*, receipt_image, expired_at, last_checked_at and
        // final_checked_at belong to old Bakong KHQR payments. They are history:
        // the application reads them, but never fills them again.
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'received' => 'decimal:2',
        'change_given' => 'decimal:2',
        'exchange_rate' => 'decimal:6',

        'paid_at' => 'datetime',
        'expired_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public function payable(): MorphTo
    {
        return $this->morphTo();
    }
}
