<?php

namespace Tests\Feature;

use App\Contracts\BakongGateway;
use App\Models\Business;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\Sale;
use App\Services\Bakong\BakongPaymentExpiryService;
use App\Services\Bakong\BakongPaymentService;
use App\Services\Bakong\RealBakongGateway;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\SmallShop;
use Tests\TestCase;

/**
 * ISSUE-011, 012, 033: QR payments. No test here talks to the real bank:
 * the answers of the bank are made up, so these tests do not prove that the
 * live Bakong connection works.
 */
class QrPaymentLifecycleTest extends TestCase
{
    use SmallShop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openShop();
        $this->shop->update(['bakong_account_id' => 'small_shop@test', 'bakong_merchant_name' => 'Small Shop', 'bakong_merchant_city' => 'Phnom Penh']);
        $this->as('super_admin');
    }

    /** @return array{0: Sale, 1: Payment} */
    private function qrOrder(array $extra = []): array
    {
        $sale = $this->sell(['APPLE' => 1], $extra + ['payment_method' => 'qr']);

        return [$sale, $sale->payments()->sole()];
    }

    /** The bank answers with this result from now on. An exception stands for "no connection". */
    private function bankSays(array|\Throwable $result): void
    {
        $gateway = new class($result) implements BakongGateway
        {
            public function __construct(private array|\Throwable $result) {}

            public function createKhqr(string $amount, string $currency, string $reference, Business $business): array
            {
                return [];
            }

            public function checkPayment(string $qrMd5): array
            {
                return $this->result instanceof \Throwable ? throw $this->result : $this->result;
            }
        };
        $this->app->instance(BakongGateway::class, $gateway);
        $this->app->forgetInstance(BakongPaymentExpiryService::class);
    }

    private function paid(Payment $payment, array $changes = []): array
    {
        $sale = $payment->payable;

        return $changes + ['status' => 'paid_candidate', 'response_code' => 0, 'amount' => $sale->total_in_currency,
            'currency' => $sale->currency, 'to_account_id' => 'small_shop@test', 'transaction_hash' => str_repeat('a', 64)];
    }

    private function check(Payment $payment)
    {
        $this->travel(4)->seconds(); // the bank is asked at most every 3 seconds

        return $this->postJson("/api/v1/payments/{$payment->id}/check");
    }

    public function test_a_wrong_driver_never_stops_cash_sales(): void
    {
        $cash = null;

        foreach ([['local', 'nonsense'], ['production', 'sit'], ['production', 'production'], ['production', 'mock'], ['staging', 'mock']] as [$env, $driver]) {
            $this->app['env'] = $env;
            config(['services.bakong.driver' => $driver, 'services.bakong.token' => 'token']);
            $this->app->forgetInstance(BakongGateway::class);
            $this->app->forgetInstance(BakongPaymentExpiryService::class);

            try {
                $cash = $this->sell(['APPLE' => 1]);
                $this->getJson('/api/v1/pos/config')->assertOk()->assertJsonPath('data.qr.enabled', false);
                $this->checkout(['APPLE' => 1], ['payment_method' => 'qr'])->assertStatus(422)->assertJsonValidationErrors('payment_method');
                $this->patchJson("/api/v1/orders/{$cash->id}", ['status' => 'cancelled'])->assertOk();
            } finally {
                $this->app['env'] = 'testing';
            }
        }

        $this->assertSame(0, Payment::where('method', 'qr')->count());
        $this->assertSame(100.0, $this->stock($this->apple));
    }

    public function test_real_payments_need_two_switches(): void
    {
        $service = app(BakongPaymentService::class);
        $this->app['env'] = 'production';
        config(['services.bakong.driver' => 'production', 'services.bakong.token' => 'token', 'services.bakong.production_enabled' => false]);

        try {
            $this->assertSame('not_available', $service->availability($this->shop)['reason']);
            config(['services.bakong.production_enabled' => true]);
            $this->assertTrue($service->availability($this->shop)['enabled']);
            config(['services.bakong.token' => '']);
            $this->assertSame('not_configured', $service->availability($this->shop)['reason']);
            config(['services.bakong.token' => 'token']);
            $this->shop->bakong_merchant_city = null;
            $this->assertSame('merchant_incomplete', $service->availability($this->shop)['reason']);

            // The production host is used only now, and never the test host.
            Http::fake(['https://api-bakong.nbc.gov.kh/*' => Http::response(['responseCode' => 1, 'errorCode' => 1, 'responseMessage' => 'Transaction could not be found. Please check and try again.', 'data' => null])]);
            config(['services.bakong.base_url' => 'https://api-bakong.nbc.gov.kh']);
            $this->assertInstanceOf(RealBakongGateway::class, app(BakongGateway::class));
            app(BakongGateway::class)->checkPayment(md5('x'));
            Http::assertSent(fn (Request $request) => $request->url() === 'https://api-bakong.nbc.gov.kh/v1/check_transaction_by_md5');
            config(['services.bakong.base_url' => 'https://sit-api-bakong.nbc.gov.kh']);
            $this->expectException(\RuntimeException::class);
            app(BakongGateway::class)->checkPayment(md5('x'));
        } finally {
            $this->app['env'] = 'testing';
            $this->app->forgetInstance(BakongGateway::class);
        }
    }

    public function test_the_pos_check_completes_a_paid_order_once(): void
    {
        [$sale, $payment] = $this->qrOrder(['currency' => 'KHR']);
        $this->bankSays(['status' => 'not_found']);
        $this->check($payment)->assertOk()->assertJsonPath('data.payment.status', 'pending')->assertJsonPath('data.sale.status', 'pending');

        $this->bankSays($this->paid($payment));
        $this->check($payment)->assertOk()->assertJsonPath('data.payment.status', 'paid')->assertJsonPath('data.sale.payment_status', 'paid');
        $this->check($payment)->assertOk()->assertJsonPath('data.payment.status', 'paid');

        $this->assertSame(1, Payment::where('payable_id', $sale->id)->where('payable_type', Sale::class)->count());
        $this->assertSame(1, Notification::where('title', "New order {$sale->number}")->count());
        $this->assertSame(99.0, $this->stock($this->apple));
    }

    public function test_a_wrong_amount_currency_or_account_never_completes_the_order(): void
    {
        [$sale, $payment] = $this->qrOrder();

        foreach ([['amount' => '2.19'], ['amount' => '2.21'], ['currency' => 'KHR'], ['to_account_id' => 'other@test'], ['transaction_hash' => '']] as $change) {
            $this->bankSays($this->paid($payment, $change));
            $this->check($payment)->assertOk()->assertJsonPath('data.payment.status', 'pending');
            $this->assertSame('pending', $sale->fresh()->status);
        }
    }

    public function test_an_order_that_was_just_paid_is_not_cancelled(): void
    {
        [$sale, $payment] = $this->qrOrder();
        $this->bankSays($this->paid($payment));
        $this->patchJson("/api/v1/orders/{$sale->id}", ['status' => 'cancelled'])->assertStatus(409);
        $this->assertSame(['completed', 'paid'], [$sale->fresh()->status, $payment->fresh()->status]);
        $this->assertSame(99.0, $this->stock($this->apple));
    }

    public function test_cancelling_waits_when_the_bank_does_not_answer(): void
    {
        [$sale, $payment] = $this->qrOrder();
        $this->bankSays(new \RuntimeException('no connection'));
        $this->patchJson("/api/v1/orders/{$sale->id}", ['status' => 'cancelled'])->assertStatus(409);
        $this->assertSame('pending', $sale->fresh()->status);

        $this->bankSays(['status' => 'not_found']);
        $this->patchJson("/api/v1/orders/{$sale->id}", ['status' => 'cancelled'])->assertOk();
        $this->assertSame(['cancelled', 'cancelled'], [$sale->fresh()->status, $payment->fresh()->status]);
        $this->assertSame(100.0, $this->stock($this->apple));
    }

    public function test_a_payment_without_an_answer_goes_to_a_manager_and_not_to_the_waste_bin(): void
    {
        [$sale, $payment] = $this->qrOrder();
        $payment->update(['expired_at' => now()->subMinutes(5)]);
        $this->bankSays(new \RuntimeException('no connection'));
        $this->artisan('bakong:expire-pending')->assertSuccessful();
        $this->assertSame('pending', $payment->fresh()->status);

        $payment->update(['expired_at' => now()->subMinutes(31)]);
        $this->artisan('bakong:expire-pending')->assertSuccessful();
        $this->artisan('bakong:expire-pending')->assertSuccessful();
        $this->assertSame('needs_review', $payment->fresh()->status);
        $this->assertSame('pending', $sale->fresh()->status);
        $this->assertSame(99.0, $this->stock($this->apple), 'stock stays reserved');
        $this->assertSame(1, Notification::where('title', "Check QR payment of {$sale->number}")->count());
        $this->getJson('/api/v1/orders?payment_review=1')->assertOk()->assertJsonPath('meta.total', 1);
        $this->patchJson("/api/v1/orders/{$sale->id}", ['status' => 'cancelled'])->assertStatus(409);
    }

    private function review(Payment $payment, array $data)
    {
        return $this->postJson("/api/v1/payments/{$payment->id}/review", $data);
    }

    public function test_a_manager_approves_with_a_bank_reference(): void
    {
        [$sale, $payment] = $this->qrOrder();
        $this->review($payment, ['decision' => 'approve', 'reference' => 'BANK-1', 'note' => 'seen'])->assertStatus(422);
        $payment->update(['status' => 'needs_review']);
        $this->review($payment, ['decision' => 'approve', 'note' => 'seen'])->assertStatus(422)->assertJsonValidationErrors('reference');
        $this->review($payment, ['decision' => 'approve', 'reference' => 'BANK-1', 'note' => 'seen in the bank app'])->assertOk()->assertJsonPath('data.sale.status', 'completed');
        $this->assertSame($this->staff['super_admin']->id, $payment->fresh()->reviewed_by);

        [, $second] = $this->qrOrder();
        $second->update(['status' => 'needs_review']);
        $this->review($second, ['decision' => 'approve', 'reference' => 'BANK-1', 'note' => 'again'])->assertStatus(422);
        $this->assertSame('needs_review', $second->fresh()->status);
    }

    public function test_a_manager_rejects_and_the_stock_comes_back(): void
    {
        [$sale, $payment] = $this->qrOrder();
        $payment->update(['status' => 'needs_review']);
        $this->review($payment, ['decision' => 'reject', 'note' => 'no money'])->assertOk()->assertJsonPath('data.sale.status', 'cancelled');
        $this->assertSame('cancelled', $payment->fresh()->status);
        $this->assertSame(100.0, $this->stock($this->apple));
        $this->review($payment, ['decision' => 'reject', 'note' => 'again'])->assertStatus(422);
        $this->assertSame(100.0, $this->stock($this->apple));
    }

    public function test_review_permissions(): void
    {
        [, $payment] = $this->qrOrder();
        $payment->update(['status' => 'needs_review']);
        foreach (['manager', 'sales', 'accountant', 'auditor'] as $role) {
            $this->as($role);
            $this->review($payment, ['decision' => 'reject', 'note' => 'x'])->assertForbidden();
        }
        $this->actingAsRole('sokha@sbs.com');
        $this->review($payment, ['decision' => 'reject', 'note' => 'x'])->assertNotFound();
        $this->check($payment)->assertNotFound();
    }

    public function test_money_that_arrives_after_the_order_was_closed_is_found(): void
    {
        [$sale, $payment] = $this->qrOrder();
        $payment->update(['expired_at' => now()->subMinute()]);
        $this->bankSays(['status' => 'not_found']);
        $this->artisan('bakong:expire-pending')->assertSuccessful();
        $this->assertSame('expired', $payment->fresh()->status);

        $this->travel(15)->minutes();
        $this->bankSays($this->paid($payment));
        $this->artisan('bakong:expire-pending')->assertSuccessful();
        $this->assertSame('needs_review', $payment->fresh()->status);
        $this->assertSame('cancelled', $sale->fresh()->status);
        $this->assertSame(100.0, $this->stock($this->apple), 'stock is not changed again');

        $this->review($payment, ['decision' => 'approve', 'reference' => 'B', 'note' => 'x'])->assertStatus(422);
        $this->review($payment, ['decision' => 'reject', 'note' => 'money returned'])->assertOk();
        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertSame(100.0, $this->stock($this->apple));
    }
}
