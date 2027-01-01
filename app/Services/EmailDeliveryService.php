<?php

namespace App\Services;

use App\Exceptions\EmailFailed;
use App\Models\EmailDelivery;
use Closure;
use Throwable;

/**
 * Remembers what happened with each email. A mail server cannot take part in a database transaction,
 * so "exactly once" is not possible. The rule here is: when nobody knows if an email left, it is not
 * sent again by itself. Its status is "uncertain" and a person decides.
 */
class EmailDeliveryService
{
    /**
     * Sends one email, unless this operation was sent before.
     *
     * @param  string  $operation  the same for each try, different for each email that a person asked for
     */
    public function once(string $operation, string $kind, ?int $businessId, Closure $send): void
    {
        $this->queued($operation, $kind, $businessId);

        // One statement, so only one worker gets the email.
        $mine = EmailDelivery::query()->where('operation', $operation)->whereIn('status', ['queued', 'failed'])
            ->increment('attempts', 1, ['status' => 'sending', 'started_at' => now(), 'error' => null]);

        if ($mine === 0) {
            $this->whyNot($operation);

            return;
        }

        try {
            $send();
        } catch (Throwable $e) {
            $error = EmailFailed::from($e);
            $this->set($operation, $error->isUncertain() ? 'uncertain' : 'failed', $error->reason);

            throw $e;
        }

        EmailDelivery::query()->where('operation', $operation)->update(['status' => 'sent', 'sent_at' => now(), 'error' => null]);
    }

    public function queued(string $operation, string $kind, ?int $businessId): void
    {
        EmailDelivery::query()->insertOrIgnore([
            'operation' => $operation, 'kind' => $kind, 'business_id' => $businessId, 'status' => 'queued',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function isQueuedOrSent(string $operation): bool
    {
        return EmailDelivery::query()->where('operation', $operation)->where('status', '<>', 'failed')->exists();
    }

    /**
     * The queue stops trying. A worker that was killed while it sent the email leaves "sending" behind.
     *
     * @return string the reason to show
     */
    public function gaveUp(string $operation, string $reason): string
    {
        $status = EmailDelivery::query()->where('operation', $operation)->value('status');
        if (in_array($status, ['sending', 'uncertain'], true)) {
            $this->set($operation, 'uncertain', 'unknown');

            return 'unknown';
        }
        if ($status !== 'sent') {
            $this->set($operation, 'failed', $reason);
        }

        return $reason;
    }

    private function whyNot(string $operation): void
    {
        $delivery = EmailDelivery::query()->where('operation', $operation)->firstOrFail();

        if ($delivery->status === 'sent') {
            return;
        }
        // Another worker sends it at this moment: look again later.
        if ($delivery->status === 'sending' && $delivery->started_at->gt(now()->subSeconds((int) config('queue.connections.database.retry_after') - 5))) {
            throw new EmailFailed('busy');
        }

        // The worker stopped in the middle. The email may have left.
        $this->set($operation, 'uncertain', 'unknown');

        throw new EmailFailed('unknown');
    }

    private function set(string $operation, string $status, string $error): void
    {
        EmailDelivery::query()->where('operation', $operation)->update(['status' => $status, 'error' => $error]);
    }
}
