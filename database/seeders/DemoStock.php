<?php

namespace Database\Seeders;

use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Product;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Stock history of the demo data. Every demo sale and purchase gets its movement, so the stock is
 * always the sum of its movements. Collected first and saved at once, because 60 days are about 900 rows.
 */
class DemoStock
{
    /** @var array<int, array{0: Product, 1: float}> */
    private array $targets = [];

    private array $changes = [];

    public function __construct(private int $businessId, private int $branchId, private CarbonInterface $start) {}

    public static function onlyForDemo(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Demo data is only for the local and testing environments.');
        }
    }

    /** The stock that the product has today. */
    public function target(Product $product, float $quantity): void
    {
        $this->targets[$product->id] = [$product, $quantity];
    }

    public function change(Product $product, float $quantity, string $type, string $reason, string $reference, ?Model $source, ?int $userId, mixed $at): void
    {
        $this->changes[$product->id][] = compact('quantity', 'type', 'reason', 'reference', 'source', 'userId') + ['at' => Carbon::parse($at)];
    }

    public function save(): void
    {
        $rows = [];

        foreach ($this->targets as $id => [$product, $target]) {
            $changes = collect($this->changes[$id] ?? [])->sortBy('at')->values();

            // Enough opening stock that the demo history never goes below zero.
            $balance = $lowest = 0;
            foreach ($changes as $change) {
                $lowest = min($lowest, $balance += $change['quantity']);
            }
            $opening = max($target - $balance, -$lowest);
            $changes->prepend(['quantity' => $opening, 'type' => 'in', 'reason' => 'Opening stock', 'at' => $this->start]);
            $changes->push(['quantity' => $target - $balance - $opening, 'type' => 'adjustment', 'reason' => 'Stock recount', 'at' => now()]);

            $after = 0;
            foreach ($changes->where('quantity', '<>', 0) as $change) {
                $after += $change['quantity'];
                $rows[] = [
                    'business_id' => $this->businessId, 'branch_id' => $this->branchId, 'product_id' => $id,
                    'user_id' => $change['userId'] ?? null, 'type' => $change['type'], 'quantity' => $change['quantity'],
                    'quantity_after' => $after, 'reason' => $change['reason'], 'reference' => $change['reference'] ?? null,
                    'source_type' => isset($change['source']) ? get_class($change['source']) : null, 'source_id' => $change['source']->id ?? null,
                    'unit_cost' => $product->cost_price, 'created_at' => $change['at'], 'updated_at' => $change['at'],
                ];
            }

            Inventory::create(['business_id' => $this->businessId, 'branch_id' => $this->branchId, 'product_id' => $id, 'quantity' => $after]);
        }

        foreach (collect($rows)->sortBy('created_at')->chunk(500) as $chunk) {
            InventoryMovement::insert($chunk->values()->all());
        }
    }
}
