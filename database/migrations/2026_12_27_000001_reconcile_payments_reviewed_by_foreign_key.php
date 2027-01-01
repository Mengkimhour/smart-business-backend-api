<?php

require_once __DIR__.'/Support/ReviewedByMigrationSupport.php';

use Database\Migrations\Support\ReviewedByMigrationSupport;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        ReviewedByMigrationSupport::up();
    }

    public function down(): void
    {
        // Without reviewer data there is nothing to lose. The column itself is
        // restored by the earlier migration 2026_12_23_070820.
        if (ReviewedByMigrationSupport::canRollBackSafely()) {
            return;
        }

        throw new RuntimeException(
            'This migration is forward-only. Use a separately reviewed corrective migration to reverse its schema changes.'
        );
    }
};
