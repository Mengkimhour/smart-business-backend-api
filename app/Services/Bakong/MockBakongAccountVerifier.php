<?php

namespace App\Services\Bakong;

use App\Contracts\BakongAccountVerifier;
use InvalidArgumentException;

class MockBakongAccountVerifier implements BakongAccountVerifier
{
    public function verifyAccount(string $accountId): array
    {
        $accountId = trim($accountId);

        if ($accountId === '') {
            throw new InvalidArgumentException(
                'Bakong account ID is required.'
            );
        }

        /*
         * Mock-only scenarios for development and automated tests.
         * These results do not verify a real Bakong account.
         */

        if (str_starts_with($accountId, 'MOCK-NOT-FOUND-')) {
            return [
                'status' => 'not_found',
                'message' => 'Mock account was not found.',
            ];
        }

        if (str_starts_with($accountId, 'MOCK-UNAVAILABLE-')) {
            return [
                'status' => 'unavailable',
                'message' => 'Mock verification service is unavailable.',
            ];
        }

        if (str_starts_with($accountId, 'MOCK-VERIFIED-')) {
            return [
                'status' => 'verified',
                'message' => 'Mock account verification succeeded.',
            ];
        }

        return [
            'status' => 'not_found',
            'message' => 'Mock account was not found.',
        ];
    }
}
