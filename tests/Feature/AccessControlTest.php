<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SmallShop;
use Tests\TestCase;

/** ISSUE-007, 018, 019, 020, 027, 042, 043, 044, 055: who may do what. */
class AccessControlTest extends TestCase
{
    use SmallShop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openShop();
    }

    private function userData(User $user, array $changes = []): array
    {
        return $changes + ['name' => $user->name, 'email' => $user->email, 'role_id' => $user->role_id, 'branch_id' => $user->branch_id, 'status' => $user->status];
    }

    public function test_an_admin_cannot_touch_the_super_admin(): void
    {
        $owner = $this->staff['super_admin'];
        $this->as('admin');

        $this->putJson("/api/v1/users/{$owner->id}", $this->userData($owner, ['email' => 'stolen@small.shop', 'password' => 'new-password', 'role_id' => $this->staff['sales']->role_id]))->assertForbidden();
        $this->deleteJson("/api/v1/users/{$owner->id}")->assertForbidden();
        $this->postJson('/api/v1/users/bulk-delete', ['ids' => [$owner->id]])->assertForbidden();

        $this->assertSame($owner->only('email', 'role_id', 'password'), $owner->fresh()->only('email', 'role_id', 'password'));
    }

    public function test_an_admin_cannot_change_another_admin_but_can_manage_staff(): void
    {
        $second = User::create(['business_id' => $this->shop->id, 'role_id' => $this->staff['admin']->role_id, 'name' => 'Second', 'email' => 'second@small.shop', 'password' => 'secret-password', 'status' => 'active']);
        $this->as('admin');
        $this->putJson("/api/v1/users/{$second->id}", $this->userData($second, ['name' => 'X']))->assertForbidden();
        $this->putJson('/api/v1/users/'.$this->staff['sales']->id, $this->userData($this->staff['sales'], ['name' => 'New Name']))->assertOk()->assertJsonPath('data.name', 'New Name');
        $this->deleteJson('/api/v1/users/'.$this->staff['warehouse']->id)->assertOk();
    }

    public function test_the_last_super_admin_stays(): void
    {
        $owner = $this->staff['super_admin'];
        $second = User::create(['business_id' => $this->shop->id, 'role_id' => $owner->role_id, 'name' => 'Partner', 'email' => 'partner@small.shop', 'password' => 'secret-password', 'status' => 'inactive']);
        $this->as('super_admin');

        $this->deleteJson("/api/v1/users/{$owner->id}")->assertForbidden();
        $this->putJson("/api/v1/users/{$owner->id}", $this->userData($owner, ['status' => 'inactive']))->assertForbidden();
        $this->putJson("/api/v1/users/{$owner->id}", $this->userData($owner, ['role_id' => $this->staff['sales']->role_id]))->assertForbidden();
        $this->deleteJson("/api/v1/users/{$second->id}")->assertOk();
    }

    public function test_nobody_can_give_permissions_that_they_do_not_have(): void
    {
        $admin = $this->as('admin');
        $all = Permission::pluck('id')->all();
        $own = $admin->role->permissions()->pluck('permissions.id')->all();
        $staffRole = $this->staff['warehouse']->role;

        $this->putJson("/api/v1/roles/{$admin->role_id}", ['permission_ids' => $all])->assertForbidden();
        $this->putJson("/api/v1/roles/{$staffRole->id}", ['permission_ids' => $all])->assertForbidden();
        $this->postJson('/api/v1/roles', ['name' => 'Everything', 'permission_ids' => $all])->assertForbidden();
        $this->putJson('/api/v1/roles/'.$this->staff['super_admin']->role_id, ['permission_ids' => []])->assertForbidden();

        $some = array_slice($own, 0, 5);
        $this->putJson("/api/v1/roles/{$staffRole->id}", ['permission_ids' => $some])->assertOk();
        $this->assertEqualsCanonicalizing($some, $staffRole->permissions()->pluck('permissions.id')->all());
        $this->assertTrue(ActivityLog::where('action', 'role.permissions_changed')->exists());

        // A stronger role made by the owner cannot be given to somebody by an admin.
        $strong = Role::create(['business_id' => $this->shop->id, 'name' => 'Strong', 'slug' => 'strong']);
        $strong->permissions()->sync($all);
        $this->putJson('/api/v1/users/'.$this->staff['sales']->id, $this->userData($this->staff['sales'], ['role_id' => $strong->id]))->assertForbidden();
        $this->postJson('/api/v1/auth/invitations', ['email' => 'x@small.shop', 'role_id' => $strong->id])->assertForbidden();
    }

    public function test_changing_role_permissions_needs_roles_manage(): void
    {
        $editor = Role::create(['business_id' => $this->shop->id, 'name' => 'Editor', 'slug' => 'editor']);
        $editor->permissions()->sync(Permission::whereIn('name', ['roles.view', 'roles.update', 'products.view'])->pluck('id'));
        $this->staff['sales']->update(['role_id' => $editor->id]);
        $this->as('sales');

        $role = $this->staff['warehouse']->role;
        $before = $role->permissions()->pluck('permissions.id')->sort()->values()->all();
        $this->putJson("/api/v1/roles/{$role->id}", ['description' => 'new text', 'permission_ids' => $before])->assertOk();
        $this->putJson("/api/v1/roles/{$role->id}", ['permission_ids' => []])->assertForbidden();
        $this->assertSame($before, $role->permissions()->pluck('permissions.id')->sort()->values()->all());
    }

    public function test_only_financial_permission_changes_rate_and_tax(): void
    {
        foreach (['sales', 'accountant', 'inventory', 'purchase', 'warehouse', 'customer_service', 'auditor', 'manager'] as $role) {
            $this->as($role);
            $this->putJson('/api/v1/settings', ['exchange_rate' => 2000])->assertForbidden();
            $this->putJson('/api/v1/settings', ['tax_rate' => 0])->assertForbidden();
        }
        $this->assertSame(['4000.000000', '10.00'], [$this->shop->fresh()->exchange_rate, $this->shop->fresh()->tax_rate]);

        // Settings without the financial part are possible, also when the form repeats the old values.
        $limited = Role::create(['business_id' => $this->shop->id, 'name' => 'Office', 'slug' => 'office']);
        $limited->permissions()->sync(Permission::whereIn('name', ['settings.view', 'settings.update'])->pluck('id'));
        $this->staff['sales']->update(['role_id' => $limited->id]);
        $this->as('sales');
        $this->putJson('/api/v1/settings', ['business_phone' => '012', 'exchange_rate' => 4000, 'tax_rate' => 10, 'currency' => 'USD'])->assertOk();
        $this->putJson('/api/v1/settings', ['exchange_rate' => 4001])->assertForbidden();

        $this->as('admin');
        $this->putJson('/api/v1/settings', ['exchange_rate' => 1])->assertStatus(422);
        $this->putJson('/api/v1/settings', ['exchange_rate' => 4100, 'tax_rate' => 5])->assertOk()->assertJsonPath('data.exchange_rate', 4100);
        $this->assertDatabaseHas('exchange_rates', ['business_id' => $this->shop->id, 'rate' => 4100]);
        $this->assertTrue(ActivityLog::where('action', 'settings.financial_changed')->exists());
    }

    public function test_every_role_can_load_the_app_and_its_own_profile(): void
    {
        foreach (array_keys($this->staff) as $role) {
            $this->as($role);
            $this->getJson('/api/v1/auth/me')->assertOk();
            $this->getJson('/api/v1/settings/context')->assertOk()->assertJsonPath('data.business_name', 'Small Shop')
                ->assertJsonPath('data.exchange_rate', 4000)->assertJsonMissingPath('data.bakong_account_id');
            $this->getJson('/api/v1/branches/options')->assertOk()->assertJsonCount(2, 'data')->assertJsonMissingPath('data.0.address');
            $this->putJson('/api/v1/auth/profile', ['phone' => '012345'])->assertOk();
        }

        $this->as('sales');
        $this->getJson('/api/v1/pos/config')->assertOk()->assertJsonPath('data.qr.enabled', true);
        $this->getJson('/api/v1/branches')->assertForbidden();
        $this->as('warehouse');
        $this->getJson('/api/v1/pos/config')->assertForbidden();
    }

    /** The permission of each endpoint, for every standard role. */
    public function test_permission_matrix(): void
    {
        $matrix = [
            ['getJson', 'inventory/summary', ['super_admin', 'admin', 'manager', 'inventory', 'purchase', 'warehouse', 'auditor']],
            ['getJson', 'expenses/summary', ['super_admin', 'admin', 'manager', 'accountant', 'auditor']],
            ['getJson', 'reports/overview', ['super_admin', 'admin', 'manager', 'accountant', 'inventory', 'auditor']],
            ['getJson', 'reports/export', ['super_admin', 'admin', 'manager', 'accountant', 'auditor']],
            ['getJson', 'products/export', ['super_admin', 'admin', 'manager', 'inventory']],
            ['getJson', 'customers/export', ['super_admin', 'admin', 'manager', 'sales', 'customer_service']],
            ['getJson', 'payments', ['super_admin', 'admin', 'accountant']],
            ['getJson', 'orders', ['super_admin', 'admin', 'manager', 'accountant', 'sales', 'customer_service', 'auditor']],
            ['getJson', 'users', ['super_admin', 'admin']],
            ['getJson', 'roles', ['super_admin', 'admin']],
            ['getJson', 'permissions', ['super_admin', 'admin']],
            ['getJson', 'settings', ['super_admin', 'admin', 'accountant', 'sales', 'inventory', 'purchase', 'warehouse', 'customer_service', 'auditor']],
            ['getJson', 'dashboard', array_keys($this->staff)],
            ['getJson', 'notifications', array_keys($this->staff)],
        ];

        foreach (array_keys($this->staff) as $role) {
            $this->as($role);
            foreach ($matrix as [$method, $path, $allowed]) {
                $status = $this->{$method}("/api/v1/{$path}")->status();
                $this->assertSame(in_array($role, $allowed, true) ? 200 : 403, $status, "{$role}: {$path}");
            }
        }
    }

    public function test_only_approvers_can_approve_expenses(): void
    {
        $body = ['category' => 'rent', 'amount' => 5, 'date' => '2026-06-15'];
        $this->as('manager'); // may create, not approve
        $this->postJson('/api/v1/expenses', $body + ['status' => 'approved'])->assertForbidden();
        $id = $this->postJson('/api/v1/expenses', $body)->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');

        $this->as('accountant');
        $this->putJson("/api/v1/expenses/{$id}", $body + ['status' => 'approved'])->assertOk()->assertJsonPath('data.status', 'approved');

        $role = Role::create(['business_id' => $this->shop->id, 'name' => 'Clerk', 'slug' => 'clerk']);
        $role->permissions()->sync(Permission::whereIn('name', ['expenses.view', 'expenses.update', 'expenses.delete'])->pluck('id'));
        $this->staff['sales']->update(['role_id' => $role->id]);
        $this->as('sales');
        $this->putJson("/api/v1/expenses/{$id}", ['amount' => 1] + $body)->assertForbidden();
        $this->deleteJson("/api/v1/expenses/{$id}")->assertForbidden();
    }

    public function test_a_deactivated_user_is_out_at_once(): void
    {
        $sales = $this->staff['sales'];
        $token = $this->login($sales->email)->json('data.token');
        $this->as('admin');
        $this->putJson("/api/v1/users/{$sales->id}", $this->userData($sales, ['status' => 'inactive']))->assertOk();
        $this->assertSame(0, $sales->tokens()->count());

        // Also when a token still exists, no endpoint answers.
        $sales->refresh()->createToken('old');
        Sanctum::actingAs($sales);
        foreach (['auth/me', 'preferences', 'notifications', 'settings/context', 'search?q=a'] as $path) {
            $this->getJson("/api/v1/{$path}")->assertUnauthorized();
        }
        $this->putJson('/api/v1/auth/profile', ['name' => 'X'])->assertUnauthorized();
        $this->assertNotEmpty($token);
    }

    private function login(string $email, array $extra = [])
    {
        return $this->postJson('/api/v1/auth/login', $extra + ['email' => $email, 'password' => 'secret-password']);
    }

    private function withFreshToken(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    public function test_tokens_end_and_password_change_signs_out_other_devices(): void
    {
        $user = $this->staff['sales'];
        $phone = $this->login($user->email)->assertOk()->json('data.token');
        $laptop = $this->login(strtoupper($user->email), ['remember' => true])->assertOk()->json('data.token');
        $hours = $user->tokens()->orderBy('id')->get()->map(fn ($t) => (int) round(now()->diffInMinutes($t->expires_at) / 60))->all();
        $this->assertSame([12, 720], $hours);

        $this->withFreshToken($laptop)->postJson('/api/v1/auth/change-password', ['current_password' => 'secret-password', 'new_password' => 'short'])->assertStatus(422);
        $this->withFreshToken($laptop)->postJson('/api/v1/auth/change-password', ['current_password' => 'wrong-password', 'new_password' => 'new-password-1'])->assertStatus(422);
        $this->withFreshToken($laptop)->postJson('/api/v1/auth/change-password', ['current_password' => 'secret-password', 'new_password' => 'new-password-1'])->assertOk();

        $this->withFreshToken($laptop)->getJson('/api/v1/auth/me')->assertOk();
        $this->withFreshToken($phone)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->assertTrue(Hash::check('new-password-1', $user->fresh()->password));
    }

    public function test_logout_signs_out_only_this_device(): void
    {
        $email = $this->staff['sales']->email;
        [$a, $b] = [$this->login($email)->json('data.token'), $this->login($email)->json('data.token')];
        $this->withFreshToken($a)->postJson('/api/v1/auth/logout')->assertOk();
        $this->withFreshToken($a)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->withFreshToken($b)->getJson('/api/v1/auth/me')->assertOk();
    }
}
