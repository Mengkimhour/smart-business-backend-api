<?php

use App\Models\Business;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Bakong KHQR is not part of the application any more.
 *
 * Removed: the merchant settings of each business, their trigger and the
 * permission "bakong.update". The old settings are first copied to the
 * activity log, so an accountant can still see which account received money.
 *
 * Not touched: sales, payments (also method "qr" and all qr_* columns),
 * stock and every payment status.
 */
return new class extends Migration
{
    private const ARCHIVE = 'bakong.settings_archived';

    private const COLUMNS = [
        'bakong_account_id', 'bakong_merchant_name', 'bakong_merchant_city',
        'bakong_verification_status', 'bakong_verified_at', 'bakong_account_revision',
    ];

    public function up(): void
    {
        $this->warnAboutUnresolvedPayments();

        $businesses = DB::table('businesses')->whereNotNull('bakong_account_id')->orderBy('id')->get(['id', ...self::COLUMNS]);

        foreach ($businesses as $business) {
            DB::table('activity_logs')->insert([
                'business_id' => $business->id,
                'action' => self::ARCHIVE,
                'subject_type' => Business::class,
                'subject_id' => $business->id,
                'properties' => json_encode(collect($business)->except('id')),
                'created_at' => now(),
            ]);
        }

        $permission = DB::table('permissions')->where('name', 'bakong.update')->value('id');
        DB::table('permission_role')->where('permission_id', $permission)->delete();
        DB::table('permissions')->where('id', $permission)->delete();

        DB::unprepared('
            DROP TRIGGER IF EXISTS businesses_bakong_account_revision_trigger ON businesses;
            DROP FUNCTION IF EXISTS increment_bakong_account_revision();
        ');
        Schema::table('businesses', fn (Blueprint $t) => $t->dropColumn(self::COLUMNS));
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $t) {
            $t->string('bakong_account_id')->nullable();
            $t->string('bakong_merchant_name', 25)->nullable();
            $t->string('bakong_merchant_city', 25)->nullable()->default('Phnom Penh');
            $t->string('bakong_verification_status')->default('unverified');
            $t->timestamp('bakong_verified_at')->nullable();
            $t->unsignedBigInteger('bakong_account_revision')->default(0);
        });

        foreach (DB::table('activity_logs')->where('action', self::ARCHIVE)->orderBy('id')->get() as $log) {
            DB::table('businesses')->where('id', $log->subject_id)->update(json_decode($log->properties, true));
        }
        DB::table('activity_logs')->where('action', self::ARCHIVE)->delete();

        (require __DIR__.'/2026_12_29_193000_add_bakong_account_revision_trigger_to_businesses_table.php')->up();
        (require __DIR__.'/2026_12_27_112420_grant_bakong_update_permission_to_admin_roles.php')->up();
    }

    /** The payments stay as they are. A person must decide about them. */
    private function warnAboutUnresolvedPayments(): void
    {
        $open = DB::table('payments')->where('method', 'qr')->whereIn('status', ['pending', 'needs_review'])->count();

        if ($open > 0) {
            Log::warning("{$open} old QR payment(s) have no final result. Run: php artisan payments:unresolved");
        }
    }
};
