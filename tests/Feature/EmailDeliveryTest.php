<?php

namespace Tests\Feature;

use App\Exceptions\EmailFailed;
use App\Jobs\SendInvitationEmail;
use App\Jobs\SendPasswordResetEmail;
use App\Models\Business;
use App\Models\EmailDelivery;
use App\Models\Role;
use App\Models\UserInvitation;
use App\Notifications\WeeklySummary;
use App\Services\EmailDeliveryService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Unclear results. The real SMTP code talks to a small server on this computer; no email leaves it. */
class EmailDeliveryTest extends TestCase
{
    /** @var resource|null */
    private $server = null;

    private string $count = '';

    protected function tearDown(): void
    {
        $this->stopServer();
        parent::tearDown();
    }

    private function stopServer(): void
    {
        if ($this->server) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
        if ($this->count !== '') {
            @unlink($this->count);
        }
    }

    private function server(string $mode): void
    {
        $this->stopServer();
        $this->count = tempnam(sys_get_temp_dir(), 'smtp');
        $this->server = proc_open([PHP_BINARY, base_path('tests/Support/smtp-server.php'), $mode, $this->count], [1 => ['pipe', 'w']], $pipes);
        config(['mail.default' => 'smtp', 'mail.mailers.smtp' => [
            'transport' => 'smtp', 'host' => '127.0.0.1', 'port' => (int) fgets($pipes[1]), 'encryption' => null, 'timeout' => 1,
        ]]);
        Mail::purge('smtp');
    }

    /** Emails that the server got completely. */
    private function received(): int
    {
        clearstatcache();

        return (int) filesize($this->count);
    }

