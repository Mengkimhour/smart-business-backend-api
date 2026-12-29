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
use App\Services\Bakong\RealBakongGateway;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use KHQR\BakongKHQR;
use Tests\TestCase;

class BakongPaymentConfirmationTest extends TestCase
{
    public function test_mock_confirmation_returns_404_in_production(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $route = app('router')->getRoutes()->match(
            Request::create(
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

    public function test_mock_confirmation_is_disabled_outside_mock_environments(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $confirmation = \Mockery::mock(
            MockPaymentConfirmationService::class
        );

        $confirmation->shouldNotReceive('confirm');

        $this->app->instance(
            MockPaymentConfirmationService::class,
            $confirmation
        );

        $originalEnvironment = $this->app->environment();
        $originalDriver = config('services.bakong.driver');

        try {
            // Staging must reject mock confirmation.
            config(['services.bakong.driver' => 'mock']);
            $this->app['env'] = 'staging';

            $this->postJson('/api/v1/payments/1/mock-confirm')
                ->assertNotFound();

            // Local environment with SIT driver must reject it too.
            config(['services.bakong.driver' => 'sit']);
            $this->app['env'] = 'local';

            $this->postJson('/api/v1/payments/1/mock-confirm')
                ->assertNotFound();
        } finally {
            $this->app['env'] = $originalEnvironment;

            config([
                'services.bakong.driver' => $originalDriver,
            ]);
        }
    }

    public function test_testing_environment_always_uses_mock_bakong_gateway(): void
    {
        config(['services.bakong.driver' => 'sit']);

        $this->app->forgetInstance(BakongGateway::class);

        $gateway = app(BakongGateway::class);

        $this->assertInstanceOf(
            MockBakongGateway::class,
            $gateway
        );
    }

    public function test_production_environment_rejects_sit_bakong_driver(): void
    {
        $originalEnvironment = $this->app->environment();

        config(['services.bakong.driver' => 'sit']);

        $this->app->forgetInstance(BakongGateway::class);

        try {
            $this->app['env'] = 'production';

            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage(
                'Unsupported or disallowed Bakong driver.'
            );

            app(BakongGateway::class);
        } finally {
            $this->app['env'] = $originalEnvironment;
            $this->app->forgetInstance(BakongGateway::class);
        }
    }

    public function test_production_environment_allows_mock_bakong_driver(): void
    {
        $originalEnvironment = $this->app->environment();

        config(['services.bakong.driver' => 'mock']);

        $this->app->forgetInstance(BakongGateway::class);

        try {
            $this->app['env'] = 'production';

            $gateway = app(BakongGateway::class);

            $this->assertInstanceOf(
                MockBakongGateway::class,
                $gateway
            );
        } finally {
            $this->app['env'] = $originalEnvironment;
            $this->app->forgetInstance(BakongGateway::class);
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
                $qrData = 'MOCK-KHQR:'.$reference.':'.Str::uuid();

                return [
                    'qr_data' => $qrData,
                    'md5' => md5($qrData),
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

    public function test_real_gateway_generates_an_individual_qr_with_md5_and_expiration(): void
    {
        config([
            'services.bakong.token' => 'test-token',
            'services.bakong.base_url' => 'https://sit-api-bakong.nbc.gov.kh',
        ]);

        $business = new Business([
            'bakong_account_id' => 'merchant@bank',
            'bakong_merchant_name' => 'Merchant Name',
            'bakong_merchant_city' => 'Phnom Penh',
        ]);

        $qr = app(RealBakongGateway::class)
            ->createKhqr('12.34', 'USD', 'ORD-10001', $business);

        $decoded = BakongKHQR::decode($qr['qr_data']);

        $this->assertSame(0, $decoded->status['code']);
        $this->assertSame('merchant@bank', $decoded->data['bakongAccountID']);
        $this->assertSame('840', $decoded->data['transactionCurrency']);
        $this->assertSame('12.34', $qr['amount']);
        $this->assertSame('USD', $qr['currency']);
        $this->assertSame('ORD-10001', $qr['qr_reference']);
        $this->assertSame(md5($qr['qr_data']), $qr['md5']);
        $this->assertSame('pending', $qr['status']);
        $this->assertTrue($qr['expires_at']->isFuture());

        $khrQr = app(RealBakongGateway::class)
            ->createKhqr('12.00', 'KHR', 'ORD-10002', $business);

        $decodedKhrQr = BakongKHQR::decode($khrQr['qr_data']);

        $this->assertSame('116', $decodedKhrQr->data['transactionCurrency']);
        $this->assertSame('12', $khrQr['amount']);
    }

    public function test_real_gateway_rejects_invalid_amounts(): void
    {
        config([
            'services.bakong.token' => 'test-token',
            'services.bakong.base_url' => 'https://sit-api-bakong.nbc.gov.kh',
        ]);
        Http::fake();

        $business = new Business([
            'bakong_account_id' => 'merchant@bank',
            'bakong_merchant_name' => 'Merchant Name',
            'bakong_merchant_city' => 'Phnom Penh',
        ]);
        $gateway = app(RealBakongGateway::class);
        $positiveAmountMessage = 'Bakong amount must be a positive monetary value.';

        foreach ([
            ['0', 'USD', $positiveAmountMessage],
            ['-1.00', 'USD', $positiveAmountMessage],
            ['not-a-number', 'USD', $positiveAmountMessage],
            ['12.345', 'USD', 'Bakong amount has more than 2 decimal places.'],
            ['12.5', 'KHR', 'Bakong amount has more than 0 decimal places.'],
        ] as [$amount, $currency, $expectedMessage]) {
            $this->assertRealGatewayException(
                fn () => $gateway->createKhqr(
                    $amount,
                    $currency,
                    'ORD-INVALID',
                    $business
                ),
                \InvalidArgumentException::class,
                $expectedMessage
            );
        }

        Http::assertNothingSent();
    }

    public function test_real_gateway_rejects_unsupported_currency(): void
    {
        config([
            'services.bakong.token' => 'test-token',
            'services.bakong.base_url' => 'https://sit-api-bakong.nbc.gov.kh',
        ]);
        Http::fake();

        $business = new Business([
            'bakong_account_id' => 'merchant@bank',
            'bakong_merchant_name' => 'Merchant Name',
            'bakong_merchant_city' => 'Phnom Penh',
        ]);

        $this->assertRealGatewayException(
            fn () => app(RealBakongGateway::class)->createKhqr(
                '12.34',
                'THB',
                'ORD-UNSUPPORTED',
                $business
            ),
            \InvalidArgumentException::class,
            'Unsupported Bakong currency.'
        );

        Http::assertNothingSent();
    }

    public function test_real_gateway_rejects_incomplete_merchant_settings(): void
    {
        config([
            'services.bakong.token' => 'test-token',
            'services.bakong.base_url' => 'https://sit-api-bakong.nbc.gov.kh',
        ]);
        Http::fake();

        $business = new Business([
            'bakong_account_id' => 'merchant@bank',
            'bakong_merchant_name' => 'Merchant Name',
            'bakong_merchant_city' => '',
        ]);

        $this->assertRealGatewayException(
            fn () => app(RealBakongGateway::class)->createKhqr(
                '12.34',
                'USD',
                'ORD-INCOMPLETE',
                $business
            ),
            \RuntimeException::class,
            'Bakong merchant settings are incomplete.'
        );

        Http::assertNothingSent();
    }

    public function test_real_gateway_checks_transaction_by_md5_using_the_sit_api(): void
    {
        config([
            'services.bakong.token' => 'test-token',
            'services.bakong.base_url' => 'https://sit-api-bakong.nbc.gov.kh',
        ]);

        Http::fake([
            '*' => Http::response([
                'responseCode' => 0,
                'data' => [
                    'hash' => 'sit-transaction-hash',
                    'toAccountId' => 'merchant@bank',
                    'currency' => 'USD',
                    'amount' => '12.34',
                ],
            ]),
        ]);

        $qrMd5 = 'd60f3db96913029a2af979a1662c1e72';

        $result = app(RealBakongGateway::class)
            ->checkPayment($qrMd5);

        $this->assertSame('paid_candidate', $result['status']);
        $this->assertSame(0, $result['response_code']);
        $this->assertSame('sit-transaction-hash', $result['transaction_hash']);
        $this->assertSame('merchant@bank', $result['to_account_id']);
        $this->assertSame('USD', $result['currency']);
        $this->assertSame('12.34', $result['amount']);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request) use ($qrMd5) {
            return $request->method() === 'POST'
                && $request->url() === 'https://sit-api-bakong.nbc.gov.kh/v1/check_transaction_by_md5'
                && $request->hasHeader('Authorization', 'Bearer test-token')
                && $request->data() === ['md5' => $qrMd5];
        });
    }

    public function test_real_gateway_rejects_invalid_md5_without_sending_a_request(): void
    {
        config([
            'services.bakong.token' => 'test-token',
            'services.bakong.base_url' => 'https://sit-api-bakong.nbc.gov.kh',
        ]);

        Http::fake();

        $this->assertSame(
            'uncertain',
            app(RealBakongGateway::class)->checkPayment('not-an-md5')['status']
        );

        Http::assertNothingSent();
    }

    public function test_real_gateway_keeps_http_errors_and_unknown_responses_uncertain(): void
    {
        config([
            'services.bakong.token' => 'test-token',
            'services.bakong.base_url' => 'https://sit-api-bakong.nbc.gov.kh',
        ]);

        Http::fake([
            '*' => Http::sequence()
                ->push([], 503)
                ->push([
                    'responseCode' => 1,
                    'errorCode' => 999,
                    'responseMessage' => 'Unknown error',
                    'data' => null,
                ])
                ->push([
                    'responseCode' => 1,
                    'errorCode' => 1,
                    'responseMessage' => 'Transaction could not be found. Please check and try again.',
                ])
                ->push([
                    'responseCode' => 1,
                    'errorCode' => 1,
                    'responseMessage' => 'Transaction could not be found. Please check and try again.',
                    'data' => null,
                    'status' => 'NOT_FOUND',
                ])
                ->push([
                    'responseCode' => 0,
                    'errorCode' => null,
                    'responseMessage' => 'Success',
                    'data' => ['unexpected' => true],
                ]),
        ]);

        $gateway = app(RealBakongGateway::class);
        $qrMd5 = 'd60f3db96913029a2af979a1662c1e72';

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->assertSame(
                'uncertain',
                $gateway->checkPayment($qrMd5)['status']
            );
        }

        Http::assertSentCount(5);
    }

    public function test_real_gateway_classifies_only_the_documented_not_found_response(): void
    {
        config([
            'services.bakong.token' => 'test-token',
            'services.bakong.base_url' => 'https://sit-api-bakong.nbc.gov.kh',
        ]);

        Http::fake([
            '*' => Http::response([
                'responseCode' => 1,
                'errorCode' => 1,
                'responseMessage' => 'Transaction could not be found. Please check and try again.',
                'data' => null,
            ]),
        ]);

        $result = app(RealBakongGateway::class)
            ->checkPayment('d60f3db96913029a2af979a1662c1e72');

        $this->assertSame('not_found', $result['status']);
        $this->assertSame(1, $result['response_code']);
        $this->assertSame(1, $result['error_code']);
    }

    public function test_real_gateway_does_not_treat_http_200_without_response_code_as_paid(): void
    {
        config([
            'services.bakong.token' => 'test-token',
            'services.bakong.base_url' => 'https://sit-api-bakong.nbc.gov.kh',
        ]);

        Http::fake([
            '*' => Http::sequence()
                ->push([
                    'responseMessage' => 'Success',
                    'data' => [
                        'hash' => 'sit-transaction-hash',
                        'toAccountId' => 'merchant@bank',
                        'currency' => 'USD',
                        'amount' => '12.34',
                    ],
                ])
                ->push([
                    'responseCode' => 0,
                    'errorCode' => 1,
                    'data' => [
                        'hash' => 'sit-transaction-hash',
                        'toAccountId' => 'merchant@bank',
                        'currency' => 'USD',
                        'amount' => '12.34',
                    ],
                ]),
        ]);

        $gateway = app(RealBakongGateway::class);

        $this->assertSame(
            'uncertain',
            $gateway->checkPayment('d60f3db96913029a2af979a1662c1e72')['status']
        );

        $this->assertSame(
            'uncertain',
            $gateway->checkPayment('d60f3db96913029a2af979a1662c1e72')['status']
        );

        Http::assertSentCount(2);
    }

    public function test_expiry_verifies_real_payment_details_before_completing_sale(): void
    {
        [$business, $sale, $payment, $product, $stockBefore] =
            $this->createExpiredQrPayment();

        config([
            'services.bakong.token' => 'test-token',
            'services.bakong.base_url' => 'https://sit-api-bakong.nbc.gov.kh',
        ]);

        $this->app->instance(
            BakongGateway::class,
            app(RealBakongGateway::class)
        );

        $validData = [
            'hash' => 'sit-transaction-hash',
            'toAccountId' => $business->bakong_account_id,
            'currency' => $sale->currency,
            'amount' => (string) $sale->total_in_currency,
        ];

        $sequence = Http::sequence()
            ->push([
                'responseCode' => 0,
                'data' => array_merge($validData, [
                    'toAccountId' => 'another@bank',
                ]),
            ])
            ->push([
                'responseCode' => 0,
                'data' => array_merge($validData, [
                    'currency' => 'KHR',
                ]),
            ])
            ->push([
                'responseCode' => 0,
                'data' => array_merge($validData, [
                    'amount' => '0.01',
                ]),
            ])
            ->push([
                'responseCode' => 0,
                'data' => $validData,
            ]);

        Http::fake(['*' => $sequence]);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->assertSame(
                0,
                app(BakongPaymentExpiryService::class)->expirePending()
            );

            $this->assertSame('pending', $payment->fresh()->status);
            $this->assertSame('pending', $sale->fresh()->status);

            $this->assertSame(
                $stockBefore - 1,
                (float) $product->fresh()->stock
            );
        }

        $this->assertSame(
            0,
            app(BakongPaymentExpiryService::class)->expirePending()
        );

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('sit-transaction-hash', $payment->fresh()->transaction_hash);
        $this->assertSame('completed', $sale->fresh()->status);
        $this->assertSame('paid', $sale->fresh()->payment_status);

        $this->assertSame(
            $stockBefore - 1,
            (float) $product->fresh()->stock
        );

        Http::assertSentCount(4);
        Http::assertSent(function (\Illuminate\Http\Client\Request $request) use ($payment) {
            return $request->data() === ['md5' => strtolower($payment->qr_md5)];
        });
    }

    public function test_expiry_does_not_accept_a_transaction_hash_already_used_by_another_payment(): void
    {
        [, $originalSale, $originalPayment] = $this->createExpiredQrPayment();
        $sharedTransactionHash = 'already-used-bakong-transaction-hash';
        $originalPaidAt = now()->subMinute();

        $originalPayment->update([
            'status' => 'paid',
            'paid_at' => $originalPaidAt,
            'transaction_hash' => $sharedTransactionHash,
        ]);
        $originalSale->update([
            'status' => 'completed',
            'payment_status' => 'paid',
        ]);

        [$business, $secondSale, $secondPayment, $product] =
            $this->createExpiredQrPayment();
        $secondStockBeforeExpiry = (float) $product->fresh()->stock;
        $movementCountBeforeExpiry = InventoryMovement::query()
            ->where('product_id', $product->id)
            ->count();

        config([
            'services.bakong.token' => 'test-token',
            'services.bakong.base_url' => 'https://sit-api-bakong.nbc.gov.kh',
        ]);

        $this->app->instance(
            BakongGateway::class,
            app(RealBakongGateway::class)
        );

        Http::fake([
            '*' => Http::response([
                'responseCode' => 0,
                'data' => [
                    'hash' => $sharedTransactionHash,
                    'toAccountId' => $business->bakong_account_id,
                    'currency' => $secondSale->currency,
                    'amount' => (string) $secondSale->total_in_currency,
                ],
            ]),
        ]);

        $this->assertSame(
            0,
            app(BakongPaymentExpiryService::class)->expirePending()
        );

        $this->assertSame('paid', $originalPayment->fresh()->status);
        $this->assertSame(
            $sharedTransactionHash,
            $originalPayment->fresh()->transaction_hash
        );
        $this->assertSame(
            $originalPaidAt->toDateTimeString(),
            $originalPayment->fresh()->paid_at->toDateTimeString()
        );
        $this->assertSame('completed', $originalSale->fresh()->status);
        $this->assertSame('paid', $originalSale->fresh()->payment_status);

        $this->assertSame('pending', $secondPayment->fresh()->status);
        $this->assertNull($secondPayment->fresh()->transaction_hash);
        $this->assertSame('pending', $secondSale->fresh()->status);
        $this->assertSame('unpaid', $secondSale->fresh()->payment_status);

        $this->assertSame(
            $secondStockBeforeExpiry,
            (float) $product->fresh()->stock
        );
        $this->assertSame(
            $movementCountBeforeExpiry,
            InventoryMovement::query()
                ->where('product_id', $product->id)
                ->count()
        );

        Http::assertSentCount(1);
        Http::assertSent(function (\Illuminate\Http\Client\Request $request) use ($secondPayment) {
            return $request->data() === ['md5' => strtolower($secondPayment->qr_md5)];
        });
    }

    public function test_unavailable_sit_api_leaves_expired_payment_pending(): void
    {
        [, $sale, $payment, $product, $stockBefore] =
            $this->createExpiredQrPayment();

        config([
            'services.bakong.token' => 'test-token',
            'services.bakong.base_url' => 'https://sit-api-bakong.nbc.gov.kh',
        ]);

        $this->app->instance(
            BakongGateway::class,
            app(RealBakongGateway::class)
        );

        Http::fake([
            '*' => Http::response([], 503),
        ]);

        $this->assertSame(
            0,
            app(BakongPaymentExpiryService::class)->expirePending()
        );

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $sale->fresh()->status);
        $this->assertSame($stockBefore - 1, (float) $product->fresh()->stock);

        Http::assertSentCount(1);
    }

    public function test_failed_sit_transaction_leaves_expired_payment_pending(): void
    {
        [, $sale, $payment, $product, $stockBefore] =
            $this->createExpiredQrPayment();

        config([
            'services.bakong.token' => 'test-token',
            'services.bakong.base_url' => 'https://sit-api-bakong.nbc.gov.kh',
        ]);

        $this->app->instance(
            BakongGateway::class,
            app(RealBakongGateway::class)
        );

        Http::fake([
            '*' => Http::response([
                'responseCode' => 1,
                'errorCode' => 3,
                'responseMessage' => 'Transaction failed.',
                'data' => null,
            ]),
        ]);

        $this->assertSame(
            0,
            app(BakongPaymentExpiryService::class)->expirePending()
        );

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $sale->fresh()->status);

        $this->assertSame(
            $stockBefore - 1,
            (float) $product->fresh()->stock
        );

        Http::assertSentCount(1);
    }

