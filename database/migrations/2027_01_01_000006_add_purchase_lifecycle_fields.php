<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $t) {
            $t->decimal('amount_paid', 15, 2)->default(0);
            $t->timestamp('cancelled_at')->nullable();
        });

        // The new column gets its start value. Existing columns are not changed.
        // "partial" purchases start at 0, because the paid amount was never saved.
        DB::table('purchases')->where('payment_status', 'paid')->update(['amount_paid' => DB::raw('total')]);

        // 4 decimals for the unit cost, so 1,000 x 0.335 is 335.00.
        Schema::table('purchase_items', fn (Blueprint $t) => $t->decimal('unit_cost', 15, 4)->change());
    }

    public function down(): void
    {
        Schema::table('purchase_items', fn (Blueprint $t) => $t->decimal('unit_cost', 15, 2)->change());
        Schema::table('purchases', fn (Blueprint $t) => $t->dropColumn(['amount_paid', 'cancelled_at']));
    }
};
