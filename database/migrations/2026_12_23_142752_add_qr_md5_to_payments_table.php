<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('qr_md5', 32)
                ->nullable()
                ->after('qr_reference');

            $table->index(
                ['business_id', 'qr_md5'],
                'payments_business_id_qr_md5_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(
                'payments_business_id_qr_md5_index'
            );

            $table->dropColumn('qr_md5');
        });
    }
};
