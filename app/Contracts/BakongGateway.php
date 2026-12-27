<?php

namespace App\Contracts;

use App\Models\Business;

interface BakongGateway
{
    public function createKhqr(
        string $amount,
        string $currency,
        string $reference,
        Business $business,
    ): array;

    public function checkPayment(string $qrData): array;
}