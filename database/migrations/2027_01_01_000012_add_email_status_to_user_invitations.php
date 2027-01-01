<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Shows what happened to the email of an invitation. Older invitations keep an empty status. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_invitations', function (Blueprint $t) {
            $t->string('email_status', 20)->nullable();
            // The newest request to send. Jobs of older requests do nothing.
            $t->uuid('email_request')->nullable();
            $t->unsignedSmallInteger('email_attempts')->default(0);
            $t->string('email_error', 20)->nullable();
            $t->timestamp('email_queued_at')->nullable();
            $t->timestamp('email_sent_at')->nullable();
            // Encrypted with APP_KEY and only kept while the invitation is open, so a retry sends the same link.
            $t->text('token_encrypted')->nullable();
        });

        DB::statement("ALTER TABLE user_invitations ADD CONSTRAINT user_invitations_email_status_check CHECK (email_status IN ('queued', 'sending', 'sent', 'failed'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE user_invitations DROP CONSTRAINT IF EXISTS user_invitations_email_status_check');
        Schema::table('user_invitations', fn (Blueprint $t) => $t->dropColumn([
            'email_status', 'email_request', 'email_attempts', 'email_error', 'email_queued_at', 'email_sent_at', 'token_encrypted',
        ]));
    }
};
