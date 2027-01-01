<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps dashboard and report results for one minute. The results of a business
 * are removed as soon as one of its users saves something, so a new sale or
 * refund is visible at once.
 */
class ReportCache
{
    private const SECONDS = 60;

    public static function remember(int $businessId, string $key, Closure $compute): array
    {
        if (is_array($cached = Cache::get($key))) {
            return $cached;
        }

        $version = self::version($businessId);
        // Plain arrays and numbers only: objects cannot be read back from the cache (config/cache.php).
        $value = json_decode(json_encode($compute(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, flags: JSON_THROW_ON_ERROR);

        // When something was saved during the calculation, the result may be old: do not keep it.
        if ($version === self::version($businessId)) {
            Cache::put($key, $value, self::SECONDS);
            $keys = Cache::get(self::listKey($businessId), []);
            Cache::put(self::listKey($businessId), array_slice(array_unique([...$keys, $key]), -200), self::SECONDS * 2);
        }

        return $value;
    }

    public static function forget(int $businessId): void
    {
        Cache::put(self::versionKey($businessId), uniqid('', true), self::SECONDS * 2);

        foreach (Cache::pull(self::listKey($businessId), []) as $key) {
            Cache::forget($key);
        }
    }

    private static function version(int $businessId): ?string
    {
        return Cache::get(self::versionKey($businessId));
    }

    private static function versionKey(int $businessId): string
    {
        return "reports:version:{$businessId}";
    }

    private static function listKey(int $businessId): string
    {
        return "reports:keys:{$businessId}";
    }
}
