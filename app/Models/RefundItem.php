<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RefundItem extends Model
{
    protected $fillable = ['refund_id', 'sale_item_id', 'product_id', 'quantity', 'net', 'unit_cost', 'restocked'];

    protected $casts = ['quantity' => 'decimal:3', 'net' => 'decimal:2', 'unit_cost' => 'decimal:4', 'restocked' => 'boolean'];

    public function refund(): BelongsTo
    {
        return $this->belongsTo(Refund::class);
    }

    public function saleItem(): BelongsTo
    {
        return $this->belongsTo(SaleItem::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
