<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryTransfer extends Model
{
    use BelongsToBranch;
    use BelongsToBusiness;

    protected $table = 'inventory_transfers';

    protected $fillable = [
        'business_id',
        'from_branch_id',
        'to_branch_id',
        'reference',
        'status',
        'note',
        'created_by',
        'transferred_at',
    ];

    protected $casts = [
        'transferred_at' => 'datetime',
    ];

    /** A transfer belongs to both branches. */
    public function limitToBranch(Builder $query, int $branchId): void
    {
        $query->where(fn (Builder $q) => $q->where('inventory_transfers.from_branch_id', $branchId)
            ->orWhere('inventory_transfers.to_branch_id', $branchId));
    }

    public function fromBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id');
    }

    public function toBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(InventoryTransferItem::class, 'transfer_id');
    }
}
