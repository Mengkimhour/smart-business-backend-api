<?php

namespace Tests\Feature;

use App\Models\InventoryMovement;
use App\Models\Refund;
use App\Models\Sale;
use Tests\Support\SmallShop;
use Tests\TestCase;

/** ISSUE-003: refunds have their own process and never create a sale. */
class RefundTest extends TestCase
{
    use SmallShop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openShop();
        $this->as('manager');
    }

    private function refund(Sale $sale, array $quantities, array $extra = [])
    {
        $items = $sale->items()->orderBy('id')->get()->values();

        return $this->postJson("/api/v1/orders/{$sale->id}/refunds", $extra + [
            'items' => array_map(fn ($index, $qty) => ['sale_item_id' => $items[$index]->id, 'qty' => $qty], array_keys($quantities), $quantities),
            'method' => 'cash', 'reason' => 'Damaged',
        ]);
    }

    public function test_the_old_refund_mode_of_the_checkout_is_refused(): void
    {
        $this->checkout(['APPLE' => 1], ['mode' => 'refund'])->assertStatus(422)->assertJsonValidationErrors('mode');
        $this->assertSame(0, Sale::count());
        $this->assertSame(100.0, $this->stock($this->apple));
    }

    public function test_partial_refund_returns_money_tax_and_stock_once(): void
    {
        // 4 x 2.00 = 8.00, discount 10% = 0.80, tax 10% of 7.20 = 0.72, total 7.92
        $sale = $this->sell(['APPLE' => 4], ['discount_percent' => 10]);
        $this->assertSame('7.92', $sale->total);
        $this->assertSame(96.0, $this->stock($this->apple));

        // 1 of 4: net 1.80, tax 0.18, total 1.98
        $this->refund($sale, [0 => 1])->assertCreated()
            ->assertJsonPath('data.net', 1.8)->assertJsonPath('data.tax', 0.18)->assertJsonPath('data.total', 1.98)
            ->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.number', fn ($number) => preg_match('/\AREF-\d{5}\z/', $number) === 1);

        $this->assertSame(97.0, $this->stock($this->apple));
        $sale->refresh();
        $this->assertSame('completed', $sale->status);
        $this->assertSame('partially_refunded', $sale->payment_status);
        $this->assertSame('7.92', $sale->total, 'the original sale does not change');
        $this->assertSame(1, InventoryMovement::where('reason', 'Customer return')->count());
    }

    public function test_many_small_refunds_add_up_to_the_exact_total(): void
    {
        // 3 x 1.25 + 1 x 2.00 = 5.75, discount 7% = 0.40, tax 10% of 5.35 = 0.54 (0.535), total 5.89
        $sale = $this->sell(['BREAD' => 3, 'APPLE' => 1], ['discount_percent' => 7, 'currency' => 'KHR']);
        $this->assertSame('5.89', $sale->total);

        foreach ([[0 => 1], [0 => 1], [1 => 1], [0 => 1]] as $step) {
            $this->refund($sale, $step)->assertCreated();
        }

        $refunds = Refund::where('sale_id', $sale->id)->get();
        $this->assertEqualsWithDelta(5.89, $refunds->sum('total'), 0.0001);
        $this->assertEqualsWithDelta(5.35, $refunds->sum('net'), 0.0001);
        $this->assertEqualsWithDelta((float) $sale->total_in_currency, $refunds->sum('total_in_currency'), 0.0001);
        $this->assertSame(23560.0, (float) $sale->total_in_currency);
        $this->assertSame('refunded', $sale->fresh()->payment_status);
        $this->assertSame(100.0, $this->stock($this->bread));
        $this->assertSame(100.0, $this->stock($this->apple));

        foreach ($refunds as $refund) {
            $this->assertEqualsWithDelta((float) $refund->net, (float) $refund->items->sum('net'), 0.0001);
        }

        $this->refund($sale, [0 => 1])->assertStatus(422);
    }

    public function test_more_than_the_sold_quantity_cannot_be_refunded(): void
    {
        $sale = $this->sell(['APPLE' => 2]);
        $this->refund($sale, [0 => 3])->assertStatus(422)->assertJsonValidationErrors('items.0.qty');
        $this->refund($sale, [0 => 1])->assertCreated();
        $this->refund($sale, [0 => 2])->assertStatus(422);
        $this->assertSame(99.0, $this->stock($this->apple));
    }

    public function test_a_repeated_request_creates_one_refund(): void
    {
        $sale = $this->sell(['APPLE' => 2]);
        $first = $this->refund($sale, [0 => 1], ['idempotency_key' => 'refund-key-1'])->assertCreated();
        $second = $this->refund($sale, [0 => 1], ['idempotency_key' => 'refund-key-1'])->assertOk();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, Refund::count());
        $this->assertSame(99.0, $this->stock($this->apple));
    }

    public function test_damaged_items_do_not_go_back_to_stock(): void
    {
        $sale = $this->sell(['APPLE' => 2]);
        $item = $sale->items()->first();
        $this->postJson("/api/v1/orders/{$sale->id}/refunds", [
            'items' => [['sale_item_id' => $item->id, 'qty' => 1, 'restock' => false]], 'method' => 'cash', 'reason' => 'Broken',
        ])->assertCreated()->assertJsonPath('data.items.0.restocked', false);
        $this->assertSame(98.0, $this->stock($this->apple));
    }

    public function test_a_card_refund_is_only_recorded_until_the_bank_reference_is_known(): void
    {
        $sale = $this->sell(['APPLE' => 1], ['payment_method' => 'card']);
        $id = $this->refund($sale, [0 => 1], ['method' => 'card'])->assertCreated()
            ->assertJsonPath('data.status', 'recorded')->assertJsonPath('data.confirmed_at', null)->json('data.id');

        $this->postJson("/api/v1/refunds/{$id}/confirm", [])->assertStatus(422);
        $this->postJson("/api/v1/refunds/{$id}/confirm", ['external_reference' => 'BANK-77'])->assertOk()
            ->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.external_reference', 'BANK-77');
        $this->postJson("/api/v1/refunds/{$id}/confirm", ['external_reference' => 'BANK-78'])->assertStatus(422);
    }

    public function test_cancelled_unpaid_and_foreign_orders_cannot_be_refunded(): void
    {
        $qr = $this->oldQrSale(['APPLE' => 1]);
        $this->refund($qr, [0 => 1])->assertStatus(422);

        $sale = $this->sell(['APPLE' => 1]);
        $other = $this->sell(['BREAD' => 1]);
        $this->postJson("/api/v1/orders/{$sale->id}/refunds", [
            'items' => [['sale_item_id' => $other->items()->value('id'), 'qty' => 1]], 'method' => 'cash', 'reason' => 'x',
        ])->assertStatus(422);

        $this->patchJson("/api/v1/orders/{$sale->id}", ['status' => 'cancelled', 'reason' => 'Wrong order'])->assertOk();
        $this->refund($sale, [0 => 1])->assertStatus(422);

        $this->actingAsRole('sokha@sbs.com'); // another business
        $this->refund($other, [0 => 1])->assertNotFound();
    }

    public function test_an_order_with_refunds_cannot_be_cancelled(): void
    {
        $sale = $this->sell(['APPLE' => 2]);
        $this->refund($sale, [0 => 1])->assertCreated();
        $this->patchJson("/api/v1/orders/{$sale->id}", ['status' => 'cancelled', 'reason' => 'Wrong order'])->assertStatus(422);
        $this->assertSame(99.0, $this->stock($this->apple));
    }

    public function test_permissions_for_each_role(): void
    {
        $sale = $this->sell(['APPLE' => 9]);

        foreach (['super_admin' => 201, 'admin' => 201, 'manager' => 201, 'accountant' => 403, 'sales' => 403,
            'inventory' => 403, 'purchase' => 403, 'warehouse' => 403, 'customer_service' => 403, 'auditor' => 403] as $role => $status) {
            $this->as($role);
            $this->refund($sale, [0 => 1])->assertStatus($status);
        }

        foreach (['accountant' => 200, 'sales' => 200, 'auditor' => 200, 'warehouse' => 403, 'purchase' => 403] as $role => $status) {
            $this->as($role);
            $this->getJson('/api/v1/refunds')->assertStatus($status);
        }
    }
}
