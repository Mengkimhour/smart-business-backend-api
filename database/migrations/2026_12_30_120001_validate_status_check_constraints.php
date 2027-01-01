<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('
            ALTER TABLE public.sales
            VALIDATE CONSTRAINT sales_status_check
        ');

        DB::statement('
            ALTER TABLE public.sales
            VALIDATE CONSTRAINT sales_payment_status_check
        ');

        DB::statement('
            ALTER TABLE public.payments
            VALIDATE CONSTRAINT payments_status_check
        ');
    }

    public function down(): void
    {
        // Validation migration is forward-only.
        // Migration A rollback drops the constraints.
    }
};
