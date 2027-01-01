<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('bakong:expire-pending')
            ->everyMinute()
            ->withoutOverlapping();

        // Remove sign-in tokens that ended more than one day ago.
        $schedule->command('sanctum:prune-expired --hours=24')->daily();

        // Only for businesses that switched on "Weekly reports" in Settings.
        $schedule->command('reports:weekly-summary')
            ->weeklyOn(1, '08:00')
            ->timezone(config('sbs.timezone'));
    }

    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');
        require base_path('routes/console.php');
    }
}
