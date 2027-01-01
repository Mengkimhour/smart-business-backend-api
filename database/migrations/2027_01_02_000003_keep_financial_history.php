<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Orders, purchases, payments, refunds and stock movements cannot be deleted any more, not
 * even with a direct SQL statement. Orders and purchases are archived: they leave the lists,
 * but every report still counts them.
 */
return new class extends Migration
{
    /** [table, column, parent, old rule] */
    private const KEYS = [
        ['sales', 'business_id', 'businesses', 'cascade'],
        ['sales', 'customer_id', 'customers', 'set null'],
        ['sale_items', 'sale_id', 'sales', 'cascade'],
        ['sale_items', 'product_id', 'products', 'set null'],
        ['purchases', 'business_id', 'businesses', 'cascade'],
        ['purchases', 'supplier_id', 'suppliers', 'set null'],
        ['purchase_items', 'purchase_id', 'purchases', 'cascade'],
        ['purchase_items', 'product_id', 'products', 'set null'],
        ['payments', 'business_id', 'businesses', 'cascade'],
        ['refunds', 'business_id', 'businesses', 'cascade'],
        ['refund_items', 'refund_id', 'refunds', 'cascade'],
        ['refund_items', 'product_id', 'products', 'set null'],
        ['inventory_movements', 'business_id', 'businesses', 'cascade'],
        ['inventory_transfers', 'business_id', 'businesses', 'cascade'],
        ['expenses', 'business_id', 'businesses', 'cascade'],
    ];

    private const PROTECTED = [
        'sales', 'sale_items', 'purchases', 'purchase_items', 'payments', 'refunds', 'refund_items',
        'inventory_movements', 'inventory_transfers', 'inventory_transfer_items', 'order_cancellations',
    ];

    public function up(): void
    {
        foreach (['sales', 'purchases'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->timestamp('archived_at')->nullable();
                $t->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
            });
        }

        // Lines that were removed while the purchase was still open.
        Schema::table('purchase_items', fn (Blueprint $t) => $t->softDeletes());

        foreach (self::KEYS as [$table, $column, $parent]) {
            $this->rebuild($table, $column, $parent, 'no action');
        }

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION sbs_keep_history() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Rows of % are financial history and cannot be deleted. Archive or cancel the record instead.', TG_TABLE_NAME
                    USING ERRCODE = 'restrict_violation';
            END $$
        SQL);

        foreach (self::PROTECTED as $table) {
            DB::statement("CREATE TRIGGER {$table}_keep_history BEFORE DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION sbs_keep_history()");
        }
    }

    public function down(): void
    {
        foreach (self::PROTECTED as $table) {
            DB::statement("DROP TRIGGER IF EXISTS {$table}_keep_history ON {$table}");
        }
        DB::statement('DROP FUNCTION IF EXISTS sbs_keep_history()');

        foreach (self::KEYS as [$table, $column, $parent, $old]) {
            $this->rebuild($table, $column, $parent, $old);
        }

        Schema::table('purchase_items', fn (Blueprint $t) => $t->dropSoftDeletes());

        foreach (['sales', 'purchases'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropConstrainedForeignId('archived_by');
                $t->dropColumn('archived_at');
            });
        }
    }

    private function rebuild(string $table, string $column, string $parent, string $onDelete): void
    {
        Schema::table($table, function (Blueprint $t) use ($column, $parent, $onDelete) {
            $t->dropForeign([$column]);
            $t->foreign($column)->references('id')->on($parent)->onDelete($onDelete);
        });
    }
};
