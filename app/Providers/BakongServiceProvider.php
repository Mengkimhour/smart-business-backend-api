<?php

namespace App\Providers;

use App\Contracts\BakongAccountVerifier;
use App\Contracts\BakongGateway;
use App\Services\Bakong\MockBakongAccountVerifier;
use App\Services\Bakong\BakongPaymentService;
use App\Services\Bakong\MockBakongGateway;
use App\Services\Bakong\RealBakongGateway;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class BakongServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Payment Gateway.
        $this->app->singleton(BakongGateway::class, function ($app) {
            // Tests must never call the real Bakong API.
            if ($app->environment('testing')) {
                return $app->make(MockBakongGateway::class);
            }

            $driver = config('services.bakong.driver', 'mock');

            if ($driver === 'mock') {
                return $app->make(MockBakongGateway::class);
            }

            // Bakong test system. No real money.
            if ($driver === 'sit' && $app->environment('local', 'staging')) {
                return $app->make(RealBakongGateway::class);
            }

            // Real money: needs APP_ENV=production and BAKONG_PRODUCTION_ENABLED=true.
            if (BakongPaymentService::productionIsEnabled()) {
                return $app->make(RealBakongGateway::class);
            }

            throw new InvalidArgumentException(
                'Unsupported or disallowed Bakong driver.'
            );
        });

        // Account Verification.
        // Always use mock verification for now.
        // No real Bakong API requests are made.
        $this->app->singleton(
            BakongAccountVerifier::class,
            function ($app) {
                return $app->make(MockBakongAccountVerifier::class);
            }
        );
    }
}
