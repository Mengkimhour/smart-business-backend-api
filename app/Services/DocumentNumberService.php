<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Order, purchase, expense and refund numbers.
 *
 * Each business has one counter per document type. A counter only goes up,
 * so a number is never used again, even after the document was deleted.
 */
class DocumentNumberService
{
    /** type => [prefix, table, number column, offset used before the counter existed] */
    private const TYPES = [
        'sale' => ['ORD-', 'sales', 'number', 10000],
        'purchase' => ['PO-', 'purchases', 'number', 5000],
        'expense' => ['EXP-', 'expenses', 'reference', 3000],
        'refund' => ['REF-', 'refunds', 'number', 1000],
    ];

    /** Must be called inside the transaction that saves the document. */
    public function next(int $businessId, string $type): string
    {
        [$prefix, $table, $column, $offset] = self::TYPES[$type]
            ?? throw new InvalidArgumentException("Unknown document type [$type].");

        $row = DB::table('document_counters')
            ->where('business_id', $businessId)
            ->where('type', $type)
            ->lockForUpdate()
            ->first();

        if (! $row) {
            DB::table('document_counters')->insertOrIgnore([
                'business_id' => $businessId,
                'type' => $type,
                'last_value' => $this->highestUsed($businessId, $prefix, $table, $column, $offset),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // One UPDATE statement: two requests can never receive the same value.
        $value = (int) DB::selectOne(
            'UPDATE document_counters SET last_value = last_value + 1, updated_at = ?
             WHERE business_id = ? AND type = ? RETURNING last_value',
            [now(), $businessId, $type]
        )->last_value;

        return $prefix.str_pad((string) $value, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Start value for a business that has no counter yet. Older versions built
     * the number from the row ID, so the ID sequence is also checked. This way
     * numbers of documents that were already deleted are not used again.
     */
    private function highestUsed(int $businessId, string $prefix, string $table, string $column, int $offset): int
    {
        $fromNumbers = (int) DB::table($table)
            ->where('business_id', $businessId)
            ->where($column, 'like', $prefix.'%')
            ->selectRaw("MAX(NULLIF(REGEXP_REPLACE({$column}, '\\D', '', 'g'), '')::bigint) AS v")
            ->value('v');

        $sequence = DB::selectOne("SELECT pg_get_serial_sequence(?, 'id') AS name", [$table])->name;
        $fromIds = 0;

        if ($sequence) {
            $state = DB::selectOne("SELECT last_value, is_called FROM {$sequence}");
            $fromIds = $state->is_called ? (int) $state->last_value + $offset : 0;
        }

        return max($fromNumbers, $fromIds, $offset);
    }
}
