<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('status', 20)->nullable()->default(null);
            $table->text('qr_data')->nullable();
            $table->string('qr_reference', 100)->nullable();
            $table->string('receipt_image', 500)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('reviewed_by')->nullable();
            $table->text('review_notes')->nullable();

            $table->index(
                ['business_id', 'status'],
                'payments_business_id_status_index'
            );

            $table->index(
                ['business_id', 'qr_reference'],
                'payments_business_id_qr_reference_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_business_id_qr_reference_index');
            $table->dropIndex('payments_business_id_status_index');

            $table->dropColumn([
                'status',
                'qr_data',
                'qr_reference',
                'receipt_image',
                'paid_at',
                'expired_at',
                'reviewed_at',
                'reviewed_by',
                'review_notes',
            ]);
        });
    }
};
