<?php

namespace Tests\Feature;

use App\Models\GoogleOAuthCode;
use App\Models\Role;
use App\Models\User;
use App\Models\UserInvitation;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

class GoogleOAuthSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-client-secret',
            'services.google.redirect' => 'http://localhost/api/v1/auth/google/callback',
        ]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function beginFlow(?string $invitationToken = null): array
    {
        $response = $this->postJson('/api/v1/auth/google/redirect', $invitationToken !== null ? ['invitation_token' => $invitationToken] : []);

        $response->assertOk()->assertJsonPath('success', true);

        $url = (string) $response->json('data.url');
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertNotEmpty($query['state'] ?? null, 'OAuth redirect URL must contain a state parameter.');

        $cookie = collect($response->headers->getCookies())
            ->first(fn ($c) => $c->getName() === 'google_oauth_nonce');

        $this->assertNotNull($cookie, 'OAuth redirect must set the state-binding cookie.');

        return [$query['state'], $cookie->getValue()];
    }

    private function mockGoogleUser(array $attributes): void
    {
        $this->mockGoogleUsers([$attributes]);
    }

    private function mockGoogleUsers(array $attributeSets): void
    {
        $fakes = array_map(function (array $attributes) {
            $fake = SocialiteUser::fake(array_merge([
                'id' => 'google-sub-1',
                'email' => 'user@example.com',
                'email_verified' => true,
                // These accounts are Google Workspace accounts. Google does not run the mailbox of other
                // addresses, so those are not connected by email (see GoogleLinkingTest).
                'hd' => 'example.com',
                'name' => 'Google User',
            ], $attributes));
            $fake->user['verified_email'] = $fake->user['email_verified'] ?? null;

            return $fake;
        }, $attributeSets);

        $provider = Mockery::mock(GoogleProvider::class);
        $provider->shouldReceive('stateless')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn(...$fakes);

        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }

    private function googleCallback(string $state, ?string $cookieNonce)
    {
        if ($cookieNonce !== null) {
            // API routes have no EncryptCookies middleware, so the cookie
            // must be sent unencrypted (as a real browser would return it).
            $this->withUnencryptedCookies(['google_oauth_nonce' => $cookieNonce]);
        }
        $this->withCredentials();

        return $this->getJson('/api/v1/auth/google/callback?code=test-code&state=' . urlencode($state));
    }

    private function googleCallbackHtml(string $state, ?string $cookieNonce)
    {
        if ($cookieNonce !== null) {
            // API routes have no EncryptCookies middleware, so the cookie
            // must be sent unencrypted (as a real browser would return it).
            $this->withUnencryptedCookies(['google_oauth_nonce' => $cookieNonce]);
        }
        $this->withCredentials();

        return $this->withHeaders(['Accept' => 'text/html'])
            ->get('/api/v1/auth/google/callback?code=test-code&state=' . urlencode($state));
    }

    private function exchangeGoogleCode(?string $code)
    {
        return $this->postJson(
            '/api/v1/auth/google/exchange',
            $code !== null ? ['code' => $code] : []
        );
    }

    private function issueCodeForExistingUser(User $existing, string $googleId): string
    {
        [$state, $cookie] = $this->beginFlow();
        $this->mockGoogleUser(['id' => $googleId, 'email' => $existing->email]);

        $response = $this->googleCallback($state, $cookie);
        $response->assertOk()->assertJsonPath('data.user.id', $existing->id);

        $code = (string) $response->json('data.code');
        $this->assertNotEmpty($code);

        return $code;
    }

    private function userByEmail(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function roleBySlug(int $businessId, string $slug): Role
    {
        return Role::where('business_id', $businessId)
            ->where('slug', $slug)
            ->firstOrFail();
    }

    private function createInvitationToken(User $admin, int $roleId, string $email): string
    {
        Sanctum::actingAs($admin, ['*']);

        $response = $this->postJson('/api/v1/auth/invitations', [
            'role_id' => $roleId,
            'email' => $email,
        ]);

        $response->assertCreated();

        return $response->json('data.token');
    }

    private function assertNoTokenIssued(int $expectedCount): void
    {
        $this->assertSame($expectedCount, PersonalAccessToken::count());
    }

    private function assertNoAuthorizationCodeIssued(): void
    {
        $this->assertSame(0, GoogleOAuthCode::count());
    }

    private function assertAuthorizationCodeIssuedFor(User $user, string $plainCode): GoogleOAuthCode
    {
        $record = GoogleOAuthCode::query()
            ->where('code_hash', hash('sha256', $plainCode))
            ->first();

        $this->assertNotNull($record, 'Callback must store a Google OAuth authorization code.');
        $this->assertSame($user->id, $record->user_id);
        $this->assertSame(hash('sha256', $plainCode), $record->code_hash);
        $this->assertNotSame($plainCode, $record->code_hash);
        $this->assertNull($record->redeemed_at);
        $this->assertEqualsWithDelta(
            now()->addSeconds(120)->timestamp,
            $record->expires_at->timestamp,
            2
        );

        return $record;
    }

    private function assertStateCookieCleared($response): void
    {
        $cookie = collect($response->headers->getCookies())
            ->first(fn ($c) => $c->getName() === 'google_oauth_nonce');

        $this->assertNotNull($cookie, 'Callback must clear the OAuth nonce cookie.');
        $this->assertSame('', $cookie->getValue());
        $this->assertLessThan(time(), $cookie->getExpiresTime());
        $this->assertSame('/api/v1/auth', $cookie->getPath());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertTrue($cookie->isHttpOnly());
    }

    public function test_unverified_email_is_rejected(): void
    {
        [$state, $cookie] = $this->beginFlow();
        $this->mockGoogleUser(['email' => 'unverified@example.com', 'email_verified' => false]);

        $response = $this->googleCallback($state, $cookie);

        $response->assertStatus(422);
        $this->assertEmpty($response->json('data.token'));
        $this->assertDatabaseMissing('users', ['email' => 'unverified@example.com']);
        $this->assertNoTokenIssued(0);
        $this->assertNoAuthorizationCodeIssued();
    }

    public function test_missing_email_is_rejected(): void
    {
        [$state, $cookie] = $this->beginFlow();
        $this->mockGoogleUser(['email' => null]);

        $response = $this->googleCallback($state, $cookie);

        $response->assertStatus(422);
        $this->assertEmpty($response->json('data.token'));
        $this->assertNoTokenIssued(0);
    }

    public function test_new_user_without_invitation_is_rejected(): void
    {
        $usersBefore = User::count();

        [$state, $cookie] = $this->beginFlow();
        $this->mockGoogleUser(['id' => 'sub-new', 'email' => 'brand-new@example.com']);

        $response = $this->googleCallback($state, $cookie);

        $response->assertStatus(422)
            ->assertJsonPath('error', 'invitation_required');
        $this->assertSame($usersBefore, User::count(), 'No user may be auto-provisioned without an invitation.');
        $this->assertDatabaseMissing('users', ['email' => 'brand-new@example.com']);
        $this->assertNoTokenIssued(0);
        $this->assertNoAuthorizationCodeIssued();
    }

    public function test_new_user_with_valid_invitation_is_provisioned_in_invitation_business(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');
        $token = $this->createInvitationToken($admin, $role->id, 'newhire@example.com');

        [$state, $cookie] = $this->beginFlow($token);
        $this->mockGoogleUser([
            'id' => 'sub-newhire',
            'email' => 'NewHire@Example.com',
            'name' => 'New Hire',
        ]);

        $response = $this->googleCallback($state, $cookie);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.email', 'newhire@example.com');

        $this->assertNotEmpty($response->json('data.code'));
        $this->assertEmpty($response->json('data.token'));
        $this->assertAuthorizationCodeIssuedFor(
            $this->userByEmail('newhire@example.com'),
            (string) $response->json('data.code')
        );
        $this->assertNoTokenIssued(0);

        $this->assertDatabaseHas('users', [
            'email' => 'newhire@example.com',
            'business_id' => $admin->business_id,
            'role_id' => $role->id,
            'google_id' => 'sub-newhire',
        ]);

        $invitation = UserInvitation::withoutGlobalScopes()
            ->where('token_hash', hash('sha256', $token))
            ->firstOrFail();
        $this->assertNotNull($invitation->accepted_at);
    }

    public function test_invitation_for_different_email_is_rejected(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');
        $token = $this->createInvitationToken($admin, $role->id, 'invited@example.com');

        [$state, $cookie] = $this->beginFlow($token);
        $this->mockGoogleUser(['id' => 'sub-other', 'email' => 'other@example.com']);

        $usersBefore = User::count();
        $response = $this->googleCallback($state, $cookie);

        $response->assertStatus(422)
            ->assertJsonPath('error', 'invitation_required');
        $this->assertSame($usersBefore, User::count());
        $this->assertDatabaseMissing('users', ['email' => 'other@example.com']);
        $this->assertNoTokenIssued(0);
        $this->assertNoAuthorizationCodeIssued();
    }

    public function test_used_invitation_cannot_provision_a_second_account(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');
        $token = $this->createInvitationToken($admin, $role->id, 'reuse@example.com');

        [$state1, $cookie1] = $this->beginFlow($token);
        [$state2, $cookie2] = $this->beginFlow($token);

        $this->mockGoogleUsers([
            ['id' => 'sub-first', 'email' => 'reuse@example.com'],
            ['id' => 'sub-second', 'email' => 'reuse@example.com'],
        ]);

        $this->googleCallback($state1, $cookie1)->assertOk();

        $this->assertSame(1, User::where('email', 'reuse@example.com')->count());
        $this->assertSame(1, GoogleOAuthCode::count());
        $this->assertNoTokenIssued(0);

        // Second attempt: same invitation token, different Google subject.
        $response = $this->googleCallback($state2, $cookie2);

        $response->assertStatus(409);
        $this->assertSame(1, User::where('email', 'reuse@example.com')->count());
        $this->assertSame(1, GoogleOAuthCode::count());
        $this->assertNoTokenIssued(0);
    }

    public function test_existing_account_is_linked_by_verified_email_without_changing_business_or_role(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $originalBusinessId = $admin->business_id;
        $originalRoleId = $admin->role_id;
        $this->assertNull($admin->google_id);

        [$state, $cookie] = $this->beginFlow();
        $this->mockGoogleUser(['id' => 'sub-dara', 'email' => 'Dara@SBS.com']);

        $response = $this->googleCallback($state, $cookie);

        $response->assertOk()
            ->assertJsonPath('data.user.id', $admin->id)
            ->assertJsonPath('data.user.business_id', $originalBusinessId);

        $fresh = $admin->fresh();
        $this->assertSame('sub-dara', $fresh->google_id);
        $this->assertSame($originalBusinessId, $fresh->business_id);
        $this->assertSame($originalRoleId, $fresh->role_id);
        $this->assertNotEmpty($response->json('data.code'));
        $this->assertAuthorizationCodeIssuedFor($fresh, (string) $response->json('data.code'));
        $this->assertNoTokenIssued(0);
    }

    public function test_existing_account_resolved_by_google_id_despite_email_change(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $admin->forceFill(['google_id' => 'sub-stable'])->save();

        [$state, $cookie] = $this->beginFlow();
        $this->mockGoogleUser(['id' => 'sub-stable', 'email' => 'changed@newdomain.com']);

        $this->googleCallback($state, $cookie)
            ->assertOk()
            ->assertJsonPath('data.user.id', $admin->id);
    }

    public function test_google_id_conflict_is_rejected(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $admin->forceFill(['google_id' => 'sub-owner'])->save();

        [$state, $cookie] = $this->beginFlow();
        $this->mockGoogleUser(['id' => 'sub-intruder', 'email' => 'dara@sbs.com']);

        $response = $this->googleCallback($state, $cookie);

        $response->assertStatus(409);
        $this->assertEmpty($response->json('data.token'));
        $this->assertSame('sub-owner', $admin->fresh()->google_id);
        $this->assertNoTokenIssued(0);
    }

    public function test_inactive_user_is_rejected(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');

        $inactive = User::create([
            'name' => 'Inactive User',
            'email' => 'inactive@example.com',
            'password' => 'password123',
            'business_id' => $admin->business_id,
            'role_id' => $role->id,
            'status' => 'inactive',
        ]);
        $inactive->forceFill(['google_id' => 'sub-inactive'])->save();

        [$state, $cookie] = $this->beginFlow();
        $this->mockGoogleUser(['id' => 'sub-inactive', 'email' => 'inactive@example.com']);

        $response = $this->googleCallback($state, $cookie);

        $response->assertStatus(403);
        $this->assertEmpty($response->json('data.token'));
        $this->assertNoTokenIssued(0);
        $this->assertNoAuthorizationCodeIssued();
    }

    public function test_missing_state_is_rejected(): void
    {
        $this->mockGoogleUser([]);

        $response = $this->getJson('/api/v1/auth/google/callback?code=test-code');

        $response->assertStatus(422);
        $this->assertNoTokenIssued(0);
    }

    public function test_tampered_state_is_rejected(): void
    {
        [$state, $cookie] = $this->beginFlow();
        $this->mockGoogleUser([]);

        $tampered = substr($state, 0, -4) . 'AAAA';

        $response = $this->googleCallback($tampered, $cookie);

        $response->assertStatus(422);
        $this->assertNoTokenIssued(0);
    }

    public function test_state_cookie_mismatch_is_rejected(): void
    {
        [$state] = $this->beginFlow();
        $this->mockGoogleUser([]);

        $response = $this->googleCallback($state, 'not-the-initiating-nonce');

        $response->assertStatus(422);
        $this->assertNoTokenIssued(0);
    }

    public function test_replayed_state_is_rejected(): void
    {
        $existing = $this->userByEmail('dara@sbs.com');

        [$state, $cookie] = $this->beginFlow();
        $this->mockGoogleUser(['id' => 'sub-dara', 'email' => 'dara@sbs.com']);

        $this->googleCallback($state, $cookie)
            ->assertOk()
            ->assertJsonPath('data.user.id', $existing->id);

        $this->assertNoTokenIssued(0);
        $this->assertSame(1, GoogleOAuthCode::count());

        // Same state + cookie a second time: single-use consumption rejects it.
        $response = $this->googleCallback($state, $cookie);

        $response->assertStatus(422);
        $this->assertNoTokenIssued(0);
        $this->assertSame(1, GoogleOAuthCode::count());
    }

    public function test_expired_state_is_rejected(): void
    {
        [$state, $cookie] = $this->beginFlow();
        $this->mockGoogleUser(['id' => 'sub-dara', 'email' => 'dara@sbs.com']);

        // Simulate TTL expiry/eviction of the server-side state entry.
        Cache::flush();

        $response = $this->googleCallback($state, $cookie);

        $response->assertStatus(422);
        $this->assertNoTokenIssued(0);
    }

    public function test_google_id_assignment_failure_rolls_back_invitation_redemption(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');
        $token = $this->createInvitationToken($admin, $role->id, 'atomic@example.com');

        [$state, $cookie] = $this->beginFlow($token);
        $this->mockGoogleUser([
            'id' => str_repeat('a', 300),
            'email' => 'atomic@example.com',
        ]);

        $response = $this->googleCallback($state, $cookie);

        $response->assertStatus(500);
        $this->assertDatabaseMissing('users', ['email' => 'atomic@example.com']);

        $invitation = UserInvitation::withoutGlobalScopes()
            ->where('token_hash', hash('sha256', $token))
            ->firstOrFail();
        $this->assertNull($invitation->accepted_at);
        $this->assertNoTokenIssued(0);
    }

    public function test_inactive_account_matched_by_email_is_not_linked(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');

        $inactive = User::create([
            'name' => 'Inactive Link User',
            'email' => 'inactive-link@example.com',
            'password' => 'password123',
            'business_id' => $admin->business_id,
            'role_id' => $role->id,
            'status' => 'inactive',
        ]);
        $this->assertNull($inactive->google_id);

        [$state, $cookie] = $this->beginFlow();
        $this->mockGoogleUser([
            'id' => 'sub-inactive-link',
            'email' => 'inactive-link@example.com',
        ]);

        $response = $this->googleCallback($state, $cookie);

        $response->assertStatus(403);
        $this->assertNull($inactive->fresh()->google_id);
        $this->assertNoTokenIssued(0);
    }

    public function test_html_callback_redirects_with_one_time_code_instead_of_access_token(): void
    {
        $existing = $this->userByEmail('dara@sbs.com');

        [$state, $cookie] = $this->beginFlow();
        $this->mockGoogleUser(['id' => 'sub-html-code', 'email' => 'dara@sbs.com']);

        $response = $this->googleCallbackHtml($state, $cookie);

        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringContainsString('/#/auth/google/callback?code=', $location);
        $this->assertStringNotContainsString('token=', $location);

        $fragment = (string) parse_url($location, PHP_URL_FRAGMENT);
        $query = [];
        parse_str((string) substr($fragment, strpos($fragment, '?') + 1), $query);
        $this->assertNotEmpty($query['code'] ?? null);

        $this->assertAuthorizationCodeIssuedFor($existing, (string) $query['code']);
        $this->assertNoTokenIssued(0);
        $this->assertStateCookieCleared($response);
    }

    public function test_successful_callback_clears_state_cookie(): void
    {
        [$state, $cookie] = $this->beginFlow();
        $this->mockGoogleUser(['id' => 'sub-cookie-success', 'email' => 'dara@sbs.com']);

        $response = $this->googleCallback($state, $cookie);

        $response->assertOk();
        $this->assertStateCookieCleared($response);
    }

    public function test_failed_callback_clears_state_cookie(): void
    {
        [$state, $cookie] = $this->beginFlow();
        $this->mockGoogleUser(['id' => 'sub-cookie-failure', 'email' => 'brand-new@example.com']);

        $response = $this->googleCallback($state, $cookie);

        $response->assertStatus(422)
            ->assertJsonPath('error', 'invitation_required');
        $this->assertStateCookieCleared($response);
        $this->assertNoTokenIssued(0);
    }

    public function test_authorization_code_exchange_returns_token_for_bound_user_and_authenticates_me(): void
    {
        $existing = $this->userByEmail('dara@sbs.com');
        $code = $this->issueCodeForExistingUser($existing, 'sub-exchange-success');
        $record = $this->assertAuthorizationCodeIssuedFor($existing, $code);
        $this->assertNoTokenIssued(0);

        $response = $this->exchangeGoogleCode($code);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.id', $existing->id);
        $token = (string) $response->json('data.token');
        $this->assertNotEmpty($token);
        $this->assertStringNotContainsString($code, $response->getContent());
        $this->assertStringNotContainsString(hash('sha256', $code), $response->getContent());

        $this->assertNotNull($record->fresh()->redeemed_at);
        $this->assertNoTokenIssued(1);

        $accessToken = PersonalAccessToken::firstOrFail();
        $this->assertSame($existing->id, $accessToken->tokenable_id);
        $this->assertSame('google-auth', $accessToken->name);

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $existing->id);
    }

    public function test_authorization_code_replay_returns_401_and_issues_no_second_token(): void
    {
        $existing = $this->userByEmail('dara@sbs.com');
        $code = $this->issueCodeForExistingUser($existing, 'sub-exchange-replay');

        $this->exchangeGoogleCode($code)->assertOk();
        $this->assertNoTokenIssued(1);

        $this->exchangeGoogleCode($code)
            ->assertStatus(401)
            ->assertJsonPath('error', 'invalid_or_expired_code');

        $this->assertNoTokenIssued(1);
    }

    public function test_unknown_and_tampered_codes_return_401_without_burning_valid_code(): void
    {
        $existing = $this->userByEmail('dara@sbs.com');
        $code = $this->issueCodeForExistingUser($existing, 'sub-exchange-tamper');
        $record = $this->assertAuthorizationCodeIssuedFor($existing, $code);

        $this->exchangeGoogleCode(str_repeat('x', 64))
            ->assertStatus(401)
            ->assertJsonPath('error', 'invalid_or_expired_code');

        $tampered = substr($code, 0, -1) . (substr($code, -1) === 'a' ? 'b' : 'a');
        $this->exchangeGoogleCode($tampered)
            ->assertStatus(401)
            ->assertJsonPath('error', 'invalid_or_expired_code');

        $this->assertNull($record->fresh()->redeemed_at);
        $this->assertNoTokenIssued(0);

        $this->exchangeGoogleCode($code)->assertOk();
        $this->assertNoTokenIssued(1);
    }

    public function test_expired_authorization_code_returns_401(): void
    {
        $existing = $this->userByEmail('dara@sbs.com');
        $code = $this->issueCodeForExistingUser($existing, 'sub-exchange-expired');
        $record = $this->assertAuthorizationCodeIssuedFor($existing, $code);

        $record->forceFill(['expires_at' => now()->subSecond()])->save();

        $this->exchangeGoogleCode($code)
            ->assertStatus(401)
            ->assertJsonPath('error', 'invalid_or_expired_code');

        $this->assertNull($record->fresh()->redeemed_at);
        $this->assertNoTokenIssued(0);
    }

    public function test_missing_and_oversized_exchange_input_are_rejected_safely(): void
    {
        $this->exchangeGoogleCode(null)
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');

        $this->exchangeGoogleCode('')
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');

        $this->exchangeGoogleCode(str_repeat('a', 129))
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');

        $this->assertNoTokenIssued(0);
        $this->assertNoAuthorizationCodeIssued();
    }

    public function test_inactive_user_exchange_returns_403_and_code_remains_redeemed(): void
    {
        $existing = $this->userByEmail('dara@sbs.com');
        $code = $this->issueCodeForExistingUser($existing, 'sub-exchange-inactive');
        $record = $this->assertAuthorizationCodeIssuedFor($existing, $code);

        $existing->forceFill(['status' => 'inactive'])->save();

        $this->exchangeGoogleCode($code)
            ->assertStatus(403)
            ->assertJsonPath('error', 'account_inactive');

        $this->assertNotNull($record->fresh()->redeemed_at);
        $this->assertNoTokenIssued(0);
    }

    public function test_failed_token_creation_rolls_back_code_redemption(): void
    {
        $existing = $this->userByEmail('dara@sbs.com');
        $code = $this->issueCodeForExistingUser($existing, 'sub-exchange-rollback');
        $record = $this->assertAuthorizationCodeIssuedFor($existing, $code);

        PersonalAccessToken::creating(function () {
            throw new \RuntimeException('Forced token creation failure');
        });

        $this->exchangeGoogleCode($code)->assertStatus(500);

        $this->assertNull($record->fresh()->redeemed_at);
        $this->assertNoTokenIssued(0);
    }
}
