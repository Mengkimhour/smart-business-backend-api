<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A manager allowed one sale with a higher discount or with wholesale prices. Used once, for a few minutes. */
class SaleApproval extends Model
{
    use BelongsToBusiness;

    protected $fillable = [
        'business_id', 'branch_id', 'requested_by', 'approved_by', 'discount_percent', 'wholesale', 'reason',
        'token_hash', 'expires_at', 'used_at', 'sale_id',
    ];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'discount_percent' => 'decimal:2', 'wholesale' => 'boolean', 'expires_at' => 'datetime', 'used_at' => 'datetime',
    ];

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
