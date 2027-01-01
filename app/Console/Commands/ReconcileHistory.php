<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Looks for wrong data that older versions may have left behind.
 * It only reads. The transaction is READ ONLY, so PostgreSQL refuses any change.
 */
class ReconcileHistory extends Command
{
    protected $signature = 'data:reconcile
        {--business= : Check only this business ID}
        {--limit=20 : Rows to show per check}
        {--json : Print the result as JSON}';

    protected $description = 'Report suspicious historical data (read-only, changes nothing)';

    public function handle(): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $business = $this->option('business') ? (int) $this->option('business') : null;
        $result = [];

        DB::transaction(function () use ($limit, $business, &$result) {
            // Inside an open transaction with writes this is not allowed; tests skip it.
            if (DB::transactionLevel() === 1) {
                DB::statement('SET TRANSACTION READ ONLY');
            }

            foreach ($this->checks() as $key => [$title, $sql]) {
                $filter = $business ? "WHERE business_id = {$business}" : '';
                $rows = DB::select("SELECT * FROM ({$sql}) AS found {$filter} ORDER BY 1, 2");
                $result[$key] = ['title' => $title, 'count' => count($rows), 'rows' => array_slice($rows, 0, $limit)];
            }
        });

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        foreach ($result as $check) {
            $this->newLine();
            $this->line(($check['count'] ? '<comment>[CHECK]</comment> ' : '<info>[OK]</info>    ')."{$check['title']}: {$check['count']}");

            if ($check['rows']) {
                $rows = array_map(fn ($row) => (array) $row, $check['rows']);
                $this->table(array_keys($rows[0]), $rows);
            }

            if ($check['count'] > $limit) {
                $this->line('... and '.($check['count'] - $limit).' more. Use --limit to see more rows.');
            }
        }

        $this->newLine();
        $this->info('Nothing was changed. See docs/DATA_RECONCILIATION.md for what to do with each result.');

