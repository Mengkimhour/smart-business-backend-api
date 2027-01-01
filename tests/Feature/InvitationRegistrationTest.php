<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\UserInvitation;
use App\Services\InvitationService;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InvitationRegistrationTest extends TestCase
{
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

    private function createInvitationAs(User $creator, int $roleId, string $email): array
    {
        Sanctum::actingAs($creator, ['*']);

        $response = $this->postJson('/api/v1/auth/invitations', [
            'role_id' => $roleId,
            'email' => $email,
        ]);

        $response->assertCreated();

        return ['token' => $response->json('data.token'), 'email' => $email];
    }

    private function registerPayload(string $email, array $overrides = []): array
    {
        return array_merge([
            'name' => 'Invited User',
            'email' => $email,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ], $overrides);
    }

    public function test_registration_without_invitation_is_rejected(): void
    {
        $this->postJson('/api/v1/auth/register', $this->registerPayload('no-invite@example.com'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('invitation_token');

        $this->assertDatabaseMissing('users', ['email' => 'no-invite@example.com']);
    }

    public function test_invalid_invitation_token_is_rejected(): void
    {
        $this->postJson('/api/v1/auth/register', $this->registerPayload('invalid@example.com', [
            'invitation_token' => 'not-a-real-token',
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors('invitation_token');

        $this->assertDatabaseMissing('users', ['email' => 'invalid@example.com']);
    }

    public function test_expired_invitation_is_rejected(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');
        ['token' => $token, 'email' => $invitedEmail] = $this->createInvitationAs($admin, $role->id, 'expired-invite@example.com');

        // Expire the invitation
        UserInvitation::withoutGlobalScopes()
            ->where('token_hash', hash('sha256', $token))
            ->update(['expires_at' => now()->subMinute()]);

        $this->postJson('/api/v1/auth/register', $this->registerPayload($invitedEmail, [
            'invitation_token' => $token,
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors('invitation_token');

        $this->assertDatabaseMissing('users', ['email' => $invitedEmail]);
    }

    public function test_revoked_invitation_is_rejected(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');
        ['token' => $token, 'email' => $invitedEmail] = $this->createInvitationAs($admin, $role->id, 'revoked-invite@example.com');

        // Revoke the invitation
        Sanctum::actingAs($admin, ['*']);
        $invitation = UserInvitation::withoutGlobalScopes()
            ->where('token_hash', hash('sha256', $token))
            ->firstOrFail();
        $this->deleteJson("/api/v1/auth/invitations/{$invitation->id}")
            ->assertOk();

        $this->postJson('/api/v1/auth/register', $this->registerPayload($invitedEmail, [
            'invitation_token' => $token,
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors('invitation_token');

        $this->assertDatabaseMissing('users', ['email' => $invitedEmail]);
    }

    public function test_used_invitation_cannot_be_reused(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');
        ['token' => $token, 'email' => $invitedEmail] = $this->createInvitationAs($admin, $role->id, 'first-use@example.com');

        // First registration - should succeed
        $this->postJson('/api/v1/auth/register', $this->registerPayload($invitedEmail, [
            'invitation_token' => $token,
        ]))->assertCreated();

        // Second registration with same token - should fail
        $this->postJson('/api/v1/auth/register', $this->registerPayload('second-use@example.com', [
            'invitation_token' => $token,
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors('invitation_token');

        $this->assertSame(1, User::whereIn('email', [$invitedEmail, 'second-use@example.com'])->count());
    }

    public function test_email_mismatch_is_rejected(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');
        ['token' => $token] = $this->createInvitationAs($admin, $role->id, 'invited-mismatch@example.com');

        // Try to register with a different email than the invitation
        $this->postJson('/api/v1/auth/register', $this->registerPayload('different@example.com', [
            'invitation_token' => $token,
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors('invitation_token');

        $this->assertDatabaseMissing('users', ['email' => 'different@example.com']);
    }

    public function test_valid_invitation_creates_user_in_correct_business(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');
        ['token' => $token, 'email' => $invitedEmail] = $this->createInvitationAs($admin, $role->id, 'invited@example.com');

        $response = $this->postJson('/api/v1/auth/register', $this->registerPayload($invitedEmail, [
            'invitation_token' => $token,
        ]));

        $response->assertCreated()
            ->assertJsonPath('data.user.business_id', $admin->business_id)
            ->assertJsonPath('data.user.role.id', $role->id);

        $this->assertDatabaseHas('users', [
            'email' => $invitedEmail,
            'business_id' => $admin->business_id,
            'role_id' => $role->id,
            'branch_id' => $admin->branch_id, // the branch of the person who invited, because none was chosen
        ]);
    }

    public function test_valid_invitation_assigns_correct_authorized_role(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $managerRole = $this->roleBySlug($admin->business_id, 'manager');
        $salesRole = $this->roleBySlug($admin->business_id, 'sales');
        $accountantRole = $this->roleBySlug($admin->business_id, 'accountant');

        foreach (['manager', 'sales', 'accountant'] as $slug) {
            $role = $this->roleBySlug($admin->business_id, $slug);
            $email = "invited-{$slug}-".uniqid().'@example.com';
            ['token' => $token] = $this->createInvitationAs($admin, $role->id, $email);

            $this->postJson('/api/v1/auth/register', $this->registerPayload($email, [
                'invitation_token' => $token,
            ]))->assertCreated()
                ->assertJsonPath('data.user.role.id', $role->id);
        }
    }

    public function test_client_supplied_business_id_is_ignored(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');
        ['token' => $token, 'email' => $invitedEmail] = $this->createInvitationAs($admin, $role->id, 'override-business@example.com');

        $foreignBusiness = Business::create(['name' => 'Foreign Business']);

        $this->postJson('/api/v1/auth/register', $this->registerPayload($invitedEmail, [
            'invitation_token' => $token,
            'business_id' => $foreignBusiness->id,
        ]))->assertCreated();

        $this->assertDatabaseHas('users', [
            'email' => $invitedEmail,
            'business_id' => $admin->business_id,
        ]);
        $this->assertDatabaseMissing('users', [
            'email' => $invitedEmail,
            'business_id' => $foreignBusiness->id,
        ]);
    }

    public function test_client_supplied_role_id_is_ignored(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $salesRole = $this->roleBySlug($admin->business_id, 'sales');
        $managerRole = $this->roleBySlug($admin->business_id, 'manager');
        ['token' => $token, 'email' => $invitedEmail] = $this->createInvitationAs($admin, $salesRole->id, 'override-role@example.com');

        $this->postJson('/api/v1/auth/register', $this->registerPayload($invitedEmail, [
            'invitation_token' => $token,
            'role_id' => $managerRole->id,
        ]))->assertCreated();

        $this->assertDatabaseHas('users', [
            'email' => $invitedEmail,
            'role_id' => $salesRole->id,
        ]);
        $this->assertDatabaseMissing('users', [
            'email' => $invitedEmail,
            'role_id' => $managerRole->id,
        ]);
    }

    public function test_admin_cannot_create_invitation_for_another_business(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');

        $foreignBusiness = Business::create(['name' => 'Foreign Business']);
        $foreignRole = Role::create([
            'business_id' => $foreignBusiness->id,
            'name' => 'Foreign Sales',
            'slug' => 'foreign_sales',
            'is_system' => false,
        ]);

        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/v1/auth/invitations', [
            'email' => 'foreign@example.com',
            'role_id' => $foreignRole->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('role_id');

        $this->assertDatabaseMissing('user_invitations', ['role_id' => $foreignRole->id]);
    }

    public function test_admin_cannot_invite_with_another_business_role(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');

        $foreignBusiness = Business::create(['name' => 'Foreign Business']);
        $foreignRole = Role::create([
            'business_id' => $foreignBusiness->id,
            'name' => 'Foreign Sales',
            'slug' => 'foreign_sales',
            'is_system' => false,
        ]);

        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/v1/auth/invitations', [
            'email' => 'foreign-role@example.com',
            'role_id' => $foreignRole->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('role_id');
    }

    public function test_admin_cannot_invite_super_admin_role(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $superAdminRole = $this->roleBySlug($admin->business_id, 'super_admin');

        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/v1/auth/invitations', [
            'email' => 'super-admin-invite@example.com',
            'role_id' => $superAdminRole->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('role_id');

        $this->assertDatabaseMissing('user_invitations', ['role_id' => $superAdminRole->id]);
    }

    public function test_admin_cannot_invite_admin_role(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $adminRole = $this->roleBySlug($admin->business_id, 'admin');

        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/v1/auth/invitations', [
            'email' => 'admin-invite@example.com',
            'role_id' => $adminRole->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('role_id');

        $this->assertDatabaseMissing('user_invitations', ['role_id' => $adminRole->id]);
    }

    public function test_unauthorized_user_cannot_create_invitation(): void
    {
        $salesUser = $this->userByEmail('piseth@sbs.com');
        $role = $this->roleBySlug($salesUser->business_id, 'sales');

        Sanctum::actingAs($salesUser, ['*']);

        $this->postJson('/api/v1/auth/invitations', [
            'email' => 'unauthorized@example.com',
            'role_id' => $role->id,
        ])->assertForbidden();

        $this->assertDatabaseMissing('user_invitations', ['role_id' => $role->id]);
    }

    public function test_unauthorized_user_cannot_revoke_invitation(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');
        ['token' => $token] = $this->createInvitationAs($admin, $role->id, 'revoke-unauthorized@example.com');

        $invitation = UserInvitation::withoutGlobalScopes()
            ->where('token_hash', hash('sha256', $token))
            ->firstOrFail();

        $salesUser = $this->userByEmail('piseth@sbs.com');
        Sanctum::actingAs($salesUser, ['*']);

        $this->deleteJson("/api/v1/auth/invitations/{$invitation->id}")
            ->assertForbidden();
    }

    public function test_admin_can_revoke_own_invitation(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');
        ['token' => $token] = $this->createInvitationAs($admin, $role->id, 'revoke-own@example.com');

        $invitation = UserInvitation::withoutGlobalScopes()
            ->where('token_hash', hash('sha256', $token))
            ->firstOrFail();

        Sanctum::actingAs($admin, ['*']);
        $this->deleteJson("/api/v1/auth/invitations/{$invitation->id}")
            ->assertOk();

        $this->assertNotNull($invitation->fresh()->revoked_at);
    }

    public function test_admin_can_list_invitations(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $salesRole = $this->roleBySlug($admin->business_id, 'sales');
        $managerRole = $this->roleBySlug($admin->business_id, 'manager');

        Sanctum::actingAs($admin, ['*']);

        $response1 = $this->postJson('/api/v1/auth/invitations', [
            'email' => 'invite1@example.com',
            'role_id' => $salesRole->id,
        ])->assertCreated();

        $response2 = $this->postJson('/api/v1/auth/invitations', [
            'email' => 'invite2@example.com',
            'role_id' => $managerRole->id,
        ])->assertCreated();

        $invitation1Id = $response1->json('data.invitation.id');
        $invitation2Id = $response2->json('data.invitation.id');

        $response = $this->getJson('/api/v1/auth/invitations');
        $response->assertOk()
            ->assertJsonPath('data.invitations.0.id', $invitation2Id)
            ->assertJsonPath('data.invitations.1.id', $invitation1Id);

        $invitations = $response->json('data.invitations');
        $this->assertCount(2, $invitations);
    }

    public function test_sequential_duplicate_redemption_with_same_token_is_rejected(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');
        ['token' => $token, 'email' => $invitedEmail] = $this->createInvitationAs($admin, $role->id, 'duplicate-invite@example.com');

        // NOTE: these are two SEQUENTIAL requests in a single process, not a
        // true parallel race. This verifies one-time redemption at the API
        // level only; it does not prove parallel race-condition protection
        // (that relies on the row lock in InvitationService::redeemInvitation).
        $response1 = $this->postJson('/api/v1/auth/register', $this->registerPayload($invitedEmail, [
            'invitation_token' => $token,
        ]));

        $response2 = $this->postJson('/api/v1/auth/register', $this->registerPayload($invitedEmail, [
            'invitation_token' => $token,
        ]));

        $created = 0;
        if ($response1->status() === 201) {
            $created++;
        }
        if ($response2->status() === 201) {
            $created++;
        }

        // Only one should succeed
        $this->assertSame(1, $created);
        $this->assertSame(1, User::where('email', $invitedEmail)->count());
    }

    public function test_invitation_role_normalization_rejects_super_admin_variations(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');

        $variations = [
            'SUPER_ADMIN',
            'Super_Admin',
            'super-admin',
            'ADMIN',
            'Admin',
            'admin',
        ];

        foreach ($variations as $slug) {
            // Create a fresh business for each test to avoid unique constraint issues
            $testBusiness = Business::create(['name' => 'Test Business '.uniqid(), 'currency' => 'USD']);
            $testBranch = Branch::create([
                'business_id' => $testBusiness->id,
                'name' => 'Test Branch',
                'code' => 'TB-'.uniqid(),
                'status' => 'active',
            ]);
            $adminRole = Role::create([
                'business_id' => $testBusiness->id,
                'name' => 'Test Admin',
                'slug' => 'admin',
                'is_system' => false,
            ]);
            $adminRole->permissions()->sync(
                Permission::whereIn('name', ['invitations.create', 'users.create'])->pluck('id')
            );
            $testAdmin = User::create([
                'business_id' => $testBusiness->id,
                'branch_id' => $testBranch->id,
                'role_id' => $adminRole->id,
                'name' => 'Test Admin User',
                'email' => 'test-admin-'.uniqid().'@example.com',
                'password' => bcrypt('password123'),
                'status' => 'active',
            ]);

            // Reuse the admin role for the exact 'admin' variation to avoid
            // violating the (business_id, slug) unique constraint.
            $role = $slug === 'admin'
                ? $adminRole
                : Role::create([
                    'business_id' => $testBusiness->id,
                    'name' => ucfirst($slug),
                    'slug' => $slug,
                    'is_system' => false,
                ]);

            Sanctum::actingAs($testAdmin, ['*']);

            $this->postJson('/api/v1/auth/invitations', [
                'email' => 'privileged-invite-'.uniqid().'@example.com',
                'role_id' => $role->id,
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('role_id');
        }
    }

    public function test_service_redemption_rejects_email_mismatch(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');
        ['token' => $token] = $this->createInvitationAs($admin, $role->id, 'service-mismatch@example.com');

        $invitation = UserInvitation::withoutGlobalScopes()
            ->where('token_hash', hash('sha256', $token))
            ->firstOrFail();

        try {
            app(InvitationService::class)->redeemInvitation($invitation, [
                'name' => 'Mismatch User',
                'email' => 'someone-else@example.com',
                'password' => 'password123',
            ]);
            $this->fail('Expected ValidationException for email mismatch.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('invitation_token', $e->errors());
        }

        $this->assertDatabaseMissing('users', ['email' => 'someone-else@example.com']);
        $this->assertNull($invitation->fresh()->accepted_at);
    }

    public function test_redemption_rejected_when_role_becomes_privileged(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');

        $customRole = Role::create([
            'business_id' => $admin->business_id,
            'name' => 'Custom Sales',
            'slug' => 'custom_sales',
            'is_system' => false,
        ]);

        ['token' => $token, 'email' => $invitedEmail] = $this->createInvitationAs($admin, $customRole->id, 'promoted-role@example.com');

        // Role becomes privileged after invitation creation. The hyphenated
        // variant avoids the (business_id, slug) unique constraint against
        // the seeded super_admin role while still normalizing to it.
        Role::withoutGlobalScopes()->whereKey($customRole->id)->update(['slug' => 'super-admin']);

        $this->postJson('/api/v1/auth/register', $this->registerPayload($invitedEmail, [
            'invitation_token' => $token,
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors('invitation_token');

        $this->assertDatabaseMissing('users', ['email' => $invitedEmail]);
    }

    public function test_redemption_rejected_when_role_leaves_business(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');

        $customRole = Role::create([
            'business_id' => $admin->business_id,
            'name' => 'Custom Sales Moved',
            'slug' => 'custom_sales_moved',
            'is_system' => false,
        ]);

        ['token' => $token, 'email' => $invitedEmail] = $this->createInvitationAs($admin, $customRole->id, 'moved-role@example.com');

        $foreignBusiness = Business::create(['name' => 'Foreign Business']);
        Role::withoutGlobalScopes()->whereKey($customRole->id)->update(['business_id' => $foreignBusiness->id]);

        $this->postJson('/api/v1/auth/register', $this->registerPayload($invitedEmail, [
            'invitation_token' => $token,
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors('invitation_token');

        $this->assertDatabaseMissing('users', ['email' => $invitedEmail]);
    }

    public function test_accepted_invitation_cannot_be_revoked(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');
        ['token' => $token, 'email' => $invitedEmail] = $this->createInvitationAs($admin, $role->id, 'accepted-revoke@example.com');

        $this->postJson('/api/v1/auth/register', $this->registerPayload($invitedEmail, [
            'invitation_token' => $token,
        ]))->assertCreated();

        $invitation = UserInvitation::withoutGlobalScopes()
            ->where('token_hash', hash('sha256', $token))
            ->firstOrFail();

        Sanctum::actingAs($admin, ['*']);
        $this->deleteJson("/api/v1/auth/invitations/{$invitation->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('invitation_id');
    }

    public function test_revoking_already_revoked_invitation_is_rejected(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');
        ['token' => $token] = $this->createInvitationAs($admin, $role->id, 'double-revoke@example.com');

        $invitation = UserInvitation::withoutGlobalScopes()
            ->where('token_hash', hash('sha256', $token))
            ->firstOrFail();

        Sanctum::actingAs($admin, ['*']);
        $this->deleteJson("/api/v1/auth/invitations/{$invitation->id}")
            ->assertOk();

        $this->deleteJson("/api/v1/auth/invitations/{$invitation->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('invitation_id');
    }

    public function test_registration_email_matching_is_case_insensitive(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');
        ['token' => $token] = $this->createInvitationAs($admin, $role->id, 'CaseInsensitive@Example.com');

        // Invitation email is stored normalized (lowercased/trimmed).
        $this->assertDatabaseHas('user_invitations', [
            'token_hash' => hash('sha256', $token),
            'email' => 'caseinsensitive@example.com',
        ]);

        // Registration with a different letter casing still matches.
        $this->postJson('/api/v1/auth/register', $this->registerPayload('CASEINSENSITIVE@example.com', [
            'invitation_token' => $token,
        ]))->assertCreated()
            ->assertJsonPath('data.user.email', 'caseinsensitive@example.com');

        $this->assertDatabaseHas('users', ['email' => 'caseinsensitive@example.com']);
    }

    public function test_service_redemption_trims_supplied_email_whitespace(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');
        ['token' => $token] = $this->createInvitationAs($admin, $role->id, 'trimmed@example.com');

        $invitation = UserInvitation::withoutGlobalScopes()
            ->where('token_hash', hash('sha256', $token))
            ->firstOrFail();

        // API validation rejects padded emails, so whitespace tolerance is
        // verified at the service layer where normalization is applied.
        $user = app(InvitationService::class)->redeemInvitation($invitation, [
            'name' => 'Trimmed User',
            'email' => '  TRIMMED@example.com  ',
            'password' => 'password123',
        ]);

        $this->assertSame('trimmed@example.com', $user->email);
        $this->assertDatabaseHas('users', ['email' => 'trimmed@example.com']);
        $this->assertNotNull($invitation->fresh()->accepted_at);
    }

    public function test_legacy_pending_invitation_blocks_duplicate_pending_invitation(): void
    {
        $admin = $this->userByEmail('dara@sbs.com');
        $role = $this->roleBySlug($admin->business_id, 'sales');

        // Legacy pending invitation stored with mixed case + surrounding
        // whitespace (bypasses service normalization, as pre-hardening rows may).
        UserInvitation::withoutGlobalScopes()->create([
            'business_id' => $admin->business_id,
            'email' => '  LegacyCase@Example.com  ',
            'role_id' => $role->id,
            'token_hash' => hash('sha256', 'legacy-token-'.uniqid()),
            'expires_at' => now()->addDays(7),
            'invited_by' => $admin->id,
        ]);

        Sanctum::actingAs($admin, ['*']);

        // Normalized duplicate attempt must be rejected by the pending check.
        $this->postJson('/api/v1/auth/invitations', [
            'email' => 'legacycase@example.com',
            'role_id' => $role->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertSame(1, UserInvitation::withoutGlobalScopes()
            ->where('business_id', $admin->business_id)
            ->whereRaw("LOWER(BTRIM(email)) = 'legacycase@example.com'")
            ->count());
    }
}
