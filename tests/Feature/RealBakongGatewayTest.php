<?php

namespace Tests\Feature;

use App\Services\Bakong\RealBakongGateway;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RealBakongGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.bakong.token' => 'test-token',
            'services.bakong.base_url' => 'https://sit-api-bakong.nbc.gov.kh',
        ]);
    }

    public function test_missing_token_throws(): void
    {
        config(['services.bakong.token' => null]);

        $gateway = app(RealBakongGateway::class);

        $this->expectException(\RuntimeException::class);

        $gateway->checkPayment(str_repeat('a', 32));
    }

    public function test_non_sit_host_is_rejected(): void
    {
        config(['services.bakong.base_url' => 'https://evil.example.com']);

        $gateway = app(RealBakongGateway::class);

        $this->expectException(\RuntimeException::class);

        $gateway->checkPayment(str_repeat('a', 32));
    }

    public function test_http_failure_returns_uncertain(): void
    {
        $md5 = str_repeat('a', 32);

        Http::fake(['*' => Http::response(null, 500)]);

        $gateway = app(RealBakongGateway::class);

        $result = $gateway->checkPayment($md5);

        $this->assertSame('uncertain', $result['status']);

        Http::assertSent(function ($request) use ($md5) {
            return str_contains($request->url(), '/v1/check_transaction_by_md5')
                && ($request['md5'] ?? null) === strtolower($md5);
        });
    }

    public function test_malformed_response_returns_uncertain(): void
    {
        $md5 = str_repeat('b', 32);

        Http::fake(['*' => Http::response('not-json', 200, ['Content-Type' => 'application/json'])]);

        $gateway = app(RealBakongGateway::class);

        $result = $gateway->checkPayment($md5);

        $this->assertSame('uncertain', $result['status']);

        Http::assertSent(function ($request) use ($md5) {
            return str_contains($request->url(), '/v1/check_transaction_by_md5')
                && ($request['md5'] ?? null) === strtolower($md5);
        });
    }

    public function test_missing_transaction_hash_returns_uncertain(): void
    {
        $md5 = str_repeat('c', 32);

        Http::fake(['*' => Http::response([
            'responseCode' => 0,
            'errorCode' => null,
            'data' => ['toAccountId' => 'acct', 'currency' => 'USD', 'amount' => 10],
        ], 200)]);

        $gateway = app(RealBakongGateway::class);

        $result = $gateway->checkPayment($md5);

        $this->assertSame('uncertain', $result['status']);

        Http::assertSent(function ($request) use ($md5) {
            return str_contains($request->url(), '/v1/check_transaction_by_md5')
                && ($request['md5'] ?? null) === strtolower($md5);
        });
    }

    public function test_valid_provider_response_returns_paid_candidate(): void
    {
        $md5 = str_repeat('d', 32);

        Http::fake(['*' => Http::response([
            'responseCode' => 0,
            'errorCode' => null,
            'data' => [
                'hash' => 'TXHASH123',
                'toAccountId' => 'acct@bakong',
                'currency' => 'USD',
                'amount' => 10,
            ],
        ], 200)]);

        $gateway = app(RealBakongGateway::class);

        $result = $gateway->checkPayment($md5);

        $this->assertSame('paid_candidate', $result['status']);
        $this->assertSame('TXHASH123', $result['transaction_hash']);
        $this->assertSame('acct@bakong', $result['to_account_id']);
        $this->assertSame('USD', $result['currency']);

        Http::assertSent(function ($request) use ($md5) {
            return str_contains($request->url(), '/v1/check_transaction_by_md5')
                && ($request['md5'] ?? null) === strtolower($md5);
        });
    }

    public function test_not_found_response_returns_not_found(): void
    {
        $md5 = str_repeat('e', 32);

        Http::fake(['*' => Http::response([
            'responseCode' => 1,
            'errorCode' => 1,
            'responseMessage' => 'Transaction could not be found. Please check and try again.',
            'data' => null,
        ], 200)]);

        $gateway = app(RealBakongGateway::class);

        $result = $gateway->checkPayment($md5);

        $this->assertSame('not_found', $result['status']);

        Http::assertSent(function ($request) use ($md5) {
            return str_contains($request->url(), '/v1/check_transaction_by_md5')
                && ($request['md5'] ?? null) === strtolower($md5);
        });
    }
}