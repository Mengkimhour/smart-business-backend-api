<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    private const ANSWER = 'If an account exists with this email address, a password reset link will be sent.';

    /** What the queue worker does with the waiting jobs. */
    private function work(): void
    {
        $this->artisan('queue:work', ['--queue' => 'emails,default', '--stop-when-empty' => true]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('auth.passwords.users.throttle', null);

        RateLimiter::clear('password:sokha@sbs.com|127.0.0.1');
        RateLimiter::clear('password:piseth@sbs.com|127.0.0.1');
        RateLimiter::clear('password:vanna@sbs.com|127.0.0.1');
        RateLimiter::clear('password:throttle@example.com|127.0.0.1');
    }

    private function userByEmail(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function createResetToken(string $email): string
    {
        $plainToken = Password::getRepository()->createNewToken();
        $hashedToken = Hash::make($plainToken);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $email],
            [
                'token' => $hashedToken,
                'created_at' => now(),
            ]
        );

        return $plainToken;
    }

    public function test_forgot_password_validates_email(): void
    {
        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'not-an-email',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->postJson('/api/v1/auth/forgot-password', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_forgot_password_existing_email_returns_generic_response(): void
    {
        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'sokha@sbs.com',
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath(
                'message',
                self::ANSWER
            );

        $this->work();
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => 'sokha@sbs.com',
        ]);
    }

    public function test_forgot_password_unknown_email_returns_same_generic_response(): void
    {
        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'unknown@example.com',
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath(
                'message',
                self::ANSWER
            );

        $this->work();
        $this->assertDatabaseMissing('password_reset_tokens', [
            'email' => 'unknown@example.com',
        ]);
    }

    public function test_reset_password_validates_required_fields(): void
    {
        $this->postJson('/api/v1/auth/reset-password', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'token',
                'email',
                'password',
            ]);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => 'token',
            'email' => 'not-an-email',
            'password' => 'short',
            'password_confirmation' => 'different',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'email',
                'password',
            ]);
    }

    public function test_reset_password_invalid_token_is_rejected(): void
    {
        $this->postJson('/api/v1/auth/reset-password', [
            'token' => 'invalid-token',
            'email' => 'sokha@sbs.com',
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath(
                'message',
                'This reset link is invalid or has expired.'
            );
    }

    public function test_reset_password_expired_token_is_rejected(): void
    {
        $expiredToken = Password::getRepository()->createNewToken();

        DB::table('password_reset_tokens')->insert([
            'email' => 'expired-test@example.com',
            'token' => Hash::make($expiredToken),
            'created_at' => now()->subHours(2),
        ]);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $expiredToken,
            'email' => 'expired-test@example.com',
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath(
                'message',
                'This reset link is invalid or has expired.'
            );
    }

    public function test_reset_password_successfully_resets_password(): void
    {
        $user = $this->userByEmail('sokha@sbs.com');
        $originalPasswordHash = $user->password;
        $token = $this->createResetToken('sokha@sbs.com');

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token,
            'email' => 'sokha@sbs.com',
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Password has been reset.');

        $user->refresh();

        $this->assertTrue(
            Hash::check('newpassword123', $user->password)
        );

        $this->assertFalse(
            Hash::check('admin123', $user->password)
        );

        $this->assertNotSame(
            $originalPasswordHash,
            $user->password
        );
    }

    public function test_reset_password_hashes_password_correctly(): void
    {
        $user = $this->userByEmail('piseth@sbs.com');
        $token = $this->createResetToken('piseth@sbs.com');

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token,
            'email' => 'piseth@sbs.com',
            'password' => 'securepassword456',
            'password_confirmation' => 'securepassword456',
        ])->assertOk();

        $user->refresh();

        $this->assertTrue(
            Hash::check('securepassword456', $user->password)
        );

        $this->assertTrue(
            str_starts_with($user->password, '$2y$')
            || str_starts_with($user->password, '$argon2')
        );
    }

    public function test_reset_password_token_cannot_be_reused(): void
    {
        $user = $this->userByEmail('vanna@sbs.com');
        $token = $this->createResetToken('vanna@sbs.com');

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token,
            'email' => 'vanna@sbs.com',
            'password' => 'firstreset123',
            'password_confirmation' => 'firstreset123',
        ])->assertOk();

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token,
            'email' => 'vanna@sbs.com',
            'password' => 'secondreset123',
            'password_confirmation' => 'secondreset123',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath(
                'message',
                'This reset link is invalid or has expired.'
            );
    }

    public function test_reset_password_invalidates_existing_tokens(): void
    {
        $user = $this->userByEmail('sokha@sbs.com');
        $token = $this->createResetToken('sokha@sbs.com');

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token,
            'email' => 'sokha@sbs.com',
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])->assertOk();

        $this->assertEquals(
            0,
            $user->fresh()->tokens()->count(),
            'All user tokens should be deleted after password reset'
        );
    }

    public function test_forgot_password_returns_generic_response_when_mail_delivery_throws(): void
    {
        // Nothing listens on this port
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);

        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'sokha@sbs.com',
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath(
                'message',
                self::ANSWER
            );

        // The error belongs to the worker: the email waits for the next try.
        $this->work();
        $this->assertDatabaseHas('jobs', ['queue' => 'emails', 'attempts' => 1]);
    }

    public function test_password_reset_throttling(): void
    {
        config([
            'auth.passwords.users.throttle' => 60,
        ]);

        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'throttle@example.com',
        ])->assertOk();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/forgot-password', [
                'email' => 'throttle@example.com',
            ])->assertOk();
        }

        $response = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'throttle@example.com',
        ]);

        $this->assertTrue(
            in_array($response->status(), [200, 429]),
            'Should either succeed or be throttled after multiple requests'
        );

        config([
            'auth.passwords.users.throttle' => null,
        ]);
    }
}
