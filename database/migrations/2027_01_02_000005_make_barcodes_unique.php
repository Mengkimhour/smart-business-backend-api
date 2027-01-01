<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One barcode belongs to one product of a business. "barcode_key" is the barcode without spaces
 * and in capital letters. When old products share a barcode, nothing is deleted or merged: the
 * oldest product gets the key and the others stay without one until a person gives them another
 * barcode. "php artisan data:reconcile" lists them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->string('barcode_key', 60)->nullable());

        DB::statement(<<<'SQL'
            UPDATE products p SET barcode_key = k.key
            FROM (SELECT id, key, ROW_NUMBER() OVER (PARTITION BY business_id, key ORDER BY id) AS n
                  FROM (SELECT id, business_id, UPPER(REGEXP_REPLACE(barcode, '[[:space:][:cntrl:]]', '', 'g')) AS key
                        FROM products WHERE barcode IS NOT NULL) raw WHERE key <> '') k
            WHERE k.id = p.id AND k.n = 1
        SQL);

        Schema::table('products', fn (Blueprint $t) => $t->unique(['business_id', 'barcode_key']));
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->dropUnique(['business_id', 'barcode_key']);
            $t->dropColumn('barcode_key');
        });
    }
};
