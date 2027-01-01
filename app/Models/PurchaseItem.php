<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class PurchaseItem extends Model
{
    use SoftDeletes;

    protected $table = 'purchase_items';

    protected $fillable = ['purchase_id', 'product_id', 'name', 'sku', 'quantity', 'unit_cost', 'line_total'];

    protected $casts = ['quantity' => 'decimal:3', 'unit_cost' => 'decimal:4', 'line_total' => 'decimal:2'];

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
