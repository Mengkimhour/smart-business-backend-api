<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\SmallShop;
use Tests\TestCase;

/** ISSUE-001, 004, 039, 048, 049, 061: nothing deletes or changes history by accident. */
class HistoryProtectionTest extends TestCase
{
    use SmallShop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openShop();
        $this->as('super_admin');
    }

    public function test_editing_a_product_does_not_change_its_stock(): void
    {
        Inventory::create(['business_id' => $this->shop->id, 'branch_id' => $this->branchB->id, 'product_id' => $this->apple->id, 'quantity' => 10]);
        $data = ['name' => 'Green Apple', 'sku' => 'APPLE', 'cost_price' => 1, 'selling_price' => 2];

        for ($i = 0; $i < 3; $i++) {
            $this->putJson("/api/v1/products/{$this->apple->id}", $data)->assertOk()->assertJsonPath('data.name', 'Green Apple');
        }

        $this->assertSame([100.0, 10.0], [$this->stock($this->apple, $this->branchA), $this->stock($this->apple, $this->branchB)]);
        $this->assertSame(0, InventoryMovement::count());
        $this->putJson("/api/v1/products/{$this->apple->id}", $data + ['stock' => 110])->assertStatus(422)->assertJsonValidationErrors('stock');
        $this->assertSame(110.0, $this->stock($this->apple));
    }

    public function test_a_branch_with_history_cannot_be_deleted(): void
    {
        $sale = $this->sell(['APPLE' => 1]);
        $this->deleteJson("/api/v1/branches/{$this->branchA->id}")->assertStatus(409);
        $empty = $this->branch('Empty', 'E');

        $this->postJson('/api/v1/branches/bulk-delete', ['ids' => [$this->branchA->id, $empty->id]])->assertOk()
            ->assertJsonPath('data.deleted', 1)->assertJsonPath('data.skipped.0.id', $this->branchA->id);

        $this->assertDatabaseHas('sales', ['id' => $sale->id]);
        $this->assertDatabaseMissing('branches', ['id' => $empty->id]);
        $this->putJson("/api/v1/branches/{$this->branchA->id}", ['name' => 'Branch A', 'code' => 'A', 'status' => 'inactive'])->assertOk();
        $this->getJson("/api/v1/orders/{$sale->id}")->assertOk()->assertJsonPath('data.branch_name', 'Branch A');
    }

    public function test_the_database_also_protects_branch_history(): void
    {
        $this->sell(['APPLE' => 1]);
        $this->expectException(QueryException::class);
        DB::transaction(fn () => Branch::whereKey($this->branchA->id)->delete());
    }

    public function test_stock_cannot_become_negative_in_the_database(): void
    {
        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table('inventory')->where('product_id', $this->apple->id)->update(['quantity' => -1]));
    }

    public function test_a_product_with_history_cannot_be_deleted_but_archived(): void
    {
        $sale = $this->sell(['APPLE' => 1]);
        $this->deleteJson("/api/v1/products/{$this->apple->id}")->assertStatus(409);
        $new = $this->postJson('/api/v1/products', ['name' => 'Mistake', 'sku' => 'NEW', 'cost_price' => 1, 'selling_price' => 2, 'stock' => 5])
            ->assertCreated()->json('data.id');

        $this->postJson('/api/v1/products/bulk-delete', ['ids' => [$this->apple->id, $new]])->assertOk()
            ->assertJsonPath('data.deleted', 0)->assertJsonPath('data.skipped.0.name', 'Apple')->assertJsonPath('data.skipped.1.name', 'Mistake');
        // Also the opening stock of a new product is a stock movement, so the product stays.
        $this->assertDatabaseHas('inventory_movements', ['product_id' => $new, 'reason' => 'Opening stock']);

        $never = $this->postJson('/api/v1/products', ['name' => 'Never used', 'sku' => 'NEVER', 'cost_price' => 1, 'selling_price' => 2])
            ->assertCreated()->json('data.id');
        $this->deleteJson("/api/v1/products/{$never}")->assertOk();
        $this->assertDatabaseMissing('products', ['id' => $never]);
        $this->assertDatabaseHas('inventory_movements', ['product_id' => $this->apple->id]);

        $this->putJson("/api/v1/products/{$this->apple->id}", ['name' => 'Apple', 'sku' => 'APPLE', 'cost_price' => 1, 'selling_price' => 2, 'status' => 'inactive'])->assertOk();
        $this->checkout(['APPLE' => 1])->assertStatus(422);
        $this->getJson("/api/v1/orders/{$sale->id}")->assertJsonPath('data.items.0.name', 'Apple');
    }

    public function test_a_role_with_users_or_invitations_cannot_be_deleted(): void
    {
        $role = Role::create(['business_id' => $this->shop->id, 'name' => 'Helper', 'slug' => 'helper']);
        $user = User::create(['business_id' => $this->shop->id, 'role_id' => $role->id, 'name' => 'H', 'email' => 'h@small.shop', 'password' => 'secret-password', 'status' => 'active']);
        $this->deleteJson("/api/v1/roles/{$role->id}")->assertStatus(409);
        $this->assertSame($role->id, $user->fresh()->role_id);
        $user->delete();

        $this->postJson('/api/v1/auth/invitations', ['email' => 'new@small.shop', 'role_id' => $role->id])->assertCreated();
        $this->deleteJson("/api/v1/roles/{$role->id}")->assertStatus(409);
        DB::table('user_invitations')->update(['revoked_at' => now()]);
        $this->deleteJson("/api/v1/roles/{$role->id}")->assertOk();
    }

    public function test_bulk_delete_reports_ids_that_do_not_exist(): void
    {
        $foreign = Product::withoutGlobalScopes()->where('sku', 'SKU-1001')->firstOrFail();
        $this->postJson('/api/v1/products/bulk-delete', ['ids' => [$foreign->id]])->assertOk()
            ->assertJsonPath('data.deleted', 0)->assertJsonPath('data.not_found', 1);
        $this->assertDatabaseHas('products', ['id' => $foreign->id]);
    }

    public function test_a_stock_adjustment_needs_a_reason(): void
    {
        $this->postJson('/api/v1/inventory/adjust', ['product_id' => $this->apple->id, 'type' => 'in', 'qty' => 5])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson('/api/v1/inventory/adjust', ['product_id' => $this->apple->id, 'type' => 'in', 'qty' => 5, 'reason' => 'Counted again'])->assertOk()->assertJsonPath('data.stock', 105);
        $this->postJson('/api/v1/inventory/adjust', ['product_id' => $this->apple->id, 'type' => 'out', 'qty' => 2, 'reason' => '  ', 'branch_id' => $this->branchA->id])->assertStatus(422);
        $this->postJson('/api/v1/inventory/adjust', ['product_id' => $this->apple->id, 'type' => 'out', 'qty' => 2, 'reason' => 'Damaged', 'branch_id' => $this->branchA->id])->assertOk();
        $this->assertSame(['Counted again', 'Damaged'], InventoryMovement::orderBy('id')->pluck('reason')->all());
        $this->postJson('/api/v1/inventory/adjust', ['product_id' => $this->apple->id, 'type' => 'out', 'qty' => 1000, 'reason' => 'Damaged'])->assertStatus(422)->assertJsonValidationErrors('items');
        $this->assertSame(103.0, $this->stock($this->apple));
        $this->assertSame(0, Sale::count());
    }
}
