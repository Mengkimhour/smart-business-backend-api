<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Payment;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Sale;
use App\Models\Supplier;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SmallShop;
use Tests\TestCase;

/** PRA-008 and PRA-030: financial history is archived, never deleted, and receipts keep their customer. */
class KeepHistoryTest extends TestCase
{
    use SmallShop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openShop();
        $this->as('super_admin');
    }

    public function test_an_archived_order_leaves_the_list_but_not_the_reports(): void
    {
        $sale = $this->sell(['APPLE' => 5]);
        $this->deleteJson("/api/v1/orders/{$sale->id}")->assertStatus(422); // only cancelled orders
        $this->postJson("/api/v1/orders/{$sale->id}/cancel", ['reason' => 'Wrong order'])->assertOk();
        $before = $this->getJson('/api/v1/reports/overview?range=today')->json('data.sales');
        $this->deleteJson("/api/v1/orders/{$sale->id}")->assertOk();

        $this->getJson('/api/v1/orders')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/orders?archived=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.number', $sale->number);
        $this->getJson("/api/v1/orders/{$sale->id}")->assertOk();
        $this->assertSame([1, 1, 1], [Sale::count(), Payment::count(), $sale->items()->count()]);
        $this->assertSame($before, $this->getJson('/api/v1/reports/overview?range=today')->json('data.sales'));
        $this->assertDatabaseHas('activity_logs', ['action' => 'order.archived', 'subject_id' => $sale->id]);

        $this->as('sales');
        $this->deleteJson("/api/v1/orders/{$sale->id}")->assertForbidden();
    }

    public function test_an_archived_purchase_keeps_its_lines_and_payments(): void
    {
        $supplier = Supplier::create(['business_id' => $this->shop->id, 'name' => 'Farm']);
        $line = fn (int $product, $qty) => ['product_id' => $product, 'qty' => $qty, 'cost' => 1];
        $id = $this->postJson('/api/v1/purchases', ['supplier_id' => $supplier->id, 'payment_status' => 'paid', 'items' => [$line($this->apple->id, 2)]])
            ->assertCreated()->json('data.id');
        $this->putJson("/api/v1/purchases/{$id}", ['supplier_id' => $supplier->id, 'items' => [$line($this->bread->id, 3)]])->assertOk()->assertJsonCount(1, 'data.items');
        $this->assertSame([1, 2], [PurchaseItem::where('purchase_id', $id)->count(), PurchaseItem::withTrashed()->where('purchase_id', $id)->count()]);

        $this->deleteJson("/api/v1/purchases/{$id}")->assertStatus(422); // it has a payment
        $this->postJson("/api/v1/purchases/{$id}/cancel", ['refund_received' => true])->assertOk();
        $this->deleteJson("/api/v1/purchases/{$id}")->assertOk();
        $this->getJson('/api/v1/purchases')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/purchases?archived=1')->assertJsonCount(1, 'data');
        $this->assertSame([1, 1], [Purchase::count(), Payment::where('payable_type', Purchase::class)->count()]);
        $this->deleteJson("/api/v1/suppliers/{$supplier->id}")->assertStatus(409);
    }

    public static function tables(): array
    {
        return array_map(fn ($t) => [$t], ['sales', 'sale_items', 'payments', 'inventory_movements', 'refunds', 'refund_items', 'order_cancellations']);
    }

    #[DataProvider('tables')]
    public function test_the_database_refuses_to_delete_history(string $table): void
    {
        $sale = $this->sell(['APPLE' => 1]);
        $this->postJson("/api/v1/orders/{$sale->id}/cancel", ['reason' => 'Wrong order'])->assertOk();
        $this->assertTrue(DB::table($table)->exists());
        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table($table)->delete());
    }

    public function test_a_business_with_sales_cannot_be_deleted(): void
    {
        $this->sell(['APPLE' => 1]);
        $this->expectException(QueryException::class);
        DB::transaction(fn () => $this->shop->delete());
    }

    public function test_receipts_keep_the_customer_of_the_day_of_the_sale(): void
    {
        $customer = Customer::create(['business_id' => $this->shop->id, 'name' => 'Sok Dara', 'phone' => '012 111 222']);
        $sale = $this->sell(['APPLE' => 1], ['customer_id' => $customer->id]);
        $this->assertSame('012 111 222', $sale->customer_phone);
        $this->deleteJson("/api/v1/customers/{$customer->id}")->assertStatus(409);
        $this->putJson("/api/v1/customers/{$customer->id}", ['name' => 'Another Name', 'status' => 'inactive'])->assertOk();

        $this->getJson("/api/v1/orders/{$sale->id}")->assertJsonPath('data.customer_name', 'Sok Dara');
        $this->getJson('/api/v1/orders?search=sok+dara')->assertJsonCount(1, 'data');
        $unused = $this->customer('Never bought');
        $this->deleteJson("/api/v1/customers/{$unused->id}")->assertOk();
    }

    public function test_people_with_history_are_deactivated_and_not_deleted(): void
    {
        $this->as('sales');
        $this->sell(['APPLE' => 1]);
        $this->as('super_admin');
        $this->deleteJson("/api/v1/users/{$this->staff['sales']->id}")->assertStatus(409);
        $this->deleteJson("/api/v1/users/{$this->staff['warehouse']->id}")->assertOk();
    }
}
