<?php

namespace App\Services;

use App\Jobs\SendPasswordResetEmail;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/** Takes requests for a password reset. Nothing in here may depend on whether the account exists. */
class PasswordResetService
{
    public function request(string $email): void
    {
        $email = strtolower(trim($email));
        $wait = (int) config('auth.passwords.users.throttle');

        // More clicks within this time do not make more emails.
        if ($wait > 0 && ! Cache::add($this->key('wait', $email), true, $wait)) {
            return;
        }

        try {
            $request = (string) Str::uuid();
            Cache::put($this->key('newest', $email), $request, $this->lifetime());
            Bus::dispatch(new SendPasswordResetEmail($email, $request));
        } catch (Throwable $e) {
            // Nothing was queued: the person may try again at once.
            Cache::forget($this->key('wait', $email));

            throw $e;
        }
    }

    /** An email that waited too long, or that is replaced by a newer one, would only hold a link that does not work. */
    public function isCurrent(string $email, string $request, int $queuedAt): bool
    {
        return $queuedAt > now()->subSeconds($this->lifetime())->getTimestamp()
            && Cache::get($this->key('newest', $email), $request) === $request;
    }

    private function lifetime(): int
    {
        return (int) config('auth.passwords.users.expire') * 60;
    }

    private function key(string $name, string $email): string
    {
        return "password-reset:{$name}:".hash('sha256', $email);
    }
}
