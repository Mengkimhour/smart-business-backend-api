<?php

namespace Tests\Feature;

use App\Contracts\BakongGateway;
use App\Models\Business;
use App\Models\Branch;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\Bakong\BakongPaymentExpiryService;
use App\Services\Bakong\MockBakongGateway;
use App\Services\Bakong\MockPaymentConfirmationService;
use App\Services\Bakong\RealBakongGateway;
use Database\Seeders\BusinessSeeder;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use KHQR\BakongKHQR;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Tests\TestCase;
use Throwable;

class BakongPaymentConfirmationTest extends TestCase
{
    public function refreshDatabase(): void
    {
        if ($this->name() === 'test_two_independent_concurrent_confirmations_cannot_confirm_twice') {
            return;
        }

        parent::refreshDatabase();
    }

    protected function setUp(): void
    {
        if ($this->name() === 'test_two_independent_concurrent_confirmations_cannot_confirm_twice') {
            BaseTestCase::setUp();

            return;
        }

        parent::setUp();
    }

    public function test_unauthenticated_user_cannot_confirm_mock_payment(): void
    {
        $state = $this->createPendingQrState();
        $before = $this->snapshotPendingQrState(
            $state['payment'],
            $state['sale'],
            $state['inventory']
        );

        $this->postJson(
            "/api/v1/payments/{$state['payment']->id}/mock-confirm"
        )->assertUnauthorized();

        $this->assertSame(
            $before,
            $this->snapshotPendingQrState(
                $state['payment'],
                $state['sale'],
                $state['inventory']
            )
        );
    }


    public function test_user_without_payments_approve_cannot_confirm_mock_payment(): void
    {
        $state = $this->createPendingQrState();
        $before = $this->snapshotPendingQrState(
            $state['payment'],
            $state['sale'],
            $state['inventory']
        );

        $this->actingAsRole('piseth@sbs.com');

        $this->postJson(
            "/api/v1/payments/{$state['payment']->id}/mock-confirm"
        )
            ->assertForbidden()
            ->assertJsonPath(
                'message',
                'You do not have permission to perform this action.'
            );

        $this->assertSame(
            $before,
            $this->snapshotPendingQrState(
                $state['payment'],
                $state['sale'],
                $state['inventory']
            )
        );
    }

    public function test_super_admin_cannot_confirm_foreign_business_payment(): void
    {
        $state = $this->createPendingQrState(true);
        $before = $this->snapshotPendingQrState(
            $state['payment'],
            $state['sale'],
            $state['inventory']
        );

        $this->actingAsRole('sokha@sbs.com');

        $this->postJson(
            "/api/v1/payments/{$state['payment']->id}/mock-confirm"
        )->assertNotFound();

        $this->assertSame(
            $before,
            $this->snapshotPendingQrState(
                $state['payment'],
                $state['sale'],
                $state['inventory']
            )
        );
    }

    public function test_user_without_payments_approve_gets_forbidden_for_foreign_payment(): void
    {
        $state = $this->createPendingQrState(true);
        $before = $this->snapshotPendingQrState(
            $state['payment'],
            $state['sale'],
            $state['inventory']
        );

        $this->actingAsRole('piseth@sbs.com');

        $this->postJson(
            "/api/v1/payments/{$state['payment']->id}/mock-confirm"
        )
            ->assertForbidden()
            ->assertJsonPath(
                'message',
                'You do not have permission to perform this action.'
            );

        $this->assertSame(
            $before,
            $this->snapshotPendingQrState(
                $state['payment'],
                $state['sale'],
                $state['inventory']
            )
        );
    }

    public function test_mock_create_khqr_rejects_zero_amount(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        $this->expectExceptionMessage(
            'Mock payment amount must be greater than zero.'
        );

        app(MockBakongGateway::class)->createKhqr(
            '0',
            'USD',
            'ORD-10001',
            $this->actingAsRole('sokha@sbs.com')->business
        );
    }

    public function test_mock_create_khqr_rejects_non_numeric_amount(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        $this->expectExceptionMessage(
            'Mock payment amount must be numeric.'
        );

        app(MockBakongGateway::class)->createKhqr(
            'abc',
            'USD',
            'ORD-10001',
            $this->actingAsRole('sokha@sbs.com')->business
        );
    }

    public function test_mock_create_khqr_rejects_scientific_notation_amount(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        $this->expectExceptionMessage(
            'Mock payment amount must be numeric.'
        );

        app(MockBakongGateway::class)->createKhqr(
            '1e2',
            'USD',
            'ORD-10001',
            $this->actingAsRole('sokha@sbs.com')->business
        );
    }

    public function test_mock_create_khqr_rejects_negative_amount(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        $this->expectExceptionMessage(
            'Mock payment amount must be greater than zero.'
        );

        app(MockBakongGateway::class)->createKhqr(
            '-1',
            'USD',
            'ORD-10001',
            $this->actingAsRole('sokha@sbs.com')->business
        );
    }

    public function test_mock_create_khqr_rejects_unsupported_currency(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        $this->expectExceptionMessage(
            'Unsupported mock payment currency.'
        );

        app(MockBakongGateway::class)->createKhqr(
            '12.34',
            'EUR',
            'ORD-10001',
            $this->actingAsRole('sokha@sbs.com')->business
        );
    }

    public function test_mock_create_khqr_rejects_blank_reference(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        $this->expectExceptionMessage(
            'Mock payment reference is required.'
        );

        app(MockBakongGateway::class)->createKhqr(
            '12.34',
            'USD',
            '   ',
            $this->actingAsRole('sokha@sbs.com')->business
        );
    }

    public function test_mock_create_khqr_rejects_colon_reference(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        $this->expectExceptionMessage(
            'Mock payment reference cannot contain colon characters.'
        );

        app(MockBakongGateway::class)->createKhqr(
            '12.34',
            'USD',
            'ORD:10001',
            $this->actingAsRole('sokha@sbs.com')->business
        );
    }

