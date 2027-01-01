<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Refund;
use App\Models\Sale;
use Tests\TestCase;

class PosCheckoutTest extends TestCase
{
    public function test_checkout_response_includes_payment_id(): void
    {
        $this->actingAsRole('sokha@sbs.com');
        $product = Product::where('sku', 'SKU-1004')->firstOrFail();

        $checkout = $this->postJson('/api/v1/pos/checkout', [
            'items' => [['product_id' => $product->id, 'qty' => 1]], 'payment_method' => 'card', 'currency' => 'USD',
        ])->assertCreated();

        $payment = Sale::findOrFail($checkout->json('data.id'))->payments()->sole();
        $checkout->assertJsonPath('data.payment_id', $payment->id)->assertJsonPath('data.payment_record_status', 'paid');
    }

    public function test_orders_list_returns_correct_payment_method(): void
    {
        $this->actingAsRole('sokha@sbs.com');
        $product = Product::where('sku', 'SKU-1004')->firstOrFail();

        foreach (['cash', 'card', 'bank_transfer'] as $method) {
            $id = $this->postJson('/api/v1/pos/checkout', [
                'items' => [['product_id' => $product->id, 'qty' => 1]], 'payment_method' => $method, 'currency' => 'USD',
            ])->assertCreated()->json('data.id');

            $order = collect($this->getJson('/api/v1/orders')->assertOk()->json('data'))->firstWhere('id', $id);
            $this->assertSame($method, $order['payment_method']);
        }
    }

