<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * products.cost_price becomes the weighted average cost, with 4 decimals. The costs that are
 * already saved on old sales keep their value: only the number of decimals changes.
 */
return new class extends Migration
{
    private const COLUMNS = [['products', 'cost_price'], ['sale_items', 'unit_cost'], ['refund_items', 'unit_cost']];

    public function up(): void
    {
        foreach (self::COLUMNS as [$table, $column]) {
            DB::statement("ALTER TABLE {$table} ALTER COLUMN {$column} TYPE numeric(17,4)");
        }

        // What one unit of this movement was worth.
        Schema::table('inventory_movements', fn (Blueprint $t) => $t->decimal('unit_cost', 17, 4)->nullable());

        Schema::create('product_cost_changes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained('businesses')->noActionOnDelete();
            $t->foreignId('product_id')->constrained('products')->noActionOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->decimal('cost_before', 17, 4);
            $t->decimal('cost_after', 17, 4);
            $t->decimal('stock_before', 15, 3);
            $t->decimal('quantity', 15, 3)->default(0);
            $t->decimal('unit_cost', 17, 4)->nullable();
            $t->string('reason', 60);
            $t->string('reference', 60)->nullable();
            $t->timestamps();
            $t->index(['product_id', 'id']);
            $t->index('business_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_cost_changes');
        Schema::table('inventory_movements', fn (Blueprint $t) => $t->dropColumn('unit_cost'));
        // The 4-decimal columns stay: making them smaller again would round saved costs.
    }
};
