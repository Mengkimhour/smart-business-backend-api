<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const OLD = "'pending', 'paid', 'expired', 'refunded', 'cancelled'";

    public function up(): void
    {
        Schema::table('payments', function (Blueprint $t) {
            $t->timestamp('last_checked_at')->nullable();
            // Set after the last bank check of a closed (expired or cancelled) QR payment.
            $t->timestamp('final_checked_at')->nullable();
        });

        $this->statusCheck(self::OLD.", 'needs_review'");
    }

    public function down(): void
    {
        if (DB::table('payments')->where('status', 'needs_review')->exists()) {
            throw new RuntimeException('Rollback stopped: some payments still need a review. Approve or reject them first.');
        }

        $this->statusCheck(self::OLD);
        Schema::table('payments', fn (Blueprint $t) => $t->dropColumn(['last_checked_at', 'final_checked_at']));
    }

    private function statusCheck(string $values): void
    {
        DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_status_check');
        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_status_check
            CHECK (status IS NULL OR status IN ({$values})) NOT VALID");
        DB::statement('ALTER TABLE payments VALIDATE CONSTRAINT payments_status_check');
    }
};
