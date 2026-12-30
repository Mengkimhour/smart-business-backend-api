<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Sale;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DatabaseStatusConstraintsTest extends TestCase
{
    public function test_allowed_sales_statuses_succeed(): void
    {
        $sale = Sale::withoutGlobalScopes()->firstOrFail();

        foreach (['pending', 'completed', 'cancelled'] as $status) {
            Sale::withoutGlobalScopes()
                ->whereKey($sale->id)
                ->update(['status' => $status]);

            $this->assertSame(
                $status,
                $sale->fresh()->status
            );
        }
    }

    public function test_allowed_sales_payment_statuses_succeed(): void
    {
        $sale = Sale::withoutGlobalScopes()->firstOrFail();

        foreach (['paid', 'unpaid', 'partial', 'refunded'] as $status) {
            Sale::withoutGlobalScopes()
                ->whereKey($sale->id)
                ->update(['payment_status' => $status]);

            $this->assertSame(
                $status,
                $sale->fresh()->payment_status
            );
        }
    }

    public function test_allowed_payment_statuses_and_null_succeed(): void
    {
        $payment = Payment::withoutGlobalScopes()->firstOrFail();

        foreach (
            ['pending', 'paid', 'expired', 'refunded', 'cancelled', null]
            as $status
        ) {
            Payment::withoutGlobalScopes()
                ->whereKey($payment->id)
                ->update(['status' => $status]);

            $this->assertSame(
                $status,
                $payment->fresh()->status
            );
        }
    }

    public function test_invalid_sales_status_labels_fail(): void
    {
        $sale = Sale::withoutGlobalScopes()->firstOrFail();

        foreach (
            ['unknown', 'PENDING', ' pending', 'pending ', '']
            as $status
        ) {
            $this->assertCheckRejected(
                fn () => Sale::withoutGlobalScopes()
                    ->whereKey($sale->id)
                    ->update(['status' => $status])
            );
        }
    }

    public function test_invalid_sales_payment_status_labels_fail(): void
    {
        $sale = Sale::withoutGlobalScopes()->firstOrFail();

        foreach (
            ['unknown', 'PAID', ' paid', 'paid ', '']
            as $status
        ) {
            $this->assertCheckRejected(
                fn () => Sale::withoutGlobalScopes()
                    ->whereKey($sale->id)
                    ->update(['payment_status' => $status])
            );
        }
    }

    public function test_invalid_payment_status_labels_fail(): void
    {
        $payment = Payment::withoutGlobalScopes()->firstOrFail();

        foreach (
            ['unknown', 'PAID', ' paid', 'paid ', '']
            as $status
        ) {
            $this->assertCheckRejected(
                fn () => Payment::withoutGlobalScopes()
                    ->whereKey($payment->id)
                    ->update(['status' => $status])
            );
        }
    }

    public function test_constraint_names_exist(): void
    {
        $constraints = DB::select("
            SELECT conname
            FROM pg_catalog.pg_constraint
            WHERE conrelid IN (
                to_regclass('public.sales'),
                to_regclass('public.payments')
            )
              AND contype = 'c'
        ");

        $names = array_column($constraints, 'conname');

        $this->assertContains('sales_status_check', $names);
        $this->assertContains('sales_payment_status_check', $names);
        $this->assertContains('payments_status_check', $names);
    }

    public function test_existing_indexes_and_foreign_keys_remain_intact(): void
    {
        $salesIndexes = array_column(
            Schema::getIndexes('sales'),
            'name'
        );
        $paymentsIndexes = array_column(
            Schema::getIndexes('payments'),
            'name'
        );
        $salesForeignKeys = array_column(
            Schema::getForeignKeys('sales'),
            'name'
        );
        $paymentsForeignKeys = array_column(
            Schema::getForeignKeys('payments'),
            'name'
        );

        $this->assertContains(
            'sales_business_id_status_index',
            $salesIndexes
        );
        $this->assertContains(
            'sales_business_id_status_created_at_index',
            $salesIndexes
        );
        $this->assertContains(
            'payments_payable_type_payable_id_index',
            $paymentsIndexes
        );
        $this->assertContains(
            'payments_business_id_status_index',
            $paymentsIndexes
        );
        $this->assertContains(
            'payments_transaction_hash_unique',
            $paymentsIndexes
        );

        $this->assertContains(
            'sales_business_id_foreign',
            $salesForeignKeys
        );
        $this->assertContains(
            'sales_branch_id_foreign',
            $salesForeignKeys
        );
        $this->assertContains(
            'payments_business_id_foreign',
            $paymentsForeignKeys
        );
        $this->assertContains(
            'payments_user_id_foreign',
            $paymentsForeignKeys
        );
        $this->assertContains(
            'payments_reviewed_by_foreign',
            $paymentsForeignKeys
        );
    }

    private function assertCheckRejected(callable $operation): void
    {
        try {
            DB::transaction(function () use ($operation): void {
                $operation();
            });
        } catch (QueryException $exception) {
            $this->assertSame(
                '23514',
                $exception->errorInfo[0] ?? null
            );

            return;
        }

        $this->fail('Expected PostgreSQL CHECK constraint violation.');
    }
}
