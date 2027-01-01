<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Foreign keys without an index make joins and checks on the other table slow. Columns that are often
 * empty get a smaller index without the empty rows.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'activity_logs' => ['user_id'],
        'exchange_rates' => ['created_by'],
        'expenses' => ['branch_id'],
        'google_oauth_codes' => ['user_id'],
        'inventory' => ['product_id'],
        'inventory_movements' => ['user_id'],
        'inventory_transfers' => ['created_by'],
        'notifications' => ['user_id'],
        'order_cancellations' => ['branch_id', 'decided_by', 'refund_id', 'requested_by'],
        'payments' => ['reviewed_by', 'user_id'],
        'permission_role' => ['role_id'],
        'product_cost_changes' => ['user_id'],
        'products' => ['brand_id', 'category_id', 'supplier_id'],
        'purchases' => ['archived_by', 'branch_id', 'supplier_id', 'user_id'],
        'refund_items' => ['refund_id'],
        'refunds' => ['branch_id', 'confirmed_by', 'payment_id', 'user_id'],
        'sale_approvals' => ['approved_by', 'branch_id', 'requested_by'],
        'sales' => ['archived_by', 'cancelled_by'],
        'user_invitations' => ['branch_id', 'invited_by', 'role_id'],
        'users' => ['branch_id', 'role_id'],
    ];

    public function up(): void
    {
        $nullable = collect(DB::select("SELECT table_name || '.' || column_name AS name FROM information_schema.columns WHERE table_schema = current_schema() AND is_nullable = 'YES'"))->pluck('name')->flip();

        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $where = $nullable->has("{$table}.{$column}") ? "WHERE {$column} IS NOT NULL" : '';
                DB::statement("CREATE INDEX IF NOT EXISTS {$table}_{$column}_fk ON {$table} ({$column}) {$where}");
            }
        }

        // "The newest movement of a product in a branch" and the movement list of one branch
        DB::statement('CREATE INDEX IF NOT EXISTS inventory_movements_branch_product_newest ON inventory_movements (branch_id, product_id, id DESC)');

        // The unique index on the same column already does this work
        DB::statement('DROP INDEX IF EXISTS user_invitations_token_hash_index');

        // The order list counts and sorts the orders that are not archived
        DB::statement('CREATE INDEX IF NOT EXISTS sales_active_newest ON sales (business_id, created_at DESC, id DESC) WHERE archived_at IS NULL');

        // Old rows were never checked. Negative old stock stays as it is, and "php artisan data:reconcile" lists it.
        foreach (DB::select("SELECT c.conname AS name, t.relname AS table, pg_get_constraintdef(c.oid) AS rule FROM pg_constraint c JOIN pg_class t ON t.oid = c.conrelid
            WHERE c.contype = 'c' AND NOT c.convalidated AND c.connamespace = current_schema()::regnamespace") as $check) {
            $rule = preg_replace('/^CHECK\s*|\s*NOT VALID$/', '', $check->rule);
            if (! DB::table($check->table)->whereRaw("NOT {$rule}")->exists()) {
                DB::statement("ALTER TABLE {$check->table} VALIDATE CONSTRAINT {$check->name}");
            }
        }
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS inventory_movements_branch_product_newest');
        DB::statement('DROP INDEX IF EXISTS sales_active_newest');
        DB::statement('CREATE INDEX IF NOT EXISTS user_invitations_token_hash_index ON user_invitations (token_hash)');
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                DB::statement("DROP INDEX IF EXISTS {$table}_{$column}_fk");
            }
        }
    }
};
