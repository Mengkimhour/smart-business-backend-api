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
        // This restores numeric IDs as strings; it cannot recover prior formatting,
        // empty strings normalized to NULL, or reviewer IDs nulled on user deletion.
        ReviewedByMigrationSupport::down();
    }
};
