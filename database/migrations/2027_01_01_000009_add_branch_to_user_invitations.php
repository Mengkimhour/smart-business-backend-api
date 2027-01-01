<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An invited person starts in the branch that the inviter selected. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_invitations', function (Blueprint $t) {
            $t->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('user_invitations', function (Blueprint $t) {
            $t->dropConstrainedForeignId('branch_id');
        });
    }
};
