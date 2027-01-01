<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** After an update from an old version, or when a token may be in the wrong hands. */
class SignOutEverybody extends Command
{
    protected $signature = 'auth:sign-out-everybody {--force : Do not ask}';

    protected $description = 'End every sign-in. All users must sign in again; no other data changes';

    public function handle(): int
    {
        $tokens = DB::table('personal_access_tokens')->count();

        if (! $this->option('force') && ! $this->confirm("End {$tokens} sign-in(s)?")) {
            $this->line('Nothing was changed.');

            return self::SUCCESS;
        }

        $deleted = DB::table('personal_access_tokens')->delete();
        $this->info("{$deleted} sign-in(s) ended.");

        return self::SUCCESS;
    }
}
