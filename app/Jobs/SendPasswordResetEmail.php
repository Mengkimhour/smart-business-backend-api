<?php

namespace App\Jobs;

use App\Jobs\Middleware\HandleMailErrors;
use App\Models\User;
use App\Services\PasswordResetService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Password;

/**
 * Looks up the account and emails the reset link. The same job is queued for every address, also when
 * it has no account, so the answer of the API tells nothing. The token is made here and never stored in the queue.
 */
class SendPasswordResetEmail implements ShouldBeEncrypted, ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public float $queuedAt;

    public function __construct(public string $email, public string $request)
    {
        $this->queuedAt = microtime(true);
        $this->onQueue('emails');
    }

    public function backoff(): array
    {
        return [15, 60];
    }

    public function middleware(): array
    {
        return [new HandleMailErrors];
    }

    public function handle(PasswordResetService $resets): void
    {
        if (! $resets->isCurrent($this->email, $this->request, (int) $this->queuedAt)) {
            return;
        }

        if ($user = User::findByEmail($this->email)) {
            $user->sendPasswordResetNotification(Password::broker()->createToken($user));
        }
    }
}
