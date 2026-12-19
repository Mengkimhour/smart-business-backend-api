<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\InventoryTransfer;
use App\Models\InventoryTransferItem;
use App\Models\Notification;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryTransferService
{
    /**
     * Transfer stock between two branches atomically.
     */
    public function transfer(
        array $data,
        int $businessId,
        ?int $userId
    ): InventoryTransfer {
        return DB::transaction(function () use (
            $data,
            $businessId,
            $userId
        ) {
            $fromBranchId = (int) $data['from_branch_id'];
            $toBranchId = (int) $data['to_branch_id'];

            if ($fromBranchId === $toBranchId) {
                throw ValidationException::withMessages([
                    'to_branch_id' => [
                        'Source and destination branches must be different.',
                    ],
                ]);
            }

            // Lock branches in deterministic order.
            $branchIds = [$fromBranchId, $toBranchId];
            sort($branchIds, SORT_NUMERIC);

            $branches = Branch::query()
                ->where('business_id', $businessId)
                ->whereIn('id', $branchIds)
                ->where('status', 'active')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($branches->count() !== 2) {
                throw ValidationException::withMessages([
                    'branch_id' => [
                        'Both branches must belong to your business and be active.',
                    ],
                ]);
            }

            $fromBranch = $branches->get($fromBranchId);
            $toBranch = $branches->get($toBranchId);

            $items = collect($data['items'])
                ->sortBy(fn ($item) => (int) $item['product_id'])
                ->values();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => ['At least one transfer item is required.'],
                ]);
            }

            // Validate product IDs and reject duplicates.
            $productIds = $items
                ->pluck('product_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            if ($productIds->count() !== $items->count()) {
                throw ValidationException::withMessages([
                    'items' => ['Duplicate products are not allowed.'],
                ]);
            }

            // Validate quantity format and precision.
            foreach ($items as $index => $item) {
                $quantity = (string) ($item['quantity'] ?? '');

                if (
                    !preg_match('/^\d{1,12}(?:\.\d{1,3})?$/', $quantity)
                    || !is_numeric($quantity)
                    || bccomp($quantity, '0', 3) <= 0
                ) {
                    throw ValidationException::withMessages([
                        "items.{$index}.quantity" => [
                            'Quantity must be positive and have no more than 3 decimal places.',
                        ],
                    ]);
                }
            }

            // Lock active products in deterministic order.
            $products = Product::query()
                ->where('business_id', $businessId)
                ->whereIn('id', $productIds)
                ->where('status', 'active')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($products->count() !== $productIds->count()) {
                throw ValidationException::withMessages([
                    'items' => [
                        'One or more products do not belong to your business or are inactive.',
                    ],
                ]);
            }

            // Lock inventory rows in deterministic branch/product order.
            $inventoryRows = Inventory::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->whereIn('branch_id', $branchIds)
                ->whereIn('product_id', $productIds)
                ->orderBy('branch_id')
                ->orderBy('product_id')
                ->lockForUpdate()
                ->get();

            $inventoryMap = $inventoryRows->keyBy(
                fn ($row) => $row->branch_id . ':' . $row->product_id
            );

            // Verify all source stock before writing any records.
            foreach ($items as $item) {
                $productId = (int) $item['product_id'];
                $quantity = (string) $item['quantity'];

                $sourceInventory = $inventoryMap->get(
                    $fromBranchId . ':' . $productId
                );

                $available = $sourceInventory
                    ? (string) $sourceInventory->quantity
                    : '0.000';

                if (bccomp($available, $quantity, 3) < 0) {
                    throw ValidationException::withMessages([
                        'items' => [
                            "Insufficient stock for {$products->get($productId)->name}.",
                        ],
                    ]);
                }
            }

            $reference = $this->generateUniqueReference($businessId);

            $transfer = InventoryTransfer::create([
                'business_id' => $businessId,
                'from_branch_id' => $fromBranch->id,
                'to_branch_id' => $toBranch->id,
                'reference' => $reference,
                'status' => 'completed',
                'note' => $data['note'] ?? null,
                'created_by' => $userId,
                'transferred_at' => now(),
            ]);

            foreach ($items as $item) {
                $productId = (int) $item['product_id'];
                $quantity = (string) $item['quantity'];
                $product = $products->get($productId);

                $sourceKey = $fromBranchId . ':' . $productId;
                $destinationKey = $toBranchId . ':' . $productId;

                $sourceInventory = $inventoryMap->get($sourceKey);
                $destinationInventory = $inventoryMap->get($destinationKey);

                $sourceBefore = (string) $sourceInventory->quantity;
                $sourceAfter = bcsub($sourceBefore, $quantity, 3);

                // Create destination inventory if it does not exist.
                if (!$destinationInventory) {
                    $destinationInventory = Inventory::create([
                        'business_id' => $businessId,
                        'branch_id' => $toBranchId,
                        'product_id' => $productId,
                        'quantity' => '0.000',
                    ]);
                }

                $destinationBefore = (string) $destinationInventory->quantity;
                $destinationAfter = bcadd($destinationBefore, $quantity, 3);

                $sourceInventory->update([
                    'quantity' => $sourceAfter,
                ]);

                $destinationInventory->update([
                    'quantity' => $destinationAfter,
                ]);

                InventoryTransferItem::create([
                    'business_id' => $businessId,
                    'transfer_id' => $transfer->id,
                    'product_id' => $productId,
                    'quantity' => $quantity,
                ]);

                // Stock-out movement.
                InventoryMovement::create([
                    'business_id' => $businessId,
                    'branch_id' => $fromBranchId,
                    'product_id' => $productId,
                    'user_id' => $userId,
                    'type' => 'out',
                    'quantity' => bcsub('0', $quantity, 3),
                    'quantity_after' => $sourceAfter,
                    'reason' => 'Warehouse transfer',
                    'reference' => $reference,
                    'source_type' => InventoryTransfer::class,
                    'source_id' => $transfer->id,
                ]);

                // Stock-in movement.
                InventoryMovement::create([
                    'business_id' => $businessId,
                    'branch_id' => $toBranchId,
                    'product_id' => $productId,
                    'user_id' => $userId,
                    'type' => 'in',
                    'quantity' => $quantity,
                    'quantity_after' => $destinationAfter,
                    'reason' => 'Warehouse transfer',
                    'reference' => $reference,
                    'source_type' => InventoryTransfer::class,
                    'source_id' => $transfer->id,
                ]);

                $this->notifyIfLow($product, $sourceAfter);
            }

            return $transfer->load([
                'fromBranch',
                'toBranch',
                'creator',
                'items.product',
            ]);
        }, 3);
    }

    /**
     * Generate a reference unique within the business.
     */
    private function generateUniqueReference(int $businessId): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $reference = 'TRF-' . now()->format('YmdHis')
                . '-' . strtoupper(bin2hex(random_bytes(6)));

            $exists = InventoryTransfer::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->where('reference', $reference)
                ->exists();

            if (!$exists) {
                return $reference;
            }
        }

        throw ValidationException::withMessages([
            'reference' => [
                'Unable to generate a unique transfer reference. Please try again.',
            ],
        ]);
    }

    /**
     * Notify when source stock reaches or falls below reorder level.
     */
    private function notifyIfLow(Product $product, string $after): void
    {
        $reorderLevel = (string) ($product->reorder_level ?? '0');

        if (bccomp($after, $reorderLevel, 3) > 0) {
            return;
        }

        $isOutOfStock = bccomp($after, '0', 3) <= 0;

        $title = $isOutOfStock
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
            'type' => $isOutOfStock ? 'danger' : 'warning',
            'title' => $title,
            'message' => $isOutOfStock
                ? 'Stock reached 0 after warehouse transfer.'
                : "Only {$after} units left after warehouse transfer.",
            'link' => '/inventory',
        ]);
    }
}
