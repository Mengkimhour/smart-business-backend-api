<?php

namespace App\Services\Bakong;

use App\Contracts\BakongGateway;
use App\Models\Business;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class MockBakongGateway implements BakongGateway
{
    public function createKhqr(
        string $amount,
        string $currency,
        string $reference,
        Business $business,
    ): array {
        if (! preg_match(
            '/\A[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)\z/',
            $amount
        )) {
            throw new UnprocessableEntityHttpException(
                'Mock payment amount must be numeric.'
            );
        }

        $normalizedAmount = ltrim($amount, '+');

        if (str_starts_with($normalizedAmount, '.')) {
            $normalizedAmount = '0'.$normalizedAmount;
        }

        if (str_ends_with($normalizedAmount, '.')) {
            $normalizedAmount .= '0';
        }

        if (bccomp($normalizedAmount, '0', 6) <= 0) {
            throw new UnprocessableEntityHttpException(
                'Mock payment amount must be greater than zero.'
            );
        }

        if (! in_array($currency, ['USD', 'KHR'], true)) {
            throw new UnprocessableEntityHttpException(
                'Unsupported mock payment currency.'
            );
        }

        $decimals = $currency === 'KHR' ? 0 : 2;
        $fraction = explode('.', $normalizedAmount, 2)[1] ?? '';

        if (strlen(rtrim($fraction, '0')) > $decimals) {
            throw new UnprocessableEntityHttpException(
                $currency === 'KHR'
                    ? 'Mock KHR payment amount must be a whole number.'
                    : 'Mock USD payment amount has more than 2 decimal places.'
            );
        }

        if (trim($reference) === '') {
            throw new UnprocessableEntityHttpException(
                'Mock payment reference is required.'
            );
        }

        if (str_contains($reference, ':')) {
            throw new UnprocessableEntityHttpException(
                'Mock payment reference cannot contain colon characters.'
            );
        }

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
    }

    public function checkPayment(string $qrMd5): array
    {
        return [
            'status' => 'pending',
            'amount' => null,
            'currency' => null,
            'transaction_hash' => null,
            'paid_at' => null,
        ];
    }

    /**
     * Development/testing only.
     * Simulates successful payment for the exact expected reference and amount.
     *
     * This method is deliberately not part of BakongGateway.
     */
    public function simulateSuccessfulPayment(
        string $qrData,
        string $expectedReference,
        string $amount,
        string $currency,
    ): array {
        if (! in_array($currency, ['USD', 'KHR'], true)) {
            throw new UnprocessableEntityHttpException(
                'Unsupported payment currency.'
            );
        }

        $parts = explode(':', $qrData);

        if (
            count($parts) !== 3
            || $parts[0] !== 'MOCK-KHQR'
            || $parts[1] !== $expectedReference
            || ! Str::isUuid($parts[2])
        ) {
            throw new UnprocessableEntityHttpException(
                'Invalid mock QR payment reference.'
            );
        }

        return [
            'status' => 'paid',
            'amount' => $amount,
            'currency' => $currency,
            'transaction_hash' => 'MOCK-'.Str::uuid(),
            'paid_at' => now(),
        ];
    }
}
