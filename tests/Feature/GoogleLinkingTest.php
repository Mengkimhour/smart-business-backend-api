<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Role;
use App\Models\User;
use App\Models\UserInvitation;
use App\Notifications\InvitationLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Laravel\Socialite\Contracts\Factory;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

/** Google sign-in for existing and invited users: who gets in, who does not, and with which rights. */
class GoogleLinkingTest extends TestCase
{
    private const PASSWORD = 'Correct-Horse-9';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.frontend_url' => 'https://shop.example',
            'services.google.client_id' => 'id',
            'services.google.client_secret' => 'secret',
            'services.google.redirect' => 'http://localhost/api/v1/auth/google/callback',
        ]);
    }

    private function user(string $email): User
    {
        $user = User::query()->where('email', $email)->firstOrFail();
        $user->update(['password' => self::PASSWORD]);

        return $user->fresh();
    }

    /** Opens Google sign-in like the browser does and returns the state and the cookie. */
    private function begin(array $form = []): array
    {
        $response = $this->post('/api/v1/auth/google/redirect', $form, ['Accept' => 'text/html'])->assertRedirect();
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === 'google_oauth_nonce');

        return [$query, $cookie?->getValue()];
    }

    /** Comes back from Google with this account. Returns the address in the web app. */
    private function comeBack(array $begin, array $google, string $extra = ''): string
    {
        $fake = SocialiteUser::fake($google + ['id' => 'sub-1', 'name' => 'Google Name', 'email_verified' => true]);
        $provider = Mockery::mock(GoogleProvider::class);
        $provider->shouldReceive('stateless')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn($fake);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $location = $this->withUnencryptedCookies(['google_oauth_nonce' => $begin[1]])
            ->get('/api/v1/auth/google/callback?code=x&state='.urlencode($begin[0]['state']).$extra, ['Accept' => 'text/html'])
            ->assertRedirect()->headers->get('Location');
        Socialite::clearResolvedInstances();
        $this->app->forgetInstance(Factory::class);

        return str_replace('https://shop.example/#', '', $location);
    }

    private function ticket(User $user): string
    {
        Sanctum::actingAs($user, ['*']);

        return $this->postJson('/api/v1/auth/google/link/start', ['current_password' => self::PASSWORD])->assertOk()->json('data.ticket');
    }

    private function codeFrom(string $page): string
    {
        $this->assertStringStartsWith('/profile?google_code=', $page);

        return urldecode(explode('google_code=', $page)[1]);
    }

    private function invite(array $values = []): string
    {
        Sanctum::actingAs($this->user('dara@sbs.com'), ['*']);
        $role = Role::query()->where('slug', 'sales')->firstOrFail();

        return $this->postJson('/api/v1/auth/invitations', $values + ['email' => 'new.person@gmail.com', 'role_id' => $role->id])
            ->assertCreated()->json('data.token');
    }

    public function test_a_user_connects_a_google_account_with_a_different_email(): void
    {
        $user = $this->user('piseth@sbs.com');
        $before = $user->only(['business_id', 'branch_id', 'role_id', 'email', 'status', 'password']);
        $page = $this->comeBack($this->begin(['link_ticket' => $this->ticket($user)]), ['id' => 'sub-p', 'email' => 'private@gmail.com']);
        $this->assertNull($user->fresh()->google_id, 'Nothing is connected before the signed-in page confirms it.');

        $this->postJson('/api/v1/auth/google/link', ['code' => $this->codeFrom($page)])->assertOk();
        $this->assertSame('sub-p', $user->fresh()->google_id);
        $this->assertSame($before, $user->fresh()->only(array_keys($before)));
        $this->assertDatabaseHas('activity_logs', ['action' => 'user.google_connected', 'subject_id' => $user->id]);
        Sanctum::actingAs($user->fresh(), ['*']);
        $this->getJson('/api/v1/auth/me')->assertJsonPath('data.google_connected', true)->assertJsonMissing(['google_id' => 'sub-p']);

        // From now on the Google account signs in as this user, with the same role and branch
        $page = $this->comeBack($this->begin(), ['id' => 'sub-p', 'email' => 'private@gmail.com']);
        $this->assertStringStartsWith('/auth/google/callback?code=', $page);
        $answer = $this->postJson('/api/v1/auth/google/exchange', ['code' => urldecode(explode('code=', $page)[1])])->assertOk();
        $this->assertSame($user->id, $answer->json('data.user.id'));

        // The password still works
        $this->postJson('/api/v1/auth/login', ['email' => 'piseth@sbs.com', 'password' => self::PASSWORD])->assertOk();
    }

    public function test_connecting_needs_the_password_and_a_fresh_ticket(): void
    {
        $user = $this->user('piseth@sbs.com');
        $this->postJson('/api/v1/auth/google/link/start', ['current_password' => self::PASSWORD])->assertUnauthorized();
        Sanctum::actingAs($user, ['*']);
        $this->postJson('/api/v1/auth/google/link/start', ['current_password' => 'wrong'])->assertJsonValidationErrors('current_password');

        $form = ['link_ticket' => $this->ticket($user)];
        $this->begin($form);
        // A ticket works once, and an unknown ticket never starts a normal sign-in
        foreach ([$form, ['link_ticket' => 'made-up']] as $used) {
            $this->post('/api/v1/auth/google/redirect', $used, ['Accept' => 'text/html'])->assertRedirect('https://shop.example/#/profile?google_error=google_expired');
        }

        $old = ['link_ticket' => $this->ticket($user)];
        $this->travel(3)->minutes();
        $this->post('/api/v1/auth/google/redirect', $old, ['Accept' => 'text/html'])->assertRedirect('https://shop.example/#/profile?google_error=google_expired');
    }

    public function test_a_link_made_by_another_person_never_connects_an_account(): void
    {
        $attacker = $this->user('piseth@sbs.com');
        $victim = $this->user('dara@sbs.com');
        $code = $this->codeFrom($this->comeBack($this->begin(['link_ticket' => $this->ticket($attacker)]), ['id' => 'sub-evil', 'email' => 'evil@gmail.com']));

        Sanctum::actingAs($victim, ['*']);
        $this->postJson('/api/v1/auth/google/link', ['code' => $code])->assertStatus(422);
        $this->assertNull($victim->fresh()->google_id);

        // The code is used up, also for the person who made it
        Sanctum::actingAs($attacker, ['*']);
        $this->postJson('/api/v1/auth/google/link', ['code' => $code])->assertStatus(422);
        $this->assertNull($attacker->fresh()->google_id);
    }

    public function test_one_google_account_belongs_to_one_user(): void
    {
        $this->user('dara@sbs.com')->forceFill(['google_id' => 'sub-taken'])->save();
        $user = $this->user('piseth@sbs.com');
        $page = $this->comeBack($this->begin(['link_ticket' => $this->ticket($user)]), ['id' => 'sub-taken', 'email' => 'x@gmail.com']);
        $this->assertSame('/profile?google_error=google_already_linked', $page);

        // Also when the other user was faster
        $code = $this->codeFrom($this->comeBack($this->begin(['link_ticket' => $this->ticket($user)]), ['id' => 'sub-race', 'email' => 'x@gmail.com']));
        $this->user('vanna@sbs.com')->forceFill(['google_id' => 'sub-race'])->save();
        $this->postJson('/api/v1/auth/google/link', ['code' => $code])->assertStatus(409);
        $this->assertNull($user->fresh()->google_id);
    }

    public function test_disconnect_needs_the_password_and_stops_google_sign_in(): void
    {
        $user = $this->user('piseth@sbs.com');
        $user->forceFill(['google_id' => 'sub-old'])->save();
        Sanctum::actingAs($user, ['*']);
        $this->deleteJson('/api/v1/auth/google/link', ['current_password' => 'wrong'])->assertStatus(422);
        $this->assertSame('sub-old', $user->fresh()->google_id);
        $this->deleteJson('/api/v1/auth/google/link', ['current_password' => self::PASSWORD])->assertOk();
        $this->assertSame('/login?error=invitation_required', $this->comeBack($this->begin(), ['id' => 'sub-old', 'email' => 'x@gmail.com']));
    }

    public function test_an_email_connects_by_itself_only_when_google_runs_the_mailbox(): void
    {
        $user = $this->user('dara@sbs.com');
        $this->assertSame('/login?error=google_link_required', $this->comeBack($this->begin(), ['id' => 'sub-x', 'email' => 'dara@sbs.com']));
        $this->assertNull($user->fresh()->google_id);

        $user->update(['email' => 'Dara.Shop@gmail.com']);
        $this->assertStringStartsWith('/auth/google/callback?code=', $this->comeBack($this->begin(), ['id' => 'sub-x', 'email' => 'dara.shop@GMAIL.com']));
        $this->assertSame('sub-x', $user->fresh()->google_id);
    }

    public function test_unknown_people_stay_outside(): void
    {
        $users = User::query()->count();
        $this->assertSame('/login?error=invitation_required', $this->comeBack($this->begin(), ['email' => 'stranger@gmail.com']));
        $this->assertSame('/login?error=google_cancelled', $this->comeBack($this->begin(), ['email' => 'stranger@gmail.com'], '&error=access_denied'));
        $this->assertSame('/login?error=invitation_invalid', $this->comeBack($this->begin(['invitation_token' => 'made-up']), ['email' => 'stranger@gmail.com']));
        $this->assertSame($users, User::query()->count());
        $this->assertDatabaseCount('google_oauth_codes', 0);
    }

    public function test_an_invited_person_gets_the_business_branch_and_role_of_the_invitation(): void
    {
        $branch = Branch::query()->orderByDesc('id')->firstOrFail();
        $token = $this->invite(['branch_id' => $branch->id]);
        $this->postJson('/api/v1/auth/invitations/preview', ['token' => $token])->assertOk()
            ->assertJsonPath('data.email', 'new.person@gmail.com')->assertJsonMissingPath('data.token_hash');

        $this->assertSame('/login?error=invitation_other_email', $this->comeBack($this->begin(['invitation_token' => $token]), ['email' => 'other@gmail.com']));
        $page = $this->comeBack($this->begin(['invitation_token' => $token]), ['id' => 'sub-new', 'email' => 'new.person@gmail.com']);
        $this->assertStringStartsWith('/auth/google/callback?code=', $page);

        $user = User::query()->where('google_id', 'sub-new')->firstOrFail();
        $this->assertSame([$branch->business_id, $branch->id, 'sales', 'active'], [$user->business_id, $user->branch_id, $user->role->slug, $user->status]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'user.joined_by_invitation', 'subject_id' => $user->id]);
        $this->postJson('/api/v1/auth/invitations/preview', ['token' => $token])->assertStatus(422)->assertJsonPath('error', 'invitation_used');
    }

    public function test_the_invitation_link_is_sent_by_email(): void
    {
        config(['mail.default' => 'smtp']);
        Notification::fake();
        Sanctum::actingAs($this->user('dara@sbs.com'), ['*']);
        $form = ['email' => 'New.Person@gmail.com', 'role_id' => Role::query()->where('slug', 'sales')->value('id')];
        $answer = $this->postJson('/api/v1/auth/invitations', $form)->assertCreated()->assertJsonPath('data.email_status', 'queued');
        Notification::assertNothingSent();
        $this->artisan('queue:work', ['--queue' => 'emails', '--stop-when-empty' => true]);

        Notification::assertSentOnDemandTimes(InvitationLink::class, 1);
        Notification::assertSentOnDemand(InvitationLink::class, function ($email, $channels, $to) use ($answer) {
            $mail = $email->toMail($to);

            return $to->routes['mail'] === 'new.person@gmail.com'
                && $mail->actionUrl === 'https://shop.example/#/invitation?token='.$answer->json('data.token')
                && str_contains($mail->introLines[0], 'Cashier');
        });
    }

    public function test_an_invitation_survives_a_failed_or_missing_email(): void
    {
        Sanctum::actingAs($this->user('dara@sbs.com'), ['*']);
        $role = Role::query()->where('slug', 'sales')->value('id');
        $send = fn (string $email) => $this->postJson('/api/v1/auth/invitations', ['email' => $email, 'role_id' => $role])->assertCreated();

        config(['mail.default' => 'log']);
        $send('a@gmail.com')->assertJsonPath('data.email_status', 'not_configured');

        // Nothing listens on this port
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        $answer = $send('b@gmail.com')->assertJsonPath('data.email_status', 'queued');
        $this->artisan('queue:work', ['--queue' => 'emails', '--stop-when-empty' => true]);
        $this->assertDatabaseHas('user_invitations', ['email' => 'b@gmail.com', 'email_status' => 'queued', 'email_error' => 'connection']);
        $this->postJson('/api/v1/auth/invitations/preview', ['token' => $answer->json('data.token')])->assertOk();
    }

    public function test_an_invited_person_can_also_join_with_a_password(): void
    {
        $branch = Branch::query()->firstOrFail();
        $token = $this->invite(['branch_id' => $branch->id]);
        $form = ['name' => 'New Person', 'email' => 'new.person@gmail.com', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD, 'invitation_token' => $token];
        $this->postJson('/api/v1/auth/register', $form)->assertCreated()->assertJsonPath('data.user.branch_id', $branch->id)->assertJsonPath('data.user.role.slug', 'sales');
        $this->assertTrue(Hash::check(self::PASSWORD, User::query()->where('email', 'new.person@gmail.com')->value('password')));
    }

    public function test_invitations_that_ended_say_why(): void
    {
        $token = $this->invite();
        UserInvitation::query()->update(['expires_at' => now()->subMinute()]);
        $this->assertSame('/login?error=invitation_expired', $this->comeBack($this->begin(['invitation_token' => $token]), ['email' => 'new.person@gmail.com']));
        UserInvitation::query()->update(['expires_at' => now()->addDay(), 'revoked_at' => now()]);
        $this->postJson('/api/v1/auth/invitations/preview', ['token' => $token])->assertStatus(422)->assertJsonPath('error', 'invitation_invalid');
    }

    public function test_invitations_are_refused_for_admins_existing_users_and_foreign_branches(): void
    {
        $other = DB::table('businesses')->insertGetId(['name' => 'Other', 'created_at' => now(), 'updated_at' => now()]);
        $foreign = DB::table('branches')->insertGetId(['business_id' => $other, 'name' => 'Far', 'code' => 'FAR', 'created_at' => now(), 'updated_at' => now()]);
        $admin = $this->user('sokha@sbs.com');
        $role = fn (string $slug) => Role::query()->where('business_id', $admin->business_id)->where('slug', $slug)->value('id');
        Sanctum::actingAs($admin, ['*']);
        $send = fn (array $v) => $this->postJson('/api/v1/auth/invitations', $v + ['email' => 'a@gmail.com', 'role_id' => $role('sales')]);
        $send(['role_id' => $role('admin')])->assertJsonValidationErrors('role_id');
        $send(['email' => 'PISETH@sbs.com'])->assertJsonValidationErrors('email');
        $send(['branch_id' => $foreign])->assertJsonValidationErrors('branch_id');
        $this->assertDatabaseCount('user_invitations', 0);
    }

    public function test_google_and_password_sign_in_have_separate_limits(): void
    {
        $user = $this->user('piseth@sbs.com');
        for ($i = 0; $i < 60; $i++) {
            $this->get('/api/v1/auth/google/redirect', ['Accept' => 'text/html']);
        }
        // A page for the person, not JSON
        $this->get('/api/v1/auth/google/redirect', ['Accept' => 'text/html'])->assertRedirect('https://shop.example/#/login?error=google_busy');
        $this->getJson('/api/v1/auth/google/redirect')->assertStatus(429);
        $this->postJson('/api/v1/auth/login', ['email' => 'piseth@sbs.com', 'password' => self::PASSWORD])->assertOk();

        // Normal work does not use up the tries for connecting Google, but guessing the password does
        Sanctum::actingAs($user, ['*']);
        for ($i = 0; $i < 15; $i++) {
            $this->getJson('/api/v1/auth/me')->assertOk();
        }
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/auth/google/link/start', ['current_password' => 'wrong'])->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/google/link/start', ['current_password' => self::PASSWORD])->assertStatus(429);
    }

    public function test_sign_in_moves_once_to_the_host_that_google_returns_to(): void
    {
        config(['services.google.redirect' => 'http://localhost:8000/api/v1/auth/google/callback']);
        $moved = 'http://localhost:8000/api/v1/auth/google/redirect?host=callback';
        $this->get('http://127.0.0.1:8000/api/v1/auth/google/redirect', ['Accept' => 'text/html'])->assertStatus(307)->assertRedirect($moved);
        $google = $this->get('http://127.0.0.1:8000/api/v1/auth/google/redirect?host=callback', ['Accept' => 'text/html'])->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/', $google);
        $this->assertStringContainsString('prompt=select_account', $google);
    }
}
