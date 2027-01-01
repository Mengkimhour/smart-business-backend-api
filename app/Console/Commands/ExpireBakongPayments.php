<?php

namespace App\Console\Commands;

use App\Services\Bakong\BakongPaymentExpiryService;
use Illuminate\Console\Command;

class ExpireBakongPayments extends Command
{
    protected $signature = 'bakong:expire-pending';

    protected $description = 'Expire pending Bakong QR payments and restore reserved inventory.';

    public function handle(BakongPaymentExpiryService $expiry): int
    {
        $count = $expiry->expirePending();

        $late = $expiry->recheckClosed();

        if ($late > 0) {
            $this->warn("{$late} payment(s) arrived after the order was closed and need a review.");
        }

        $this->info("Expired {$count} pending Bakong payment(s).");

        return self::SUCCESS;
    }
}
