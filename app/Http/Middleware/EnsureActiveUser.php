<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;

/** A deactivated user cannot use any part of the API, also not with a token from before. */
class EnsureActiveUser
{
    public function handle(Request $request, Closure $next)
    {
        if (! $request->user()?->isActive()) {
            return ApiResponse::error('Your account is not active. Please contact your manager.', 401);
        }

        return $next($request);
    }
}