    public function test_documented_not_found_response_expires_payment_and_restores_inventory(): void
    {
        [, $sale, $payment, $product, $stockBefore] =
            $this->createExpiredQrPayment();

        config([
            'services.bakong.token' => 'test-token',
            'services.bakong.base_url' => 'https://sit-api-bakong.nbc.gov.kh',
        ]);

        $this->app->instance(
            BakongGateway::class,
            app(RealBakongGateway::class)
        );

        Http::fake([
            '*' => Http::response([
                'responseCode' => 1,
                'errorCode' => 1,
                'responseMessage' => 'Transaction could not be found. Please check and try again.',
                'data' => null,
            ]),
        ]);

        $this->assertSame(
            1,
            app(BakongPaymentExpiryService::class)->expirePending()
        );

        $this->assertSame('expired', $payment->fresh()->status);
        $this->assertSame('cancelled', $sale->fresh()->status);
        $this->assertSame($stockBefore, (float) $product->fresh()->stock);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request) use ($payment) {
            return $request->data() === ['md5' => strtolower($payment->qr_md5)];
        });
    }

    public function test_mismatched_qr_payload_and_stored_md5_are_not_sent_to_bakong(): void
    {
        [, $sale, $payment, $product, $stockBefore] =
            $this->createExpiredQrPayment();

        $payment->update(['qr_data' => 'changed-qr-payload']);

        config([
            'services.bakong.token' => 'test-token',
            'services.bakong.base_url' => 'https://sit-api-bakong.nbc.gov.kh',
        ]);

        $this->app->instance(
            BakongGateway::class,
            app(RealBakongGateway::class)
        );

        Http::fake();

        $this->assertSame(
            0,
            app(BakongPaymentExpiryService::class)->expirePending()
        );

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $sale->fresh()->status);
        $this->assertSame($stockBefore - 1, (float) $product->fresh()->stock);

        Http::assertNothingSent();
    }

    public function test_changed_qr_payload_during_verification_prevents_stale_result_updates(): void
    {
        $this->assertStaleQrVerificationDoesNotUpdatePayment('qr_data');
    }

    public function test_changed_qr_md5_during_verification_prevents_stale_result_updates(): void
    {
        $this->assertStaleQrVerificationDoesNotUpdatePayment('qr_md5');
    }

    public function test_khr_real_payment_uses_zero_decimal_amount_comparison(): void
    {
        [$business, $sale, $payment] = $this->createExpiredQrPayment('KHR');

        config([
            'services.bakong.token' => 'test-token',
            'services.bakong.base_url' => 'https://sit-api-bakong.nbc.gov.kh',
        ]);

        $this->app->instance(
            BakongGateway::class,
            app(RealBakongGateway::class)
        );

        Http::fake([
            '*' => Http::response([
                'responseCode' => 0,
                'data' => [
                    'hash' => 'sit-khr-transaction-hash',
                    'toAccountId' => $business->bakong_account_id,
                    'currency' => 'KHR',
                    'amount' => (string) $sale->total_in_currency,
                ],
            ]),
        ]);

        $this->assertSame(
            0,
            app(BakongPaymentExpiryService::class)->expirePending()
        );

        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_sit_connection_failure_leaves_expired_payment_pending(): void
    {
        [, $sale, $payment, $product, $stockBefore] =
            $this->createExpiredQrPayment();

        config([
            'services.bakong.token' => 'test-token',
            'services.bakong.base_url' => 'https://sit-api-bakong.nbc.gov.kh',
        ]);

        $this->app->instance(
            BakongGateway::class,
            app(RealBakongGateway::class)
        );

        $requestAttempts = 0;

        Http::fake(function (
            \Illuminate\Http\Client\Request $request
        ) use (&$requestAttempts) {
            $requestAttempts++;

            throw new ConnectionException(
                'Simulated network failure.'
            );
        });

        $this->assertSame(
            0,
            app(BakongPaymentExpiryService::class)->expirePending()
        );

        $this->assertSame(1, $requestAttempts);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $sale->fresh()->status);

        $this->assertSame(
            $stockBefore - 1,
            (float) $product->fresh()->stock
        );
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

        // Count inventory movements belonging to this sale.
        $movementCountBefore = InventoryMovement::query()
            ->where('source_type', Sale::class)
            ->where('source_id', $sale->id)
            ->count();

        $payment->update([
            'expired_at' => now()->subMinute(),
        ]);

        // First expiry run.
        $this->assertSame(0, Artisan::call('bakong:expire-pending'));

        $this->assertSame('expired', $payment->fresh()->status);
        $this->assertSame('cancelled', $sale->fresh()->status);

        // Stock must be restored.
        $this->assertSame(
            $before,
            (float) Product::findOrFail($product->id)->stock
        );

        // Exactly one inventory restoration movement must exist.
        $this->assertSame(
            $movementCountBefore + 1,
            InventoryMovement::query()
                ->where('source_type', Sale::class)
                ->where('source_id', $sale->id)
                ->count()
        );

        // Second expiry run must not process the same payment again.
        $this->assertSame(0, Artisan::call('bakong:expire-pending'));

        $this->assertSame('expired', $payment->fresh()->status);
        $this->assertSame('cancelled', $sale->fresh()->status);

        // Stock must remain unchanged.
        $this->assertSame(
            $before,
            (float) Product::findOrFail($product->id)->stock
        );

        // Inventory movement must not be duplicated.
        $this->assertSame(
            $movementCountBefore + 1,
            InventoryMovement::query()
                ->where('source_type', Sale::class)
                ->where('source_id', $sale->id)
                ->count()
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

    private function createExpiredQrPayment(string $currency = 'USD'): array
    {
        $user = $this->actingAsRole('sokha@sbs.com');
        $business = $user->business;

        $business->update([
            'bakong_account_id' => 'merchant@bank',
            'bakong_merchant_name' => 'Merchant Name',
            'bakong_merchant_city' => 'Phnom Penh',
        ]);

        $product = Product::where('sku', 'SKU-1004')->firstOrFail();
        $stockBefore = (float) $product->stock;

        $checkout = $this->postJson('/api/v1/pos/checkout', [
            'items' => [
                [
                    'product_id' => $product->id,
                    'qty' => 1,
                ],
            ],
            'payment_method' => 'qr',
            'currency' => $currency,
        ]);

        $checkout->assertCreated();

        $sale = Sale::findOrFail($checkout->json('data.id'));
        $payment = $sale->payments()->firstOrFail();

        $payment->update([
            'expired_at' => now()->subMinute(),
        ]);

        return [$business, $sale, $payment, $product, $stockBefore];
    }

    private function assertStaleQrVerificationDoesNotUpdatePayment(string $changedField): void
    {
        [$business, $sale, $payment, $product, $stockBefore] =
            $this->createExpiredQrPayment();

        $storedQrMd5 = $payment->qr_md5;
        $changedValue = $changedField === 'qr_data'
            ? 'changed-qr-payload'
            : str_repeat('a', 32);

        $gateway = \Mockery::mock(BakongGateway::class);
        $gateway->shouldReceive('checkPayment')
            ->once()
            ->with($storedQrMd5)
            ->andReturnUsing(function () use (
                $payment,
                $changedField,
                $changedValue,
                $business,
                $sale
            ) {
                $payment->update([$changedField => $changedValue]);

                return [
                    'status' => 'paid_candidate',
                    'response_code' => 0,
                    'transaction_hash' => 'stale-transaction-hash',
                    'to_account_id' => $business->bakong_account_id,
                    'currency' => $sale->currency,
                    'amount' => (string) $sale->total_in_currency,
                ];
            });

        $this->app->instance(BakongGateway::class, $gateway);

        $this->assertSame(
            0,
            app(BakongPaymentExpiryService::class)->expirePending()
        );

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $sale->fresh()->status);
        $this->assertSame($stockBefore - 1, (float) $product->fresh()->stock);
    }

    private function assertRealGatewayException(
        callable $operation,
        string $expectedException,
        string $expectedMessage
    ): void {
        try {
            $operation();
        } catch (\Throwable $exception) {
            $this->assertInstanceOf($expectedException, $exception);
            $this->assertSame($expectedMessage, $exception->getMessage());

            return;
        }

        $this->fail("Expected {$expectedException} to be thrown.");
    }
}
