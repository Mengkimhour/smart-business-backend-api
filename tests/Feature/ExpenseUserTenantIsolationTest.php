<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Expense;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExpenseUserTenantIsolationTest extends TestCase
{
    private function makeTenant(string $code): array
    {
        $business = Business::create([
            'name' => "{$code} Business",
            'currency' => 'USD',
            'exchange_rate' => 1,
            'tax_rate' => 0,
        ]);

        $branch = Branch::withoutGlobalScopes()->create([
            'business_id' => $business->id,
            'name' => "{$code} Main",
            'code' => $code,
            'status' => 'active',
        ]);

        $role = Role::create([
            'business_id' => $business->id,
            'name' => 'Expense User',
            'slug' => 'expense_user',
            'is_system' => false,
        ]);

        $role->permissions()->sync(
            Permission::whereIn('name', ['expenses.view', 'reports.view'])->pluck('id')->all()
        );

        $user = User::create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'role_id' => $role->id,
            'name' => "{$code} User",
            'email' => strtolower($code) . '@expense-tenant-test.local',
            'password' => 'password123',
            'status' => 'active',
        ]);

        return ['business' => $business, 'user' => $user, 'branch' => $branch];
    }

    public function test_expense_api_hides_foreign_user_name(): void
    {
        $tenantA = $this->makeTenant('ALPHA');
        $tenantB = $this->makeTenant('BETA');

        $foreignExpense = Expense::withoutGlobalScopes()->create([
            'business_id' => $tenantA['business']->id,
            'branch_id' => $tenantA['branch']->id,
            'user_id' => $tenantB['user']->id,
            'reference' => 'EXP-FOREIGN-USER',
            'category' => 'Supplies',
            'amount' => 50,
            'currency' => 'USD',
            'exchange_rate' => 1,
            'payment_method' => 'cash',
            'date' => now()->toDateString(),
            'status' => 'approved',
        ]);

        Sanctum::actingAs($tenantA['user']);

        $this->getJson('/api/v1/expenses/' . $foreignExpense->id)
            ->assertOk()
            ->assertJsonPath('data.id', $foreignExpense->id)
            ->assertJsonPath('data.user_name', null);

        $reportResponse = $this->getJson('/api/v1/reports/overview?range=last30')
            ->assertOk();

        $reportExpenses = $reportResponse->json('data.expenses.list');

        $this->assertNotEmpty($reportExpenses);

        $this->assertEquals(
            $foreignExpense->id,
            $reportExpenses[0]['id']
        );

        $this->assertNull($reportExpenses[0]['user']);

        $reportJson = json_encode($reportExpenses);

        $this->assertStringNotContainsString(
            $tenantB['user']->name,
            $reportJson
        );
    }

    public function test_expense_api_shows_own_user_name(): void
    {
        $tenant = $this->makeTenant('GAMMA');

        $ownExpense = Expense::withoutGlobalScopes()->create([
            'business_id' => $tenant['business']->id,
            'branch_id' => $tenant['branch']->id,
            'user_id' => $tenant['user']->id,
            'reference' => 'EXP-OWN-USER',
            'category' => 'Supplies',
            'amount' => 75,
            'currency' => 'USD',
            'exchange_rate' => 1,
            'payment_method' => 'cash',
            'date' => now()->toDateString(),
            'status' => 'approved',
        ]);

        Sanctum::actingAs($tenant['user']);

        $this->getJson('/api/v1/expenses/' . $ownExpense->id)
            ->assertOk()
            ->assertJsonPath('data.user_name', $tenant['user']->name);

        $response = $this->getJson('/api/v1/reports/overview?range=last30')
            ->assertOk();

        $json = json_encode($response->json('data.expenses.list'));
        $this->assertStringContainsString($tenant['user']->name, $json);
    }
}