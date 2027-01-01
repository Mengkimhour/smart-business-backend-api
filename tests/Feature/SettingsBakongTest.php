<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Role;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use App\Models\Permission;
use Tests\TestCase;

class SettingsBakongTest extends TestCase
{
    public function test_super_admin_can_save_and_retrieve_bakong_settings(): void
    {
        $user = $this->actingAsRole('sokha@sbs.com');
        $business = $user->business;

        $payload = [
            'bakong_account_id' => 'example@bank',
            'bakong_merchant_name' => 'Angkor Mart',
            'bakong_merchant_city' => 'Phnom Penh',
        ];

        $this->putJson('/api/v1/settings', $payload)
            ->assertOk()
            ->assertJsonPath('data.bakong_account_id', $payload['bakong_account_id'])
            ->assertJsonPath('data.bakong_merchant_name', $payload['bakong_merchant_name'])
            ->assertJsonPath('data.bakong_merchant_city', $payload['bakong_merchant_city']);

        $this->assertDatabaseHas('businesses', [
            'id' => $business->id,
            'bakong_account_id' => $payload['bakong_account_id'],
            'bakong_merchant_name' => $payload['bakong_merchant_name'],
            'bakong_merchant_city' => $payload['bakong_merchant_city'],
        ]);

        $this->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonPath('data.bakong_account_id', $payload['bakong_account_id'])
            ->assertJsonPath('data.bakong_merchant_name', $payload['bakong_merchant_name'])
            ->assertJsonPath('data.bakong_merchant_city', $payload['bakong_merchant_city']);
    }

    public function test_admin_can_update_bakong_settings(): void
    {
        $user = $this->actingAsRole('dara@sbs.com');
        $payload = [
            'bakong_account_id' => 'admin-example@bank',
            'bakong_merchant_name' => 'Admin Shop',
            'bakong_merchant_city' => 'Phnom Penh',
        ];

        $this->putJson('/api/v1/settings', $payload)
            ->assertOk()
            ->assertJsonPath(
                'data.bakong_account_id',
                $payload['bakong_account_id']
            );

        $this->assertDatabaseHas('businesses', [
            'id' => $user->business_id,
            'bakong_account_id' => $payload['bakong_account_id'],
            'bakong_merchant_name' => $payload['bakong_merchant_name'],
            'bakong_merchant_city' => $payload['bakong_merchant_city'],
        ]);
    }

    public function test_only_super_admin_and_admin_roles_receive_bakong_update(): void
    {
        $business = $this->actingAsRole('sokha@sbs.com')->business;

        $rolesWithBakongPermission = Role::query()
            ->where('business_id', $business->id)
            ->with('permissions')
            ->get()
            ->filter(
                fn (Role $role) => $role->permissions
                    ->contains('name', 'bakong.update')
            )
            ->pluck('slug')
            ->all();

        $this->assertEqualsCanonicalizing(
            ['super_admin', 'admin'],
            $rolesWithBakongPermission
        );
    }

    /**
     * @dataProvider rolesWithoutBakongPermission
     */
    public function test_other_roles_cannot_update_bakong_settings(
        string $roleSlug,
        ?string $email
    ): void {
        $user = $this->actingAsTestRole($roleSlug, $email);
        $this->assertSame($roleSlug, $user->role->slug);

        $this->putJson('/api/v1/settings', [
            'bakong_account_id' => 'unauthorized-example@bank',
        ])
            ->assertForbidden()
            ->assertJsonPath(
                'message',
                'You do not have permission to perform this action.'
            );
    }

    public static function rolesWithoutBakongPermission(): array
    {
        return [
            'manager' => ['manager', 'vanna@sbs.com'],
            'accountant' => ['accountant', 'sreyneang@sbs.com'],
            'sales cashier' => ['sales', 'piseth@sbs.com'],
            'inventory' => ['inventory', 'bopha@sbs.com'],
            'purchase' => ['purchase', null],
            'warehouse' => ['warehouse', null],
            'customer service' => ['customer_service', null],
            'auditor' => ['auditor', null],
        ];
    }

    public function test_accountant_cannot_clear_bakong_fields_with_null_values(): void
    {
        $this->actingAsRole('sreyneang@sbs.com');

        $this->putJson('/api/v1/settings', [
            'bakong_account_id' => null,
            'bakong_merchant_name' => null,
            'bakong_merchant_city' => null,
        ])
            ->assertForbidden()
            ->assertJsonPath(
                'message',
                'You do not have permission to perform this action.'
            );
    }

