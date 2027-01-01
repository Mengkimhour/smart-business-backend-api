<?php

namespace App\Console\Commands;

use App\Models\UserInvitation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Shows if the emails leave the queue. Prints no address and no link. */
class EmailQueueStatus extends Command
{
    protected $signature = 'emails:status {--warn : Also write a warning to the log when emails wait too long}';

    protected $description = 'Show how many emails wait, how long the oldest one waits, and how many failed';

    public function handle(): int
    {
        $now = now()->getTimestamp();
        $jobs = DB::table('jobs')->where('queue', 'emails')->selectRaw(
            'count(*) FILTER (WHERE reserved_at IS NULL AND available_at <= ?) AS ready,
             count(*) FILTER (WHERE reserved_at IS NULL AND available_at > ?) AS later,
             count(*) FILTER (WHERE reserved_at IS NOT NULL) AS running,
             min(available_at) FILTER (WHERE reserved_at IS NULL AND available_at <= ?) AS oldest',
            [$now, $now, $now]
        )->first();
        $wait = $jobs->oldest === null ? 0 : $now - $jobs->oldest;
        $invitations = UserInvitation::withoutGlobalScopes()->whereNotNull('email_status')
            ->selectRaw('email_status, count(*) AS total')->groupBy('email_status')->orderBy('email_status')->pluck('total', 'email_status');

        $this->table(['Emails', ''], [
            ['Ready to send', $jobs->ready],
            ['Oldest one waits (seconds)', $wait],
            ['Being sent', $jobs->running],
            ['Next try later', $jobs->later],
            ['Failed (queue:failed)', DB::table('failed_jobs')->where('queue', 'emails')->count()],
            ['Unknown result (emails:resolve)', DB::table('email_deliveries')->where('status', 'uncertain')->count()],
            ...$invitations->map(fn ($total, $status) => ["Invitations: {$status}", $total])->values(),
        ]);

        if ($wait < config('queue.warn_after')) {
            return self::SUCCESS;
        }

        $this->error('Emails wait too long. Is the queue worker running?');
        if ($this->option('warn')) {
            Log::warning('Emails wait too long. Is the queue worker running?', ['ready' => $jobs->ready, 'oldest_seconds' => $wait]);
        }

        return self::FAILURE;
    }
}
