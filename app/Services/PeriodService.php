<?php

namespace App\Services;

use App\Support\BusinessTime;
use Carbon\CarbonImmutable;

/**
 * Resolves range presets (today, yesterday, last7, last30, last90, thisMonth, lastMonth, thisYear, lastYear, custom).
 *
 * Days are calendar days in the business timezone. "start"/"end" are the same
 * moments in UTC, for timestamp columns. "from"/"to" are local dates, for date columns.
 */
class PeriodService
{
    public function bounds(string $range = 'last30', ?string $from = null, ?string $to = null): array
    {
        $now = BusinessTime::now();
        $parse = fn (?string $date) => $date ? CarbonImmutable::parse($date, BusinessTime::zone()) : $now;

        [$start, $end] = match ($range) {
            'today' => [$now, $now],
            'yesterday' => [$now->subDay(), $now->subDay()],
            'last7' => [$now->subDays(6), $now],
            'last90' => [$now->subDays(89), $now],
            'thisMonth' => [$now->startOfMonth(), $now],
            'lastMonth' => [$now->subMonthNoOverflow()->startOfMonth(), $now->subMonthNoOverflow()->endOfMonth()],
            'thisYear' => [$now->startOfYear(), $now],
            'lastYear' => [$now->subYearNoOverflow()->startOfYear(), $now->subYearNoOverflow()->endOfYear()],
            'custom' => [$parse($from), $parse($to)],
            default => [$now->subDays(29), $now],
        };

        if ($end->lt($start)) {
            [$start, $end] = [$end, $start];
        }
        $start = $start->startOfDay();
        $end = $end->endOfDay();
        $days = (int) $start->diffInDays($end) + 1;

        // The previous period has the same number of days and ends just before this one.
        $prevStart = $start->subDays($days);
        $prevEnd = $start->subDay()->endOfDay();

        return [
            'start' => $start->utc(), 'end' => $end->utc(),
            'prev_start' => $prevStart->utc(), 'prev_end' => $prevEnd->utc(),
            'from' => $start->toDateString(), 'to' => $end->toDateString(),
            'days' => $days,
            'mode' => $days <= 1 ? 'hour' : ($days > 92 ? 'month' : 'day'),
        ];
    }
}
