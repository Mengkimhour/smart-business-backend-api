<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const OLD = "'paid', 'unpaid', 'partial', 'refunded'";

    public function up(): void
    {
        // Amounts are in USD, like in the sales table. The rate is the rate of the original sale.
        Schema::create('refunds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained()->noActionOnDelete();
            $t->foreignId('sale_id')->constrained()->noActionOnDelete();
            $t->foreignId('payment_id')->nullable()->constrained()->noActionOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('number', 30);
            $t->string('method', 20);               // cash | card | qr | bank_transfer
            $t->string('status', 20);               // recorded | confirmed
            $t->decimal('net', 15, 2);              // without tax, after discount
            $t->decimal('tax', 15, 2)->default(0);
            $t->decimal('total', 15, 2);            // net + tax
            $t->string('currency', 3);
            $t->decimal('exchange_rate', 15, 6);
            $t->decimal('total_in_currency', 15, 2);
            $t->string('reason', 255);
            $t->string('external_reference', 100)->nullable();
            $t->timestamp('confirmed_at')->nullable();
            $t->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('idempotency_key', 80)->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
            $t->unique(['business_id', 'idempotency_key']);
            $t->index(['business_id', 'created_at']);
            $t->index('sale_id');
        });

        Schema::create('refund_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('refund_id')->constrained()->cascadeOnDelete();
            $t->foreignId('sale_item_id')->constrained()->noActionOnDelete();
            $t->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $t->decimal('quantity', 15, 3);
            $t->decimal('net', 15, 2);              // this line's share of refunds.net
            $t->decimal('unit_cost', 15, 2)->default(0);
            $t->boolean('restocked')->default(true);
            $t->timestamps();
            $t->index('sale_item_id');
            $t->index('product_id');
        });

        DB::statement('ALTER TABLE refunds ADD CONSTRAINT refunds_status_check CHECK (status IN (\'recorded\', \'confirmed\'))');
        DB::statement('ALTER TABLE refunds ADD CONSTRAINT refunds_total_check CHECK (total >= 0 AND net >= 0 AND tax >= 0)');
        DB::statement('ALTER TABLE refund_items ADD CONSTRAINT refund_items_quantity_check CHECK (quantity > 0)');

        $this->paymentStatusCheck(self::OLD.", 'partially_refunded'");

        Schema::table('sales', function (Blueprint $t) {
            // Hash of the cart that belongs to the idempotency key.
            $t->string('idempotency_fingerprint', 64)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('refunds')->exists()) {
            throw new RuntimeException('Rollback stopped: the refunds table contains refund history. Export it first.');
        }

        Schema::table('sales', fn (Blueprint $t) => $t->dropColumn('idempotency_fingerprint'));
        $this->paymentStatusCheck(self::OLD);
        Schema::dropIfExists('refund_items');
        Schema::dropIfExists('refunds');
    }

    private function paymentStatusCheck(string $values): void
    {
        DB::statement('ALTER TABLE sales DROP CONSTRAINT IF EXISTS sales_payment_status_check');
        DB::statement("ALTER TABLE sales ADD CONSTRAINT sales_payment_status_check
            CHECK (payment_status IS NOT NULL AND payment_status IN ({$values})) NOT VALID");
        DB::statement('ALTER TABLE sales VALIDATE CONSTRAINT sales_payment_status_check');
    }
};