    public function test_restricted_user_can_still_update_ordinary_settings(): void
    {
        // Staff roles do not have settings.update by default any more (ISSUE-018).
        // A business can still give it to a role, without the Bakong permission.
        $user = User::where('email', 'sreyneang@sbs.com')->firstOrFail();
        $user->role->permissions()->attach(Permission::where('name', 'settings.update')->value('id'));
        $user = $this->actingAsRole('sreyneang@sbs.com');

        $this->putJson('/api/v1/settings', [
            'business_name' => 'Updated by Accountant',
        ])->assertOk();

        $this->assertDatabaseHas('businesses', [
            'id' => $user->business_id,
            'name' => 'Updated by Accountant',
        ]);
    }

    public function test_bakong_settings_are_saved_only_to_the_authenticated_users_business(): void
    {
        $user = $this->actingAsRole('sokha@sbs.com');
        $userBusiness = $user->business;

        $otherBusiness = Business::create([
            'name' => 'Another Test Business',
            'bakong_account_id' => 'other-shop@bank',
            'bakong_merchant_name' => 'Other Shop',
            'bakong_merchant_city' => 'Siem Reap',
        ]);

        $this->putJson('/api/v1/settings', [
            'bakong_account_id' => 'example@bank',
            'bakong_merchant_name' => 'Angkor Mart',
            'bakong_merchant_city' => 'Phnom Penh',
        ])->assertOk();

        $this->assertDatabaseHas('businesses', [
            'id' => $userBusiness->id,
            'bakong_account_id' => 'example@bank',
        ]);

        $this->assertDatabaseHas('businesses', [
            'id' => $otherBusiness->id,
            'bakong_account_id' => 'other-shop@bank',
            'bakong_merchant_name' => 'Other Shop',
            'bakong_merchant_city' => 'Siem Reap',
        ]);
    }

    public function test_unchanged_bakong_account_id_does_not_increment_revision(): void
    {
        $user = $this->actingAsRole('sokha@sbs.com');
        $business = $user->business;

        $business->forceFill([
            'bakong_account_id' => 'SAME-MOCK-ACCOUNT',
        ])->save();

        Business::query()
            ->whereKey($business->getKey())
            ->update([
                'bakong_account_revision' => 7,
            ]);

        $this->putJson('/api/v1/settings', [
            'bakong_account_id' => 'SAME-MOCK-ACCOUNT',
        ])->assertOk();

        $business->refresh();

        $this->assertSame(
            7,
            (int) $business->bakong_account_revision
        );
    }

    public function test_bakong_merchant_name_and_city_cannot_exceed_25_characters(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $this->putJson('/api/v1/settings', [
            'bakong_merchant_name' => str_repeat('A', 26),
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['bakong_merchant_name']);

        $this->putJson('/api/v1/settings', [
            'bakong_merchant_city' => str_repeat('A', 26),
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['bakong_merchant_city']);
    }

    public function test_public_settings_do_not_expose_bakong_account_details(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $this->putJson('/api/v1/settings', [
            'bakong_account_id' => 'private-example@bank',
            'bakong_merchant_name' => 'Angkor Mart',
            'bakong_merchant_city' => 'Phnom Penh',
        ])->assertOk();

        $this->getJson('/api/v1/settings/public')
            ->assertOk()
            ->assertJsonMissingPath('data.bakong_account_id')
            ->assertJsonMissingPath('data.bakong_merchant_name')
            ->assertJsonMissingPath('data.bakong_merchant_city');
    }

    private function actingAsTestRole(
        string $roleSlug,
        ?string $email
    ): User {
        if ($email !== null) {
            return $this->actingAsRole($email);
        }

        $admin = $this->actingAsRole('sokha@sbs.com');
        $role = Role::query()
            ->where('business_id', $admin->business_id)
            ->where('slug', $roleSlug)
            ->firstOrFail();

        $user = User::create([
            'business_id' => $admin->business_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'name' => "Bakong Test {$roleSlug}",
            'email' => "bakong-test-{$roleSlug}@example.test",
            'password' => 'password',
            'status' => 'active',
        ]);

        Sanctum::actingAs($user, ['*']);

        return $user;
    }
}
