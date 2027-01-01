<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every event of an order gets its own time: saved (created_at), paid, completed, cancelled.
 * "recognized_at" is the day on which the order counts as revenue. It is set once and never
 * changes: a later refund or cancellation is a separate record on its own day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $t) {
            $t->timestamp('paid_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamp('recognized_at')->nullable();
            $t->timestamp('cancelled_at')->nullable();
            $t->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('cancel_reason', 255)->nullable();
            // The customer as they were on the day of the sale.
            $t->string('customer_name')->nullable();
            $t->string('customer_phone', 40)->nullable();
            $t->index(['business_id', 'recognized_at']);
            $t->index(['branch_id', 'recognized_at']);
        });

        Schema::table('refunds', function (Blueprint $t) {
            $t->string('kind', 20)->default('refund'); // refund, or cancellation of a paid order
        });
        DB::statement("ALTER TABLE refunds ADD CONSTRAINT refunds_kind_check CHECK (kind IN ('refund', 'cancellation'))");

        Schema::create('order_cancellations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained('businesses')->noActionOnDelete();
            $t->foreignId('branch_id')->constrained('branches')->noActionOnDelete();
            $t->foreignId('sale_id')->constrained('sales')->noActionOnDelete();
            $t->string('status', 20); // pending, approved, rejected
            $t->string('reason', 255);
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 255)->nullable();
            $t->string('status_before', 20);
            $t->string('payment_status_before', 20);
            $t->string('status_after', 20)->nullable();
            $t->string('payment_status_after', 20)->nullable();
            // The money that goes back to the customer. Empty for an unpaid order.
            $t->foreignId('refund_id')->nullable()->constrained('refunds')->noActionOnDelete();
            $t->jsonb('stock_returned')->nullable();
            $t->timestamps();
            $t->index(['business_id', 'status']);
            $t->index('sale_id');
        });
        DB::statement("ALTER TABLE order_cancellations ADD CONSTRAINT order_cancellations_status_check CHECK (status IN ('pending', 'approved', 'rejected'))");
        // One open request and one approved cancellation per order.
        DB::statement("CREATE UNIQUE INDEX order_cancellations_one_open ON order_cancellations (sale_id) WHERE status = 'pending'");
        DB::statement("CREATE UNIQUE INDEX order_cancellations_one_approved ON order_cancellations (sale_id) WHERE status = 'approved'");

        $this->fillFromHistory();
    }

    /** Only facts that the database already has. What is not known stays empty. */
    private function fillFromHistory(): void
    {
        DB::statement("
            UPDATE sales s SET paid_at = p.paid_at
            FROM (SELECT payable_id, MIN(COALESCE(paid_at, created_at)) AS paid_at FROM payments
                  WHERE payable_type = 'App\\Models\\Sale' AND (status IN ('paid', 'refunded') OR status IS NULL)
                  GROUP BY payable_id) p
            WHERE p.payable_id = s.id AND s.payment_status IN ('paid', 'partially_refunded', 'refunded')");

        // The same orders as before count as revenue, now on the day of the payment.
        DB::statement("
            UPDATE sales s SET recognized_at = COALESCE(s.paid_at, s.created_at)
            WHERE s.status = 'completed' AND (s.payment_status IN ('paid', 'partially_refunded')
                OR (s.payment_status = 'refunded' AND EXISTS (SELECT 1 FROM refunds r WHERE r.sale_id = s.id)))");

        DB::statement("UPDATE sales SET completed_at = COALESCE(paid_at, created_at) WHERE status = 'completed'");

        DB::statement("
            UPDATE sales s SET cancelled_at = m.at
            FROM (SELECT source_id, MIN(created_at) AS at FROM inventory_movements
                  WHERE source_type = 'App\\Models\\Sale' AND reason = 'Order cancelled' GROUP BY source_id) m
            WHERE m.source_id = s.id AND s.status = 'cancelled'");

        // The name of the linked customer today. Orders of a deleted customer have no name to restore.
        DB::statement('UPDATE sales s SET customer_name = c.name, customer_phone = c.phone FROM customers c WHERE c.id = s.customer_id');
    }

    public function down(): void
    {
        Schema::dropIfExists('order_cancellations');
        DB::statement('ALTER TABLE refunds DROP CONSTRAINT IF EXISTS refunds_kind_check');
        Schema::table('refunds', fn (Blueprint $t) => $t->dropColumn('kind'));
        Schema::table('sales', function (Blueprint $t) {
            $t->dropIndex(['business_id', 'recognized_at']);
            $t->dropIndex(['branch_id', 'recognized_at']);
            $t->dropConstrainedForeignId('cancelled_by');
            $t->dropColumn(['paid_at', 'completed_at', 'recognized_at', 'cancelled_at', 'cancel_reason', 'customer_name', 'customer_phone']);
        });
    }
};