    private function work(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'emails,default', '--stop-when-empty' => true, '--sleep' => 0]);
    }

    private function invited(): UserInvitation
    {
        $admin = $this->actingAsRole('dara@sbs.com');
        $this->postJson('/api/v1/auth/invitations', [
            'email' => 'new.person@example.test',
            'role_id' => Role::withoutGlobalScopes()->where('business_id', $admin->business_id)->where('slug', 'sales')->value('id'),
        ])->assertCreated();

        return UserInvitation::query()->where('email', 'new.person@example.test')->firstOrFail();
    }

    private function assertDelivery(string $status, ?string $error, int $attempts): void
    {
        $this->assertSame([$status, $error, $attempts], array_values(EmailDelivery::query()->latest('id')->firstOrFail()->only('status', 'error', 'attempts')));
    }

    public function test_an_accepted_email_is_sent_once(): void
    {
        $this->server('ok');
        $invitation = $this->invited();
        $this->work();
        $this->assertSame(1, $this->received());
        $this->assertDelivery('sent', null, 1);

        // The same job twice, for example after a restart of the worker
        UserInvitation::query()->update(['email_status' => 'queued']);
        Bus::dispatch(new SendInvitationEmail($invitation->id, $invitation->email_request));
        $this->work();
        $this->assertSame(1, $this->received());
        $this->assertSame('sent', $invitation->fresh()->email_status);
    }

    #[DataProvider('unclearAnswers')]
    public function test_an_unclear_answer_is_not_sent_again_by_itself(string $mode): void
    {
        $this->server($mode);
        $invitation = $this->invited();
        $this->work();
        $this->travel(5)->minutes();
        $this->work();

        $this->assertSame(1, $this->received());
        $this->assertDelivery('uncertain', 'unknown', 1);
        $this->assertSame(['failed', 'unknown'], array_values($invitation->fresh()->only('email_status', 'email_error')));
        $this->assertDatabaseCount('jobs', 0);

        // "queue:retry" alone must not send it either
        $this->artisan('queue:retry', ['id' => ['all']]);
        $this->work();
        $this->assertSame(1, $this->received());

        // A person decides: a new request is a new email
        $this->postJson("/api/v1/auth/invitations/{$invitation->id}/resend")->assertStatus(202);
        $this->server('ok');
        $this->work();
        $this->assertSame(1, $this->received());
        $this->assertSame('sent', $invitation->fresh()->email_status);
        $this->assertSame(['sent', 'uncertain'], EmailDelivery::query()->orderBy('status')->pluck('status')->all());
    }

    public static function unclearAnswers(): array
    {
        return ['the connection ends' => ['lost-answer'], 'the answer is too late' => ['slow-answer']];
    }

    #[DataProvider('clearProblems')]
    public function test_a_clear_problem_is_tried_again(string $mode, string $reason): void
    {
        $this->server($mode);
        $invitation = $this->invited();
        $this->work();
        $this->assertDelivery('failed', $reason, 1);
        $this->assertSame('queued', $invitation->fresh()->email_status);

        $this->server('ok');
        $this->travel(16)->seconds();
        $this->work();
        $this->assertSame(1, $this->received());
        $this->assertDelivery('sent', null, 2);
    }

    public static function clearProblems(): array
    {
        return ['no greeting' => ['silent', 'timeout'], 'busy' => ['busy', 'busy'], 'refused after the text' => ['full', 'busy']];
    }

    public function test_a_worker_that_was_killed_while_sending_leaves_an_unclear_email(): void
    {
        $this->server('ok');
        $invitation = $this->invited();
        app(EmailDeliveryService::class)->queued("invitation-{$invitation->email_request}", 'invitation', $invitation->business_id);
        EmailDelivery::query()->update(['status' => 'sending', 'started_at' => now(), 'attempts' => 1]);

        // Another worker may still be busy with it
        $this->work();
        $this->assertDelivery('sending', null, 1);

        $this->travel(config('queue.connections.database.retry_after') + 1)->seconds();
        $this->work();
        $this->assertDelivery('uncertain', 'unknown', 1);
        $this->assertSame(0, $this->received());
        $this->assertSame('unknown', $invitation->fresh()->email_error);
    }

    public function test_a_person_decides_about_an_unclear_email(): void
    {
        $this->server('lost-answer');
        $this->invited();
        $this->work();
        $id = EmailDelivery::query()->value('id');

        $this->artisan('emails:resolve')->expectsOutputToContain('invitation')->assertSuccessful();
        $this->artisan('emails:resolve', ['id' => $id, 'result' => 'perhaps'])->assertExitCode(2);
        $this->artisan('emails:resolve', ['id' => $id, 'result' => 'not-sent'])->assertSuccessful();
        $this->artisan('emails:resolve', ['id' => $id, 'result' => 'sent'])->assertFailed();

        $this->server('ok');
        $this->artisan('queue:retry', ['id' => ['all']]);
        $this->work();
        $this->assertSame(1, $this->received());
        $this->assertDelivery('sent', null, 2);
    }

    public function test_an_unclear_password_reset_is_not_sent_again_and_stores_no_address(): void
    {
        $this->server('lost-answer');
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'sokha@sbs.com'])->assertOk();
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.test'])->assertOk();
        $this->work();
        $this->travel(3)->minutes();
        $this->work();

        $this->assertSame(1, $this->received());
        $this->assertDatabaseCount('email_deliveries', 1);
        $this->assertDelivery('uncertain', 'unknown', 1);
        $this->assertStringNotContainsString('sokha', EmailDelivery::query()->get()->toJson());
    }

    public function test_the_weekly_report_leaves_once_per_person_and_week(): void
    {
        $this->server('ok');
        $business = Business::query()->firstOrFail();
        $business->update(['notification_settings' => ['notify_reports' => true]]);

        $this->artisan('reports:weekly-summary')->assertSuccessful();
        $this->artisan('reports:weekly-summary')->assertSuccessful();
        $people = DB::table('jobs')->count();
        $this->assertGreaterThan(0, $people);
        $this->work();
        $this->artisan('reports:weekly-summary')->assertSuccessful();
        $this->work();

        $this->assertSame($people, $this->received());
        $this->assertSame($people, EmailDelivery::query()->where('kind', 'weekly_summary')->where('status', 'sent')->count());

        $this->travel(7)->days();
        $this->artisan('reports:weekly-summary')->assertSuccessful();
        $this->assertDatabaseCount('jobs', $people);
    }

    public function test_the_timeouts_have_the_right_order(): void
    {
        $mail = (int) config('mail.mailers.smtp.timeout');
        $retry = (int) config('queue.connections.database.retry_after');
        $jobs = [new SendInvitationEmail(1, 'x'), new SendPasswordResetEmail('a@example.test', 'x'), new WeeklySummary('x', [], [], 0, 'x')];

        foreach ($jobs as $job) {
            $this->assertLessThan($job->timeout, $mail);
            $this->assertLessThan($retry, $job->timeout);
            $this->assertSame([15, 60], $job->backoff());
        }
        $this->assertTrue((new EmailFailed('unknown'))->isUncertain());
        $this->assertFalse((new EmailFailed('unknown'))->isPermanent());
    }
}
