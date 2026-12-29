<?php

namespace App\Contracts;

interface BakongAccountVerifier
{
    /**
     * Verify whether a Bakong merchant account exists.
     *
     * Possible statuses:
     * - verified
     * - not_found
     * - unavailable
     */
    public function verifyAccount(string $accountId): array;
}