    public function test_checkout_recomputes_totals_updates_stock_and_snapshots_rate(): void
    {
        $this->actingAsRole('piseth@sbs.com');

        $product = Product::where('sku', 'SKU-1001')->firstOrFail();
        $before = (float) $product->stock;

        $res = $this->postJson('/api/v1/pos/checkout', [
            'items' => [
                [
                    'product_id' => $product->id,
                    'qty' => 2,
                ],
            ],
            'discount_percent' => 5,
            'payment_method' => 'cash',
            'currency' => 'KHR',
            'received' => 10000,
            'total' => 0.01,
            'exchange_rate' => 1,
            'idempotency_key' => 'test-key-1',
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('success', true);

        $d = $res->json('data');

        // Server calculates totals instead of trusting client values.
        $this->assertEquals(1.2, (float) $d['subtotal']);
        $this->assertEquals(0.06, (float) $d['discount']);
        $this->assertEquals(0.11, (float) $d['tax']);
        $this->assertEquals(1.25, (float) $d['total']);

        $this->assertSame('KHR', $d['currency']);
        $this->assertEquals(4047.0, $d['exchange_rate']);
        $this->assertEquals(5059.0, $d['total_in_currency']);

        $this->assertEquals(
            4941.0,
            (float) $d['change']
        );

        $this->assertSame(
            $before - 2,
            (float) Product::find($product->id)->stock
        );

        // Same idempotency key must not create another sale
        // or deduct stock again.
        $again = $this->postJson('/api/v1/pos/checkout', [
            'items' => [
                [
                    'product_id' => $product->id,
                    'qty' => 2,
                ],
            ],
            'payment_method' => 'cash',
            'idempotency_key' => 'test-key-1',
        ]);

        $again->assertStatus(201);

        $this->assertSame(
            $d['number'],
            $again->json('data.number')
        );

        $this->assertSame(
            $before - 2,
            (float) Product::find($product->id)->stock
        );
    }

    public function test_checkout_rejects_insufficient_stock_and_payment(): void
    {
        $this->actingAsRole('piseth@sbs.com');

        $speaker = Product::where('sku', 'SKU-1012')->firstOrFail();

        $this->postJson('/api/v1/pos/checkout', [
            'items' => [
                [
                    'product_id' => $speaker->id,
                    'qty' => 5,
                ],
            ],
            'payment_method' => 'cash',
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Validation failed');

        $this->postJson('/api/v1/pos/checkout', [
            'items' => [
                [
                    'product_id' => $speaker->id,
                    'qty' => 1,
                ],
            ],
            'payment_method' => 'cash',
            'received' => 1,
        ])
            ->assertStatus(422)
            ->assertJsonPath(
                'errors.received.0',
                'Amount received is less than the total.'
            );
    }

    public function test_cancelling_an_order_restores_stock_and_refunds_payment_only_once(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $product = Product::where('sku', 'SKU-1004')->firstOrFail();

        $before = (float) $product->stock;

        // Create a sale that deducts 3 units.
        $checkout = $this->postJson('/api/v1/pos/checkout', [
            'items' => [
                [
                    'product_id' => $product->id,
                    'qty' => 3,
                ],
            ],
            'payment_method' => 'card',
        ]);

        $checkout->assertStatus(201);

        $id = $checkout->json('data.id');

        $sale = Sale::findOrFail($id);
        $payment = $sale->payments()->firstOrFail();

        $this->assertSame('paid', $sale->payment_status);
        $this->assertSame('paid', $payment->status);

        $this->assertSame(
            $before - 3,
            (float) Product::find($product->id)->stock
        );

        // First cancellation restores stock and records the refund. A card refund needs a
        // confirmation with the bank reference before the payment counts as returned.
        $this->patchJson("/api/v1/orders/{$id}", [
            'status' => 'cancelled',
            'reason' => 'Wrong order',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.payment_status', 'refunded');

        $refund = Refund::where('sale_id', $id)->sole();
        $this->assertSame(['recorded', 'paid'], [$refund->status, $payment->fresh()->status]);
        $this->postJson("/api/v1/refunds/{$refund->id}/confirm", ['external_reference' => 'BANK-1'])->assertOk();
        $this->assertSame('refunded', $payment->fresh()->status);

        $this->assertSame(
            $before,
            (float) Product::find($product->id)->stock
        );

        // Second cancellation must not restore stock or alter refund.
        $this->patchJson("/api/v1/orders/{$id}", [
            'status' => 'cancelled',
            'reason' => 'Wrong order',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.payment_status', 'refunded');

        $this->assertSame(
            'refunded',
            $payment->fresh()->status
        );

        $this->assertSame(
            $before,
            (float) Product::find($product->id)->stock
        );
    }

    public function test_order_update_cannot_directly_change_payment_status(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $product = Product::where('sku', 'SKU-1004')->firstOrFail();

        $checkout = $this->postJson('/api/v1/pos/checkout', [
            'items' => [
                [
                    'product_id' => $product->id,
                    'qty' => 1,
                ],
            ],
            'payment_method' => 'cash',
        ]);

        $checkout->assertStatus(201);

        $id = $checkout->json('data.id');

        // Direct payment status changes must be rejected.
        $this->patchJson("/api/v1/orders/{$id}", [
            'payment_status' => 'refunded',
        ])->assertUnprocessable();

        // The sale and payment must remain paid.
        $sale = Sale::findOrFail($id);

        $this->assertSame('paid', $sale->payment_status);

        $this->assertSame(
            'paid',
            $sale->payments()->firstOrFail()->status
        );
    }

    public function test_historical_rate_is_preserved_when_business_rate_changes(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $id = $this->postJson('/api/v1/pos/checkout', [
            'items' => [
                [
                    'product_id' => Product::first()->id,
                    'qty' => 1,
                ],
            ],
            'payment_method' => 'cash',
            'currency' => 'KHR',
        ])->json('data.id');

        $this->putJson('/api/v1/settings', [
            'exchange_rate' => 4100,
        ])
            ->assertOk()
            ->assertJsonPath('data.exchange_rate', 4100);

        $this->assertSame(
            4047.0,
            (float) Sale::find($id)->exchange_rate
        );

        $this->assertEquals(
            4100.0,
            $this->getJson('/api/v1/settings/public')
                ->json('data.exchange_rate')
        );
    }
}
