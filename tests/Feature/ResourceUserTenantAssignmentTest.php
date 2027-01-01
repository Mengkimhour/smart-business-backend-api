<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ResourceUserTenantAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::where('email', 'dara@sbs.com')->firstOrFail();

        Sanctum::actingAs($admin, ['*']);

        return $admin;
    }

    private function createForeignBusiness(): Business
    {
        return Business::create([
            'name' => 'Foreign Test Business',
        ]);
    }

    public function test_admin_can_create_user_with_same_business_role_and_branch(): void
    {
        $admin = $this->admin();

        $role = Role::where('business_id', $admin->business_id)
            ->where('slug', 'sales')
            ->firstOrFail();

        $branch = Branch::where('business_id', $admin->business_id)
            ->where('code', 'PP-01')
            ->firstOrFail();

        $email = 'same-business-user@example.com';

        $response = $this->postJson('/api/v1/users', [
            'name' => 'Same Business User',
            'email' => $email,
            'password' => 'password123',
            'role_id' => $role->id,
            'branch_id' => $branch->id,
        ]);

        $response->assertCreated();

        $this->assertDatabaseHas('users', [
            'email' => $email,
            'business_id' => $admin->business_id,
            'role_id' => $role->id,
            'branch_id' => $branch->id,
        ]);
    }

    public function test_admin_cannot_assign_role_from_another_business(): void
    {
        $admin = $this->admin();

        $foreignBusiness = $this->createForeignBusiness();

        $foreignRole = Role::create([
            'business_id' => $foreignBusiness->id,
            'name' => 'Foreign Sales',
            'slug' => 'foreign_sales',
            'is_system' => false,
        ]);

        $localBranch = Branch::where('business_id', $admin->business_id)
            ->where('code', 'PP-01')
            ->firstOrFail();

        $email = 'foreign-role-user@example.com';

        $response = $this->postJson('/api/v1/users', [
            'name' => 'Foreign Role User',
            'email' => $email,
            'password' => 'password123',
            'role_id' => $foreignRole->id,
            'branch_id' => $localBranch->id,
        ]);

        $response->assertUnprocessable();

        $this->assertDatabaseMissing('users', [
            'email' => $email,
        ]);
    }

    public function test_admin_cannot_assign_branch_from_another_business(): void
    {
        $admin = $this->admin();

        $foreignBusiness = $this->createForeignBusiness();

        $foreignBranch = Branch::create([
            'business_id' => $foreignBusiness->id,
            'name' => 'Foreign Branch',
            'code' => 'FB-01',
            'status' => 'active',
        ]);

        $localRole = Role::where('business_id', $admin->business_id)
            ->where('slug', 'sales')
            ->firstOrFail();

        $email = 'foreign-branch-user@example.com';

        $response = $this->postJson('/api/v1/users', [
            'name' => 'Foreign Branch User',
            'email' => $email,
            'password' => 'password123',
            'role_id' => $localRole->id,
            'branch_id' => $foreignBranch->id,
        ]);

        $response->assertUnprocessable();

        $this->assertDatabaseMissing('users', [
            'email' => $email,
        ]);
    }

    public function test_admin_cannot_assign_super_admin_role_on_create(): void
    {
        $admin = $this->admin();

        $superAdminRole = Role::where('business_id', $admin->business_id)
            ->where('slug', 'super_admin')
            ->firstOrFail();

        $email = 'assign-superadmin@example.com';

        $response = $this->postJson('/api/v1/users', [
            'name' => 'Assign Super Admin',
            'email' => $email,
            'password' => 'password123',
            'role_id' => $superAdminRole->id,
        ]);

        $response->assertUnprocessable();

        $this->assertDatabaseMissing('users', [
            'email' => $email,
        ]);
    }

    public function test_admin_cannot_assign_admin_role_on_create(): void
    {
        $admin = $this->admin();

        $adminRole = Role::where('business_id', $admin->business_id)
            ->where('slug', 'admin')
            ->firstOrFail();

        $email = 'assign-admin@example.com';

        $response = $this->postJson('/api/v1/users', [
            'name' => 'Assign Admin',
            'email' => $email,
            'password' => 'password123',
            'role_id' => $adminRole->id,
        ]);

        $response->assertUnprocessable();

        $this->assertDatabaseMissing('users', [
            'email' => $email,
        ]);
    }

    public function test_admin_cannot_change_user_role_to_super_admin_on_update(): void
    {
        $admin = $this->admin();

        $salesRole = Role::where('business_id', $admin->business_id)
            ->where('slug', 'sales')
            ->firstOrFail();

        $superAdminRole = Role::where('business_id', $admin->business_id)
            ->where('slug', 'super_admin')
            ->firstOrFail();

        $targetUser = User::create([
            'name' => 'Promote Target',
            'email' => 'promote-target@example.com',
            'password' => 'password123',
            'business_id' => $admin->business_id,
            'role_id' => $salesRole->id,
            'status' => 'active',
        ]);

        $response = $this->putJson("/api/v1/users/{$targetUser->id}", [
            'name' => 'Promote Target',
            'email' => 'promote-target@example.com',
            'role_id' => $superAdminRole->id,
        ]);

        $response->assertUnprocessable();

        $this->assertDatabaseHas('users', [
            'email' => 'promote-target@example.com',
            'role_id' => $salesRole->id,
        ]);
    }

    public function test_admin_cannot_change_user_role_to_admin_on_update(): void
    {
        $admin = $this->admin();

        $salesRole = Role::where('business_id', $admin->business_id)
            ->where('slug', 'sales')
            ->firstOrFail();

        $adminRole = Role::where('business_id', $admin->business_id)
            ->where('slug', 'admin')
            ->firstOrFail();

        $targetUser = User::create([
            'name' => 'Promote Admin Target',
            'email' => 'promote-admin-target@example.com',
            'password' => 'password123',
            'business_id' => $admin->business_id,
            'role_id' => $salesRole->id,
            'status' => 'active',
        ]);

        $response = $this->putJson("/api/v1/users/{$targetUser->id}", [
            'name' => 'Promote Admin Target',
            'email' => 'promote-admin-target@example.com',
            'role_id' => $adminRole->id,
        ]);

        $response->assertUnprocessable();

        $this->assertDatabaseHas('users', [
            'email' => 'promote-admin-target@example.com',
            'role_id' => $salesRole->id,
        ]);
    }

    public function test_admin_can_assign_allowed_role_on_create_and_update(): void
    {
        $admin = $this->admin();

        $managerRole = Role::where('business_id', $admin->business_id)
            ->where('slug', 'manager')
            ->firstOrFail();

        $salesRole = Role::where('business_id', $admin->business_id)
            ->where('slug', 'sales')
            ->firstOrFail();

        $email = 'allowed-role-user@example.com';

        // Create with allowed role.
        $createResponse = $this->postJson('/api/v1/users', [
            'name' => 'Allowed Role User',
            'email' => $email,
            'password' => 'password123',
            'role_id' => $managerRole->id,
        ]);

        $createResponse->assertCreated();

        $createdUser = User::where('email', $email)->firstOrFail();

        $this->assertSame($managerRole->id, $createdUser->role_id);

        // Update to another allowed role.
        $updateResponse = $this->putJson("/api/v1/users/{$createdUser->id}", [
            'name' => 'Allowed Role User',
            'email' => $email,
            'role_id' => $salesRole->id,
        ]);

        $updateResponse->assertOk();

        $this->assertDatabaseHas('users', [
            'email' => $email,
            'role_id' => $salesRole->id,
        ]);
    }

    public function test_super_admin_can_assign_privileged_role(): void
    {
        // Authoritative super-admin detection is User::permissionNames() returning ['*'].
        $superAdmin = User::where('email', 'sokha@sbs.com')->firstOrFail();

        Sanctum::actingAs($superAdmin, ['*']);

        $adminRole = Role::where('business_id', $superAdmin->business_id)
            ->where('slug', 'admin')
            ->firstOrFail();

        $email = 'super-admin-assigned@example.com';

        $response = $this->postJson('/api/v1/users', [
            'name' => 'Super Admin Assigned',
            'email' => $email,
            'password' => 'password123',
            'role_id' => $adminRole->id,
        ]);

        $response->assertCreated();

        $this->assertDatabaseHas('users', [
            'email' => $email,
            'role_id' => $adminRole->id,
        ]);
    }
}
