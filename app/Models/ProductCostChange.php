<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/** Every change of the average cost of a product, with the numbers of the calculation. */
class ProductCostChange extends Model
{
    use BelongsToBusiness;

    protected $fillable = [
        'business_id', 'product_id', 'user_id', 'cost_before', 'cost_after', 'stock_before', 'quantity', 'unit_cost', 'reason', 'reference',
    ];

    protected $casts = [
        'cost_before' => 'decimal:4', 'cost_after' => 'decimal:4', 'stock_before' => 'decimal:3', 'quantity' => 'decimal:3', 'unit_cost' => 'decimal:4',
    ];
}
