<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Notification;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    /**
     * Apply a signed quantity change for a product in a branch.
     *
     * Positive delta = stock in.
     * Negative delta = stock out.
     *
     * Inventory, movement, and notification changes are atomic.
     */
    public function move(
        Product $product,
        int $branchId,
        string $delta,
        string $type,
        ?string $reason,
        ?string $reference,
        ?int $userId,
        $source = null
    ): InventoryMovement {
        return DB::transaction(function () use (
            $product,
            $branchId,
            $delta,
            $type,
            $reason,
            $reference,
            $userId,
            $source
        ) {
            // Validate and lock the branch.
            // The branch lock also coordinates concurrent stock updates
            // for products in the same branch.
            $branch = Branch::query()
                ->whereKey($branchId)
                ->where('business_id', $product->business_id)
                ->lockForUpdate()
                ->first();

            if (!$branch) {
                throw ValidationException::withMessages([
                    'branch_id' => [
                        'The selected branch does not belong to this business.'
                    ]
                ]);
            }

            // Validate supported inventory movement types.
            if (!in_array($type, ['in', 'out', 'adjustment'], true)) {
                throw ValidationException::withMessages([
                    'type' => [
                        'Invalid inventory movement type.'
                    ]
                ]);
            }

            // Validate the signed quantity.
            $sign = bccomp($delta, '0', 3);

            if ($sign === 0) {
                throw ValidationException::withMessages([
                    'quantity' => [
                        'The stock adjustment quantity must not be zero.'
                    ]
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
                        'The quantity sign does not match the movement type.'
                    ]
                ]);
            }

            // Explicitly filter business_id because withoutGlobalScopes()
            // bypasses the BelongsToBusiness global scope.
            $inventory = Inventory::withoutGlobalScopes()
                ->where('business_id', $product->business_id)
                ->where('branch_id', $branch->id)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->first();

            // Create the inventory row if it does not exist.
            if (!$inventory) {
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
                        "Insufficient stock for {$product->name}."
                    ]
                ]);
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
            ]);

            // Create a low-stock notification when necessary.
            $this->notifyIfLow(
                $product,
                (float) $after
            );

            return $movement;
        });
    }

    /**
     * Create a notification when stock reaches or falls below
     * the product reorder level.
     */
    private function notifyIfLow(
        Product $product,
        float $after
    ): void {
        $reorderLevel = (float) $product->reorder_level;

        if ($after > $reorderLevel) {
            return;
        }

        $title = $after <= 0
            ? "Out of stock: {$product->name}"
            : "Low stock: {$product->name}";

        $exists = Notification::withoutGlobalScopes()
            ->where('business_id', $product->business_id)
            ->where('title', $title)
            ->whereNull('read_at')
            ->exists();

        if ($exists) {
            return;
        }

        Notification::create([
            'business_id' => $product->business_id,
            'type' => $after <= 0
                ? 'danger'
                : 'warning',
            'title' => $title,
            'message' => $after <= 0
                ? 'Stock reached 0. Consider creating a purchase order.'
                : "Only {$after} units left (reorder at {$product->reorder_level}).",
            'link' => '/inventory',
        ]);
    }
}