    public function test_mock_create_khqr_rejects_usd_excessive_precision(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        $this->expectExceptionMessage(
            'Mock USD payment amount has more than 2 decimal places.'
        );

        app(MockBakongGateway::class)->createKhqr(
            '12.345',
            'USD',
            'ORD-10001',
            $this->actingAsRole('sokha@sbs.com')->business
        );
    }

    public function test_mock_create_khqr_rejects_fractional_khr(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        $this->expectExceptionMessage(
            'Mock KHR payment amount must be a whole number.'
        );

        app(MockBakongGateway::class)->createKhqr(
            '1200.5',
            'KHR',
            'ORD-10001',
            $this->actingAsRole('sokha@sbs.com')->business
        );
    }

    public function test_mock_create_khqr_accepts_valid_usd_amount(): void
    {
        $result = app(MockBakongGateway::class)->createKhqr(
            '12.34',
            'USD',
            'ORD-10001',
            $this->actingAsRole('sokha@sbs.com')->business
        );

        $this->assertSame('12.34', $result['amount']);
        $this->assertSame('USD', $result['currency']);
        $this->assertSame('ORD-10001', $result['qr_reference']);
        $this->assertSame(
            md5($result['qr_data']),
            $result['md5']
        );
    }

    public function test_mock_create_khqr_accepts_usd_with_trailing_zero(): void
    {
        $result = app(MockBakongGateway::class)->createKhqr(
            '12.340',
            'USD',
            'ORD-10001',
            $this->actingAsRole('sokha@sbs.com')->business
        );

        $this->assertSame('12.340', $result['amount']);
        $this->assertSame('USD', $result['currency']);
        $this->assertSame('ORD-10001', $result['qr_reference']);
    }

    public function test_mock_create_khqr_accepts_valid_khr_amount(): void
    {
        $result = app(MockBakongGateway::class)->createKhqr(
            '1200',
            'KHR',
            'ORD-10001',
            $this->actingAsRole('sokha@sbs.com')->business
        );

        $this->assertSame('1200', $result['amount']);
        $this->assertSame('KHR', $result['currency']);
        $this->assertSame('ORD-10001', $result['qr_reference']);
        $this->assertSame(
            md5($result['qr_data']),
            $result['md5']
        );
    }

    public function test_mock_create_khqr_accepts_khr_with_trailing_zeros(): void
    {
        $result = app(MockBakongGateway::class)->createKhqr(
            '1200.000',
            'KHR',
            'ORD-10001',
            $this->actingAsRole('sokha@sbs.com')->business
        );

        $this->assertSame('1200.000', $result['amount']);
        $this->assertSame('KHR', $result['currency']);
        $this->assertSame('ORD-10001', $result['qr_reference']);
    }

    public function test_mock_create_khqr_accepts_leading_decimal_usd(): void
    {
        $result = app(MockBakongGateway::class)->createKhqr(
            '.5',
            'USD',
            'ORD-10001',
            $this->actingAsRole('sokha@sbs.com')->business
        );

        $this->assertSame('.5', $result['amount']);
        $this->assertSame('USD', $result['currency']);
        $this->assertSame('ORD-10001', $result['qr_reference']);
    }

    public function test_mock_create_khqr_accepts_existing_sale_reference(): void
    {
        $result = app(MockBakongGateway::class)->createKhqr(
            '12.34',
            'USD',
            'ORD-10001',
            $this->actingAsRole('sokha@sbs.com')->business
        );

        $this->assertStringStartsWith(
            'MOCK-KHQR:ORD-10001:',
            $result['qr_data']
        );
        $this->assertSame('ORD-10001', $result['qr_reference']);
    }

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

    public function test_mock_qr_confirmation_before_expiry_pays_and_completes_sale(): void
    {
        $this->travelTo('2026-12-30 10:00:00');

        try {
            $this->actingAsRole('sokha@sbs.com');

            $state = $this->createPendingQrState();
            $payment = $state['payment'];
            $sale = $state['sale'];
            $inventory = $state['inventory'];
            $product = $state['product'];
            $inventoryBefore = (string) $inventory->quantity;
            $stockBefore = (float) $product->stock;
            $movementCountBefore = InventoryMovement::query()
                ->where('source_type', Sale::class)
                ->where('source_id', $sale->id)
                ->count();

            $payment->update([
                'expired_at' => now()->addMinute(),
            ]);

            $this->postJson(
                "/api/v1/payments/{$payment->id}/mock-confirm"
            )
                ->assertOk()
                ->assertJsonPath('data.payment.status', 'paid')
                ->assertJsonPath('data.sale.status', 'completed')
                ->assertJsonPath('data.sale.payment_status', 'paid')
                ->assertJsonPath('data.already_confirmed', false)
                ->assertJsonPath('data.expired', false);

            $this->assertSame('paid', $payment->fresh()->status);
            $this->assertSame('completed', $sale->fresh()->status);
            $this->assertSame(
                'paid',
                $sale->fresh()->payment_status
            );
            $this->assertSame(
                $inventoryBefore,
                (string) $inventory->fresh()->quantity
            );
            $this->assertSame(
                $stockBefore,
                (float) $product->fresh()->stock
            );
            $this->assertSame(
                $movementCountBefore,
                InventoryMovement::query()
                    ->where('source_type', Sale::class)
                    ->where('source_id', $sale->id)
                    ->count()
            );
        } finally {
            $this->travelBack();
        }
    }

