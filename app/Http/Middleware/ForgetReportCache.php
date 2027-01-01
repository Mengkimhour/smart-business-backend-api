<?php

namespace App\Http\Middleware;

use App\Services\ReportCache;
use Closure;
use Illuminate\Http\Request;

/** After a successful change, the next dashboard or report is calculated again. */
class ForgetReportCache
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        if (! $request->isMethodSafe() && $response->getStatusCode() < 400 && $request->user()?->business_id) {
            ReportCache::forget((int) $request->user()->business_id);
        }

        return $response;
    }
}
