<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Times are stored in UTC. Days and months are calculated in the business
 * timezone (Asia/Phnom_Penh by default), so "today" starts at midnight in
 * Cambodia and not at 07:00.
 */
final class BusinessTime
{
    public static function zone(): string
    {
        return (string) config('sbs.timezone', 'Asia/Phnom_Penh');
    }

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::zone());
    }

    /** Local calendar date, for example "2027-01-01". */
    public static function today(): string
    {
        return self::now()->toDateString();
    }

    /** SQL expression that converts a stored UTC timestamp to local time. */
    public static function sql(string $column): string
    {
        // The zone comes from the config file, but it is still checked because
        // it becomes part of an SQL statement.
        $zone = self::zone();

        if (preg_match('/\A[A-Za-z0-9_+\-\/]+\z/', $zone) !== 1) {
            throw new \InvalidArgumentException('Invalid business timezone.');
        }

        return "({$column} AT TIME ZONE 'UTC' AT TIME ZONE '{$zone}')";
    }

    /** Limit a UTC timestamp column to local calendar days (both included). */
    public static function whereDays($query, string $column, ?string $from, ?string $to): void
    {
        if ($from) {
            $query->where($column, '>=', CarbonImmutable::parse($from, self::zone())->startOfDay()->utc());
        }

        if ($to) {
            $query->where($column, '<=', CarbonImmutable::parse($to, self::zone())->endOfDay()->utc());
        }
    }
}
