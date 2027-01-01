<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deleting a branch or product used to delete its sales, purchases and stock
 * history. These keys now block the delete. NO ACTION is used (not RESTRICT),
 * so removing a whole business still works: PostgreSQL checks it at the end
 * of the statement, when the related rows are already gone.
 */
return new class extends Migration
{
    private const KEYS = [
        ['sales', 'branch_id', 'branches'],
        ['purchases', 'branch_id', 'branches'],
        ['inventory', 'branch_id', 'branches'],
        ['inventory_movements', 'branch_id', 'branches'],
        ['inventory', 'product_id', 'products'],
        ['inventory_movements', 'product_id', 'products'],
    ];

    public function up(): void
    {
        $this->rebuild('no action');

        // NOT VALID: old rows are not checked, new writes are.
        DB::statement('ALTER TABLE inventory ADD CONSTRAINT inventory_quantity_check CHECK (quantity >= 0) NOT VALID');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE inventory DROP CONSTRAINT IF EXISTS inventory_quantity_check');
        $this->rebuild('cascade');
    }

    private function rebuild(string $onDelete): void
    {
        foreach (self::KEYS as [$table, $column, $references]) {
            Schema::table($table, function (Blueprint $t) use ($column, $references, $onDelete) {
                $t->dropForeign([$column]);
                $t->foreign($column)->references('id')->on($references)->onDelete($onDelete);
            });
        }
    }
};
