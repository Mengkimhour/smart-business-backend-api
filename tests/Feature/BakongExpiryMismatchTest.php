<?php

namespace Tests\Feature;

use App\Contracts\BakongGateway;
use App\Models\InventoryMovement;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Services\Bakong\BakongPaymentExpiryService;
use App\Services\InventoryService;
use Tests\TestCase;

class BakongExpiryMismatchTest extends TestCase
{
    private function makePendingQrPayment(): array
    {
        $user = $this->actingAsRole('sokha@sbs.com');

        $product = Product::where('sku', 'SKU-1004')->firstOrFail();
        $stockBefore = (float) $product->stock;

        $checkout = $this->postJson('/api/v1/pos/checkout', [
            'items' => [
                ['product_id' => $product->id, 'qty' => 1],
            ],
            'payment_method' => 'qr',
            'currency' => 'USD',
        ]);

        $checkout->assertCreated();

        $sale = Sale::findOrFail($checkout->json('data.id'));
        $payment = $sale->payments()->firstOrFail();

        return [$user, $product, $sale, $payment, $stockBefore];
    }

    private function fakeGateway(array $result): BakongGateway
    {
        return new class($result) implements BakongGateway {
            public function __construct(private array $result) {}
            public function createKhqr(string $amount, string $currency, string $reference, \App\Models\Business $business): array { return []; }
            public function checkPayment(string $qrMd5): array { return $this->result; }
        };
    }

    private function restorationMovementCount(Product $product): int
    {
        return InventoryMovement::where('product_id', $product->id)
            ->where('reason', 'Expired QR payment')
            ->where('type', 'in')
            ->count();
    }

    public function test_amount_mismatch_leaves_payment_pending(): void
    {
        [, $product, $sale, $payment, ] = $this->makePendingQrPayment();

        $stockAfterCheckout = (float) $product->fresh()->stock;
        $restorationBefore = $this->restorationMovementCount($product);

        $payment->update(['expired_at' => now()->subMinute()]);

        $business = \App\Models\Business::query()->find($sale->business_id);

        $business->update(['bakong_account_id' => 'test-account@bakong']);

        $gateway = $this->fakeGateway([
            'status' => 'paid_candidate',
            'response_code' => 0,
            'transaction_hash' => 'TX-AMOUNT',
            'to_account_id' => 'test-account@bakong',
            'currency' => 'USD',
            'amount' => '999.99',
        ]);

        $service = new BakongPaymentExpiryService(app(\App\Services\InventoryService::class), $gateway);

        $expired = $service->expirePending();

        $this->assertSame(0, $expired);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertEquals($stockAfterCheckout, (float) $product->fresh()->stock, 0.001);
        $this->assertSame($restorationBefore, $this->restorationMovementCount($product));
    }

    public function test_currency_mismatch_leaves_payment_pending(): void
    {
        [, $product, $sale, $payment, ] = $this->makePendingQrPayment();

        $stockAfterCheckout = (float) $product->fresh()->stock;
        $restorationBefore = $this->restorationMovementCount($product);

        $payment->update(['expired_at' => now()->subMinute()]);

        $business = \App\Models\Business::query()->find($sale->business_id);

        $business->update(['bakong_account_id' => 'test-account@bakong']);

        $gateway = $this->fakeGateway([
            'status' => 'paid_candidate',
            'response_code' => 0,
            'transaction_hash' => 'TX-CUR',
            'to_account_id' => 'test-account@bakong',
            'currency' => 'KHR',
            'amount' => (string) $sale->total_in_currency,
        ]);

        $service = new BakongPaymentExpiryService(app(\App\Services\InventoryService::class), $gateway);

        $expired = $service->expirePending();

        $this->assertSame(0, $expired);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertEquals($stockAfterCheckout, (float) $product->fresh()->stock, 0.001);
        $this->assertSame($restorationBefore, $this->restorationMovementCount($product));
    }

