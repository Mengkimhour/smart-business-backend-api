<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('bakong_verification_status')
                ->default('unverified')
                ->after('bakong_merchant_city');

            $table->timestamp('bakong_verified_at')
                ->nullable()
                ->after('bakong_verification_status');
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn([
                'bakong_verification_status',
                'bakong_verified_at',
            ]);
        });
    }
};
