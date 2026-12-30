<?php

namespace Tests\Feature;

use App\Contracts\BakongAccountVerifier;
use App\Models\Business;
use Illuminate\Http\Client\ConnectionException;
use Mockery;
use Tests\TestCase;

class BakongAccountVerificationTest extends TestCase
{
    public function test_admin_can_verify_bakong_account(): void
    {
        // Use a normal Admin, not Super Admin.
        $user = $this->actingAsRole('dara@sbs.com');
        $business = $user->business;

        $business->update([
            'bakong_account_id' => 'MOCK-VERIFIED-001',
        ]);

        $verifier = Mockery::mock(BakongAccountVerifier::class);

        $verifier->shouldReceive('verifyAccount')
            ->once()
            ->with('MOCK-VERIFIED-001')
            ->andReturn([
                'status' => 'verified',
                'message' => 'Mock verification succeeded.',
            ]);

        $this->app->instance(
            BakongAccountVerifier::class,
            $verifier
        );

        $this->postJson('/api/v1/settings/bakong/verify')
            ->assertOk()
            ->assertJsonPath('data.status', 'verified');

        $business->refresh();

        $this->assertSame(
            'verified',
            $business->bakong_verification_status
        );

        $this->assertNotNull($business->bakong_verified_at);
    }

    public function test_not_found_account_resets_verification_status(): void
    {
        $user = $this->actingAsRole('sokha@sbs.com');
        $business = $user->business;

        $business->forceFill([
            'bakong_account_id' => 'MOCK-NOT-FOUND-001',
            'bakong_verification_status' => 'verified',
            'bakong_verified_at' => now()->subDay(),
        ])->save();

        $verifier = Mockery::mock(BakongAccountVerifier::class);

        $verifier->shouldReceive('verifyAccount')
            ->once()
            ->with('MOCK-NOT-FOUND-001')
            ->andReturn([
                'status' => 'not_found',
                'message' => 'Mock account was not found.',
            ]);

        $this->app->instance(
            BakongAccountVerifier::class,
            $verifier
        );

        $this->postJson('/api/v1/settings/bakong/verify')
            ->assertOk()
            ->assertJsonPath('data.status', 'not_found');

        $business->refresh();

        $this->assertSame(
            'unverified',
            $business->bakong_verification_status
        );

        $this->assertNull($business->bakong_verified_at);
    }

    public function test_unavailable_service_does_not_change_verification_state(): void
    {
        $user = $this->actingAsRole('sokha@sbs.com');
        $business = $user->business;

        $originalVerifiedAt = now()->subDay();

        $business->forceFill([
            'bakong_account_id' => 'MOCK-UNAVAILABLE-001',
            'bakong_verification_status' => 'verified',
            'bakong_verified_at' => $originalVerifiedAt,
        ])->save();

        $verifier = Mockery::mock(BakongAccountVerifier::class);

        $verifier->shouldReceive('verifyAccount')
            ->once()
            ->with('MOCK-UNAVAILABLE-001')
            ->andReturn([
                'status' => 'unavailable',
                'message' => 'Mock verification service is unavailable.',
            ]);

        $this->app->instance(
            BakongAccountVerifier::class,
            $verifier
        );

        $this->postJson('/api/v1/settings/bakong/verify')
            ->assertOk()
            ->assertJsonPath('data.status', 'unavailable');

        $business->refresh();

        $this->assertSame(
            'verified',
            $business->bakong_verification_status
        );

        $this->assertSame(
            $originalVerifiedAt->format('Y-m-d H:i:s'),
            $business->bakong_verified_at->format('Y-m-d H:i:s')
        );
    }

    public function test_verification_fails_when_bakong_account_id_is_missing(): void
    {
        $user = $this->actingAsRole('sokha@sbs.com');

        $user->business->update([
            'bakong_account_id' => null,
        ]);

        $verifier = Mockery::mock(BakongAccountVerifier::class);

        $verifier->shouldNotReceive('verifyAccount');

        $this->app->instance(
            BakongAccountVerifier::class,
            $verifier
        );

        $this->postJson('/api/v1/settings/bakong/verify')
            ->assertStatus(422)
            ->assertJsonPath(
                'message',
                'Bakong merchant account ID is required.'
            );
    }

    public function test_user_without_bakong_update_permission_cannot_verify_account(): void
    {
        $user = $this->actingAsRole('vanna@sbs.com');

        $user->business->update([
            'bakong_account_id' => 'MOCK-VERIFIED-002',
        ]);

        $verifier = Mockery::mock(BakongAccountVerifier::class);

        $verifier->shouldNotReceive('verifyAccount');

        $this->app->instance(
            BakongAccountVerifier::class,
            $verifier
        );

        $this->postJson('/api/v1/settings/bakong/verify')
            ->assertForbidden();
    }

