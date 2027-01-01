<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    protected function schedule(Schedule $schedule): void
    {
        // onOneServer and withoutOverlapping keep their locks in the cache table. So a second scheduler, for
        // example during an update, runs nothing twice. A lock of a stopped container ends by itself.

        // Remove sign-in tokens that ended more than one day ago.
        $schedule->command('sanctum:prune-expired --hours=24')->daily()->onOneServer()->withoutOverlapping(60);

        // Only for businesses that switched on "Weekly reports" in Settings.
        $schedule->command('reports:weekly-summary')
            ->weeklyOn(1, '08:00')
            ->timezone(config('sbs.timezone'))
            ->onOneServer()->withoutOverlapping(60);

        // Emails: say in the log when they are not sent, and do not keep old data.
        $schedule->command('emails:status --warn')->everyFiveMinutes()->onOneServer()->withoutOverlapping(5);
        $schedule->command('invitations:forget-links')->daily()->onOneServer()->withoutOverlapping(60);
        $schedule->command('queue:prune-failed --hours=720')->daily()->onOneServer()->withoutOverlapping(60);
    }

    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');
        require base_path('routes/console.php');
    }
}
