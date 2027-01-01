<?php

namespace App\Providers;

use App\Http\Controllers\HealthController;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    public const HOME = '/';

    public function boot(): void
    {
        // One limit for each user, and a much higher one for each internet address.
        RateLimiter::for('api', fn (Request $request) => [
            Limit::perMinute(config('sbs.requests_per_minute'))->by('user:'.($request->user()?->id ?? $request->ip())),
            Limit::perMinute(config('sbs.requests_per_minute_per_address'))->by('address:'.$request->ip()),
        ]);

        // "?page=" followed by a huge number would be an invalid offset in PostgreSQL.
        Paginator::currentPageResolver(function ($name = 'page') {
            $page = request()->input($name);

            return is_scalar($page) && preg_match('/\A[1-9]\d{0,6}\z/', (string) $page) ? (int) $page : 1;
        });

        $this->routes(function () {
            // For Docker and monitoring. No session, no sign-in, no rate limit.
            Route::get('health/live', [HealthController::class, 'live']);
            Route::get('health/ready', [HealthController::class, 'ready']);

            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));
        });
    }
}
