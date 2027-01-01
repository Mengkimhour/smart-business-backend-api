<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Supplier;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SmallShop;
use Tests\TestCase;

/** PRA-015, 016, 021, 024, 025: numbers that do not fit, barcodes, customers, reasons and the order list. */
class InputLimitsTest extends TestCase
{
    use SmallShop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openShop(taxRate: 0);
        $this->as('super_admin');
    }

    /** @return array<string, array{string, array<string, mixed>, string}> */
    public static function hugeNumbers(): array
    {
        $product = ['name' => 'X', 'sku' => 'X', 'cost_price' => 1, 'selling_price' => 1];
        $cases = [];
        foreach (['1e30', '100000000', '99999999999999999999', 'NaN', '-1'] as $value) {
            $cases["price {$value}"] = ['products', ['selling_price' => $value] + $product, 'selling_price'];
            $cases["cost {$value}"] = ['products', ['cost_price' => $value] + $product, 'cost_price'];
            $cases["stock {$value}"] = ['products', ['stock' => $value] + $product, 'stock'];
            $cases["reorder level {$value}"] = ['products', ['reorder_level' => $value] + $product, 'reorder_level'];
        }
        $cases['category'] = ['products', ['category_id' => '99999999999999999999'] + $product, 'category_id'];
        $cases['expense'] = ['expenses', ['category' => 'rent', 'amount' => '1e20', 'date' => '2026-01-01'], 'amount'];
        $cases['cash'] = ['pos/checkout', ['received' => '1e20'], 'received'];
        $cases['expected total'] = ['pos/checkout', ['expected_total' => '1e20'], 'expected_total'];
        $cases['discount'] = ['pos/checkout', ['discount_percent' => 101], 'discount_percent'];
        $cases['customer'] = ['pos/checkout', ['customer_id' => '99999999999999999999'], 'customer_id'];
        $cases['adjustment'] = ['inventory/adjust', ['qty' => '1e12'], 'qty'];
        $cases['role discount'] = ['roles', ['name' => 'X', 'max_discount_percent' => 1000], 'max_discount_percent'];

        // "stock" and "category" read 100000000 as a normal number, which is above the limit too
        return $cases;
    }

    #[DataProvider('hugeNumbers')]
    public function test_numbers_that_do_not_fit_are_refused_with_a_message(string $path, array $data, string $field): void
    {
        $this->postJson("/api/v1/{$path}", $data)->assertStatus(422)->assertJsonValidationErrors($field);
    }

    public function test_a_calculated_total_that_is_too_large_is_refused(): void
    {
        $this->apple->update(['selling_price' => '99999999.99']);
        Inventory::query()->where('product_id', $this->apple->id)->update(['quantity' => 200000]);
        $this->checkout(['APPLE' => 100000])->assertStatus(422);
        $this->checkout(['APPLE' => 1], ['payment_method' => 'card', 'currency' => 'KHR'])->assertCreated();

        $supplier = Supplier::create(['business_id' => $this->shop->id, 'name' => 'Farm']);
        $this->postJson('/api/v1/purchases', ['supplier_id' => $supplier->id, 'branch_id' => $this->branchA->id, 'items' => [
            ['product_id' => $this->apple->id, 'qty' => 9999999, 'cost' => 99999999.99],
        ]])->assertStatus(422);
        $this->assertSame(1, Sale::count());
    }

    /** @return array<int, array{string}> */
    public static function addresses(): array
    {
        return array_map(fn ($path) => [$path], ['orders/%s', 'products/%s', 'purchases/%s', 'payments/%s', 'refunds/%s', 'users/%s', 'inventory/transfers/%s', 'orders/%s/refund-options']);
    }

    #[DataProvider('addresses')]
    public function test_an_id_that_is_too_long_does_not_exist(string $path): void
    {
        foreach (['99999999999999999999', '9223372036854775808', '999999999999999999', '0'] as $id) {
            $this->getJson('/api/v1/'.sprintf($path, $id))->assertNotFound();
        }
    }

    public function test_filters_and_pages_never_cause_a_server_error(): void
    {
        foreach (['orders?customer_id=99999999999999999999', 'orders?branch_id=abc', 'products?category_id=99999999999999999999', 'inventory/movements?branch_id=99999999999999999999', 'reports/overview?branch_id=99999999999999999999'] as $path) {
            $this->getJson("/api/v1/{$path}")->assertStatus(422);
        }
        foreach (['orders', 'products', 'customers', 'purchases'] as $list) {
            $this->getJson("/api/v1/{$list}?page=99999999999999999999")->assertOk();
            $this->getJson("/api/v1/{$list}?page=-1&per_page=-5")->assertSuccessful();
        }
    }

    // Customers

    public function test_an_unknown_customer_stops_the_sale_and_a_walk_in_customer_does_not(): void
    {
        $foreign = Customer::withoutGlobalScopes()->where('business_id', '<>', $this->shop->id)->value('id');
        foreach ([$foreign, 999999999] as $id) {
            $this->checkout(['APPLE' => 1], ['customer_id' => $id])->assertStatus(422)->assertJsonValidationErrors('customer_id');
        }
        $this->assertSame(0, Sale::count());

        $this->assertNull($this->sell(['APPLE' => 1], ['customer_id' => null])->customer_id);
        $customer = $this->customer('Bopha');
        $sale = $this->sell(['APPLE' => 1], ['customer_id' => $customer->id]);

        // The receipt keeps the name of that day
        $customer->update(['name' => 'Bopha New']);
        $this->getJson("/api/v1/orders/{$sale->id}")->assertJsonPath('data.customer_name', 'Bopha');
        $this->assertCount(1, $this->getJson('/api/v1/orders?search=Bopha')->json('data'));
    }

    // Stock adjustments

    public function test_an_adjustment_needs_a_reason_and_keeps_every_detail(): void
    {
        $data = ['product_id' => $this->apple->id, 'branch_id' => $this->branchA->id, 'type' => 'out', 'qty' => 3];
        foreach ([null, '', '  ', 'ab'] as $reason) {
            $this->postJson('/api/v1/inventory/adjust', $data + ['reason' => $reason])->assertStatus(422)->assertJsonValidationErrors('reason');
        }
        $this->assertSame(100.0, $this->stock($this->apple));

        $this->postJson('/api/v1/inventory/adjust', $data + ['reason' => 'Broken in the shop'])->assertSuccessful();
        $row = $this->getJson('/api/v1/inventory/movements')->json('data.0');
        $this->assertSame([100, -3, 97], [(int) $row['quantity_before'], (int) $row['qty'], (int) $row['quantity_after']]);
        $this->assertSame('Broken in the shop', $row['reason']);
        $movement = InventoryMovement::query()->latest('id')->firstOrFail();
        $this->assertSame([$this->staff['super_admin']->id, $this->branchA->id], [$movement->user_id, $movement->branch_id]);
        $this->assertNotNull($movement->created_at);
    }

    // Barcodes

    private function newProduct(string $sku, ?string $barcode)
    {
        return $this->postJson('/api/v1/products', ['name' => $sku, 'sku' => $sku, 'barcode' => $barcode, 'cost_price' => 1, 'selling_price' => 2]);
    }

    public function test_a_barcode_belongs_to_one_product_of_a_business(): void
    {
        $id = $this->newProduct('ONE', ' 0012345 ')->assertCreated()->assertJsonPath('data.barcode', '0012345')->json('data.id');
        foreach (['0012345', '00 12 345', ' 0012345'] as $same) {
            $this->newProduct('TWO', $same)->assertStatus(422)->assertJsonValidationErrors('barcode');
        }
        // Zeros in front are part of the code
        $this->newProduct('THREE', '12345')->assertCreated();
        $this->newProduct('FOUR', null)->assertCreated();
        $this->newProduct('FIVE', '')->assertCreated();

        // Saving the same product again is fine, taking the code of another one is not
        $save = ['name' => 'ONE', 'sku' => 'ONE', 'selling_price' => 2];
        $this->putJson("/api/v1/products/{$id}", $save + ['barcode' => '0012345'])->assertOk();
        $this->putJson("/api/v1/products/{$id}", $save + ['barcode' => '12345'])->assertStatus(422);

        $this->actingAsRole('sokha@sbs.com');
        $this->newProduct('OTHER-SHOP', '0012345')->assertCreated();
    }

    public function test_the_migration_keeps_old_duplicates_and_the_report_lists_them(): void
    {
        $first = $this->product('Old one', 'OLD1', 1, 2, null);
        $second = $this->product('Old two', 'OLD2', 1, 2, null);
        $migration = require database_path('migrations/2027_01_02_000005_make_barcodes_unique.php');
        $migration->down();
        DB::table('products')->whereIn('id', [$first->id, $second->id])->update(['barcode' => '777']);
        $migration->up();

        $keys = Product::query()->whereKey([$first->id, $second->id])->orderBy('id')->pluck('barcode_key', 'id')->all();
        $this->assertSame([$first->id => '777', $second->id => null], $keys);
        $this->assertSame(2, Product::query()->where('barcode', '777')->count());
        $this->artisan('data:reconcile', ['--business' => $this->shop->id])->expectsOutputToContain('Products with the same barcode')->assertSuccessful();
    }

    // Order list

    public function test_the_order_list_needs_the_same_number_of_queries_for_every_length(): void
    {
        $queries = function (int $orders): int {
            while (Sale::count() < $orders) {
                $this->sell(['APPLE' => 1, 'BREAD' => 1], ['customer_id' => $this->customer()->id]);
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->assertCount($orders, $this->getJson('/api/v1/orders?per_page=100')->assertOk()->json('data'));
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $few = $queries(2);
        $this->assertSame($few, $queries(25));
        $this->assertLessThan(15, $few);
    }
}
