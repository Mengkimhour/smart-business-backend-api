<?php

namespace App\Console\Commands;

use App\Models\Sale;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Old Bakong KHQR payments without a final result, for a manual check with the bank.
 * It only reads. The transaction is READ ONLY, so PostgreSQL refuses any change.
 */
class ReportUnresolvedPayments extends Command
{
    protected $signature = 'payments:unresolved
        {--business= : Check only this business ID}
        {--json : Print the result as JSON}';

    protected $description = 'List old QR payments that a person must compare with the bank (read-only, changes nothing)';

    public function handle(): int
    {
        $rows = DB::transaction(function () {
            // Inside an open transaction with writes this is not allowed; tests skip it.
            if (DB::transactionLevel() === 1) {
                DB::statement('SET TRANSACTION READ ONLY');
            }

            return DB::select($this->sql(), [Sale::class, $this->option('business'), $this->option('business')]);
        });

        if ($this->option('json')) {
            $this->line(json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        if ($rows === []) {
            $this->info('No unresolved QR payments. Nothing to reconcile.');

            return self::SUCCESS;
        }

        $rows = array_map(fn ($row) => (array) $row, $rows);
        $this->table(array_keys($rows[0]), $rows);
        $this->warn(count($rows).' payment(s) need a manual check. Nothing was changed.');
        $this->line('Compare each one with the bank account, then use Orders > Review payment. See docs/DATA_RECONCILIATION.md.');

        return self::SUCCESS;
    }

    private function sql(): string
    {
        return "SELECT p.business_id, s.id AS order_id, s.number AS order_number, s.status AS order_status,
                p.id AS payment_id, p.status AS payment_status,
                COALESCE(p.transaction_hash, p.reference, p.qr_reference) AS transaction_reference, p.qr_md5,
                COALESCE(s.total_in_currency, s.total) AS amount, s.currency, p.amount AS amount_usd,
                CASE WHEN s.status = 'pending' THEN (
                    SELECT STRING_AGG(COALESCE(i.sku, i.name) || ' x ' || TRIM_SCALE(i.quantity), ', ' ORDER BY i.id)
                    FROM sale_items i WHERE i.sale_id = s.id) END AS reserved_inventory,
                CASE WHEN p.status IN ('pending', 'needs_review') THEN 'waiting for a decision'
                    ELSE 'closed without a last bank check' END AS reason,
                s.created_at
            FROM payments p JOIN sales s ON s.id = p.payable_id AND p.payable_type = ?
            WHERE p.method = 'qr' AND (p.status IN ('pending', 'needs_review')
                OR (p.status IN ('expired', 'cancelled') AND p.qr_md5 IS NOT NULL
                    AND p.final_checked_at IS NULL AND p.reviewed_at IS NULL))
              AND (CAST(? AS bigint) IS NULL OR p.business_id = CAST(? AS bigint))
            ORDER BY p.business_id, s.created_at, p.id";
    }
}
