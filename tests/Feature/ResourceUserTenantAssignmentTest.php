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
}