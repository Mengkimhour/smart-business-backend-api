<?php

namespace App\Jobs\Middleware;

use App\Exceptions\EmailFailed;
use Closure;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * For every job that sends an email: stops at once when trying again cannot help, and replaces the
 * error of the mail library with a safe one. Other errors (a bug, the database) stay as they are.
 */
class HandleMailErrors
{
    public function handle(object $job, Closure $next): void
    {
        $start = microtime(true);

        try {
            $next($job);
        } catch (TransportExceptionInterface|EmailFailed $e) {
            $error = EmailFailed::from($e);
            Log::warning('Email not sent.', $this->facts($job, $start) + ['reason' => $error->reason, 'code' => $e->getCode()]);

            if ($error->isPermanent() || $error->isUncertain()) {
                $job->fail($error);

                return;
            }

            throw $error;
        }

        Log::info('Email job finished.', $this->facts($job, $start));
    }

    /** No address, link or token in here. */
    private function facts(object $job, float $start): array
    {
        return [
            'job' => class_basename(isset($job->notification) ? $job->notification : $job),
            'attempt' => $job->attempts(),
            'ms' => (int) round((microtime(true) - $start) * 1000),
        ] + (isset($job->queuedAt) ? ['since_request_ms' => (int) round((microtime(true) - $job->queuedAt) * 1000)] : []);
    }
}
