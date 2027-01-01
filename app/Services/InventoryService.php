<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    /** numeric(15,3) in the database. */
    private const MAX_STOCK = '999999999999.999';

    public function __construct(private NotificationService $notifications, private CostService $costs) {}

    /**
     * Apply a signed quantity change for a product in a branch.
     *
     * Positive delta = stock in.
     * Negative delta = stock out.
     *
     * With a unit cost, stock that comes in changes the weighted average cost.
     *
     * Inventory, movement, cost and notification changes are atomic.
     * Callers with several products sort them by product ID, so two requests
     * never wait for each other.
     */
    public function move(
        Product $product,
        int $branchId,
        string $delta,
        string $type,
        ?string $reason,
        ?string $reference,
        ?int $userId,
        $source = null,
        ?string $unitCost = null
    ): InventoryMovement {
        return DB::transaction(function () use (
            $product,
            $branchId,
            $delta,
            $type,
            $reason,
            $reference,
            $userId,
            $source,
            $unitCost
        ) {
            // Validate and lock the branch.
            // The branch lock also coordinates concurrent stock updates
            // for products in the same branch.
            $branch = Branch::query()
                ->whereKey($branchId)
                ->where('business_id', $product->business_id)
                ->lockForUpdate()
                ->first();

            if (! $branch) {
                throw ValidationException::withMessages([
                    'branch_id' => [
                        'The selected branch does not belong to this business.',
                    ],
                ]);
            }

            // Validate supported inventory movement types.
            if (! in_array($type, ['in', 'out', 'adjustment'], true)) {
                throw ValidationException::withMessages([
                    'type' => [
                        'Invalid inventory movement type.',
                    ],
                ]);
            }

            // Validate the signed quantity.
            $sign = bccomp($delta, '0', 3);

            if ($sign === 0) {
                throw ValidationException::withMessages([
                    'quantity' => [
                        'The stock adjustment quantity must not be zero.',
                    ],
                ]);
            }

            // Stock-in must be positive; stock-out must be negative.
            // Adjustments may be positive or negative.
            if (
                ($type === 'in' && $sign < 0) ||
                ($type === 'out' && $sign > 0)
            ) {
                throw ValidationException::withMessages([
                    'quantity' => [
                        'The quantity sign does not match the movement type.',
                    ],
                ]);
            }

            // The product lock keeps the total stock and the average cost together.
            $cost = (string) Product::withoutGlobalScopes()->whereKey($product->id)->lockForUpdate()->value('cost_price');

            // Explicitly filter business_id because withoutGlobalScopes()
            // bypasses the BelongsToBusiness global scope.
            $inventory = Inventory::withoutGlobalScopes()
                ->where('business_id', $product->business_id)
                ->where('branch_id', $branch->id)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->first();

            // Create the inventory row if it does not exist.
            if (! $inventory) {
                $inventory = Inventory::create([
                    'business_id' => $product->business_id,
                    'branch_id' => $branch->id,
                    'product_id' => $product->id,
                    'quantity' => '0.000',
                ]);
            }

            $before = (string) $inventory->quantity;

            $after = bcadd(
                $before,
                $delta,
                3
            );

            // Prevent stock from becoming negative.
            if (bccomp($after, '0', 3) < 0) {
                throw ValidationException::withMessages([
                    'items' => [
                        "Insufficient stock for {$product->name}.",
                    ],
                ]);
            }

            if (bccomp($after, self::MAX_STOCK, 3) > 0) {
                throw ValidationException::withMessages([
                    'quantity' => ["The stock of {$product->name} would be too large."],
                ]);
            }

            if ($unitCost !== null && $sign > 0) {
                $cost = $this->costs->addStock($product, $delta, $unitCost, (string) $reason, $reference, $userId);
            }

            // Update inventory quantity.
            $inventory->update([
                'quantity' => $after,
            ]);

            // Record inventory movement.
            $movement = InventoryMovement::create([
                'business_id' => $product->business_id,
                'branch_id' => $branch->id,
                'product_id' => $product->id,
                'user_id' => $userId,
                'type' => $type,
                'quantity' => $delta,
                'quantity_after' => $after,
                'reason' => $reason,
                'reference' => $reference,
                'source_type' => $source
                    ? get_class($source)
                    : null,
                'source_id' => $source?->id,
                'unit_cost' => $cost,
            ]);

            // Create a low-stock notification when necessary.
            $this->notifications->stockChanged($product, $before, $after, $branch);

            return $movement;
        });
    }
}