    public function test_mock_qr_confirmation_exactly_at_expiry_expires_and_cancels_sale(): void
    {
        $this->travelTo('2026-12-30 10:00:00');

        try {
            $this->actingAsRole('sokha@sbs.com');

            $state = $this->createPendingQrState();
            $payment = $state['payment'];
            $sale = $state['sale'];
            $inventory = $state['inventory'];
            $product = $state['product'];
            $inventoryBefore = (string) $inventory->quantity;
            $stockBefore = (float) $product->stock;
            $movementCountBefore = InventoryMovement::query()
                ->where('source_type', Sale::class)
                ->where('source_id', $sale->id)
                ->count();

            $payment->update([
                'expired_at' => now(),
            ]);

            $this->postJson(
                "/api/v1/payments/{$payment->id}/mock-confirm"
            )
                ->assertOk()
                ->assertJsonPath('data.payment.status', 'expired')
                ->assertJsonPath('data.sale.status', 'cancelled')
                ->assertJsonPath('data.sale.payment_status', 'unpaid')
                ->assertJsonPath('data.already_confirmed', false)
                ->assertJsonPath('data.expired', true);

            $this->assertSame('expired', $payment->fresh()->status);
            $this->assertSame('cancelled', $sale->fresh()->status);
            $this->assertSame(
                'unpaid',
                $sale->fresh()->payment_status
            );
            $this->assertSame(
                bcadd($inventoryBefore, '1', 3),
                (string) $inventory->fresh()->quantity
            );
            $this->assertSame(
                $stockBefore + 1,
                (float) $product->fresh()->stock
            );
            $this->assertSame(
                $movementCountBefore + 1,
                InventoryMovement::query()
                    ->where('source_type', Sale::class)
                    ->where('source_id', $sale->id)
                    ->count()
            );
        } finally {
            $this->travelBack();
        }
    }

    public function test_mock_qr_confirmation_after_expiry_expires_and_cancels_sale(): void
    {
        $this->travelTo('2026-12-30 10:00:00');

        try {
            $this->actingAsRole('sokha@sbs.com');

            $state = $this->createPendingQrState();
            $payment = $state['payment'];
            $sale = $state['sale'];
            $inventory = $state['inventory'];
            $product = $state['product'];
            $inventoryBefore = (string) $inventory->quantity;
            $stockBefore = (float) $product->stock;
            $movementCountBefore = InventoryMovement::query()
                ->where('source_type', Sale::class)
                ->where('source_id', $sale->id)
                ->count();

            $payment->update([
                'expired_at' => now()->subSecond(),
            ]);

            $this->postJson(
                "/api/v1/payments/{$payment->id}/mock-confirm"
            )
                ->assertOk()
                ->assertJsonPath('data.payment.status', 'expired')
                ->assertJsonPath('data.sale.status', 'cancelled')
                ->assertJsonPath('data.sale.payment_status', 'unpaid')
                ->assertJsonPath('data.already_confirmed', false)
                ->assertJsonPath('data.expired', true);

            $this->assertSame('expired', $payment->fresh()->status);
            $this->assertSame('cancelled', $sale->fresh()->status);
            $this->assertSame(
                'unpaid',
                $sale->fresh()->payment_status
            );
            $this->assertSame(
                bcadd($inventoryBefore, '1', 3),
                (string) $inventory->fresh()->quantity
            );
            $this->assertSame(
                $stockBefore + 1,
                (float) $product->fresh()->stock
            );
            $this->assertSame(
                $movementCountBefore + 1,
                InventoryMovement::query()
                    ->where('source_type', Sale::class)
                    ->where('source_id', $sale->id)
                    ->count()
            );
        } finally {
            $this->travelBack();
        }
    }

    /**
     * @group concurrency
     */
    public function test_two_independent_concurrent_confirmations_cannot_confirm_twice(): void
    {
        BakongPaymentConfirmationConcurrencyTest::run($this);
    }

    public function test_already_paid_payment_with_pending_sale_is_rejected(): void
    {
        [$sale, $payment, $product, $state] =
            $this->createPaidQrStateForConsistencyTest();

        Sale::query()
            ->whereKey($sale->getKey())
            ->update([
                'status' => 'pending',
                'payment_status' => 'unpaid',
            ]);

        $state['sale'] = $this->snapshotSale($sale->fresh());

        $this->assertAlreadyPaidConsistencyRejected(
            $payment,
            $sale,
            $product,
            $state
        );
    }

    public function test_already_paid_payment_with_unpaid_sale_is_rejected(): void
    {
        [$sale, $payment, $product, $state] =
            $this->createPaidQrStateForConsistencyTest();

        Sale::query()
            ->whereKey($sale->getKey())
            ->update([
                'status' => 'completed',
                'payment_status' => 'unpaid',
            ]);

        $state['sale'] = $this->snapshotSale($sale->fresh());

        $this->assertAlreadyPaidConsistencyRejected(
            $payment,
            $sale,
            $product,
            $state
        );
    }

    public function test_already_paid_payment_with_mismatched_amount_is_rejected(): void
    {
        [$sale, $payment, $product, $state] =
            $this->createPaidQrStateForConsistencyTest();

        Payment::query()
            ->whereKey($payment->getKey())
            ->update([
                'amount' => bcadd((string) $sale->total, '1', 2),
            ]);

        $state['payment'] = $this->snapshotPayment($payment->fresh());

        $this->assertAlreadyPaidConsistencyRejected(
            $payment,
            $sale,
            $product,
            $state
        );
    }

    public function test_already_paid_payment_with_mismatched_currency_is_rejected(): void
    {
        [$sale, $payment, $product, $state] =
            $this->createPaidQrStateForConsistencyTest();

        Payment::query()
            ->whereKey($payment->getKey())
            ->update([
                'currency' => 'KHR',
            ]);

        $state['payment'] = $this->snapshotPayment($payment->fresh());

        $this->assertAlreadyPaidConsistencyRejected(
            $payment,
            $sale,
            $product,
            $state
        );
    }

    public function test_already_paid_payment_missing_paid_at_is_rejected(): void
    {
        [$sale, $payment, $product, $state] =
            $this->createPaidQrStateForConsistencyTest();

        Payment::query()
            ->whereKey($payment->getKey())
            ->update([
                'paid_at' => null,
            ]);

        $state['payment'] = $this->snapshotPayment($payment->fresh());

        $this->assertAlreadyPaidConsistencyRejected(
            $payment,
            $sale,
            $product,
            $state
        );
    }

    public function test_already_paid_payment_missing_transaction_hash_is_rejected(): void
    {
        [$sale, $payment, $product, $state] =
            $this->createPaidQrStateForConsistencyTest();

        Payment::query()
            ->whereKey($payment->getKey())
            ->update([
                'transaction_hash' => null,
            ]);

        $state['payment'] = $this->snapshotPayment($payment->fresh());

        $this->assertAlreadyPaidConsistencyRejected(
            $payment,
            $sale,
            $product,
            $state
        );
    }

