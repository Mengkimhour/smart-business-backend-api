<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Riel notes start at 100. A shop can round cash payments in riel. It is off until the shop sets it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $t) {
            $t->unsignedInteger('cash_rounding_increment')->default(0); // in riel, 0 = off
            $t->string('cash_rounding_method', 10)->default('nearest');
        });
        DB::statement("ALTER TABLE businesses ADD CONSTRAINT businesses_cash_rounding_check
            CHECK (cash_rounding_method IN ('nearest', 'down', 'up') AND cash_rounding_increment IN (0, 50, 100, 500, 1000))");

        // The rule of that day, and the difference in the payment currency. The total never changes.
        Schema::table('sales', function (Blueprint $t) {
            $t->decimal('cash_rounding', 15, 2)->default(0);
            $t->unsignedInteger('rounding_increment')->default(0);
            $t->string('rounding_method', 10)->nullable();
        });
        Schema::table('refunds', fn (Blueprint $t) => $t->decimal('cash_rounding', 15, 2)->default(0));
    }

    public function down(): void
    {
        Schema::table('refunds', fn (Blueprint $t) => $t->dropColumn('cash_rounding'));
        Schema::table('sales', fn (Blueprint $t) => $t->dropColumn(['cash_rounding', 'rounding_increment', 'rounding_method']));
        DB::statement('ALTER TABLE businesses DROP CONSTRAINT IF EXISTS businesses_cash_rounding_check');
        Schema::table('businesses', fn (Blueprint $t) => $t->dropColumn(['cash_rounding_increment', 'cash_rounding_method']));
    }
};
