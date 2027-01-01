<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\InventoryTransfer;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleApproval;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SmallShop;
use Tests\TestCase;

/** PRA-012, 013, 018: what one person may sell, where they may work, and who sees the cost. */
class StaffRulesTest extends TestCase
{
    use SmallShop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openShop(taxRate: 0);
        Inventory::create(['business_id' => $this->shop->id, 'branch_id' => $this->branchB->id, 'product_id' => $this->apple->id, 'quantity' => 50]);
        // A second cashier and a second manager, in branch B
        foreach (['sales' => 'salesB', 'manager' => 'managerB'] as $role => $name) {
            $this->staff[$name] = User::create(['branch_id' => $this->branchB->id, 'name' => $name, 'email' => "{$name}@small.shop", 'password' => 'secret-password']
                + $this->staff[$role]->only('business_id', 'role_id', 'status'));
        }
    }

    private function grant(string $role, string ...$permissions): void
    {
        Role::withoutGlobalScopes()->findOrFail($this->staff[$role]->role_id)->permissions()
            ->syncWithoutDetaching(Permission::query()->whereIn('name', $permissions)->pluck('id'));
    }

    private function approve(array $data): TestResponse
    {
        return $this->postJson('/api/v1/pos/approvals', $data + [
            'email' => 'manager@small.shop', 'password' => 'secret-password', 'branch_id' => $this->branchA->id, 'reason' => 'Damaged box',
        ]);
    }

    // Branches

    public function test_staff_of_one_branch_cannot_see_or_change_anything_of_another_branch(): void
    {
        $this->grant('manager', 'payments.view', 'refunds.view', 'expenses.create', 'expenses.delete', 'purchases.approve');
        $this->as('sales');
        $sale = $this->sell(['APPLE' => 2]);
        $payment = $sale->payments()->value('id');
        $this->as('manager');
        $supplier = Supplier::create(['business_id' => $this->shop->id, 'name' => 'Farm']);
        $purchase = $this->postJson('/api/v1/purchases', ['supplier_id' => $supplier->id, 'branch_id' => $this->branchA->id, 'items' => [['product_id' => $this->apple->id, 'qty' => 5, 'cost' => 1]]])
            ->assertCreated()->json('data.id');
        $expense = $this->postJson('/api/v1/expenses', ['category' => 'rent', 'amount' => 20, 'date' => now()->toDateString(), 'branch_id' => $this->branchA->id])->assertCreated()->json('data.id');
        $this->as('salesB');
        $this->postJson("/api/v1/orders/{$sale->id}/cancellation-requests", ['reason' => 'Not mine'])->assertNotFound();

        $this->as('managerB');
        foreach (["orders/{$sale->id}", "orders/{$sale->id}/refund-options", "purchases/{$purchase}", "expenses/{$expense}", "payments/{$payment}"] as $path) {
            $this->assertSame(404, $this->getJson("/api/v1/{$path}")->status(), $path);
        }
        $this->postJson("/api/v1/orders/{$sale->id}/cancel", ['reason' => 'Not mine'])->assertNotFound();
        $this->postJson("/api/v1/purchases/{$purchase}/receive")->assertNotFound();
        $this->deleteJson("/api/v1/expenses/{$expense}")->assertNotFound();

        foreach (['orders', 'purchases', 'expenses', 'payments', 'inventory/movements', 'refunds', 'cancellation-requests'] as $list) {
            $this->assertSame([], $this->getJson("/api/v1/{$list}")->assertOk()->json('data'), $list);
            // A branch in the address does not help
            $this->assertEmpty($this->getJson("/api/v1/{$list}?branch_id={$this->branchA->id}")->json('data') ?: [], "{$list} with branch_id");
        }

        $this->assertSame('completed', $sale->fresh()->status);
        $this->assertSame(98.0, $this->stock($this->apple, $this->branchA));
    }

    public function test_staff_cannot_sell_buy_adjust_or_move_stock_of_another_branch(): void
    {
        $this->as('salesB');
        $this->checkout(['APPLE' => 1])->assertForbidden();
        // Without a branch the order goes to the own branch
        $this->assertSame($this->branchB->id, $this->sell(['APPLE' => 1], ['branch_id' => null])->branch_id);

        $this->as('managerB');
        $line = ['product_id' => $this->apple->id];
        $this->postJson('/api/v1/inventory/adjust', $line + ['type' => 'in', 'qty' => 5, 'reason' => 'Counted', 'branch_id' => $this->branchA->id])->assertForbidden();
        $supplier = Supplier::create(['business_id' => $this->shop->id, 'name' => 'Farm']);
        $this->postJson('/api/v1/purchases', ['supplier_id' => $supplier->id, 'branch_id' => $this->branchA->id, 'items' => [$line + ['qty' => 5, 'cost' => 1]]])->assertForbidden();
        $this->postJson('/api/v1/expenses', ['category' => 'rent', 'amount' => 20, 'date' => now()->toDateString(), 'branch_id' => $this->branchA->id])->assertForbidden();
        $transfer = ['from_branch_id' => $this->branchA->id, 'to_branch_id' => $this->branchB->id, 'items' => [$line + ['quantity' => 5]]];
        $this->postJson('/api/v1/inventory/transfers', $transfer)->assertForbidden();
        $this->assertSame(100.0, $this->stock($this->apple, $this->branchA));

        // Sending own stock to another branch is normal work
        $this->postJson('/api/v1/inventory/transfers', ['from_branch_id' => $this->branchB->id, 'to_branch_id' => $this->branchA->id] + $transfer)->assertCreated();
        $this->assertSame(105.0, $this->stock($this->apple, $this->branchA));
        $this->as('manager');
        $this->getJson('/api/v1/inventory/transfers/'.InventoryTransfer::query()->value('id'))->assertOk();
    }

    public function test_reports_and_the_dashboard_hold_only_the_own_branch(): void
    {
        $this->as('sales');
        $this->sell(['APPLE' => 10]);
        $this->as('salesB');
        $this->sell(['APPLE' => 1], ['branch_id' => $this->branchB->id]);

        $revenue = fn (string $query = '') => (float) $this->getJson("/api/v1/reports/overview?range=today{$query}")->assertOk()->json('data.sales.revenue');
        $this->as('managerB');
        $this->assertSame(2.0, $revenue());
        $this->getJson("/api/v1/reports/overview?branch_id={$this->branchA->id}")->assertForbidden();
        $this->getJson("/api/v1/dashboard?branch_id={$this->branchA->id}")->assertForbidden();
        $this->getJson("/api/v1/reports/export?branch_id={$this->branchA->id}")->assertForbidden();
        $this->assertSame([$this->branchB->id], array_column($this->getJson('/api/v1/branches/options')->json('data'), 'id'));
        $this->assertCount(2, $this->getJson('/api/v1/branches/options?all=1')->json('data'));

        $this->as('admin');
        $this->assertSame(22.0, $revenue());
        $this->assertSame(20.0, $revenue("&branch_id={$this->branchA->id}"));
        $this->assertCount(2, $this->getJson('/api/v1/branches/options')->json('data'));
    }

    public function test_an_account_without_a_branch_can_do_nothing_when_there_are_several(): void
    {
        $this->staff['sales']->update(['branch_id' => null]);
        $this->as('sales');
        $this->checkout(['APPLE' => 1])->assertForbidden()->assertJsonPath('message', 'Your account has no branch. Ask an administrator to choose your branch.');
        $this->assertSame([], $this->getJson('/api/v1/orders')->json('data'));
        $this->assertSame([], $this->getJson('/api/v1/branches/options')->json('data'));

        $this->branchB->update(['status' => 'inactive']);
        $this->as('sales');
        $this->checkout(['APPLE' => 1])->assertCreated();
    }

    public function test_the_permission_for_all_branches_opens_them(): void
    {
        $this->grant('manager', 'branches.all');
        $this->as('managerB');
        $this->checkout(['APPLE' => 1])->assertCreated();
        $this->assertCount(1, $this->getJson('/api/v1/orders')->json('data'));
    }

    // Discounts and wholesale

    /** @return array<string, array{string, float, bool}> */
    public static function discounts(): array
    {
        return [
            'cashier at the limit' => ['sales', 10, true], 'cashier above' => ['sales', 10.01, false], 'cashier, everything free' => ['sales', 100, false],
            'manager at the limit' => ['manager', 30, true], 'manager above' => ['manager', 31, false], 'admin' => ['admin', 100, true], 'owner' => ['super_admin', 100, true],
        ];
    }

    #[DataProvider('discounts')]
    public function test_every_role_has_its_highest_discount(string $role, float $discount, bool $allowed): void
    {
        $this->as($role);
        $answer = $this->checkout(['APPLE' => 10], ['discount_percent' => $discount, 'received' => 100]);

        $allowed ? $answer->assertCreated() : $answer->assertStatus(422)->assertJsonValidationErrors(['discount_percent', 'approval_token']);
        $this->assertSame($allowed ? 1 : 0, Sale::count());
    }

    public function test_the_limit_of_a_role_can_be_changed_but_not_above_the_own_limit(): void
    {
        $role = $this->staff['sales']->role_id;
        $this->as('super_admin');
        $this->putJson("/api/v1/roles/{$role}", ['max_discount_percent' => 25])->assertOk()->assertJsonPath('data.max_discount_percent', '25.00');
        $this->as('sales');
        $this->assertSame(25.0, (float) $this->getJson('/api/v1/auth/me')->json('data.max_discount_percent'));
        $this->checkout(['APPLE' => 1], ['discount_percent' => 25])->assertCreated();

        $this->grant('manager', 'roles.update', 'roles.view', 'roles.manage');
        $this->as('manager');
        $this->putJson("/api/v1/roles/{$role}", ['max_discount_percent' => 90])->assertStatus(403);
        $this->assertSame('25.00', (string) Role::withoutGlobalScopes()->findOrFail($role)->max_discount_percent);
    }

    public function test_a_manager_approves_one_sale(): void
    {
        $this->as('sales');
        $token = $this->approve(['discount_percent' => 30])->assertCreated()->json('data.approval_token');

        // Not more than approved, and not in another branch
        $this->checkout(['APPLE' => 10], ['discount_percent' => 31, 'approval_token' => $token])->assertStatus(422);
        $sale = $this->sell(['APPLE' => 10], ['discount_percent' => 30, 'approval_token' => $token]);
        $this->assertSame('14.00', (string) $sale->total);
        $this->checkout(['APPLE' => 10], ['discount_percent' => 30, 'approval_token' => $token])->assertStatus(422);

        $approval = SaleApproval::query()->sole();
        $this->assertSame([$sale->id, $this->staff['manager']->id, $this->staff['sales']->id], [$approval->sale_id, $approval->approved_by, $approval->requested_by]);
        $this->getJson("/api/v1/orders/{$sale->id}")->assertJsonPath('data.approved_by', 'Manager')->assertJsonPath('data.discount_percent', 30);
        $this->assertDatabaseHas('activity_logs', ['action' => 'sale.approval_given', 'subject_id' => $approval->id]);
        $this->assertDatabaseMissing('sale_approvals', ['token_hash' => $token]);
    }

    public function test_an_approval_ends_and_belongs_to_one_cashier(): void
    {
        $this->as('sales');
        $token = $this->approve(['discount_percent' => 20])->json('data.approval_token');
        $sale = ['discount_percent' => 20, 'approval_token' => $token];

        $this->staff['salesB']->update(['branch_id' => $this->branchA->id]);
        $this->as('salesB');
        $this->checkout(['APPLE' => 1], $sale)->assertStatus(422);

        $this->as('sales');
        $this->travel(11)->minutes();
        $this->checkout(['APPLE' => 1], $sale)->assertStatus(422)->assertJsonValidationErrors('approval_token');
        $this->assertSame(0, Sale::count());
    }

    public function test_who_cannot_approve(): void
    {
        $this->as('sales');
        $this->approve(['discount_percent' => 31])->assertForbidden();                                                  // above the limit of the manager
        $this->approve(['discount_percent' => 20, 'email' => 'managerB@small.shop'])->assertForbidden();                // other branch
        $this->approve(['discount_percent' => 20, 'email' => 'sales@small.shop'])->assertForbidden();                   // the cashier
        $this->approve(['discount_percent' => 20, 'email' => 'dara@sbs.com', 'password' => 'admin123'])->assertStatus(422); // other business
        $this->approve(['discount_percent' => 20, 'reason' => ''])->assertStatus(422);
        $this->staff['manager']->update(['status' => 'inactive']);
        $this->approve(['discount_percent' => 20])->assertStatus(422);
        $this->assertSame(0, SaleApproval::query()->count());
    }

    public function test_approvals_cannot_be_used_to_guess_a_password(): void
    {
        $this->as('sales');
        for ($i = 0; $i < 5; $i++) {
            $this->approve(['discount_percent' => 20, 'password' => "wrong-{$i}"])->assertStatus(422);
        }
        $this->approve(['discount_percent' => 20])->assertStatus(429);
    }

    public function test_wholesale_prices_need_the_permission_or_an_approval(): void
    {
        $this->as('sales');
        $this->checkout(['APPLE' => 1], ['mode' => 'wholesale'])->assertStatus(422)->assertJsonValidationErrors('mode');
        $token = $this->approve(['wholesale' => true])->assertCreated()->json('data.approval_token');
        $this->assertSame('1.50', (string) $this->sell(['APPLE' => 1], ['mode' => 'wholesale', 'approval_token' => $token])->total);

        $this->as('manager');
        $this->checkout(['APPLE' => 1], ['mode' => 'wholesale'])->assertCreated();
    }

    // Cost prices

    public function test_cashiers_get_no_cost_price_anywhere(): void
    {
        $this->as('super_admin');
        $sale = $this->sell(['APPLE' => 2]);
        $this->getJson('/api/v1/products/'.$this->apple->id)->assertJsonPath('data.cost_price', '1.0000');

        // Even with more rights, the cost stays hidden without "products.cost"
        $this->grant('sales', 'products.create', 'products.update', 'products.export', 'reports.view', 'reports.export', 'inventory.view', 'dashboard.view', 'purchases.view', 'refunds.create');
        $this->as('sales');
        foreach (['products', "products/{$this->apple->id}", 'products/export', "orders/{$sale->id}", 'orders', 'inventory/low-stock', 'inventory/movements', 'inventory/summary', 'reports/overview', 'reports/export', 'dashboard', "orders/{$sale->id}/refund-options"] as $path) {
            $answer = $this->getJson("/api/v1/{$path}");
            $this->assertSame(200, $answer->status(), $path);
            $this->assertDoesNotMatchRegularExpression('/"(cost|cost_price|unit_cost|cogs|profit|grossProfit|inventoryValue|stockValue)":\s*(?!null)[\d."\[{]/', $answer->getContent(), $path);
        }

        $product = ['name' => 'Cherry', 'sku' => 'CHERRY', 'selling_price' => 3];
        $this->postJson('/api/v1/products', $product + ['cost_price' => 0])->assertStatus(422)->assertJsonValidationErrors('cost_price');
        $this->putJson("/api/v1/products/{$this->apple->id}", ['name' => 'Apple', 'sku' => 'APPLE', 'selling_price' => 2, 'cost_price' => 9])->assertStatus(422);
        $this->assertSame('1.0000', (string) $this->apple->fresh()->cost_price);
    }
}
