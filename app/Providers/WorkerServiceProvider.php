<?php

namespace App\Providers;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** The queue worker and the scheduler show that they still work. docker/production/healthcheck.sh reads the files. */
class WorkerServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        Event::listen(Looping::class, fn () => $this->alive('queue'));
        Event::listen(CommandStarting::class, function (CommandStarting $event) {
            if ($event->command === 'schedule:run') {
                $this->alive('scheduler');
            }
        });
    }

    private function alive(string $worker): void
    {
        // Looping runs several times per second; one change every 20 seconds is enough
        $file = storage_path("framework/{$worker}.alive");
        clearstatcache(true, $file);

        if (! is_file($file) || filemtime($file) < time() - 20) {
            @touch($file);
        }
    }
}
