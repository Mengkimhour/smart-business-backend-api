<?php

namespace Tests\Feature;

use App\Jobs\SendInvitationEmail;
use App\Jobs\SendPasswordResetEmail;
use App\Models\Role;
use App\Models\UserInvitation;
use App\Services\InvitationService;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

/** Emails leave through the queue. A fake mail server in this file answers; no email leaves the computer. */
class EmailQueueTest extends TestCase
{
    private const SECRET = 'smtp-user@example.test';

    /** @var SentMessage[] emails that the fake server took */
    private array $mails = [];

    /** @var TransportExceptionInterface[] errors for the next emails */
    private array $errors = [];

    protected function setUp(): void
    {
        parent::setUp();

        $server = function (SentMessage $mail): void {
            if ($error = array_shift($this->errors)) {
                throw $error;
            }
            $this->mails[] = $mail;
        };
        Mail::extend('fake-server', fn () => new class($server) extends AbstractTransport
        {
            public function __construct(private \Closure $server)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                ($this->server)($message);
            }

            public function __toString(): string
            {
                return 'fake';
            }
        });
        config(['mail.default' => 'fake', 'mail.mailers.fake.transport' => 'fake-server', 'app.frontend_url' => 'https://shop.example']);
    }

    private function work(): void
    {
        // Each queue:work command adds its own listener. In production every worker is a new process.
        Event::forget(JobFailed::class);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'emails,default', '--stop-when-empty' => true, '--sleep' => 0]);
    }

    /** All three tries, with the waiting time between them. */
    private function workUntilTheEnd(): void
    {
        $this->work();
        $this->travel(16)->seconds();
        $this->work();
        $this->travel(61)->seconds();
        $this->work();
    }

    private function invite(string $email = 'new.person@example.test'): TestResponse
    {
        $admin = $this->actingAsRole('dara@sbs.com');

        return $this->postJson('/api/v1/auth/invitations', [
            'email' => $email,
            'role_id' => Role::withoutGlobalScopes()->where('business_id', $admin->business_id)->where('slug', 'sales')->value('id'),
        ]);
    }

    private function invited(string $email = 'new.person@example.test'): UserInvitation
    {
        $this->invite($email)->assertCreated();

        return UserInvitation::query()->where('email', $email)->firstOrFail();
    }

    private function resend(UserInvitation $invitation): TestResponse
    {
        return $this->postJson("/api/v1/auth/invitations/{$invitation->id}/resend");
    }

    private function forgot(string $email): TestResponse
    {
        return $this->postJson('/api/v1/auth/forgot-password', ['email' => $email]);
    }

    private function refusedConnection(): TransportException
    {
        return new TransportException('Connection could not be established with host "smtp.example.test:587": '.self::SECRET);
    }

    private function assertStatus(string $status, ?string $error, UserInvitation $invitation): void
    {
        $this->assertSame([$status, $error], array_values($invitation->fresh()->only('email_status', 'email_error')));
    }

    // Invitations

    public function test_an_invitation_answers_before_the_email_is_sent(): void
    {
        $answer = $this->invite()->assertCreated()
            ->assertJsonPath('data.email_status', 'queued')
            ->assertJsonPath('data.invitation.email_status', 'queued')
            ->assertJsonPath('data.invitation.can_send_email', false);
        $this->assertSame([], $this->mails);
        $this->assertDatabaseCount('jobs', 1);
        // The link works at once, also without the email
        $this->postJson('/api/v1/auth/invitations/preview', ['token' => $answer->json('data.token')])->assertOk();

        $this->work();
        $this->assertCount(1, $this->mails);
        $this->assertSame('new.person@example.test', $this->mails[0]->getEnvelope()->getRecipients()[0]->getAddress());
        $this->assertStringContainsString($answer->json('data.token'), quoted_printable_decode($this->mails[0]->toString()));
        $this->getJson('/api/v1/auth/invitations')->assertOk()
            ->assertJsonPath('data.invitations.0.email_status', 'sent')
            ->assertJsonPath('data.invitations.0.email_attempts', 1);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_the_queue_holds_no_token_and_the_database_only_an_encrypted_one(): void
    {
        $token = $this->invite()->json('data.token');
        $this->forgot('sokha@sbs.com')->assertOk();

        $payloads = DB::table('jobs')->pluck('payload')->implode("\n");
        $this->assertStringNotContainsString($token, $payloads);
        $this->assertStringNotContainsString('new.person@example.test', $payloads);
        $this->assertStringNotContainsString('sokha@sbs.com', $payloads);
        $this->assertStringNotContainsString($token, json_encode(DB::table('user_invitations')->first()));

        $list = $this->getJson('/api/v1/auth/invitations')->assertOk()->getContent();
        $this->assertStringNotContainsString('token', $list);
        $this->assertStringNotContainsString('email_request', $list);
    }

    public function test_the_same_invitation_twice_makes_one_email(): void
    {
        $this->invite()->assertCreated();
        $this->invite()->assertStatus(422)->assertJsonValidationErrors('email');
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_a_rolled_back_invitation_sends_nothing(): void
    {
        $admin = $this->actingAsRole('dara@sbs.com');
        $role = Role::query()->where('slug', 'sales')->value('id');

        try {
            DB::transaction(function () use ($admin, $role) {
                app(InvitationService::class)->createInvitation($admin->business_id, 'new.person@example.test', $role, $admin->id);
                $this->assertDatabaseCount('jobs', 0);

                throw new RuntimeException('stop');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('stop', $e->getMessage());
        }

        $this->assertDatabaseCount('user_invitations', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_when_the_queue_does_not_work_the_link_can_still_be_copied(): void
    {
        Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('no queue'));
        $answer = $this->invite()->assertCreated()->assertJsonPath('data.email_status', 'failed')->assertJsonPath('data.invitation.can_send_email', true);
        $this->assertSame(40, strlen($answer->json('data.token')));
    }

    // Errors and tries

    public function test_a_connection_problem_is_tried_three_times_with_longer_waits(): void
    {
        $this->freezeTime();
        $this->errors = [$this->refusedConnection(), new TransportException('Connection to "smtp" timed out.'), new TransportException('busy', 421)];
        $invitation = $this->invited();

        $this->work();
        $this->assertStatus('queued', 'connection', $invitation);
        $this->travel(14)->seconds();
        $this->work();
        $this->assertCount(2, $this->errors, 'The second try was too early');
        $this->travel(2)->seconds();
        $this->work();
        $this->assertStatus('queued', 'timeout', $invitation);
        $this->travel(59)->seconds();
        $this->work();
        $this->assertCount(1, $this->errors, 'The third try was too early');
        $this->travel(2)->seconds();
        $this->work();

        $this->assertStatus('failed', 'busy', $invitation);
        $this->assertSame(3, $invitation->fresh()->email_attempts);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertSame([], $this->mails);
    }

    public function test_the_second_try_sends_the_same_link(): void
    {
        $this->errors = [$this->refusedConnection()];
        $token = $this->invite()->json('data.token');
        $this->work();
        $this->travel(16)->seconds();
        $this->work();

        $this->assertCount(1, $this->mails);
        $this->assertStringContainsString($token, quoted_printable_decode($this->mails[0]->toString()));
        $this->assertDatabaseHas('user_invitations', ['email_status' => 'sent', 'email_attempts' => 2, 'email_error' => null]);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_a_wrong_smtp_password_or_a_refused_address_is_not_tried_again(): void
    {
        foreach (['login' => new TransportException('Failed to authenticate on SMTP server with username "'.self::SECRET.'"', 535), 'rejected' => new TransportException('no such user', 550)] as $reason => $error) {
            $this->errors = [$error];
            $invitation = $this->invited("{$reason}@example.test");
            $this->work();
            $this->assertStatus('failed', $reason, $invitation);
            $this->assertSame(1, $invitation->fresh()->email_attempts);
        }
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 2);
    }

    public function test_logs_and_failed_jobs_hold_no_smtp_user_and_no_token(): void
    {
        $lines = [];
        Log::listen(function ($log) use (&$lines) {
            $lines[] = $log->message.json_encode($log->context).(isset($log->context['exception']) ? (string) $log->context['exception'] : '');
        });
        $this->errors = array_fill(0, 6, $this->refusedConnection());
        $token = $this->invite()->json('data.token');
        $this->forgot('sokha@sbs.com');
        $this->workUntilTheEnd();

        $this->assertDatabaseCount('failed_jobs', 2);
        $all = implode("\n", $lines).DB::table('failed_jobs')->get()->toJson();
        $this->assertStringContainsString('Email not sent.', $all);
        foreach ([self::SECRET, $token, 'sokha@sbs.com', 'new.person@example.test'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
    }

    public function test_other_errors_are_not_hidden(): void
    {
        $invitation = $this->invited();
        // For example another APP_KEY: the stored link cannot be read
        DB::table('user_invitations')->update(['token_encrypted' => 'broken']);
        $this->workUntilTheEnd();
        $this->assertStatus('failed', 'other', $invitation);
        $this->assertStringContainsString('DecryptException', DB::table('failed_jobs')->value('exception'));
    }

    // Send again

    public function test_a_failed_email_can_be_sent_again(): void
    {
        $this->errors = [new TransportException('wrong password', 535)];
        $token = $this->invite()->json('data.token');
        $invitation = UserInvitation::query()->firstOrFail();
        $this->work();

        $this->resend($invitation)->assertStatus(202)->assertJsonPath('data.invitation.email_status', 'queued')->assertJsonPath('data.invitation.email_error', null);
        // More clicks make no more jobs
        $this->resend($invitation)->assertStatus(202)->assertJsonPath('message', 'The email is already on its way.');
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('activity_logs', ['action' => 'user.invitation_resent', 'subject_id' => $invitation->id]);

        $this->work();
        $this->assertStatus('sent', null, $invitation);
        $this->assertStringContainsString($token, quoted_printable_decode($this->mails[0]->toString()));

        // Sent just now: wait a minute. Later it is allowed, for example when the person lost the email.
        $this->resend($invitation)->assertStatus(429);
        $this->travel(61)->seconds();
        $this->resend($invitation)->assertStatus(202);
        $this->work();
        $this->assertCount(2, $this->mails);
    }

    public function test_a_newer_request_stops_the_older_job(): void
    {
        $invitation = $this->invited();
        $this->resend($invitation)->assertStatus(202);
        $this->assertDatabaseCount('jobs', 1);

        // No worker for eleven minutes: the administrator tries again
        $this->travel(11)->minutes();
        $this->resend($invitation)->assertStatus(202)->assertJsonPath('message', 'The email is queued.');
        $this->assertDatabaseCount('jobs', 2);
        $this->work();
        $this->assertCount(1, $this->mails);
    }

    public function test_queue_retry_sends_a_failed_invitation_and_never_a_sent_one(): void
    {
        $this->errors = [new TransportException('wrong password', 535)];
        $invitation = $this->invited();
        $this->work();
        $this->artisan('queue:retry', ['id' => ['all']]);
        $this->work();
        $this->assertStatus('sent', null, $invitation);

        // The worker stopped after sending but before it removed the job
        Bus::dispatch(new SendInvitationEmail($invitation->id, $invitation->fresh()->email_request));
        $this->work();
        $this->assertCount(1, $this->mails);
    }

    public function test_used_revoked_and_expired_invitations_are_not_sent(): void
    {
        $revoked = $this->invited('revoked@example.test');
        $expired = $this->invited('expired@example.test');
        $used = $this->invited('used@example.test');
        $this->deleteJson("/api/v1/auth/invitations/{$revoked->id}")->assertOk();
        $expired->update(['expires_at' => now()->subMinute()]);
        $used->update(['accepted_at' => now()]);

        $this->work();
        $this->assertSame([], $this->mails);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        foreach ([$revoked, $expired, $used] as $invitation) {
            $this->resend($invitation)->assertStatus(422)->assertJsonValidationErrors('invitation_id');
        }

        // The stored link is removed when nobody can use it
        $this->assertNull($revoked->fresh()->token_encrypted);
        $this->assertNull($used->fresh()->token_encrypted);
        $this->artisan('invitations:forget-links');
        $this->assertNull($expired->fresh()->token_encrypted);
    }

    public function test_invitations_without_a_stored_link_or_without_smtp_cannot_be_sent(): void
    {
        $invitation = $this->invited();
        DB::table('user_invitations')->update(['token_encrypted' => null, 'email_status' => null]);
        $this->resend($invitation)->assertStatus(422);

        config(['mail.default' => 'log']);
        $other = $this->invite('other@example.test')->assertCreated()->assertJsonPath('data.email_status', 'not_configured');
        $this->postJson("/api/v1/auth/invitations/{$other->json('data.invitation.id')}/resend")->assertStatus(422);
        $this->assertDatabaseCount('jobs', 1);

        // After SMTP is set up, the link of this invitation can be sent
        config(['mail.default' => 'fake']);
        $this->postJson("/api/v1/auth/invitations/{$other->json('data.invitation.id')}/resend")->assertStatus(202);
    }

    public function test_status_and_send_again_need_the_permission_and_the_same_business(): void
    {
        $invitation = $this->invited();
        $status = fn (array $ids) => $this->getJson('/api/v1/auth/invitations/email-status?'.http_build_query(['ids' => $ids]));
        $status([$invitation->id])->assertOk()->assertJsonCount(1, 'data.invitations')->assertJsonPath('data.invitations.0.email_status', 'queued');
        $status([])->assertStatus(422);

        $foreign = UserInvitation::query()->findOrFail($invitation->id)->replicate();
        $foreign->forceFill(['business_id' => DB::table('businesses')->insertGetId(['name' => 'Other', 'created_at' => now(), 'updated_at' => now()]), 'token_hash' => 'other', 'email_status' => 'failed'])->save();
        $status([$invitation->id, $foreign->id])->assertOk()->assertJsonCount(1, 'data.invitations');
        $this->resend($foreign)->assertNotFound();
        $this->assertDatabaseCount('jobs', 1);

        $this->actingAsRole('piseth@sbs.com');
        $status([$invitation->id])->assertForbidden();
        $this->resend($invitation)->assertForbidden();
        $this->app['auth']->forgetGuards();
    }

    public function test_visitors_cannot_see_the_status(): void
    {
        $this->getJson('/api/v1/auth/invitations/email-status?ids[]=1')->assertUnauthorized();
        $this->postJson('/api/v1/auth/invitations/1/resend')->assertUnauthorized();
    }

    // Password reset

    public function test_the_same_answer_and_the_same_work_for_every_address(): void
    {
        $answers = $counts = [];
        foreach (['sokha@sbs.com', 'nobody@example.test'] as $email) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $answers[] = $this->forgot($email)->assertOk()->getContent();
            $counts[] = array_map(fn ($q) => $q['query'], DB::getQueryLog());
        }
        $this->assertSame($answers[0], $answers[1]);
        $this->assertSame($counts[0], $counts[1]);
        $this->assertStringNotContainsString('users', implode(' ', $counts[0]));

        $jobs = DB::table('jobs')->pluck('payload')->map(fn ($p) => json_decode($p, true));
        $this->assertSame([SendPasswordResetEmail::class, SendPasswordResetEmail::class], $jobs->pluck('displayName')->all());

        $this->work();
        $this->assertCount(1, $this->mails);
        $this->assertDatabaseCount('password_reset_tokens', 1);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_the_emailed_reset_link_works_once(): void
    {
        $this->errors = [$this->refusedConnection()];
        $this->forgot(' Piseth@SBS.com ')->assertOk();
        $this->work();
        $this->travel(16)->seconds();
        $this->work();

        $this->assertSame(1, preg_match('/reset-password\?token=([a-f0-9]{64})/', quoted_printable_decode($this->mails[0]->toString()), $found));
        $form = ['token' => $found[1], 'email' => 'piseth@sbs.com', 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1'];
        $this->postJson('/api/v1/auth/reset-password', $form)->assertOk();
        $this->postJson('/api/v1/auth/reset-password', $form)->assertStatus(422);
    }

    public function test_many_clicks_make_one_reset_email(): void
    {
        config(['auth.passwords.users.throttle' => 60]);
        foreach (['sokha@sbs.com', 'SOKHA@sbs.com', 'sokha@sbs.com', 'nobody@example.test', 'nobody@example.test'] as $email) {
            $this->forgot($email)->assertOk();
        }
        $this->assertDatabaseCount('jobs', 2);

        $this->travel(61)->seconds();
        $this->forgot('sokha@sbs.com')->assertOk();
        $this->assertDatabaseCount('jobs', 3);
        // The worker was off. Only the newest link works, so only that one is sent.
        $this->work();
        $this->assertCount(1, $this->mails);
    }

    public function test_a_reset_that_waited_too_long_is_not_sent(): void
    {
        $this->forgot('sokha@sbs.com')->assertOk();
        $this->travel(61)->minutes();
        Cache::flush();
        $this->work();
        $this->assertSame([], $this->mails);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_a_broken_queue_is_not_reported_as_success(): void
    {
        config(['auth.passwords.users.throttle' => 60]);
        $bus = Bus::getFacadeRoot();
        Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('no queue'));
        $this->forgot('sokha@sbs.com')->assertStatus(500);
        Bus::swap($bus);
        $this->forgot('sokha@sbs.com')->assertOk();
        $this->assertDatabaseCount('jobs', 1);
    }

    // Weekly report

    public function test_weekly_reports_are_queued_encrypted_and_tried_again(): void
    {
        DB::table('businesses')->update(['notification_settings' => json_encode(['notify_reports' => true])]);
        $this->artisan('reports:weekly-summary')->assertSuccessful();
        $waiting = DB::table('jobs')->count();
        $this->assertGreaterThan(0, $waiting);
        $this->assertSame([], $this->mails);
        $this->assertStringNotContainsString('grossProfit', DB::table('jobs')->pluck('payload')->implode(''));

        $this->errors = [$this->refusedConnection()];
        $this->work();
        $this->assertCount($waiting - 1, $this->mails);
        $this->travel(16)->seconds();
        $this->work();
        $this->assertCount($waiting, $this->mails);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    // Worker

    public function test_the_job_of_a_dead_worker_is_done_by_the_next_one(): void
    {
        $invitation = $this->invited();
        // This worker takes the job and is killed
        $this->assertNotNull(Queue::connection('database')->pop('emails'));
        UserInvitation::query()->update(['email_status' => 'sending']);

        $this->work();
        $this->assertSame([], $this->mails, 'Another worker may still be sending it');
        $this->travel(91)->seconds();
        $this->work();
        $this->assertCount(1, $this->mails);
        $this->assertStatus('sent', null, $invitation);
    }

    public function test_a_job_starts_again_only_after_the_worker_timeout(): void
    {
        $after = config('queue.connections.database.retry_after');
        foreach ([new SendInvitationEmail(1, 'x'), new SendPasswordResetEmail('a@example.test', 'x')] as $job) {
            $this->assertGreaterThan($job->timeout, $after);
        }
        $script = file_get_contents(base_path('docker/queue-worker.sh'));
        $this->assertSame(1, preg_match('/--timeout=(\d+)/', $script, $found));
        $this->assertGreaterThan((int) $found[1], $after);
        $this->assertLessThan(60, (int) config('mail.mailers.smtp.timeout'));
        $this->assertSame('database', config('queue.default'));
    }

    public function test_the_status_command_says_when_emails_wait_too_long(): void
    {
        $this->withoutMockingConsoleOutput();
        $this->invited();
        $this->assertSame(0, Artisan::call('emails:status'));

        $this->travel(6)->minutes();
        Log::shouldReceive('warning')->once()->withArgs(fn ($text, $facts) => $facts === ['ready' => 1, 'oldest_seconds' => 360]);
        $this->assertSame(1, Artisan::call('emails:status --warn'));
        $this->assertStringContainsString('Emails wait too long', Artisan::output());
    }
}
