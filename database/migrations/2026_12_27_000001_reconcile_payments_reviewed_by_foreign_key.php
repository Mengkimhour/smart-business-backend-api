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
        throw new RuntimeException(
            'This migration is forward-only. Use a separately reviewed corrective migration to reverse its schema changes.'
        );
    }
};
