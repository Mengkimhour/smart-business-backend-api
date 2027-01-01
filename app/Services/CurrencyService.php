<?php

namespace App\Services;

use App\Models\Business;
use App\Models\ExchangeRate;
use Illuminate\Support\Facades\DB;

/**
 * Centralized money handling. Amounts are STORED in the base currency (USD).
 * USD -> KHR: amount x rate.  KHR -> USD: amount / rate.  Rounding happens once per conversion.
 * Transactions snapshot the rate in force, so history never changes when the rate is updated.
 */
class CurrencyService
{
    public const BASE = 'USD';

    private const DECIMALS = ['USD' => 2, 'KHR' => 0];

    /**
     * The rate is always read from the database. It is one indexed query, and a
     * saved copy could be older than the rate that a manager has just set.
     */
    public function currentRate(Business $business): string
    {
        $latest = ExchangeRate::withoutGlobalScopes()->where('business_id', $business->id)
            ->where('from_currency', self::BASE)->where('to_currency', 'KHR')
            ->orderByDesc('effective_date')->orderByDesc('id')->value('rate');

        return (string) ($latest ?? $business->exchange_rate ?? config('sbs.default_exchange_rate'));
    }

    public function normalize(?string $code): string
    {
        return in_array($code, config('sbs.currencies'), true) ? $code : self::BASE;
    }

    public function decimals(string $currency): int
    {
        return self::DECIMALS[$currency] ?? 2;
    }

    /** Convert a base amount to a display currency using an explicit rate (historical or current). */
    public function fromBase(string|float $amount, string $currency, string|float $rate): string
    {
        $currency = $this->normalize($currency);
        if ($currency === self::BASE) {
            return $this->round($amount, 2);
        }

        return $this->round(bcmul($this->plain($amount), $this->plain($rate), 10), $this->decimals($currency));
    }

    /** Convert an amount typed in a display currency back to base (4 decimals for payments to avoid drift). */
    public function toBase(string|float $amount, string $currency, string|float $rate, int $decimals = 2): string
    {
        $currency = $this->normalize($currency);
        if ($currency === self::BASE) {
            return $this->round($amount, $decimals);
        }
        if (bccomp($this->plain($rate), '0', 6) <= 0) {
            return $this->round('0', $decimals);
        }

        return $this->round(bcdiv($this->plain($amount), $this->plain($rate), 10), $decimals);
    }

    /** Round half up (away from zero) with exact decimal arithmetic, never with floats. */
    public function round(string|float $amount, int $decimals): string
    {
        $value = $this->plain($amount);
        $half = '0.'.str_repeat('0', $decimals).'5';
        $rounded = str_starts_with($value, '-')
            ? bcsub($value, $half, $decimals)
            : bcadd($value, $half, $decimals);

        // Never return "-0.00".
        return bccomp($rounded, '0', $decimals) === 0 ? bcadd('0', '0', $decimals) : $rounded;
    }

    /** A plain decimal string. Floats are cut at 8 decimals, so 1.005 stays 1.005. */
    private function plain(string|float $value): string
    {
        if (is_string($value) && preg_match('/\A-?\d+(\.\d+)?\z/', $value) === 1) {
            return $value;
        }

        return number_format((float) $value, 8, '.', '');
    }

    public function setRate(Business $business, float $rate, int $userId): ExchangeRate
    {
        return DB::transaction(function () use ($business, $rate, $userId) {
            $business->update(['exchange_rate' => $rate]);

            return ExchangeRate::create(['business_id' => $business->id, 'from_currency' => self::BASE, 'to_currency' => 'KHR', 'rate' => $rate, 'effective_date' => now()->toDateString(), 'created_by' => $userId]);
        });
    }
}