    public function test_already_paid_payment_blank_transaction_hash_is_rejected(): void
    {
        [$sale, $payment, $product, $state] =
            $this->createPaidQrStateForConsistencyTest();

        Payment::query()
            ->whereKey($payment->getKey())
            ->update([
                'transaction_hash' => '   ',
            ]);

        $state['payment'] = $this->snapshotPayment($payment->fresh());

        $this->assertAlreadyPaidConsistencyRejected(
            $payment,
            $sale,
            $product,
            $state
        );
    }

    public function test_already_paid_payment_hash_without_mock_prefix_is_rejected(): void
    {
        [$sale, $payment, $product, $state] =
            $this->createPaidQrStateForConsistencyTest();

        Payment::query()
            ->whereKey($payment->getKey())
            ->update([
                'transaction_hash' => 'OTHER-test-transaction',
            ]);

        $state['payment'] = $this->snapshotPayment($payment->fresh());

        $this->assertAlreadyPaidConsistencyRejected(
            $payment,
            $sale,
            $product,
            $state
        );
    }

    public function test_already_paid_payment_missing_total_in_currency_is_rejected(): void
    {
        [$sale, $payment, $product, $state] =
            $this->createPaidQrStateForConsistencyTest();

        Sale::query()
            ->whereKey($sale->getKey())
            ->update([
                'total_in_currency' => null,
            ]);

        $state['sale'] = $this->snapshotSale($sale->fresh());

        $this->assertAlreadyPaidConsistencyRejected(
            $payment,
            $sale,
            $product,
            $state
        );
    }

    public function test_already_paid_payment_with_unsupported_matching_currency_is_rejected(): void
    {
        [$sale, $payment, $product, $state] =
            $this->createPaidQrStateForConsistencyTest();

        Payment::query()
            ->whereKey($payment->getKey())
            ->update([
                'currency' => 'EUR',
            ]);

        Sale::query()
            ->whereKey($sale->getKey())
            ->update([
                'currency' => 'EUR',
            ]);

        $state['payment'] = $this->snapshotPayment($payment->fresh());
        $state['sale'] = $this->snapshotSale($sale->fresh());

        $this->assertAlreadyPaidConsistencyRejected(
            $payment,
            $sale,
            $product,
            $state
        );
    }

    public function test_already_paid_khr_payment_with_fractional_total_in_currency_is_rejected(): void
    {
        [$sale, $payment, $product, $state] =
            $this->createPaidQrStateForConsistencyTest();

        Payment::query()
            ->whereKey($payment->getKey())
            ->update([
                'currency' => 'KHR',
            ]);

        Sale::query()
            ->whereKey($sale->getKey())
            ->update([
                'currency' => 'KHR',
                'total_in_currency' => '1200.50',
            ]);

        $state['payment'] = $this->snapshotPayment($payment->fresh());
        $state['sale'] = $this->snapshotSale($sale->fresh());

        $this->assertAlreadyPaidConsistencyRejected(
            $payment,
            $sale,
            $product,
            $state
        );
    }

    public function test_already_paid_khr_payment_with_trailing_zero_total_in_currency_is_idempotent(): void
    {
        [$sale, $payment, $product, $state] =
            $this->createPaidQrStateForConsistencyTest();

        Payment::query()
            ->whereKey($payment->getKey())
            ->update([
                'currency' => 'KHR',
            ]);

        Sale::query()
            ->whereKey($sale->getKey())
            ->update([
                'currency' => 'KHR',
                'total_in_currency' => '1200.000',
            ]);

        $state['payment'] = $this->snapshotPayment($payment->fresh());
        $state['sale'] = $this->snapshotSale($sale->fresh());

        $this->postJson(
            "/api/v1/payments/{$payment->id}/mock-confirm"
        )
            ->assertOk()
            ->assertJsonPath('data.already_confirmed', true);

        $this->assertSame(
            $state['stock'],
            (float) $product->fresh()->stock
        );
        $this->assertSame(
            $state['payment'],
            $this->snapshotPayment($payment->fresh())
        );
        $this->assertSame(
            $state['sale'],
            $this->snapshotSale($sale->fresh())
        );
    }

    public function test_already_paid_payment_with_zero_total_in_currency_is_idempotent(): void
    {
        [$sale, $payment, $product, $state] =
            $this->createPaidQrStateForConsistencyTest();

        Sale::query()
            ->whereKey($sale->getKey())
            ->update([
                'total_in_currency' => '0.00',
            ]);

        $state['sale'] = $this->snapshotSale($sale->fresh());

        $this->postJson(
            "/api/v1/payments/{$payment->id}/mock-confirm"
        )
            ->assertOk()
            ->assertJsonPath('data.already_confirmed', true);

        $this->assertSame(
            $state['stock'],
            (float) $product->fresh()->stock
        );
        $this->assertSame(
            $state['payment'],
            $this->snapshotPayment($payment->fresh())
        );
        $this->assertSame(
            $state['sale'],
            $this->snapshotSale($sale->fresh())
        );
    }

    public function test_valid_already_paid_consistent_state_is_idempotent(): void
    {
        [$sale, $payment, $product, $state] =
            $this->createPaidQrStateForConsistencyTest();

        $this->postJson(
            "/api/v1/payments/{$payment->id}/mock-confirm"
        )
            ->assertOk()
            ->assertJsonPath('data.payment.status', 'paid')
            ->assertJsonPath('data.sale.status', 'completed')
            ->assertJsonPath('data.sale.payment_status', 'paid')
            ->assertJsonPath('data.already_confirmed', true)
            ->assertJsonPath('data.expired', false);

        $this->assertSame(
            $state['stock'],
            (float) $product->fresh()->stock
        );
        $this->assertSame(
            $state['payment'],
            $this->snapshotPayment($payment->fresh())
        );
        $this->assertSame(
            $state['sale'],
            $this->snapshotSale($sale->fresh())
        );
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

        // Old data: before products with sales were protected, deleting a
        // product left its sale items without a product.
        $lastItem->update(['product_id' => null]);
        $this->assertDatabaseHas('products', ['id' => $lastProduct->id]);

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

    private function createPaidQrStateForConsistencyTest(): array
    {
        $this->actingAsRole('sokha@sbs.com');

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
            'currency' => 'USD',
        ]);

