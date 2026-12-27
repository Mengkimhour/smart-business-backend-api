<?php

namespace App\Providers;

use App\Contracts\BakongGateway;
use App\Services\Bakong\MockBakongGateway;
use App\Services\Bakong\UnavailableBakongGateway;
use Illuminate\Support\ServiceProvider;

class BakongServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(
            BakongGateway::class,
            $this->app->environment(['local', 'testing'])
                ? MockBakongGateway::class
                : UnavailableBakongGateway::class
        );
    }
}
