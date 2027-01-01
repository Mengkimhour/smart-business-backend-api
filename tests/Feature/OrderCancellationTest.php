<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\InventoryMovement;
use App\Models\OrderCancellation;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Sale;
use Illuminate\Support\Carbon;
use Tests\Support\SmallShop;
use Tests\TestCase;

/** PRA-006 and PRA-007: who may cancel a paid order, and what a cancellation does to the reports. */
class OrderCancellationTest extends TestCase
{
    use SmallShop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openShop();
        $this->as('sales');
    }

    private function cancel(Sale $sale, array $data = [])
    {
        return $this->postJson("/api/v1/orders/{$sale->id}/cancel", $data + ['reason' => 'Customer changed their mind']);
    }

    private function revenue(string $from, string $to): array
    {
        $sales = $this->getJson("/api/v1/reports/overview?range=custom&from={$from}&to={$to}")->assertOk()->json('data.sales');

        return [$sales['grossSales'], $sales['refunds'], $sales['revenue'], $sales['orders']];
    }

    public function test_a_cashier_cannot_cancel_a_paid_order(): void
    {
        $sale = $this->sell(['APPLE' => 2]);

        foreach (['sales', 'customer_service'] as $role) {
            $this->as($role);
            $this->cancel($sale)->assertForbidden();
            $this->patchJson("/api/v1/orders/{$sale->id}", ['status' => 'cancelled', 'reason' => 'Trick'])->assertForbidden();
        }

        $this->assertSame(['completed', 'paid'], [$sale->fresh()->status, $sale->fresh()->payment_status]);
        $this->assertSame(98.0, $this->stock($this->apple));
        $this->assertSame([0, 0], [Refund::count(), OrderCancellation::count()]);
    }

    public function test_a_cashier_asks_and_a_manager_approves(): void
    {
        $sale = $this->sell(['APPLE' => 2]);
        $this->postJson("/api/v1/orders/{$sale->id}/cancellation-requests", [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $request = $this->postJson("/api/v1/orders/{$sale->id}/cancellation-requests", ['reason' => 'Wrong customer'])->assertCreated()
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.cancellation_request.reason', 'Wrong customer')
            ->json('data.cancellation_request.id');

        // Nothing has changed yet, and a second request is not needed.
        $this->assertSame(98.0, $this->stock($this->apple));
        $this->postJson("/api/v1/orders/{$sale->id}/cancellation-requests", ['reason' => 'Again'])->assertStatus(409);
        $this->postJson("/api/v1/cancellation-requests/{$request}/approve")->assertForbidden();

        $manager = $this->as('manager');
        $this->getJson('/api/v1/orders?cancellation_requested=1')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/cancellation-requests/{$request}/approve", ['note' => 'OK'])->assertOk()
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.requested_by', 'Sales')->assertJsonPath('data.decided_by', 'Manager')
            ->assertJsonPath('data.status_before', 'completed')->assertJsonPath('data.status_after', 'cancelled')
            ->assertJsonPath('data.payment_status_before', 'paid')->assertJsonPath('data.payment_status_after', 'refunded')
            ->assertJsonPath('data.refund.total', 4.4)->assertJsonPath('data.stock_returned.0.quantity', '2.000');

        $this->postJson("/api/v1/cancellation-requests/{$request}/approve")->assertStatus(422);
        $this->cancel($sale)->assertOk(); // already cancelled: nothing happens

        $sale->refresh();
        $this->assertSame(['cancelled', 'refunded', $manager->id, 'Wrong customer'], [$sale->status, $sale->payment_status, $sale->cancelled_by, $sale->cancel_reason]);
        $this->assertSame(100.0, $this->stock($this->apple));
        $this->assertSame(1, InventoryMovement::where('reason', 'Order cancelled')->count());
        $this->assertSame(1, Refund::where('kind', 'cancellation')->count());
        $this->assertSame(['order.cancellation_requested', 'order.cancelled'],
            ActivityLog::where('action', 'like', 'order.cancel%')->orderBy('id')->pluck('action')->all());
    }

    public function test_a_manager_rejects_with_a_note(): void
    {
        $sale = $this->sell(['APPLE' => 1]);
        $request = $this->postJson("/api/v1/orders/{$sale->id}/cancellation-requests", ['reason' => 'Mistake'])->json('data.cancellation_request.id');

        $this->as('manager');
        $this->postJson("/api/v1/cancellation-requests/{$request}/reject")->assertStatus(422)->assertJsonValidationErrors('note');
        $this->postJson("/api/v1/cancellation-requests/{$request}/reject", ['note' => 'The sale is correct'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame(['completed', 'paid', 99.0], [$sale->fresh()->status, $sale->fresh()->payment_status, $this->stock($this->apple)]);

        // The cashier can ask again later.
        $this->as('sales');
        $this->postJson("/api/v1/orders/{$sale->id}/cancellation-requests", ['reason' => 'Really'])->assertCreated();
    }

    public function test_an_unpaid_order_is_closed_without_a_refund(): void
    {
        $sale = $this->unpaidSale(['APPLE' => 3]);
        $this->postJson("/api/v1/orders/{$sale->id}/cancel", [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->cancel($sale)->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.payment_status', 'unpaid');

        $this->assertSame(0, Refund::count());
        $this->assertSame(100.0, $this->stock($this->apple));
        $this->assertSame('unpaid', OrderCancellation::sole()->payment_status_after);
    }

    public function test_a_card_refund_is_finished_only_after_the_bank_reference(): void
    {
        $sale = $this->sell(['APPLE' => 1], ['payment_method' => 'card']);
        $this->as('manager');
        $this->cancel($sale)->assertOk()->assertJsonPath('data.refund_unconfirmed', true);
        $refund = Refund::sole();
        $this->assertSame(['recorded', null], [$refund->status, $refund->confirmed_at]);
        $this->assertSame('paid', Payment::where('payable_id', $sale->id)->sole()->status);

        $this->postJson("/api/v1/refunds/{$refund->id}/confirm", ['external_reference' => 'BANK-77'])->assertOk();
        $this->assertSame('refunded', Payment::where('payable_id', $sale->id)->sole()->status);
        $this->getJson("/api/v1/orders/{$sale->id}")->assertJsonPath('data.refund_unconfirmed', false);
    }

    public function test_an_order_with_refunds_cannot_be_cancelled(): void
    {
        $sale = $this->sell(['APPLE' => 2]);
        $this->as('manager');
        $this->postJson("/api/v1/orders/{$sale->id}/refunds", [
            'items' => [['sale_item_id' => $sale->items()->value('id'), 'qty' => 1]], 'method' => 'cash', 'reason' => 'Broken',
        ])->assertCreated();
        $this->cancel($sale)->assertStatus(422);
        $this->assertSame(99.0, $this->stock($this->apple));
    }

    /** The example of the audit: 100 USD in January, cancelled in February. */
    public function test_a_cancellation_never_changes_an_earlier_month(): void
    {
        // 50 apples x 2.00 = 100.00. 31 January, 23:30 in Phnom Penh.
        Carbon::setTestNow('2026-01-31 16:30:00');
        $sale = $this->sell(['APPLE' => 50]);
        $this->as('super_admin');
        $january = $this->revenue('2026-01-01', '2026-01-31');
        $this->assertEquals([100, 0, 100, 1], $january);

        // 1 February, 00:30 in Phnom Penh (still January in UTC).
        Carbon::setTestNow('2026-01-31 17:30:00');
        $this->cancel($sale)->assertOk();

        $this->assertSame($january, $this->revenue('2026-01-01', '2026-01-31'));
        $this->assertEquals([0, 100, -100, 0], $this->revenue('2026-02-01', '2026-02-28'));
        $this->assertEquals([100, 100, 0, 1], $this->revenue('2026-01-01', '2026-02-28'));

        $profit = fn (string $from, string $to) => $this->getJson("/api/v1/reports/overview?range=custom&from={$from}&to={$to}")->json('data.profit');
        $this->assertEquals([50, 50], [$profit('2026-01-01', '2026-01-31')['cogs'], $profit('2026-01-01', '2026-01-31')['grossProfit']]);
        $this->assertEquals([-50, -50], [$profit('2026-02-01', '2026-02-28')['cogs'], $profit('2026-02-01', '2026-02-28')['grossProfit']]);

        // The dashboard and the CSV export follow the same rule.
        $this->assertEquals(100, $this->getJson('/api/v1/dashboard?range=custom&from=2026-01-01&to=2026-01-31')->json('data.kpis.revenue.value'));
        $this->assertEquals(-100, $this->getJson('/api/v1/dashboard?range=custom&from=2026-02-01&to=2026-02-28')->json('data.kpis.revenue.value'));
        $this->assertEquals(-100, $this->getJson('/api/v1/reports/export?range=custom&from=2026-02-01&to=2026-02-28')->json('data.sales.revenue'));

        // The receipt keeps its own day.
        $this->getJson("/api/v1/orders/{$sale->id}")->assertJsonPath('data.created_at', '2026-01-31T16:30:00.000000Z')
            ->assertJsonPath('data.cancelled_at', '2026-01-31T17:30:00.000000Z')->assertJsonPath('data.total', 110);
    }

    /** PRA-014: an old unpaid order is revenue on the day when the customer pays. */
    public function test_revenue_counts_on_the_day_of_the_payment(): void
    {
        Carbon::setTestNow('2026-03-30 05:00:00');
        $sale = $this->unpaidSale(['APPLE' => 10], 'completed');
        $this->as('super_admin');
        $this->assertEquals([0, 0, 0, 0], $this->revenue('2026-03-01', '2026-03-31'));

        Carbon::setTestNow('2026-04-02 05:00:00');
        $this->postJson("/api/v1/orders/{$sale->id}/mark-paid", ['method' => 'cash'])->assertOk()
            ->assertJsonPath('data.paid_at', '2026-04-02T05:00:00.000000Z')->assertJsonPath('data.completed_at', '2026-03-30T05:00:00.000000Z');

        $this->assertEquals([0, 0, 0, 0], $this->revenue('2026-03-01', '2026-03-31'));
        $this->assertEquals([20, 0, 20, 1], $this->revenue('2026-04-01', '2026-04-30'));
    }

    public function test_an_old_partly_paid_order_is_completed_with_the_rest_of_the_money(): void
    {
        $sale = $this->unpaidSale(['APPLE' => 10]); // total 22.00
        $sale->update(['payment_status' => 'partial']);
        $sale->payments()->create(['business_id' => $this->shop->id, 'method' => 'cash', 'amount' => 5, 'status' => 'paid', 'paid_at' => now()]);
        $this->as('super_admin');
        $today = now('Asia/Phnom_Penh')->toDateString();
        $this->assertEquals([0, 0, 0, 0], $this->revenue($today, $today));

        $this->postJson("/api/v1/orders/{$sale->id}/mark-paid", ['method' => 'card'])->assertOk();
        $this->assertSame(['5.00', '17.00'], $sale->payments()->orderBy('id')->pluck('amount')->all());
        $this->assertEquals([20, 0, 20, 1], $this->revenue($today, $today));
    }

    public function test_cancelling_a_partly_paid_order_returns_only_what_was_paid(): void
    {
        $sale = $this->unpaidSale(['APPLE' => 10]);
        $sale->update(['payment_status' => 'partial']);
        $sale->payments()->create(['business_id' => $this->shop->id, 'method' => 'cash', 'amount' => 5.5, 'status' => 'paid', 'paid_at' => now()]);
        $this->cancel($sale)->assertForbidden(); // money was received, so this needs a manager
        $this->as('super_admin');
        $this->cancel($sale)->assertOk();

        $this->assertSame(['5.50', '5.00', '0.50'], array_values(Refund::sole()->only(['total', 'net', 'tax'])));
        $today = now('Asia/Phnom_Penh')->toDateString();
        $this->assertEquals([0, 0, 0, 0], $this->revenue($today, $today)); // it never was revenue
        $this->assertSame(100.0, $this->stock($this->apple));
    }
}