        $checkout->assertCreated();

        $sale = Sale::findOrFail($checkout->json('data.id'));
        $payment = $sale->payments()->firstOrFail();

        $this->postJson(
            "/api/v1/payments/{$payment->id}/mock-confirm"
        )->assertOk();

        $state = [
            'payment' => $this->snapshotPayment($payment->fresh()),
            'sale' => $this->snapshotSale($sale->fresh()),
            'stock' => $stockBefore - 1,
        ];

        return [$sale, $payment, $product, $state];
    }

    private function createPendingQrState(bool $foreign = false): array
    {
        if ($foreign) {
            $business = Business::create([
                'name' => 'Foreign Mock Payment Business',
                'currency' => 'USD',
            ]);

            $branch = Branch::withoutGlobalScopes()->create([
                'business_id' => $business->id,
                'name' => 'Foreign Mock Payment Branch',
                'code' => 'P2C-'.substr((string) Str::uuid(), 0, 8),
                'status' => 'active',
            ]);

            $product = Product::withoutGlobalScopes()->create([
                'business_id' => $business->id,
                'name' => 'Foreign Mock Payment Product',
                'sku' => 'P2C-'.substr((string) Str::uuid(), 0, 10),
                'unit' => 'pcs',
                'cost_price' => 1,
                'selling_price' => 1.10,
                'status' => 'active',
            ]);

            $inventory = Inventory::withoutGlobalScopes()->create([
                'business_id' => $business->id,
                'branch_id' => $branch->id,
                'product_id' => $product->id,
                'quantity' => 10,
            ]);

            $userId = null;
        } else {
            $user = User::where('email', 'sokha@sbs.com')->firstOrFail();
            $business = Business::query()
                ->whereKey($user->business_id)
                ->firstOrFail();
            $branch = Branch::withoutGlobalScopes()
                ->whereKey($user->branch_id)
                ->firstOrFail();
            $product = Product::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->where('sku', 'SKU-1004')
                ->firstOrFail();
            $inventory = Inventory::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->where('branch_id', $branch->id)
                ->where('product_id', $product->id)
                ->firstOrCreate([
                    'business_id' => $business->id,
                    'branch_id' => $branch->id,
                    'product_id' => $product->id,
                ], [
                    'quantity' => 10,
                ]);
            $userId = $user->id;
        }

        $saleNumber = 'ORD-P2C-'.substr((string) Str::uuid(), 0, 12);
        $qrData = 'MOCK-KHQR:'.$saleNumber.':'.Str::uuid();

        $sale = Sale::withoutGlobalScopes()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'customer_id' => null,
            'user_id' => $userId,
            'number' => $saleNumber,
            'mode' => 'standard',
            'subtotal' => 1.10,
            'discount' => 0,
            'discount_percent' => 0,
            'tax' => 0,
            'tax_rate' => 0,
            'total' => 1.10,
            'currency' => 'USD',
            'exchange_rate' => 1,
            'total_in_currency' => 1.10,
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'idempotency_key' => null,
            'note' => null,
        ]);

        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'quantity' => 1,
            'unit_price' => 1.10,
            'unit_cost' => $product->cost_price,
            'discount' => 0,
            'line_total' => 1.10,
        ]);

        $payment = Payment::withoutGlobalScopes()->create([
            'business_id' => $business->id,
            'payable_type' => Sale::class,
            'payable_id' => $sale->id,
            'user_id' => $userId,
            'method' => 'qr',
            'amount' => 1.10,
            'received' => null,
            'change_given' => 0,
            'currency' => 'USD',
            'exchange_rate' => 1,
            'reference' => null,
            'transaction_hash' => null,
            'status' => 'pending',
            'qr_data' => $qrData,
            'qr_reference' => $saleNumber,
            'qr_md5' => md5($qrData),
            'receipt_image' => null,
            'paid_at' => null,
            'expired_at' => now()->subMinute(),
            'reviewed_at' => null,
            'reviewed_by' => null,
            'review_notes' => null,
        ]);

        return [
            'business' => $business,
            'sale' => $sale,
            'payment' => $payment,
            'product' => $product,
            'inventory' => $inventory,
            'initial_quantity' => (string) $inventory->quantity,
        ];
    }

    private function snapshotPendingQrState(
        Payment $payment,
        Sale $sale,
        Inventory $inventory
    ): array {
        $payment = Payment::withoutGlobalScopes()
            ->whereKey($payment->getKey())
            ->firstOrFail();
        $sale = Sale::withoutGlobalScopes()
            ->whereKey($sale->getKey())
            ->firstOrFail();
        $inventory = Inventory::withoutGlobalScopes()
            ->whereKey($inventory->getKey())
            ->firstOrFail();

        return [
            'payment' => [
                'business_id' => (int) $payment->business_id,
                'payable_type' => $payment->payable_type,
                'payable_id' => (int) $payment->payable_id,
                'method' => $payment->method,
                'amount' => (string) $payment->amount,
                'currency' => $payment->currency,
                'status' => $payment->status,
                'qr_data' => $payment->qr_data,
                'qr_reference' => $payment->qr_reference,
                'qr_md5' => $payment->qr_md5,
                'paid_at' => $payment->paid_at,
                'transaction_hash' => $payment->transaction_hash,
            ],
            'sale' => [
                'business_id' => (int) $sale->business_id,
                'status' => $sale->status,
                'payment_status' => $sale->payment_status,
                'total' => (string) $sale->total,
                'currency' => $sale->currency,
                'total_in_currency' => (string) $sale->total_in_currency,
            ],
            'inventory_quantity' => (string) $inventory->quantity,
        ];
    }

    private function assertAlreadyPaidConsistencyRejected(
        Payment $payment,
        Sale $sale,
        Product $product,
        array $state
    ): void {
        $this->postJson(
            "/api/v1/payments/{$payment->id}/mock-confirm"
        )
            ->assertUnprocessable()
            ->assertJsonPath(
                'message',
                'Paid payment consistency check failed.'
            );

        $this->assertSame(
            $state['payment'],
            $this->snapshotPayment($payment->fresh())
        );
        $this->assertSame(
            $state['sale'],
            $this->snapshotSale($sale->fresh())
        );
        $this->assertSame(
            $state['stock'],
            (float) $product->fresh()->stock
        );
    }

    private function snapshotPayment(Payment $payment): array
    {
        return [
            'status' => $payment->status,
            'amount' => (string) $payment->amount,
            'currency' => $payment->currency,
            'paid_at' => $payment->paid_at?->toISOString(),
            'transaction_hash' => $payment->transaction_hash,
        ];
    }

    private function snapshotSale(Sale $sale): array
    {
        return [
            'status' => $sale->status,
            'payment_status' => $sale->payment_status,
            'total' => (string) $sale->total,
            'currency' => $sale->currency,
            'total_in_currency' => $sale->total_in_currency === null
                ? null
                : (string) $sale->total_in_currency,
        ];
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



class BakongPaymentConfirmationConcurrencyTest
{
    public static function run(BaseTestCase $test): void
    {
        // Check required process functions before touching the database.
        foreach ([
            'pcntl_fork',
            'pcntl_waitpid',
            'pcntl_wifexited',
            'pcntl_wexitstatus',
            'posix_kill',
            'stream_socket_pair',
        ] as $function) {
            if (! function_exists($function)) {
                $test->markTestSkipped(
                    "{$function} is required for this concurrency test."
                );
            }
        }

        if (! defined('SIGTERM') || ! defined('SIGKILL')) {
            $test->markTestSkipped(
                'POSIX signal constants are required for this concurrency test.'
            );
        }

        // Refuse to run destructive migrations against any other database.
        if (config('database.default') !== 'pgsql') {
            throw new \RuntimeException(
                'Concurrency test requires the pgsql default connection.'
            );
        }

        $databaseName = DB::connection('pgsql')->getDatabaseName();

        if ($databaseName !== 'sbs_concurrency_isolated_test') {
            throw new \RuntimeException(
                'Refusing to run migrate:fresh against unexpected database: '
                .$databaseName
            );
        }

        $resultFiles = [];
        $childPids = [];
        $socketPairs = [];

        $saleId = null;
        $businessId = null;
        $branchId = null;
        $productId = null;
        $inventoryBeforeCheckout = null;
        $stockBeforeCheckout = null;

        try {
            $test->artisan('migrate:fresh');
            $test->seed(PermissionSeeder::class);
            $test->seed(BusinessSeeder::class);
            $test->seed(DemoDataSeeder::class);

            $user = User::where('email', 'sokha@sbs.com')->firstOrFail();
            Sanctum::actingAs($user, ['*']);

            $product = Product::where('sku', 'SKU-1004')->firstOrFail();

            $inventory = Inventory::withoutGlobalScopes()
                ->where('business_id', $user->business_id)
                ->where('branch_id', $user->branch_id)
                ->where('product_id', $product->id)
                ->firstOrFail();

            $inventoryBeforeCheckout = (string) $inventory->quantity;
            $stockBeforeCheckout = (float) $product->stock;

            $businessId = (int) $inventory->business_id;
            $branchId = (int) $inventory->branch_id;
            $productId = (int) $product->id;
            $userId = (int) $user->id;

            $checkout = $test->postJson('/api/v1/pos/checkout', [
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

            $saleId = (int) $checkout->json('data.id');

            $sale = Sale::findOrFail($saleId);
            $payment = $sale->payments()->firstOrFail();
            $saleItem = $sale->items()->firstOrFail();

            $paymentId = (int) $payment->id;

            $postCheckoutInventory = (string) $inventory->fresh()->quantity;
            $postCheckoutStock = (float) $product->fresh()->stock;

            $postCheckoutMovementCount = InventoryMovement::query()
                ->where('source_type', Sale::class)
                ->where('source_id', $saleId)
                ->count();

            $paymentAmount = (string) $payment->amount;
            $paymentCurrency = $payment->currency;
            $saleTotal = (string) $sale->total;
            $saleCurrency = $sale->currency;
            $saleItemQuantity = (string) $saleItem->quantity;

            foreach (['phase2d_a_', 'phase2d_b_'] as $prefix) {
                $resultFile = tempnam(sys_get_temp_dir(), $prefix);

                if ($resultFile === false) {
                    throw new \RuntimeException(
                        "Could not create temporary result file: {$prefix}"
                    );
                }

                $resultFiles[] = $resultFile;
            }

            $root = dirname(__DIR__, 2);

            $runChild = function (
                $barrier,
                string $resultFile,
                int $userId,
                int $paymentId,
                string $root
            ): int {
                try {
                    require $root.'/vendor/autoload.php';

                    $app = require $root.'/bootstrap/app.php';
                    $app->make(ConsoleKernel::class)->bootstrap();

                    // Each child must use its own database connection.
                    DB::purge('pgsql');
                    DB::reconnect('pgsql');

                    $user = User::withoutGlobalScopes()->findOrFail($userId);

                    Sanctum::actingAs($user, ['*']);

                    $request = Request::create(
                        "/api/v1/payments/{$paymentId}/mock-confirm",
                        'POST'
                    );

                    $request->headers->set('Accept', 'application/json');
                    $request->setUserResolver(fn () => $user);

                    // Tell the parent this child is ready.
                    if (fwrite($barrier, 'r') !== 1) {
                        throw new \RuntimeException(
                            'Could not signal concurrency readiness.'
                        );
                    }

                    // Wait until both children are ready.
                    $byte = fread($barrier, 1);

                    if ($byte !== 'x') {
                        throw new \RuntimeException(
                            'Concurrency barrier was not released correctly.'
                        );
                    }

                    $response = $app->make(HttpKernel::class)->handle($request);

                    file_put_contents(
                        $resultFile,
                        json_encode([
                            'status' => $response->getStatusCode(),
                            'content' => $response->getContent(),
                        ], JSON_THROW_ON_ERROR),
                        LOCK_EX
                    );

                    return 0;
                } catch (Throwable $e) {
                    file_put_contents(
                        $resultFile,
                        json_encode([
                            'exception' => get_class($e),
                            'message' => $e->getMessage(),
                        ], JSON_THROW_ON_ERROR),
                        LOCK_EX
                    );

                    return 1;
                } finally {
                    if (is_resource($barrier)) {
                        fclose($barrier);
                    }
                }
            };

            $pairA = stream_socket_pair(
                STREAM_PF_UNIX,
                STREAM_SOCK_STREAM,
                STREAM_IPPROTO_IP
            );

            if ($pairA === false) {
                throw new \RuntimeException(
                    'Could not create first concurrency barrier.'
                );
            }

            $socketPairs[] = $pairA;

            $pidA = pcntl_fork();

            if ($pidA === -1) {
                throw new \RuntimeException(
                    'Could not fork first child process.'
                );
            }

            if ($pidA === 0) {
                fclose($pairA[0]);

                exit($runChild(
                    $pairA[1],
                    $resultFiles[0],
                    $userId,
                    $paymentId,
                    $root
                ));
            }

            $childPids[] = $pidA;

            $pairB = stream_socket_pair(
                STREAM_PF_UNIX,
                STREAM_SOCK_STREAM,
                STREAM_IPPROTO_IP
            );

            if ($pairB === false) {
                throw new \RuntimeException(
                    'Could not create second concurrency barrier.'
                );
            }

            $socketPairs[] = $pairB;

            $pidB = pcntl_fork();

            if ($pidB === -1) {
                throw new \RuntimeException(
                    'Could not fork second child process.'
                );
            }

            if ($pidB === 0) {
                // The second child must not retain the first child's sockets.
                fclose($pairA[0]);
                fclose($pairA[1]);
                fclose($pairB[0]);

                exit($runChild(
                    $pairB[1],
                    $resultFiles[1],
                    $userId,
                    $paymentId,
                    $root
                ));
            }

            $childPids[] = $pidB;
            fclose($pairA[1]);
            fclose($pairB[1]);

            $waitForReady = function (
                $socket,
                string $name,
                string $resultFile
            ): void {
                stream_set_timeout($socket, 30);

                $ready = fread($socket, 1);
                $meta = stream_get_meta_data($socket);

                if ($meta['timed_out']) {
                    throw new \RuntimeException(
                        "Timed out waiting for {$name} readiness."
                    );
                }

                if ($ready !== 'r') {
                    $message = "{$name} did not signal readiness.";

                    if (file_exists($resultFile)) {
                        $json = @file_get_contents($resultFile);

                        if ($json !== false) {
                            try {
                                $result = json_decode(
                                    $json,
                                    true,
                                    512,
                                    JSON_THROW_ON_ERROR
                                );
                            } catch (\JsonException) {
                                $result = null;
                            }

                            if (
                                is_array($result)
                                && isset($result['exception'])
                                && is_string($result['exception'])
                                && $result['exception'] !== ''
                                && isset($result['message'])
                                && is_string($result['message'])
                                && $result['message'] !== ''
                            ) {
                                $message .= ' Child exception: '
                                    .$result['exception']
                                    .': '
                                    .$result['message'];
                            }
                        }
                    }

                    throw new \RuntimeException($message);
                }
            };

            // Both children must be ready before either request is released.
            $waitForReady(
                $pairA[0],
                'first child',
                $resultFiles[0]
            );
            $waitForReady(
                $pairB[0],
                'second child',
                $resultFiles[1]
            );

            if (
                fwrite($pairA[0], 'x') !== 1
                || fwrite($pairB[0], 'x') !== 1
            ) {
                throw new \RuntimeException(
                    'Could not release both concurrency children.'
                );
            }

            fclose($pairA[0]);
            fclose($pairB[0]);

            $waitForChild = function (int $pid): int {
                $deadline = microtime(true) + 30;
                $status = 0;

                while (true) {
                    $waited = pcntl_waitpid($pid, $status, WNOHANG);

                    if ($waited === -1) {
                        throw new \RuntimeException(
                            "Could not wait for child process {$pid}."
                        );
                    }

                    if ($waited === $pid) {
                        return $status;
                    }

                    if (microtime(true) >= $deadline) {
                        posix_kill($pid, SIGTERM);

                        $killDeadline = microtime(true) + 5;

                        while (microtime(true) < $killDeadline) {
                            $waited = pcntl_waitpid(
                                $pid,
                                $status,
                                WNOHANG
                            );

                            if ($waited === $pid) {
                                throw new \RuntimeException(
                                    "Child process {$pid} timed out and was terminated."
                                );
                            }

                            if ($waited === -1) {
                                throw new \RuntimeException(
                                    "Could not reap timed-out child {$pid}."
                                );
                            }

                            usleep(10000);
                        }

                        posix_kill($pid, SIGKILL);

                        $waited = pcntl_waitpid($pid, $status);

                        if ($waited !== $pid) {
                            throw new \RuntimeException(
                                "Could not reap timed-out child {$pid}."
                            );
                        }

                        throw new \RuntimeException(
                            "Child process {$pid} timed out and was killed."
                        );
                    }

                    usleep(10000);
                }
            };

            $statusA = $waitForChild($pidA);
            $statusB = $waitForChild($pidB);

            $test->assertTrue(pcntl_wifexited($statusA));
            $test->assertTrue(pcntl_wifexited($statusB));
            $test->assertSame(0, pcntl_wexitstatus($statusA));
            $test->assertSame(0, pcntl_wexitstatus($statusB));

            $responses = [];

            foreach ($resultFiles as $resultFile) {
                $json = file_get_contents($resultFile);

                $test->assertNotFalse($json);

                $responses[] = json_decode(
                    $json,
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                );
            }

            $responseBodies = [];

            foreach ($responses as $response) {
                $test->assertArrayNotHasKey('exception', $response);
                $test->assertSame(200, $response['status']);
                $test->assertNotSame('', $response['content']);

                $body = json_decode(
                    $response['content'],
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                );

                $test->assertTrue($body['success']);
                $test->assertSame(
                    'paid',
                    $body['data']['payment']['status']
                );
                $test->assertSame(
                    'completed',
                    $body['data']['sale']['status']
                );
                $test->assertSame(
                    'paid',
                    $body['data']['sale']['payment_status']
                );
                $test->assertFalse($body['data']['expired']);

                $responseBodies[] = $body;
            }

            $alreadyConfirmed = array_column($responseBodies, 'data');

            $test->assertSame(
                1,
                count(array_filter(
                    $alreadyConfirmed,
                    fn (array $data): bool =>
                        $data['already_confirmed'] === false
                ))
            );

            $test->assertSame(
                1,
                count(array_filter(
                    $alreadyConfirmed,
                    fn (array $data): bool =>
                        $data['already_confirmed'] === true
                ))
            );

            // Reconnect the parent before checking committed database state.
            DB::purge('pgsql');
            DB::reconnect('pgsql');

            $payments = Payment::withoutGlobalScopes()
                ->where('payable_type', Sale::class)
                ->where('payable_id', $saleId)
                ->get();

            $test->assertCount(1, $payments);

            $payment = $payments->first();

            $test->assertSame('paid', $payment->status);
            $test->assertNotNull($payment->paid_at);
            $test->assertSame($paymentAmount, (string) $payment->amount);
            $test->assertSame($paymentCurrency, $payment->currency);
            $test->assertIsString($payment->reference);
            $test->assertNotSame('', $payment->reference);
            $test->assertSame(
                $payment->reference,
                $payment->transaction_hash
            );
            $test->assertStringStartsWith(
                'MOCK-',
                $payment->transaction_hash
            );

            $sale = Sale::withoutGlobalScopes()->findOrFail($saleId);

            $test->assertSame('completed', $sale->status);
            $test->assertSame('paid', $sale->payment_status);
            $test->assertSame($saleTotal, (string) $sale->total);
            $test->assertSame($saleCurrency, $sale->currency);

            $saleItem = SaleItem::withoutGlobalScopes()
                ->where('sale_id', $saleId)
                ->firstOrFail();

            $test->assertSame(
                $saleItemQuantity,
                (string) $saleItem->quantity
            );

            $inventory = Inventory::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->where('branch_id', $branchId)
                ->where('product_id', $productId)
                ->firstOrFail();

            $test->assertSame(
                $postCheckoutInventory,
                (string) $inventory->quantity
            );

            $test->assertSame(
                $postCheckoutStock,
                (float) Product::withoutGlobalScopes()
                    ->findOrFail($productId)
                    ->stock
            );

            $test->assertSame(
                $postCheckoutMovementCount,
                InventoryMovement::query()
                    ->where('source_type', Sale::class)
                    ->where('source_id', $saleId)
                    ->count()
            );
        } finally {
            // Close all parent-side socket resources.
            foreach ($socketPairs as $pair) {
                foreach ($pair as $socket) {
                    if (is_resource($socket)) {
                        fclose($socket);
                    }
                }
            }

            // Terminate and reap every child before database cleanup.
            $childrenStopped = true;

            foreach ($childPids as $pid) {
                $status = 0;
                $waited = pcntl_waitpid($pid, $status, WNOHANG);

                if ($waited === $pid || $waited === -1) {
                    continue;
                }

                if ($waited !== 0) {
                    $childrenStopped = false;
                    continue;
                }

                posix_kill($pid, SIGTERM);

                $deadline = microtime(true) + 5;

                while (microtime(true) < $deadline) {
                    $waited = pcntl_waitpid(
                        $pid,
                        $status,
                        WNOHANG
                    );

                    if ($waited === $pid || $waited === -1) {
                        break;
                    }

                    usleep(10000);
                }

                if ($waited === 0) {
                    posix_kill($pid, SIGKILL);

                    $killDeadline = microtime(true) + 5;

                    while (microtime(true) < $killDeadline) {
                        $waited = pcntl_waitpid(
                            $pid,
                            $status,
                            WNOHANG
                        );

                        if ($waited === $pid || $waited === -1) {
                            break;
                        }

                        usleep(10000);
                    }
                }

                if ($waited !== $pid && $waited !== -1) {
                    $childrenStopped = false;
                }
            }

            // Remove temporary result files.
            foreach ($resultFiles as $resultFile) {
                if (is_file($resultFile)) {
                    unlink($resultFile);
                }
            }

            // Never modify database fixtures while a child may still run.
            if (! $childrenStopped) {
                throw new \RuntimeException(
                    'Could not confirm all concurrency children stopped; '
                    .'refusing to clean database fixtures.'
                );
            }

            // Remove only the sale fixture created by this test.
            if ($saleId !== null) {
                DB::purge('pgsql');
                DB::reconnect('pgsql');

                DB::table('payments')
                    ->where('payable_type', Sale::class)
                    ->where('payable_id', $saleId)
                    ->delete();

                DB::table('inventory_movements')
                    ->where('source_type', Sale::class)
                    ->where('source_id', $saleId)
                    ->delete();

                DB::table('sale_items')
                    ->where('sale_id', $saleId)
                    ->delete();

                DB::table('sales')
                    ->where('id', $saleId)
                    ->delete();
            }

            // Restore inventory only if checkout setup reached this point.
            if (
                $businessId !== null
                && $branchId !== null
                && $productId !== null
                && $inventoryBeforeCheckout !== null
            ) {
                DB::table('inventory')
                    ->where('business_id', $businessId)
                    ->where('branch_id', $branchId)
                    ->where('product_id', $productId)
                    ->update([
                        'quantity' => $inventoryBeforeCheckout,
                    ]);
            }

            // Verify that product stock returned to its original value.
            if (
                $productId !== null
                && $stockBeforeCheckout !== null
            ) {
                $restoredStock = (float) Product::withoutGlobalScopes()
                    ->findOrFail($productId)
                    ->stock;

                if ($restoredStock !== $stockBeforeCheckout) {
                    throw new \RuntimeException(
                        "Product stock cleanup did not restore "
                        ."{$stockBeforeCheckout}; got {$restoredStock}."
                    );
                }
            }
        }
    }
}
