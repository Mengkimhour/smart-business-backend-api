<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Services\CurrencyService;
use Tests\Support\SmallShop;
use Tests\TestCase;

/** ISSUE-005, 008, 009, 010, 021, 034, 051, 063, 064: selling in the POS. */
class CheckoutRulesTest extends TestCase
{
    use SmallShop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openShop();
        $this->as('sales');
    }

    public function test_the_same_checkout_twice_creates_one_sale(): void
    {
        $key = ['idempotency_key' => 'cart-0001'];
        $first = $this->checkout(['APPLE' => 2], $key)->assertCreated();
        $second = $this->checkout(['APPLE' => 2], $key)->assertCreated();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, Sale::count());
        $this->assertSame(1, Payment::count());
        $this->assertSame(98.0, $this->stock($this->apple));
    }

    public function test_a_changed_cart_with_the_same_key_is_refused(): void
    {
        $key = ['idempotency_key' => 'cart-0002'];
        $this->checkout(['APPLE' => 2], $key + ['expected_total' => 4.4])->assertCreated();

        $this->checkout(['APPLE' => 3], $key)->assertStatus(409);
        $this->checkout(['APPLE' => 2], $key + ['payment_method' => 'card'])->assertStatus(409);
        $this->checkout(['APPLE' => 2], $key + ['discount_percent' => 50, 'expected_total' => 2.2])->assertStatus(409);
        $this->checkout(['APPLE' => 2], $key + ['currency' => 'KHR'])->assertStatus(409);
        $this->assertSame(1, Sale::count());
    }

    public function test_the_same_key_in_another_business_is_independent(): void
    {
        $this->checkout(['APPLE' => 1], ['idempotency_key' => 'cart-0003'])->assertCreated();
        $this->actingAsRole('piseth@sbs.com');
        $product = Product::where('sku', 'SKU-1001')->firstOrFail();
        $this->postJson('/api/v1/pos/checkout', [
            'items' => [['product_id' => $product->id, 'qty' => 1]], 'payment_method' => 'cash', 'idempotency_key' => 'cart-0003',
        ])->assertCreated();
        $this->assertSame(2, Sale::withoutGlobalScopes()->where('idempotency_key', 'cart-0003')->count());
    }

    public function test_every_payment_method_works_in_both_currencies(): void
    {
        // 2.00 + 10% tax = 2.20 USD = 8800 KHR
        foreach (['cash', 'card', 'bank_transfer'] as $method) {
            foreach (['USD' => 2.2, 'KHR' => 8800.0] as $currency => $total) {
                $data = $this->checkout(['APPLE' => 1], ['payment_method' => $method, 'currency' => $currency])->assertCreated()->json('data');
                $this->assertEquals($total, $data['total_in_currency'], "$method $currency");
                $this->assertEquals(2.2, $data['total']);
                $this->assertSame($currency, $data['payment_currency']);
                $this->assertSame(['completed', 'paid'], [$data['status'], $data['payment_status']]);
                $this->assertEquals($total, $data['received']);
                $this->assertEquals(0, $data['change']);
            }
        }
    }

    public function test_an_amount_sent_with_a_card_payment_is_ignored(): void
    {
        // Older pages sent the USD total together with the currency KHR.
        $this->checkout(['APPLE' => 1], ['payment_method' => 'card', 'currency' => 'KHR', 'received' => 2.2])
            ->assertCreated()->assertJsonPath('data.received', 8800);
    }

    public function test_change_is_in_the_payment_currency(): void
    {
        $data = $this->checkout(['APPLE' => 1], ['currency' => 'KHR', 'received' => 10000])->assertCreated()->json('data');
        $this->assertEquals([10000, 1200, 'KHR'], [$data['received'], $data['change'], $data['payment_currency']]);

        $this->checkout(['APPLE' => 1], ['currency' => 'KHR', 'received' => 8799])->assertStatus(422)->assertJsonValidationErrors('received');
    }

    public function test_wholesale_uses_the_wholesale_price_only_when_it_is_set(): void
    {
        $this->as('manager');
        // 1.50 + 1.25 = 2.75, tax 0.28 (0.275), total 3.03
        $this->checkout(['APPLE' => 1, 'BREAD' => 1], ['mode' => 'wholesale'])->assertCreated()
            ->assertJsonPath('data.subtotal', 2.75)->assertJsonPath('data.total', 3.03);

        $this->apple->update(['wholesale_price' => 0]);
        $this->checkout(['APPLE' => 1], ['mode' => 'wholesale'])->assertCreated()->assertJsonPath('data.subtotal', 2);
    }

    public function test_the_sale_stops_when_the_price_on_the_screen_is_old(): void
    {
        $this->checkout(['APPLE' => 1], ['expected_total' => 2.2])->assertCreated();
        $this->apple->update(['selling_price' => 3]);
        $this->checkout(['APPLE' => 1], ['expected_total' => 2.2])->assertStatus(422)->assertJsonValidationErrors('expected_total');
        $this->assertSame(1, Sale::count());
    }

    public function test_stock_is_taken_from_the_selected_branch_only(): void
    {
        $this->checkout(['APPLE' => 1], ['branch_id' => $this->branchB->id])->assertForbidden();
        $this->as('admin');
        $this->checkout(['APPLE' => 1], ['branch_id' => $this->branchB->id])->assertStatus(422);

        Inventory::create(['business_id' => $this->shop->id, 'branch_id' => $this->branchB->id, 'product_id' => $this->apple->id, 'quantity' => 3]);
        $this->checkout(['APPLE' => 1], ['branch_id' => $this->branchB->id])->assertCreated();
        $this->assertSame(2.0, $this->stock($this->apple, $this->branchB));
        $this->assertSame(100.0, $this->stock($this->apple, $this->branchA));

        $stock = fn (string $query) => $this->getJson("/api/v1/products?search=apple{$query}")->assertOk()->json('data.0');
        $this->assertEquals(102, $stock('')['stock']);
        $this->assertEquals(2, $stock("&branch_id={$this->branchB->id}")['stock']);
        $this->assertSame('low_stock', $stock("&branch_id={$this->branchB->id}")['stock_status']);
        $this->assertEquals(0, $this->getJson("/api/v1/products?search=bread&branch_id={$this->branchB->id}")->json('data.0.stock'));
    }

    public function test_products_are_found_by_barcode_in_any_case(): void
    {
        foreach (['bc-apple', 'BC-APPLE', 'aPPle'] as $term) {
            $this->getJson('/api/v1/products?search='.$term)->assertOk()->assertJsonPath('meta.total', 1);
        }
        // "%" and "_" are normal characters, not wildcards.
        $this->getJson('/api/v1/products?search=%25')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/products?search=_')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_a_new_exchange_rate_is_used_at_once_and_old_sales_keep_theirs(): void
    {
        $old = $this->sell(['APPLE' => 1], ['currency' => 'KHR']);
        app(CurrencyService::class)->setRate($this->shop, 4100, $this->staff['admin']->id);
        $new = $this->sell(['APPLE' => 1], ['currency' => 'KHR']);

        $this->assertSame(['8800.00', '9020.00'], [$old->fresh()->total_in_currency, $new->total_in_currency]);
        $this->assertSame('4000.000000', $old->fresh()->exchange_rate);
    }

    public function test_payment_api_shows_amount_and_currency_that_belong_together(): void
    {
        $sale = $this->sell(['APPLE' => 1], ['currency' => 'KHR']);
        $this->as('accountant');
        $this->getJson('/api/v1/payments/'.$sale->payments()->value('id'))->assertOk()
            ->assertJsonPath('data.amount', '8800.00')->assertJsonPath('data.currency', 'KHR')->assertJsonPath('data.amount_usd', '2.20');
    }

    public function test_rounding_is_exact(): void
    {
        $currency = app(CurrencyService::class);
        $this->assertSame('1.01', $currency->round('1.005', 2));
        $this->assertSame('1.01', $currency->round(1.005, 2));
        $this->assertSame('-1.01', $currency->round('-1.005', 2));
        $this->assertSame('8904', $currency->fromBase('2.20', 'KHR', '4047.2'));
        $this->assertSame('1000.00', $currency->toBase('4047000', 'KHR', '4047'));
    }
}
