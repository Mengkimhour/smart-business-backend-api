<?php

namespace App\Services;

use App\Models\Inventory;
use App\Models\Product;
use App\Support\Numbers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Read-only stock numbers, for the whole business or for one branch. */
class StockService
{
    /** Product ID => quantity. */
    public function perProduct(int $businessId, ?int $branchId = null)
    {
        return DB::table('inventory')
            ->select('product_id')
            ->selectRaw('COALESCE(SUM(quantity), 0) AS stock')
            ->where('business_id', $businessId)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->groupBy('product_id');
    }

    /** Active products at or below their reorder level. */
    public function low(int $businessId, ?int $branchId = null): Builder
    {
        return Product::withoutGlobalScopes()
            ->where('products.business_id', $businessId)
            ->where('products.status', 'active')
            ->leftJoinSub($this->perProduct($businessId, $branchId), 'inv', 'inv.product_id', '=', 'products.id')
            ->whereRaw('COALESCE(inv.stock, 0) <= products.reorder_level');
    }

    public function summary(int $businessId, ?int $branchId = null): array
    {
        $rows = Inventory::withoutGlobalScopes()
            ->join('products', 'products.id', '=', 'inventory.product_id')
            ->where('inventory.business_id', $businessId)
            ->where('products.business_id', $businessId)
            ->when($branchId !== null, fn ($q) => $q->where('inventory.branch_id', $branchId));

        $totals = (clone $rows)->selectRaw('COALESCE(SUM(inventory.quantity * products.cost_price), 0) AS cost,
            COALESCE(SUM(inventory.quantity * products.selling_price), 0) AS retail,
            COALESCE(SUM(inventory.quantity), 0) AS units')->toBase()->first();

        return [
            'stockValue' => round((float) $totals->cost, 2),
            'retailValue' => round((float) $totals->retail, 2),
            'totalUnits' => (float) $totals->units,
            'byCategory' => Numbers::cast((clone $rows)
                ->leftJoin('categories', fn ($join) => $join->on('categories.id', '=', 'products.category_id')
                    ->where('categories.business_id', '=', $businessId))
                ->selectRaw("COALESCE(categories.name, 'Other') AS name,
                    SUM(inventory.quantity * products.cost_price) AS value, SUM(inventory.quantity) AS units")
                ->groupByRaw("COALESCE(categories.name, 'Other')")->orderByDesc('value')->toBase()->get(), 'value', 'units'),
            'lowStock' => $this->low($businessId, $branchId)->whereRaw('COALESCE(inv.stock, 0) > 0')->count(),
            'outOfStock' => $this->low($businessId, $branchId)->whereRaw('COALESCE(inv.stock, 0) <= 0')->count(),
        ];
    }
}
