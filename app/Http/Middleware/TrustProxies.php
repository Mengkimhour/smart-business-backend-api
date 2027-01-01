<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

/** Trusts only the proxies from config/trustedproxy.php, and only the two headers that are needed. */
class TrustProxies extends Middleware
{
    protected $headers = Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO;

    /** @return array<int, string> */
    protected function proxies(): array
    {
        return self::parse((string) config('trustedproxy.proxies'));
    }

    /** @return array<int, string> Valid addresses and networks only. */
    public static function parse(string $list): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $list)), function (string $entry) {
            [$address, $bits] = array_pad(explode('/', $entry, 2), 2, null);

            if (! filter_var($address, FILTER_VALIDATE_IP)) {
                return false;
            }

            $max = str_contains($address, ':') ? 128 : 32;

            // "0.0.0.0/0" would trust the whole internet.
            return $bits === null || (ctype_digit($bits) && (int) $bits >= 8 && (int) $bits <= $max);
        }));
    }
}
