<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Rows are created on first use by DocumentNumberService.
        Schema::create('document_counters', function (Blueprint $t) {
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('type', 20);
            $t->unsignedBigInteger('last_value');
            $t->timestamps();
            $t->primary(['business_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_counters');
    }
};
