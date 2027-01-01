<?php

namespace App\Services;

use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductCostChange;

/**
 * Weighted average cost. A product has one average cost for the whole business, so moving stock
 * between branches does not change it:
 *
 *   new cost = (stock of all branches x old cost + received quantity x its unit cost) / new stock
 *
 * Receiving goods and taking back sold goods change the average. Selling and adjusting do not.
 * The cost of a sale is copied to the sale line, so later purchases never change old profit.
 */
class CostService
{
    public function __construct(private CurrencyService $currency) {}

    /** Call this while the product row is locked and before the stock is added. */
    public function addStock(Product $product, string $quantity, string $unitCost, string $reason, ?string $reference, ?int $userId): string
    {
        $unitCost = $this->currency->round($unitCost, 4);
        $before = (string) Product::withoutGlobalScopes()->whereKey($product->id)->value('cost_price');
        $stock = (string) Inventory::withoutGlobalScopes()->where('product_id', $product->id)->sum('quantity');
        $stock = bccomp($stock, '0', 3) > 0 ? bcadd($stock, '0', 3) : '0.000';

        $after = bccomp($stock, '0', 3) === 0 ? $unitCost : $this->currency->round(bcdiv(
            bcadd(bcmul($stock, $before, 8), bcmul($quantity, $unitCost, 8), 8),
            bcadd($stock, $quantity, 3),
            10
        ), 4);

        $this->save($product, $before, $after, $stock, $reason, $reference, $userId, $quantity, $unitCost);

        return $unitCost;
    }

    /** A person typed another cost. The stock is worth more or less from now on; old sales do not change. */
    public function setManually(Product $product, string $before, string $after, ?int $userId): void
    {
        $stock = bcadd((string) Inventory::withoutGlobalScopes()->where('product_id', $product->id)->sum('quantity'), '0', 3);
        $this->save($product, $before, $after, $stock, 'Manual change', null, $userId);
    }

    private function save(Product $product, string $before, string $after, string $stock, string $reason, ?string $reference, ?int $userId, string $quantity = '0', ?string $unitCost = null): void
    {
        if (bccomp($before, $after, 4) === 0) {
            return;
        }

        Product::withoutGlobalScopes()->whereKey($product->id)->update(['cost_price' => $after, 'updated_at' => now()]);
        $product->setAttribute('cost_price', $after)->syncOriginalAttribute('cost_price');

        ProductCostChange::create([
            'business_id' => $product->business_id, 'product_id' => $product->id, 'user_id' => $userId,
            'cost_before' => $before, 'cost_after' => $after, 'stock_before' => $stock,
            'quantity' => $quantity, 'unit_cost' => $unitCost, 'reason' => $reason, 'reference' => $reference,
        ]);
    }
}
