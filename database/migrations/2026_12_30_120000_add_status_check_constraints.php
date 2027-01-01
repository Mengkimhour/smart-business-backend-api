<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            ALTER TABLE public.sales
            ADD CONSTRAINT sales_status_check
            CHECK (
                status IS NOT NULL
                AND status IN (
                    'pending',
                    'completed',
                    'cancelled'
                )
            )
            NOT VALID
        ");

        DB::statement("
            ALTER TABLE public.sales
            ADD CONSTRAINT sales_payment_status_check
            CHECK (
                payment_status IS NOT NULL
                AND payment_status IN (
                    'paid',
                    'unpaid',
                    'partial',
                    'refunded'
                )
            )
            NOT VALID
        ");

        DB::statement("
            ALTER TABLE public.payments
            ADD CONSTRAINT payments_status_check
            CHECK (
                status IS NULL
                OR status IN (
                    'pending',
                    'paid',
                    'expired',
                    'refunded',
                    'cancelled'
                )
            )
            NOT VALID
        ");
    }

    public function down(): void
    {
        DB::statement('
            ALTER TABLE public.payments
            DROP CONSTRAINT IF EXISTS payments_status_check
        ');

        DB::statement('
            ALTER TABLE public.sales
            DROP CONSTRAINT IF EXISTS sales_payment_status_check
        ');

        DB::statement('
            ALTER TABLE public.sales
            DROP CONSTRAINT IF EXISTS sales_status_check
        ');
    }
};
