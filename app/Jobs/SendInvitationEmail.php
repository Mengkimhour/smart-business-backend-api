<?php

namespace App\Jobs;

use App\Exceptions\EmailFailed;
use App\Jobs\Middleware\HandleMailErrors;
use App\Models\Business;
use App\Models\Role;
use App\Models\UserInvitation;
use App\Notifications\InvitationLink;
use App\Services\EmailDeliveryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Notification;
use Throwable;

/** Emails the personal link of one invitation. The job holds no token: only the number of the invitation. */
class SendInvitationEmail implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public float $queuedAt;

    public function __construct(public int $invitationId, public string $request)
    {
        $this->queuedAt = microtime(true);
        $this->onQueue('emails');
    }

    /** Seconds before the second and the third try. */
    public function backoff(): array
    {
        return [15, 60];
    }

    public function middleware(): array
    {
        return [new HandleMailErrors];
    }

    public function handle(EmailDeliveryService $deliveries): void
    {
        // Used, revoked or expired since the click, sent already, or replaced by a newer request: nothing to do.
        $mine = $this->mine()->pending()->update(['email_status' => 'sending', 'email_attempts' => $this->attempts(), 'email_error' => null]);
        if ($mine === 0) {
            return;
        }

        $invitation = UserInvitation::withoutGlobalScopes()->findOrFail($this->invitationId);

        try {
            $deliveries->once($this->operation(), 'invitation', $invitation->business_id, fn () => Notification::route('mail', $invitation->email)->notifyNow(new InvitationLink(
                (string) Business::query()->whereKey($invitation->business_id)->value('name'),
                (string) Role::withoutGlobalScopes()->whereKey($invitation->role_id)->value('name'),
                (string) $invitation->token_encrypted,
                $invitation->expires_at,
                // The same for each try: a mail program can see that a second copy is the same email.
                $this->operation(),
            )));
        } catch (Throwable $e) {
            // The next try starts later. After the last one failed() has the final word.
            $this->mine()->update(['email_status' => 'queued', 'email_error' => EmailFailed::from($e)->reason]);

            throw $e;
        }

        // "Sent" means: the mail server took the email. It does not mean that it is in the inbox.
        $this->mine()->update(['email_status' => 'sent', 'email_sent_at' => now()]);
    }

    public function failed(?Throwable $e): void
    {
        $reason = app(EmailDeliveryService::class)->gaveUp($this->operation(), $e ? EmailFailed::from($e)->reason : 'other');
        $this->mine()->update(['email_status' => 'failed', 'email_error' => $reason]);
    }

    private function operation(): string
    {
        return "invitation-{$this->request}";
    }

    /** The invitation, as long as this job is its newest request and the email is not sent. */
    private function mine(): Builder
    {
        return UserInvitation::withoutGlobalScopes()->whereKey($this->invitationId)
            ->where('email_request', $this->request)
            ->where('email_status', '<>', 'sent');
    }
}