        return self::SUCCESS;
    }

    /** @return array<string, array{0: string, 1: string}> Every query returns business_id first. */
    private function checks(): array
    {
        return [
            'refund_mode_sales' => ['Sales made in the old "Refund" mode (counted as normal sales)',
                "SELECT business_id, id, number, total, status, payment_status, created_at FROM sales WHERE mode = 'refund'"],

            'reopened_orders' => ['Completed orders marked "refunded" without a refund record (reopened after cancelling)',
                "SELECT s.business_id, s.id, s.number, s.total, s.created_at FROM sales s
                 WHERE s.status = 'completed' AND s.payment_status = 'refunded'
                   AND NOT EXISTS (SELECT 1 FROM refunds r WHERE r.sale_id = s.id)", ],

            'stock_restored_twice' => ['Orders whose stock was returned more than once',
                "SELECT m.business_id, s.id, s.number, m.product_id, COUNT(*) AS times, SUM(m.quantity) AS returned
                 FROM inventory_movements m JOIN sales s ON s.id = m.source_id
                 WHERE m.source_type = 'App\\Models\\Sale' AND m.type = 'in' AND m.reason = 'Order cancelled'
                 GROUP BY m.business_id, s.id, s.number, m.product_id
                 HAVING SUM(m.quantity) > (SELECT COALESCE(SUM(i.quantity), 0) FROM sale_items i WHERE i.sale_id = s.id AND i.product_id = m.product_id)", ],

            'orphan_payments' => ['Payments without an order or purchase',
                "SELECT p.business_id, p.id, p.payable_type, p.payable_id, p.amount, p.status, p.created_at FROM payments p
                 WHERE (p.payable_type = 'App\\Models\\Sale' AND NOT EXISTS (SELECT 1 FROM sales s WHERE s.id = p.payable_id))
                    OR (p.payable_type = 'App\\Models\\Purchase' AND NOT EXISTS (SELECT 1 FROM purchases c WHERE c.id = p.payable_id))", ],

            'double_sales' => ['Possible duplicate sales (same cashier, items and total within 60 seconds)',
                "WITH carts AS (
                    SELECT s.business_id, s.branch_id, s.user_id, s.id, s.number, s.total, s.created_at,
                        STRING_AGG(i.product_id || 'x' || i.quantity, ',' ORDER BY i.product_id, i.quantity) AS cart
                    FROM sales s JOIN sale_items i ON i.sale_id = s.id WHERE s.status <> 'cancelled' GROUP BY s.id)
                 SELECT b.business_id, a.number AS first_order, b.number AS second_order, b.total, b.created_at
                 FROM carts a JOIN carts b ON b.id > a.id AND b.business_id = a.business_id AND b.branch_id = a.branch_id
                    AND b.user_id = a.user_id AND b.total = a.total AND b.cart = a.cart
                    AND b.created_at - a.created_at BETWEEN INTERVAL '0' AND INTERVAL '60 seconds'", ],

            'edited_product_stock' => ['Stock changed by saving the product form',
                "SELECT m.business_id, m.product_id, p.name, COUNT(*) AS times, SUM(m.quantity) AS changed_by, MAX(m.created_at) AS last_time
                 FROM inventory_movements m JOIN products p ON p.id = m.product_id
                 WHERE m.reason = 'Stock update' GROUP BY m.business_id, m.product_id, p.name", ],

            'stock_differs_from_history' => ['Stock that is different from the last stock movement',
                'SELECT v.business_id, v.branch_id, v.product_id, v.quantity AS stock, l.quantity_after AS last_movement
                 FROM inventory v JOIN LATERAL (SELECT quantity_after FROM inventory_movements m
                    WHERE m.product_id = v.product_id AND m.branch_id = v.branch_id ORDER BY m.id DESC LIMIT 1) l ON true
                 WHERE l.quantity_after <> v.quantity', ],

            'stock_differs_from_sum' => ['Stock that is different from the sum of all its movements',
                'SELECT v.business_id, v.branch_id, v.product_id, v.quantity AS stock, COALESCE(SUM(m.quantity), 0) AS sum_of_movements
                 FROM inventory v LEFT JOIN inventory_movements m ON m.product_id = v.product_id AND m.branch_id = v.branch_id
                 GROUP BY v.id HAVING v.quantity <> COALESCE(SUM(m.quantity), 0)', ],

            'negative_stock' => ['Stock below zero (saved before the database refused it)',
                'SELECT business_id, branch_id, product_id, quantity FROM inventory WHERE quantity < 0'],

            'cancelled_without_refund' => ['Paid orders that were cancelled without a refund record (the sale is missing in old reports)',
                "SELECT s.business_id, s.id, s.number, s.total, s.paid_at, s.cancelled_at FROM sales s
                 WHERE s.status = 'cancelled' AND s.payment_status = 'refunded'
                   AND NOT EXISTS (SELECT 1 FROM refunds r WHERE r.sale_id = s.id)", ],

            'unknown_event_time' => ['Completed orders without a known payment day',
                "SELECT business_id, id, number, total, created_at FROM sales WHERE status = 'completed' AND (paid_at IS NULL OR recognized_at IS NULL)"],

            'missing_customer_name' => ['Orders of a deleted customer (the name is not known any more)',
                'SELECT business_id, id, number, customer_id, created_at FROM sales WHERE customer_id IS NOT NULL AND customer_name IS NULL'],

            'duplicate_barcodes' => ['Products with the same barcode (the POS finds only the first one)',
                "SELECT p.business_id, UPPER(REGEXP_REPLACE(p.barcode, '\s', '', 'g')) AS barcode, p.id, p.name, p.sku, p.status
                 FROM products p JOIN (SELECT business_id, UPPER(REGEXP_REPLACE(barcode, '\s', '', 'g')) AS code FROM products
                    WHERE BTRIM(COALESCE(barcode, '')) <> '' GROUP BY 1, 2 HAVING COUNT(*) > 1) d
                   ON d.business_id = p.business_id AND d.code = UPPER(REGEXP_REPLACE(p.barcode, '\s', '', 'g'))", ],

            'cost_differs_from_purchases' => ['Products whose average cost cannot be calculated from the history (received at another cost before this version)',
                "SELECT p.business_id, p.id, p.name, p.cost_price, MIN(i.unit_cost) AS lowest_purchase, MAX(i.unit_cost) AS highest_purchase
                 FROM products p JOIN purchase_items i ON i.product_id = p.id JOIN purchases c ON c.id = i.purchase_id AND c.status = 'received'
                 WHERE NOT EXISTS (SELECT 1 FROM product_cost_changes h WHERE h.product_id = p.id)
                 GROUP BY p.business_id, p.id HAVING MIN(i.unit_cost) <> p.cost_price OR MAX(i.unit_cost) <> p.cost_price", ],

            'users_without_branch' => ['Active users without a branch, who can sell in none of several branches',
                "SELECT u.business_id, u.id, u.name FROM users u WHERE u.status = 'active' AND u.branch_id IS NULL
                   AND (SELECT COUNT(*) FROM branches b WHERE b.business_id = u.business_id AND b.status = 'active') > 1
                   AND NOT EXISTS (SELECT 1 FROM permission_role pr JOIN permissions p ON p.id = pr.permission_id WHERE pr.role_id = u.role_id AND p.name = 'branches.all')
                   AND NOT EXISTS (SELECT 1 FROM roles r WHERE r.id = u.role_id AND r.slug IN ('super_admin', 'super-admin'))", ],

            'unclear_emails' => ['Emails with an unknown result (php artisan emails:resolve)',
                "SELECT business_id, id, kind, attempts, started_at FROM email_deliveries WHERE status = 'uncertain'"],

            'large_khr_expenses' => ['KHR expenses that were probably saved in riel instead of USD',
                "SELECT business_id, id, reference, category, amount, status, date FROM expenses
                 WHERE currency = 'KHR' AND amount_in_currency IS NULL AND amount >= 10000", ],

            'received_cancelled_purchases' => ['Cancelled purchases that were added to the stock',
                "SELECT c.business_id, c.id, c.number, c.status, c.received_at FROM purchases c
                 WHERE c.status = 'cancelled' AND EXISTS (SELECT 1 FROM inventory_movements m
                    WHERE m.source_type = 'App\\Models\\Purchase' AND m.source_id = c.id AND m.type = 'in')", ],

            'partial_purchases' => ['Purchases marked "partial" without a known paid amount',
                "SELECT business_id, id, number, total, created_at FROM purchases WHERE payment_status = 'partial' AND amount_paid = 0"],

            'waiting_qr_payments' => ['Old QR payments that need a decision (php artisan payments:unresolved)',
                "SELECT business_id, id, payable_id, amount, currency, status, created_at FROM payments
                 WHERE method = 'qr' AND status IN ('pending', 'needs_review')", ],

            'database_images' => ['Images still saved as text in the database (php artisan images:migrate)',
                "SELECT business_id, 'product' AS type, id FROM products WHERE image LIKE 'data:%'
                 UNION ALL SELECT business_id, 'brand', id FROM brands WHERE logo LIKE 'data:%'
                 UNION ALL SELECT business_id, 'user', id FROM users WHERE avatar LIKE 'data:%'
                 UNION ALL SELECT id, 'business', id FROM businesses WHERE logo LIKE 'data:%'", ],

            'users_without_role' => ['Users without a role',
                'SELECT business_id, id, name, status FROM users WHERE role_id IS NULL'],

            'duplicate_emails' => ['Accounts with the same email in different upper and lower case',
                'SELECT MIN(business_id) AS business_id, LOWER(BTRIM(email)) AS email, COUNT(*) AS accounts
                 FROM users GROUP BY LOWER(BTRIM(email)) HAVING COUNT(*) > 1', ],
        ];
    }
}
