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
        'qr_data',
        'qr_reference',
        'qr_md5',
        'receipt_image',

        'paid_at',
        'expired_at',
        'reviewed_at',
        'reviewed_by',
        'review_notes',
        'last_checked_at',
        'final_checked_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'received' => 'decimal:2',
        'change_given' => 'decimal:2',
        'exchange_rate' => 'decimal:6',

        'paid_at' => 'datetime',
        'expired_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'last_checked_at' => 'datetime',
        'final_checked_at' => 'datetime',
    ];

    public function payable(): MorphTo
    {
        return $this->morphTo();
    }
}
