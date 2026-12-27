<?php

namespace App\Providers;

use App\Contracts\BakongGateway;
use App\Services\Bakong\MockBakongGateway;
use App\Services\Bakong\UnavailableBakongGateway;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class BakongServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(BakongGateway::class, function ($app) {
            // Tests must never call the real Bakong API.
            if ($app->environment('testing')) {
                return $app->make(MockBakongGateway::class);
            }

            $driver = config('services.bakong.driver', 'mock');

            if ($driver === 'mock') {
                return $app->make(MockBakongGateway::class);
            }

            if ($driver === 'sit' && $app->environment('local')) {
                return $app->make(UnavailableBakongGateway::class);
            }

            throw new InvalidArgumentException(
                'Unsupported or disallowed Bakong driver.'
            );
        });
    }
}
