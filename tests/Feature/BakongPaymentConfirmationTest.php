<?php

namespace Tests\Feature;

use App\Contracts\BakongGateway;
use App\Models\Business;
use App\Models\InventoryMovement;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Services\Bakong\BakongPaymentExpiryService;
use App\Services\Bakong\MockBakongGateway;
use App\Services\Bakong\MockPaymentConfirmationService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

class BakongPaymentConfirmationTest extends TestCase
{
    public function test_mock_confirmation_returns_404_in_production(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $route = app('router')->getRoutes()->match(
            \Illuminate\Http\Request::create(
                '/api/v1/payments/1/mock-confirm',
                'POST'
            )
        );
        $this->assertSame(
            'App\Http\Controllers\Api\V1\PaymentController@mockConfirm',
            $route->getActionName()
        );

        $confirmation = \Mockery::mock(
            MockPaymentConfirmationService::class
        );
        $confirmation->shouldNotReceive('confirm');
        $this->app->instance(
            MockPaymentConfirmationService::class,
            $confirmation
        );

        $originalEnvironment = $this->app->environment();

        try {
            $this->app['env'] = 'production';

            $this->postJson('/api/v1/payments/1/mock-confirm')
                ->assertNotFound();
        } finally {
            $this->app['env'] = $originalEnvironment;
        }
    }

    public function test_qr_checkout_passes_the_business_merchant_to_the_gateway(): void
    {
        $user = $this->actingAsRole('sokha@sbs.com');
        $business = $user->business;
        $business->update([
            'bakong_account_id' => 'angkormart@bank',
            'bakong_merchant_name' => 'Angkor Mart',
            'bakong_merchant_city' => 'Phnom Penh',
        ]);

        $gateway = \Mockery::mock(BakongGateway::class);
        $gateway->shouldReceive('createKhqr')
            ->once()
            ->withArgs(function (
                $amount,
                $currency,
                $reference,
                $merchantBusiness
            ) use ($business) {
                return $merchantBusiness instanceof Business
                    && $merchantBusiness->is($business)
                    && $merchantBusiness->bakong_account_id === 'angkormart@bank'
                    && $merchantBusiness->bakong_merchant_name === 'Angkor Mart'
                    && $merchantBusiness->bakong_merchant_city === 'Phnom Penh';
            })
            ->andReturnUsing(function (
                $amount,
                $currency,
                $reference,
                $merchantBusiness
            ) {
                return [
                    'qr_data' => 'MOCK-KHQR:' . $reference . ':' . Str::uuid(),
                    'qr_reference' => $reference,
                    'amount' => $amount,
                    'currency' => $currency,
                    'status' => 'pending',
                    'expires_at' => now()->addMinutes(5),
                ];
            });

        $this->app->instance(BakongGateway::class, $gateway);

        $product = Product::where('sku', 'SKU-1004')->firstOrFail();

        $this->postJson('/api/v1/pos/checkout', [
            'items' => [
                [
                    'product_id' => $product->id,
                    'qty' => 1,
                ],
            ],
            'payment_method' => 'qr',
            'currency' => 'USD',
        ])->assertCreated();
    }

