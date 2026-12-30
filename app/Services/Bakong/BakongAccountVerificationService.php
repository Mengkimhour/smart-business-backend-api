<?php

namespace App\Services\Bakong;

use App\Contracts\BakongAccountVerifier;
use App\Models\Business;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class BakongAccountVerificationService
{
    public function __construct(
        private readonly BakongAccountVerifier $verifier
    ) {}

    public function verify(Business $business): array
    {
        $businessSnapshot = Business::query()
            ->whereKey($business->getKey())
            ->firstOrFail();

        $accountId = trim(
            (string) $businessSnapshot->bakong_account_id
        );
        $accountRevision = (int) $businessSnapshot->bakong_account_revision;

        if ($accountId === '') {
            throw new InvalidArgumentException(
                'Bakong merchant account ID is required.'
            );
        }

        // Verify outside the transaction to avoid holding a DB lock
        // while waiting for the verification provider.
        try {
            $result = $this->verifier->verifyAccount($accountId);
        } catch (ConnectionException) {
            return [
                'status' => 'unavailable',
                'verified_at' => null,
                'message' => 'Verification service is unavailable.',
            ];
        }

        $status = $result['status'] ?? null;

        if (! in_array(
            $status,
            ['verified', 'not_found', 'unavailable'],
            true
        )) {
            throw new InvalidArgumentException(
                'Invalid account verification result.'
            );
        }

        // A temporary service failure must not change database state.
        if ($status === 'unavailable') {
            return [
                'status' => 'unavailable',
                'verified_at' => null,
                'message' => $result['message']
                    ?? 'Verification service is unavailable.',
            ];
        }

        return DB::transaction(function () use (
            $business,
            $accountId,
            $accountRevision,
            $result,
            $status
        ) {
            // Lock the latest database row before applying the result.
            $currentBusiness = Business::query()
                ->whereKey($business->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $currentAccountId = trim(
                (string) $currentBusiness->bakong_account_id
            );
            $currentAccountRevision =
                (int) $currentBusiness->bakong_account_revision;

            // Do not apply a result belonging to an older account revision.
            if (
                $currentAccountId !== $accountId
                || $currentAccountRevision !== $accountRevision
            ) {
                return [
                    'status' => 'stale',
                    'verified_at' => null,
                    'message' => 'Bakong account ID changed during verification. Please verify again.',
                ];
            }

            if ($status === 'not_found') {
                $currentBusiness->forceFill([
                    'bakong_verification_status' => 'unverified',
                    'bakong_verified_at' => null,
                ])->save();

                return [
                    'status' => 'not_found',
                    'verified_at' => null,
                    'message' => $result['message']
                        ?? 'Merchant account was not found.',
                ];
            }

            // Only a successful result for the current account
            // can mark the account as verified.
            $verifiedAt = now();

            $currentBusiness->forceFill([
                'bakong_verification_status' => 'verified',
                'bakong_verified_at' => $verifiedAt,
            ])->save();

            return [
                'status' => 'verified',
                'verified_at' => $verifiedAt,
                'message' => $result['message']
                    ?? 'Mock account verification succeeded.',
            ];
        });
    }
}
