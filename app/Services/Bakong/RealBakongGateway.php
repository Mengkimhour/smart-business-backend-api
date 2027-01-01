<?php

namespace App\Services\Bakong;

use App\Contracts\BakongGateway;
use App\Models\Business;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use KHQR\BakongKHQR;
use KHQR\Helpers\KHQRData;
use KHQR\Models\IndividualInfo;
use RuntimeException;

class RealBakongGateway implements BakongGateway
{
    private const SIT_BASE_URL = 'https://sit-api-bakong.nbc.gov.kh';
    private const PRODUCTION_BASE_URL = 'https://api-bakong.nbc.gov.kh';

    public function createKhqr(
        string $amount,
        string $currency,
        string $reference,
        Business $business,
    ): array {
        $this->assertConfiguration();

        $currencyId = match ($currency) {
            'KHR' => KHQRData::CURRENCY_KHR,
            'USD' => KHQRData::CURRENCY_USD,
            default => throw new InvalidArgumentException('Unsupported Bakong currency.'),
        };
        $decimals = $currency === 'KHR' ? 0 : 2;

        if (! preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $amount)
            || bccomp($amount, '0', $decimals) <= 0) {
            throw new InvalidArgumentException('Bakong amount must be a positive monetary value.');
        }

        $fraction = explode('.', $amount, 2)[1] ?? '';

        if (strlen(rtrim($fraction, '0')) > $decimals) {
            throw new InvalidArgumentException(
                "Bakong amount has more than {$decimals} decimal places."
            );
        }

        $normalizedAmount = number_format((float) $amount, $decimals, '.', '');

        if (bccomp($amount, $normalizedAmount, 6) !== 0) {
            throw new InvalidArgumentException(
                "Bakong amount has more than {$decimals} decimal places."
            );
        }

        $accountId = trim((string) $business->bakong_account_id);
        $merchantName = trim((string) $business->bakong_merchant_name);
        $merchantCity = trim((string) $business->bakong_merchant_city);

        if ($accountId === '' || $merchantName === '' || $merchantCity === '') {
            throw new RuntimeException('Bakong merchant settings are incomplete.');
        }

        $expiresAt = now()->addMinutes(5);
        $response = BakongKHQR::generateIndividual(new IndividualInfo(
            bakongAccountID: $accountId,
            merchantName: $merchantName,
            merchantCity: $merchantCity,
            currency: $currencyId,
            amount: (float) $normalizedAmount,
            billNumber: $reference,
            expirationTimestamp: $expiresAt->getTimestamp().'000',
        ));

        if (($response->status['code'] ?? null) !== 0
            || ! is_array($response->data)
            || ! is_string($response->data['qr'] ?? null)
            || ! is_string($response->data['md5'] ?? null)
            || ! hash_equals(md5($response->data['qr']), $response->data['md5'])) {
            throw new RuntimeException('Bakong KHQR generation failed.');
        }

        return [
            'qr_data' => $response->data['qr'],
            'md5' => $response->data['md5'],
            'qr_reference' => $reference,
            'amount' => $normalizedAmount,
            'currency' => $currency,
            'status' => 'pending',
            'expires_at' => $expiresAt,
        ];
    }

    public function checkPayment(string $qrMd5): array
    {
        if (preg_match('/\A[a-fA-F0-9]{32}\z/', $qrMd5) !== 1) {
            return ['status' => 'uncertain'];
        }

        $token = $this->token();
        $response = Http::acceptJson()
            ->withToken($token)
            ->connectTimeout(3)
            ->timeout(8)
            ->post($this->baseUrl().'/v1/check_transaction_by_md5', [
                'md5' => strtolower($qrMd5),
            ]);

        if (! $response->successful()) {
            return ['status' => 'uncertain'];
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            return ['status' => 'uncertain'];
        }

        $responseCode = $payload['responseCode'] ?? null;
        $errorCode = $payload['errorCode'] ?? null;

        if ($responseCode === 1
            && $errorCode === 1
            && count($payload) === 4
            && array_diff(
                array_keys($payload),
                ['responseCode', 'errorCode', 'responseMessage', 'data']
            ) === []
            && array_key_exists('data', $payload)
            && $payload['data'] === null
            && ($payload['responseMessage'] ?? null)
                === 'Transaction could not be found. Please check and try again.') {
            return [
                'status' => 'not_found',
                'response_code' => $responseCode,
                'error_code' => 1,
            ];
        }

        if ($responseCode !== 0
            || $errorCode !== null
            || ! is_array($payload['data'] ?? null)) {
            return [
                'status' => 'uncertain',
                'response_code' => $responseCode,
            ];
        }

        $data = $payload['data'];
        $transactionHash = $data['hash'] ?? null;

        if (! is_string($transactionHash) || trim($transactionHash) === '') {
            return [
                'status' => 'uncertain',
                'response_code' => $responseCode,
            ];
        }

        return [
            'status' => 'paid_candidate',
            'response_code' => $responseCode,
            'transaction_hash' => $transactionHash,
            'to_account_id' => $data['toAccountId'] ?? null,
            'currency' => $data['currency'] ?? null,
            'amount' => $data['amount'] ?? null,
            'paid_at' => $data['createdDate'] ?? null,
        ];
    }

    private function assertConfiguration(): void
    {
        $this->token();
        $this->baseUrl();
    }

    private function token(): string
    {
        $token = config('services.bakong.token');

        if (! is_string($token) || trim($token) === '') {
            throw new RuntimeException('Bakong credentials are not configured.');
        }

        return $token;
    }

    /**
     * Only the two official hosts are allowed. The production host is used
     * only when the production driver was switched on in production.
     */
    private function baseUrl(): string
    {
        $expected = BakongPaymentService::productionIsEnabled()
            ? self::PRODUCTION_BASE_URL
            : self::SIT_BASE_URL;

        $configuredUrl = rtrim((string) config('services.bakong.base_url'), '/');
        $parts = parse_url($configuredUrl);

        if (! is_array($parts)
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || strtolower($parts['host'] ?? '') !== parse_url($expected, PHP_URL_HOST)
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || isset($parts['path'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            throw new RuntimeException("Bakong gateway is restricted to the API host {$expected}.");
        }

        return $expected;
    }
}