    /**
     * QR checkout creates a pending sale and confirmation completes it.
     */
    public function test_mock_qr_payment_confirmation_completes_sale(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $product = Product::where('sku', 'SKU-1004')->firstOrFail();
        $before = (float) $product->stock;

        $checkout = $this->postJson('/api/v1/pos/checkout', [
            'items' => [
                [
                    'product_id' => $product->id,
                    'qty' => 2,
                ],
            ],
            'payment_method' => 'qr',
            'currency' => 'USD',
        ]);

        $checkout->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.payment_status', 'unpaid');

        $sale = Sale::findOrFail($checkout->json('data.id'));
        $payment = $sale->payments()->firstOrFail();

        $this->assertSame('qr', $payment->method);
        $this->assertSame('pending', $payment->status);
        $this->assertNotNull($payment->qr_data);

        $this->assertStringStartsWith(
            'MOCK-KHQR:',
            $payment->qr_data
        );

        // Verify QR MD5 hash generation and storage.
        $this->assertNotNull($payment->qr_md5);
        $this->assertSame(
            md5($payment->qr_data),
            $payment->qr_md5
        );
        $this->assertSame(32, strlen($payment->qr_md5));

        // Stock is reserved during checkout.
        $this->assertSame(
            $before - 2,
            (float) Product::find($product->id)->stock
        );

        $this->postJson(
            "/api/v1/payments/{$payment->id}/mock-confirm"
        )
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.payment.status', 'paid')
            ->assertJsonPath('data.sale.status', 'completed')
            ->assertJsonPath('data.sale.payment_status', 'paid')
            ->assertJsonPath('data.already_confirmed', false)
            ->assertJsonPath('data.expired', false);

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertNotNull($payment->fresh()->paid_at);

        $this->assertSame('completed', $sale->fresh()->status);
        $this->assertSame('paid', $sale->fresh()->payment_status);

        // Confirmation must not deduct stock again.
        $this->assertSame(
            $before - 2,
            (float) Product::find($product->id)->stock
        );
    }

