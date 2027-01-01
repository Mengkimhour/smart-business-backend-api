<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    protected function schedule(Schedule $schedule): void
    {
        // Remove sign-in tokens that ended more than one day ago.
        $schedule->command('sanctum:prune-expired --hours=24')->daily();

        // Only for businesses that switched on "Weekly reports" in Settings.
        $schedule->command('reports:weekly-summary')
            ->weeklyOn(1, '08:00')
            ->timezone(config('sbs.timezone'));

        // Emails: say in the log when they are not sent, and do not keep old data.
        $schedule->command('emails:status --warn')->everyFiveMinutes();
        $schedule->command('invitations:forget-links')->daily();
        $schedule->command('queue:prune-failed --hours=720')->daily();
    }

    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');
        require base_path('routes/console.php');
    }
}
