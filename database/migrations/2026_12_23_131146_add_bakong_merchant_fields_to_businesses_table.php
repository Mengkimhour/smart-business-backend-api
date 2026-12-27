<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('bakong_account_id')
                ->nullable()
                ->after('phone');

            $table->string('bakong_merchant_name', 25)
                ->nullable()
                ->after('bakong_account_id');

            $table->string('bakong_merchant_city', 25)
                ->nullable()
                ->default('Phnom Penh')
                ->after('bakong_merchant_name');
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn([
                'bakong_account_id',
                'bakong_merchant_name',
                'bakong_merchant_city',
            ]);
        });
    }
};
