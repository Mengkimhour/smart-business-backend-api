<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // expenses.amount is always USD. This column keeps the amount exactly as
        // the user typed it. It is empty for expenses saved before this change.
        Schema::table('expenses', fn (Blueprint $t) => $t->decimal('amount_in_currency', 15, 2)->nullable());
    }

    public function down(): void
    {
        Schema::table('expenses', fn (Blueprint $t) => $t->dropColumn('amount_in_currency'));
    }
};