    public function test_destination_account_mismatch_leaves_payment_pending(): void
    {
        [, $product, $sale, $payment, ] = $this->makePendingQrPayment();

        $stockAfterCheckout = (float) $product->fresh()->stock;
        $restorationBefore = $this->restorationMovementCount($product);

        $business = \App\Models\Business::query()->find($sale->business_id);

        $business->update(['bakong_account_id' => 'test-account@bakong']);

        $payment->update(['expired_at' => now()->subMinute()]);

        $gateway = $this->fakeGateway([
            'status' => 'paid_candidate',
            'response_code' => 0,
            'transaction_hash' => 'TX-ACCT',
            'to_account_id' => 'foreign-account',
            'currency' => 'USD',
            'amount' => (string) $sale->total_in_currency,
        ]);

        $service = new BakongPaymentExpiryService(app(\App\Services\InventoryService::class), $gateway);

        $expired = $service->expirePending();

        $this->assertSame(0, $expired);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertEquals($stockAfterCheckout, (float) $product->fresh()->stock, 0.001);
        $this->assertSame($restorationBefore, $this->restorationMovementCount($product));
    }

    public function test_uncertain_verification_leaves_payment_pending(): void
    {
        [, $product, , $payment, ] = $this->makePendingQrPayment();

        $stockAfterCheckout = (float) $product->fresh()->stock;
        $restorationBefore = $this->restorationMovementCount($product);

        $payment->update(['expired_at' => now()->subMinute()]);

        $gateway = $this->fakeGateway(['status' => 'uncertain']);

        $service = new BakongPaymentExpiryService(app(\App\Services\InventoryService::class), $gateway);

        $expired = $service->expirePending();

        $this->assertSame(0, $expired);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertEquals($stockAfterCheckout, (float) $product->fresh()->stock, 0.001);
        $this->assertSame($restorationBefore, $this->restorationMovementCount($product));
    }

    public function test_matching_paid_candidate_marks_payment_paid_without_restoring_inventory(): void
    {
        [, $product, $sale, $payment, ] = $this->makePendingQrPayment();

        $stockAfterCheckout = (float) $product->fresh()->stock;
        $restorationBefore = $this->restorationMovementCount($product);

        $payment->update(['expired_at' => now()->subMinute()]);

$business = \App\Models\Business::query()->find($sale->business_id);

        $business->update(['bakong_account_id' => 'test-account@bakong']);

        $gateway = $this->fakeGateway([
            'status' => 'paid_candidate',
            'response_code' => 0,
            'transaction_hash' => 'TX-MATCH',
            'to_account_id' => 'test-account@bakong',
            'currency' => 'USD',
            'amount' => (string) $sale->total_in_currency,
        ]);

        $service = new BakongPaymentExpiryService(app(\App\Services\InventoryService::class), $gateway);

        $expired = $service->expirePending();

        $this->assertSame(0, $expired);
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('TX-MATCH', $payment->fresh()->transaction_hash);
        $this->assertEquals($stockAfterCheckout, (float) $product->fresh()->stock, 0.001);
        $this->assertSame($restorationBefore, $this->restorationMovementCount($product));

        $second = $service->expirePending();

        $this->assertSame(0, $second);
        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_repeated_expiry_does_not_restore_inventory_twice(): void
    {
        [$user, $product, $sale, $payment, $stockBefore] = $this->makePendingQrPayment();

        $restorationBefore = $this->restorationMovementCount($product);

        $payment->update(['expired_at' => now()->subMinute()]);

        $service = new BakongPaymentExpiryService(app(\App\Services\InventoryService::class), app(\App\Contracts\BakongGateway::class));

        $first = $service->expirePending();
        $second = $service->expirePending();

        $this->assertSame(1, $first);
        $this->assertSame(0, $second);
        $this->assertSame('expired', $payment->fresh()->status);
        $this->assertEquals($stockBefore, (float) $product->fresh()->stock, 0.001);
        $this->assertSame($restorationBefore + 1, $this->restorationMovementCount($product));
    }
}