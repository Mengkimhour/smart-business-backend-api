<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Purchase;
use App\Models\Supplier;
use Tests\Support\SmallShop;
use Tests\TestCase;

/** ISSUE-032, 038, 062: edit, cancel, pay and receive purchases. */
class PurchaseLifecycleTest extends TestCase
{
    use SmallShop;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openShop();
        $this->supplier = Supplier::create(['business_id' => $this->shop->id, 'name' => 'Supplier']);
        $this->as('manager');
    }

    private function body(float $qty = 10, float $cost = 1, array $extra = []): array
    {
        return $extra + ['supplier_id' => $this->supplier->id, 'branch_id' => $this->branchA->id,
            'items' => [['product_id' => $this->apple->id, 'qty' => $qty, 'cost' => $cost]]];
    }

    private function order(float $qty = 10, float $cost = 1, array $extra = []): int
    {
        return $this->postJson('/api/v1/purchases', $this->body($qty, $cost, $extra))->assertCreated()->json('data.id');
    }

    public function test_small_unit_costs_are_not_rounded_before_the_multiplication(): void
    {
        $this->postJson('/api/v1/purchases', $this->body(1000, 0.335))->assertCreated()
            ->assertJsonPath('data.total', 335)->assertJsonPath('data.items.0.cost', 0.335);
        $this->postJson('/api/v1/purchases', $this->body(3, 0.115))->assertCreated()->assertJsonPath('data.total', 0.35); // 0.345
        $this->postJson('/api/v1/purchases', $this->body(1, 0.12345))->assertStatus(422);
    }

    public function test_an_open_order_can_be_edited_and_then_received_once(): void
    {
        $id = $this->order();
        $this->putJson("/api/v1/purchases/{$id}", $this->body(12, 1.5, ['note' => 'changed']))->assertOk()
            ->assertJsonPath('data.total', 18)->assertJsonPath('data.note', 'changed');

        $this->postJson("/api/v1/purchases/{$id}/receive")->assertOk();
        $this->postJson("/api/v1/purchases/{$id}/receive")->assertOk();
        $this->assertSame(112.0, $this->stock($this->apple));

        $this->putJson("/api/v1/purchases/{$id}", $this->body(1))->assertStatus(422);
        $this->postJson("/api/v1/purchases/{$id}/cancel")->assertStatus(422);
        $this->deleteJson("/api/v1/purchases/{$id}")->assertStatus(422);
    }

    public function test_a_cancelled_order_cannot_be_received(): void
    {
        $id = $this->order();
        $this->postJson("/api/v1/purchases/{$id}/cancel", ['reason' => 'Too late'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson("/api/v1/purchases/{$id}/cancel")->assertOk();
        $this->postJson("/api/v1/purchases/{$id}/receive")->assertStatus(422);
        $this->postJson("/api/v1/purchases/{$id}/payments", ['amount' => 1, 'method' => 'cash'])->assertStatus(422);
        $this->assertSame(100.0, $this->stock($this->apple));
    }

    public function test_later_payments_and_the_open_amount(): void
    {
        $id = $this->order();
        $pay = fn (float $amount) => $this->postJson("/api/v1/purchases/{$id}/payments", ['amount' => $amount, 'method' => 'bank_transfer', 'reference' => 'T1']);

        $pay(4)->assertOk()->assertJsonPath('data.payment_status', 'partial')->assertJsonPath('data.amount_due', 6);
        $pay(6.01)->assertStatus(422)->assertJsonValidationErrors('amount');
        $pay(0)->assertStatus(422);
        $pay(6)->assertOk()->assertJsonPath('data.payment_status', 'paid')->assertJsonCount(2, 'data.payments');
        $pay(1)->assertStatus(422);
        $this->assertEquals(10, Payment::where('payable_type', Purchase::class)->where('payable_id', $id)->sum('amount'));
    }

    public function test_a_paid_order_needs_the_money_back_before_it_is_cancelled(): void
    {
        $id = $this->order(10, 1, ['payment_status' => 'paid', 'payment_method' => 'cash']);
        $this->putJson("/api/v1/purchases/{$id}", $this->body(5))->assertStatus(422);
        $this->deleteJson("/api/v1/purchases/{$id}")->assertStatus(422);
        $this->postJson("/api/v1/purchases/{$id}/cancel")->assertStatus(422)->assertJsonValidationErrors('refund_received');
        $this->postJson("/api/v1/purchases/{$id}/cancel", ['refund_received' => true])->assertOk()->assertJsonPath('data.payment_status', 'refunded');
        $this->assertSame('refunded', Payment::where('payable_type', Purchase::class)->where('payable_id', $id)->value('status'));
    }

    public function test_partial_payment_needs_an_amount(): void
    {
        $this->postJson('/api/v1/purchases', $this->body(10, 1, ['payment_status' => 'partial']))->assertStatus(422)->assertJsonValidationErrors('amount_paid');
        $this->postJson('/api/v1/purchases', $this->body(10, 1, ['payment_status' => 'partial', 'amount_paid' => 2.5]))->assertCreated()
            ->assertJsonPath('data.amount_due', 7.5);
    }

    public function test_bulk_delete_and_numbers(): void
    {
        [$open, $received] = [$this->order(), $this->order()];
        $this->postJson("/api/v1/purchases/{$received}/receive")->assertOk();
        $number = Purchase::find($open)->number;

        $this->postJson('/api/v1/purchases/bulk-delete', ['ids' => [$open, $received]])->assertOk()
            ->assertJsonPath('data.deleted', 1)->assertJsonPath('data.skipped.0.id', $received);
        $this->assertNotSame($number, Purchase::find($this->order())->number);
    }

    public function test_permissions(): void
    {
        $id = $this->order();
        $calls = [
            'edit' => fn () => $this->putJson("/api/v1/purchases/{$id}", $this->body()),
            'pay' => fn () => $this->postJson("/api/v1/purchases/{$id}/payments", ['amount' => 0.01, 'method' => 'cash']),
            'delete' => fn () => $this->postJson('/api/v1/purchases/bulk-delete', ['ids' => [0]]),
        ];
        $expected = ['purchase' => [200, 200, 200], 'warehouse' => [200, 403, 403], 'accountant' => [403, 403, 403],
            'auditor' => [403, 403, 403], 'sales' => [403, 403, 403]];

        foreach ($expected as $role => $statuses) {
            $this->as($role);
            foreach (array_values($calls) as $i => $call) {
                $call()->assertStatus($statuses[$i]);
            }
        }

        $this->actingAsRole('sokha@sbs.com');
        $this->postJson("/api/v1/purchases/{$id}/cancel")->assertNotFound();
    }
}
