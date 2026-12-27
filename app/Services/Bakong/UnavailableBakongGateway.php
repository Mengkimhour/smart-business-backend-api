<?php

namespace App\Services\Bakong;

use App\Contracts\BakongGateway;
use App\Models\Business;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class UnavailableBakongGateway implements BakongGateway
{
    public function createKhqr(
        string $amount,
        string $currency,
        string $reference,
        Business $business,
    ): array {
        throw new ServiceUnavailableHttpException(
            null, 'Bakong QR payment are not configured.'
        );
    }

    public function checkPayment(string $qrData): array
    {
        throw new ServiceUnavailableHttpException(
            null, 'Bakong payment verification is not configured.'
        );
    }
}