    /**
     * Repeated confirmation must not process payment or stock twice.
     */
    public function test_repeated_mock_confirmation_is_idempotent(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $product = Product::where('sku', 'SKU-1004')->firstOrFail();
        $before = (float) $product->stock;

        $checkout = $this->postJson('/api/v1/pos/checkout', [
            'items' => [
                [
                    'product_id' => $product->id,
                    'qty' => 3,
                ],
            ],
            'payment_method' => 'qr',
        ]);

        $checkout->assertCreated();

        $sale = Sale::findOrFail($checkout->json('data.id'));
        $payment = $sale->payments()->firstOrFail();

        // Verify QR MD5 hash.
        $this->assertNotNull($payment->qr_md5);
        $this->assertSame(
            md5($payment->qr_data),
            $payment->qr_md5
        );
        $this->assertSame(32, strlen($payment->qr_md5));

        $url = "/api/v1/payments/{$payment->id}/mock-confirm";

        $this->postJson($url)->assertOk();

        $this->postJson($url)
            ->assertOk()
            ->assertJsonPath('data.payment.status', 'paid')
            ->assertJsonPath('data.sale.status', 'completed')
            ->assertJsonPath('data.already_confirmed', true);

        $this->assertSame(
            $before - 3,
            (float) Product::find($product->id)->stock
        );

        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_khr_confirmation_uses_sale_amount_in_payment_currency(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $product = Product::where('sku', 'SKU-1004')->firstOrFail();
        $checkout = $this->postJson('/api/v1/pos/checkout', [
            'items' => [
                [
                    'product_id' => $product->id,
                    'qty' => 2,
                ],
            ],
            'payment_method' => 'qr',
            'currency' => 'KHR',
        ]);
        $checkout->assertCreated();

        $sale = Sale::findOrFail($checkout->json('data.id'));
        $payment = $sale->payments()->firstOrFail();
        $expectedAmount = (string) $sale->total_in_currency;

        $this->assertSame('KHR', $sale->currency);
        $this->assertNotSame((string) $payment->amount, $expectedAmount);

        $gateway = \Mockery::mock(MockBakongGateway::class);
        $gateway->shouldReceive('simulateSuccessfulPayment')
            ->once()
            ->with(
                $payment->qr_data,
                $payment->qr_reference,
                $expectedAmount,
                'KHR'
            )
            ->andReturn([
                'status' => 'paid',
                'amount' => $expectedAmount,
                'currency' => 'KHR',
                'transaction_hash' => 'MOCK-test-transaction',
                'paid_at' => now(),
            ]);
        $this->app->instance(MockBakongGateway::class, $gateway);

        $this->postJson(
            "/api/v1/payments/{$payment->id}/mock-confirm"
        )
            ->assertOk()
            ->assertJsonPath('data.payment.status', 'paid');
    }

    public function test_confirmation_rejects_a_mismatched_payment_amount(): void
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
            'payment_method' => 'qr',
            'currency' => 'USD',
        ]);
        $checkout->assertCreated();

        $sale = Sale::findOrFail($checkout->json('data.id'));
        $payment = $sale->payments()->firstOrFail();

        $gateway = \Mockery::mock(MockBakongGateway::class);
        $gateway->shouldReceive('simulateSuccessfulPayment')
            ->once()
            ->andReturn([
                'status' => 'paid',
                'amount' => '0.00',
                'currency' => 'USD',
                'transaction_hash' => 'MOCK-invalid-amount',
                'paid_at' => now(),
            ]);
        $this->app->instance(MockBakongGateway::class, $gateway);

        $this->postJson(
            "/api/v1/payments/{$payment->id}/mock-confirm"
        )->assertUnprocessable();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $sale->fresh()->status);
    }

    /**
     * Expired QR confirmation cancels the sale and restores stock once.
     */
    public function test_expired_mock_qr_cancels_sale_and_restores_stock(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $product = Product::where('sku', 'SKU-1004')->firstOrFail();
        $before = (float) $product->stock;

        $checkout = $this->postJson('/api/v1/pos/checkout', [
            'items' => [
                [
                    'product_id' => $product->id,
                    'qty' => 2,
                ],
            ],
            'payment_method' => 'qr',
        ]);

        $checkout->assertCreated();

        $sale = Sale::findOrFail($checkout->json('data.id'));
        $payment = $sale->payments()->firstOrFail();

        // Verify QR MD5 hash.
        $this->assertNotNull($payment->qr_md5);
        $this->assertSame(
            md5($payment->qr_data),
            $payment->qr_md5
        );
        $this->assertSame(32, strlen($payment->qr_md5));

        // Simulate an expired QR code.
        $payment->update([
            'expired_at' => now()->subMinute(),
        ]);

        // Stock was deducted during checkout.
        $this->assertSame(
            $before - 2,
            (float) Product::find($product->id)->stock
        );

        $this->postJson(
            "/api/v1/payments/{$payment->id}/mock-confirm"
        )
            ->assertOk()
            ->assertJsonPath('data.payment.status', 'expired')
            ->assertJsonPath('data.sale.status', 'cancelled')
            ->assertJsonPath('data.expired', true);

        $this->assertSame('expired', $payment->fresh()->status);
        $this->assertSame('cancelled', $sale->fresh()->status);

        // Stock must be restored exactly once.
        $this->assertSame(
            $before,
            (float) Product::find($product->id)->stock
        );
    }

    public function test_expiry_command_restores_inventory_without_confirmation_polling(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $product = Product::where('sku', 'SKU-1004')->firstOrFail();
        $before = (float) $product->stock;

        $checkout = $this->postJson('/api/v1/pos/checkout', [
            'items' => [
                [
                    'product_id' => $product->id,
                    'qty' => 2,
                ],
            ],
            'payment_method' => 'qr',
        ]);
        $checkout->assertCreated();

        $sale = Sale::findOrFail($checkout->json('data.id'));
        $payment = $sale->payments()->firstOrFail();
        $payment->update([
            'expired_at' => now()->subMinute(),
        ]);

        $this->assertSame(0, Artisan::call('bakong:expire-pending'));
        $this->assertSame('expired', $payment->fresh()->status);
        $this->assertSame('cancelled', $sale->fresh()->status);
        $this->assertSame(
            $before,
            (float) Product::find($product->id)->stock
        );

        Artisan::call('bakong:expire-pending');
        $this->assertSame(
            $before,
            (float) Product::find($product->id)->stock
        );
    }

    public function test_expiry_rolls_back_a_failed_payment_and_continues_with_remaining_payments(): void
    {
        $this->actingAsRole('sokha@sbs.com');
        Log::spy();

        $products = Product::whereIn('sku', ['SKU-1004', 'SKU-1005'])
            ->orderBy('id')
            ->get();
        $this->assertCount(2, $products);

        $stockBeforeCheckout = $products->mapWithKeys(
            fn (Product $product) => [
                $product->id => (float) $product->stock,
            ]
        );

        $checkout = $this->postJson('/api/v1/pos/checkout', [
            'items' => $products->map(fn (Product $product) => [
                'product_id' => $product->id,
                'qty' => 1,
            ])->all(),
            'payment_method' => 'qr',
        ]);
        $checkout->assertCreated();

        $sale = Sale::findOrFail($checkout->json('data.id'));
        $payment = $sale->payments()->firstOrFail();
        $saleItems = SaleItem::query()
            ->where('sale_id', $sale->id)
            ->orderBy('id')
            ->get();
        $firstProductId = $saleItems[0]->product_id;
        $lastItem = $saleItems->last();
        $lastProduct = Product::findOrFail($lastItem->product_id);
        $firstProductStockAfterCheckout = Product::findOrFail($firstProductId)->stock;
        $this->assertSame(
            $stockBeforeCheckout[$firstProductId] - 1,
            (float) $firstProductStockAfterCheckout
        );
        $lastProduct->delete();
        $payment->update([
            'expired_at' => now()->subMinute(),
        ]);

        $healthyProduct = Product::findOrFail($firstProductId);
        $healthyStockBeforeCheckout = (float) $healthyProduct->stock;
        $healthyCheckout = $this->postJson('/api/v1/pos/checkout', [
            'items' => [
                [
                    'product_id' => $healthyProduct->id,
                    'qty' => 1,
                ],
            ],
            'payment_method' => 'qr',
        ]);
        $healthyCheckout->assertCreated();

        $healthySale = Sale::findOrFail($healthyCheckout->json('data.id'));
        $healthyPayment = $healthySale->payments()->firstOrFail();
        $healthyPayment->update([
            'expired_at' => now()->subMinute(),
        ]);

        $movementCountBeforeExpiry = InventoryMovement::query()
            ->where('product_id', $firstProductId)
            ->count();

        $this->assertSame(
            1,
            app(BakongPaymentExpiryService::class)->expirePending()
        );

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $sale->fresh()->status);
        $this->assertSame(
            (float) $firstProductStockAfterCheckout,
            (float) Product::findOrFail($firstProductId)->stock
        );
        $this->assertSame('expired', $healthyPayment->fresh()->status);
        $this->assertSame('cancelled', $healthySale->fresh()->status);
        $this->assertSame(
            $healthyStockBeforeCheckout,
            (float) Product::findOrFail($firstProductId)->stock
        );
        $this->assertSame(
            $movementCountBeforeExpiry + 1,
            InventoryMovement::query()
                ->where('product_id', $firstProductId)
                ->count()
        );

        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(function (string $message, array $context) use ($payment, $lastItem) {
                return $message === 'Failed to expire pending Bakong payment.'
                    && (int) $context['payment_id'] === (int) $payment->id
                    && $context['exception_class'] === \RuntimeException::class
                    && str_contains(
                        $context['exception_message'],
                        "sale item {$lastItem->id}"
                    );
            });
    }

    /**
     * Cash payments cannot use the mock QR confirmation endpoint.
     */
    public function test_cash_payment_cannot_use_mock_qr_confirmation(): void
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

        $checkout->assertCreated();

        $sale = Sale::findOrFail($checkout->json('data.id'));
        $payment = $sale->payments()->firstOrFail();

        // Cash payments must not contain QR data or QR MD5.
        $this->assertNull($payment->qr_data);
        $this->assertNull($payment->qr_md5);

        $this->postJson(
            "/api/v1/payments/{$payment->id}/mock-confirm"
        )->assertUnprocessable();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('completed', $sale->fresh()->status);
    }
}
