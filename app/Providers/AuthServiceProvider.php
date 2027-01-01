<?php

namespace App\Providers;

use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Gate;

class AuthServiceProvider extends ServiceProvider
{
    protected $policies = [];

    public function boot(): void
    {
        // Gate::before: super admins pass every ability; everything else resolves against role permissions (products.create, ...)
        Gate::before(fn ($user, string $ability) => $user->hasPermission($ability) ? true : null);

        // The email opens the reset page of the web app.
        ResetPassword::createUrlUsing(fn ($user, string $token) => rtrim((string) config('app.frontend_url'), '/')
            .'/#/reset-password?token='.urlencode($token).'&email='.urlencode($user->getEmailForPasswordReset()));

        // The API description shows that a sign-in token is needed. (Not in config/: config:cache cannot store functions.)
        Scramble::afterOpenApiGenerated(fn (OpenApi $openApi) => $openApi->secure(SecurityScheme::http('bearer')));
    }
}