    public function test_changing_bakong_account_id_resets_verification(): void
    {
        $user = $this->actingAsRole('sokha@sbs.com');
        $business = $user->business;

        $business->forceFill([
            'bakong_account_id' => 'OLD-MOCK-ACCOUNT',
            'bakong_verification_status' => 'verified',
            'bakong_verified_at' => now()->subDay(),
        ])->save();

        $this->putJson('/api/v1/settings', [
            'bakong_account_id' => 'NEW-MOCK-ACCOUNT',
        ])->assertOk();

        $business->refresh();

        $this->assertSame(
            'NEW-MOCK-ACCOUNT',
            $business->bakong_account_id
        );

        $this->assertSame(
            'unverified',
            $business->bakong_verification_status
        );

        $this->assertNull($business->bakong_verified_at);

        $this->assertSame(
            2,
            (int) $business->bakong_account_revision
        );
    }

    public function test_stale_verification_result_does_not_verify_changed_account(): void
    {
        $user = $this->actingAsRole('sokha@sbs.com');
        $business = $user->business;

        $business->forceFill([
            'bakong_account_id' => 'OLD-MOCK-ACCOUNT',
            'bakong_verification_status' => 'unverified',
            'bakong_verified_at' => null,
        ])->save();

        $verifier = Mockery::mock(BakongAccountVerifier::class);

        $verifier->shouldReceive('verifyAccount')
            ->once()
            ->with('OLD-MOCK-ACCOUNT')
            ->andReturnUsing(function () use ($business) {
                // Simulate another request changing the account
                // while the old account is being verified.
                Business::query()
                    ->whereKey($business->getKey())
                    ->update([
                        'bakong_account_id' => 'NEW-MOCK-ACCOUNT',
                    ]);

                return [
                    'status' => 'verified',
                    'message' => 'Mock verification succeeded.',
                ];
            });

        $this->app->instance(
            BakongAccountVerifier::class,
            $verifier
        );

        $this->postJson('/api/v1/settings/bakong/verify')
            ->assertOk()
            ->assertJsonPath('data.status', 'stale');

        $business->refresh();

        $this->assertSame(
            'NEW-MOCK-ACCOUNT',
            $business->bakong_account_id
        );

        $this->assertSame(
            'unverified',
            $business->bakong_verification_status
        );

        $this->assertNull($business->bakong_verified_at);
    }

    public function test_stale_verification_result_does_not_verify_account_changed_away_and_back(): void
    {
        $user = $this->actingAsRole('sokha@sbs.com');
        $business = $user->business;

        $business->forceFill([
            'bakong_account_id' => 'OLD-MOCK-ACCOUNT',
            'bakong_verification_status' => 'unverified',
            'bakong_verified_at' => null,
        ])->save();

        Business::query()
            ->whereKey($business->getKey())
            ->update([
                'bakong_account_revision' => 0,
            ]);

        $verifier = Mockery::mock(BakongAccountVerifier::class);

        $verifier->shouldReceive('verifyAccount')
            ->once()
            ->with('OLD-MOCK-ACCOUNT')
            ->andReturnUsing(function () {
                $this->putJson('/api/v1/settings', [
                    'bakong_account_id' => 'NEW-MOCK-ACCOUNT',
                ])->assertOk();

                $this->putJson('/api/v1/settings', [
                    'bakong_account_id' => 'OLD-MOCK-ACCOUNT',
                ])->assertOk();

                return [
                    'status' => 'verified',
                    'message' => 'Mock verification succeeded.',
                ];
            });

        $this->app->instance(
            BakongAccountVerifier::class,
            $verifier
        );

        $this->postJson('/api/v1/settings/bakong/verify')
            ->assertOk()
            ->assertJsonPath('data.status', 'stale');

        $business->refresh();

        $this->assertSame(
            'OLD-MOCK-ACCOUNT',
            $business->bakong_account_id
        );

        $this->assertSame(
            2,
            (int) $business->bakong_account_revision
        );

        $this->assertSame(
            'unverified',
            $business->bakong_verification_status
        );

        $this->assertNull($business->bakong_verified_at);
    }

    /**
     * @dataProvider providerConnectionFailures
     */
    public function test_provider_connection_or_timeout_exception_preserves_verification_state(
        string $message
    ): void {
        $user = $this->actingAsRole('sokha@sbs.com');
        $business = $user->business;
        $originalVerifiedAt = now()->subDay();

        $business->forceFill([
            'bakong_account_id' => 'MOCK-CONNECTION-001',
            'bakong_verification_status' => 'verified',
            'bakong_verified_at' => $originalVerifiedAt,
        ])->save();

        $verifier = Mockery::mock(BakongAccountVerifier::class);

        $verifier->shouldReceive('verifyAccount')
            ->once()
            ->with('MOCK-CONNECTION-001')
            ->andThrow(new ConnectionException($message));

        $this->app->instance(
            BakongAccountVerifier::class,
            $verifier
        );

        $this->postJson('/api/v1/settings/bakong/verify')
            ->assertOk()
            ->assertJsonPath('data.status', 'unavailable');

        $business->refresh();

        $this->assertSame(
            'verified',
            $business->bakong_verification_status
        );

        $this->assertSame(
            $originalVerifiedAt->format('Y-m-d H:i:s'),
            $business->bakong_verified_at->format('Y-m-d H:i:s')
        );
    }

    public static function providerConnectionFailures(): array
    {
        return [
            'connection failure' => ['Simulated connection failure.'],
            'timeout failure' => ['Simulated timeout failure.'],
        ];
    }
}
