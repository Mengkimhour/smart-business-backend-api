<?php

namespace App\Services;

/**
 * Cash in riel is rounded, because small notes do not exist. Example with "nearest 100":
 * 90,118 riel -> the customer pays 90,100 and the difference of -18 is saved.
 * Card, bank transfer and US dollars are never rounded.
 */
class CashRounding
{
    public const METHODS = ['nearest', 'down', 'up'];

    public const INCREMENTS = [0, 50, 100, 500, 1000];

    /** The difference between the cash amount and the exact amount, for example "-18.00". */
    public function adjustment(string $amount, string $currency, int $increment, ?string $method): string
    {
        if ($currency !== 'KHR' || $increment <= 0) {
            return '0.00';
        }

        $step = (string) $increment;
        $rest = bcmod($amount, $step, 2);

        if (bccomp($rest, '0', 2) === 0) {
            return '0.00';
        }

        $up = match ($method) {
            'up' => true,
            'down' => false,
            default => bccomp(bcmul($rest, '2', 2), $step, 2) >= 0,
        };

        return $up ? bcsub($step, $rest, 2) : bcsub('0', $rest, 2);
    }
}
