<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // No address, subject or link: only what is needed to send an email one time.
        Schema::create('email_deliveries', function (Blueprint $t) {
            $t->id();
            $t->string('operation', 120)->unique();
            $t->string('kind', 30);
            $t->foreignId('business_id')->nullable()->index()->constrained();
            $t->string('status', 20)->default('queued');
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->string('error', 20)->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });
        DB::statement("ALTER TABLE email_deliveries ADD CONSTRAINT email_deliveries_status_check CHECK (status IN ('queued', 'sending', 'sent', 'failed', 'uncertain'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('email_deliveries');
    }
};
