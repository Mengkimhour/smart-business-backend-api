<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductCostChange;
use App\Models\Supplier;
use Tests\Support\SmallShop;
use Tests\TestCase;

/** PRA-010: receiving goods changes the average cost; the cost of old sales never changes. */
class WeightedAverageCostTest extends TestCase
{
    use SmallShop;

    private Product $rice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openShop();
        $this->as('super_admin');
        $this->rice = $this->product('Rice', 'RICE', 2.00, 5.00, null, 10);
    }

    private function purchase(array $lines, ?Branch $branch = null): int
    {
        $supplier = Supplier::firstOrCreate(['business_id' => $this->shop->id, 'name' => 'Farm']);

        return $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id, 'branch_id' => ($branch ?? $this->branchA)->id,
            'items' => array_map(fn ($l) => ['product_id' => $this->rice->id, 'qty' => $l[0], 'cost' => $l[1]], $lines),
        ])->assertCreated()->json('data.id');
    }

    private function receive(array $lines, ?Branch $branch = null): void
    {
        $this->postJson('/api/v1/purchases/'.$this->purchase($lines, $branch).'/receive')->assertOk();
    }

    private function cost(): string
    {
        return $this->rice->fresh()->cost_price;
    }

    public function test_ten_at_two_and_ten_at_four_cost_three(): void
    {
        $this->receive([[10, 4]]);
        $this->assertSame('3.0000', $this->cost());

        $change = ProductCostChange::sole();
        $this->assertSame(['2.0000', '3.0000', '10.000', '10.000', '4.0000'],
            array_values($change->only(['cost_before', 'cost_after', 'stock_before', 'quantity', 'unit_cost'])));
        $this->assertSame('Purchase received', $change->reason);
    }

    public function test_receiving_twice_counts_once_and_editing_or_cancelling_changes_nothing(): void
    {
        $id = $this->purchase([[10, 4]]);
        $this->assertSame('2.0000', $this->cost());
        $this->putJson("/api/v1/purchases/{$id}", ['supplier_id' => Supplier::where('name', 'Farm')->value('id'),
            'items' => [['product_id' => $this->rice->id, 'qty' => 10, 'cost' => 6]]])->assertOk()->assertJsonCount(1, 'data.items');
        $this->assertSame('2.0000', $this->cost());
        $this->postJson("/api/v1/purchases/{$id}/receive")->assertOk();
        $this->postJson("/api/v1/purchases/{$id}/receive")->assertOk();
        $this->assertSame('4.0000', $this->cost()); // (10 x 2 + 10 x 6) / 20

        $cancelled = $this->purchase([[10, 99]]);
        $this->postJson("/api/v1/purchases/{$cancelled}/cancel")->assertOk();
        $this->assertSame('4.0000', $this->cost());
    }

    public function test_the_cost_of_an_old_sale_stays(): void
    {
        $sale = $this->sell(['RICE' => 4]);          // cost 2.00 each, 6 left
        $this->receive([[6, 4]]);                    // (6 x 2 + 6 x 4) / 12 = 3
        $second = $this->sell(['RICE' => 2]);        // cost 3.00 each, 10 left

        $this->assertSame('2.0000', $sale->items()->sole()->unit_cost);
        $this->assertSame('3.0000', $second->items()->sole()->unit_cost);
        $profit = $this->getJson('/api/v1/reports/overview?range=today')->json('data.profit');
        $this->assertEquals(14, $profit['cogs']);    // 4 x 2 + 2 x 3
        $this->assertEquals(16, $profit['grossProfit']); // 30 - 14

        // Returned goods come back with the cost they had: (10 x 3 + 4 x 2) / 14 = 2.7143
        $this->postJson("/api/v1/orders/{$sale->id}/cancel", ['reason' => 'Wrong order'])->assertOk();
        $this->assertSame('2.7143', $this->cost());
        $this->assertEquals(6, $this->getJson('/api/v1/reports/overview?range=today')->json('data.profit.cogs'));
        $this->assertEquals(round(14 * 2.7143, 2), $this->getJson('/api/v1/inventory/summary')->json('data.stockValue') - 150); // apples 100 + bread 50
    }

    public function test_empty_stock_takes_the_new_cost(): void
    {
        $this->sell(['RICE' => 10]);
        $this->receive([[3, 7.1234]]);
        $this->assertSame('7.1234', $this->cost());
    }

    public function test_the_average_is_one_value_for_all_branches_and_transfers_do_not_change_it(): void
    {
        $this->receive([[10, 4]], $this->branchB); // 10 at 2.00 in A, 10 at 4.00 in B
        $this->assertSame('3.0000', $this->cost());
        $this->postJson('/api/v1/inventory/transfers', [
            'from_branch_id' => $this->branchA->id, 'to_branch_id' => $this->branchB->id, 'items' => [['product_id' => $this->rice->id, 'quantity' => 5]],
        ])->assertCreated();
        $this->postJson('/api/v1/inventory/adjust', ['product_id' => $this->rice->id, 'type' => 'in', 'qty' => 5, 'reason' => 'Counted again'])->assertOk();
        $this->assertSame('3.0000', $this->cost());
        $this->assertSame(25.0, (float) Inventory::where('product_id', $this->rice->id)->sum('quantity'));
    }

    public function test_many_lines_keep_the_value_of_the_stock(): void
    {
        // 10 x 2 + 3 x 1.1111 + 7 x 2.3333 + 0.5 x 10 = 44.6664 for 20.5 units
        $this->receive([[3, 1.1111], [7, 2.3333], [0.5, 10]]);
        $this->assertEqualsWithDelta(44.6664, 20.5 * (float) $this->cost(), 20.5 * 0.0002);
    }

    public function test_a_manual_change_is_recorded_and_an_old_form_value_does_not_undo_a_purchase(): void
    {
        $this->receive([[10, 4]]);
        // The form sends no cost when nobody changed it.
        $this->putJson("/api/v1/products/{$this->rice->id}", ['name' => 'Rice 1kg', 'sku' => 'RICE', 'selling_price' => 5])->assertOk();
        $this->assertSame('3.0000', $this->cost());
        $this->putJson("/api/v1/products/{$this->rice->id}", ['name' => 'Rice 1kg', 'sku' => 'RICE', 'selling_price' => 5, 'cost_price' => 3.5])->assertOk();
        $this->assertSame(['Purchase received', 'Manual change'], ProductCostChange::orderBy('id')->pluck('reason')->all());
    }
}
