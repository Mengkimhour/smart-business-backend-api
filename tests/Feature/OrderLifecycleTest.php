<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\InventoryMovement;
use App\Models\Payment;
use App\Models\Sale;
use Tests\Support\SmallShop;
use Tests\TestCase;

/** ISSUE-002, 014, 035: order status, mark as paid, order numbers. */
class OrderLifecycleTest extends TestCase
{
    use SmallShop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openShop();
        $this->as('manager');
    }

    private function setStatus(Sale $sale, string $status)
    {
        return $this->patchJson("/api/v1/orders/{$sale->id}", ['status' => $status] + ($status === 'cancelled' ? ['reason' => 'Wrong order'] : []));
    }

    private function unpaidOrder(): Sale
    {
        // Saved like an old version did it: payments cannot be deleted any more.
        return $this->unpaidSale(['APPLE' => 2]);
    }

    public function test_a_cancelled_order_stays_cancelled_and_stock_comes_back_once(): void
    {
        $sale = $this->sell(['APPLE' => 3]);
        $this->setStatus($sale, 'cancelled')->assertOk();
        $this->setStatus($sale, 'cancelled')->assertOk();
        $this->setStatus($sale, 'completed')->assertStatus(422);
        $this->setStatus($sale, 'pending')->assertStatus(422);

        $this->assertSame('cancelled', $sale->fresh()->status);
        $this->assertSame(100.0, $this->stock($this->apple));
        $this->assertSame(1, InventoryMovement::where('reason', 'Order cancelled')->count());
    }

    public function test_a_completed_order_cannot_go_back_to_pending(): void
    {
        $sale = $this->sell(['APPLE' => 1]);
        $this->setStatus($sale, 'pending')->assertStatus(422);
        $this->setStatus($sale, 'completed')->assertOk();
    }

    public function test_an_unpaid_order_can_be_completed_and_paid(): void
    {
        $sale = $this->unpaidOrder();
        $this->setStatus($sale, 'completed')->assertOk()->assertJsonPath('data.payment_status', 'unpaid');

        $this->postJson("/api/v1/orders/{$sale->id}/mark-paid", ['method' => 'bank_transfer', 'reference' => 'TX-1'])
            ->assertOk()->assertJsonPath('data.payment_status', 'paid')->assertJsonPath('data.payment_method', 'bank_transfer');

        $payment = Payment::where('payable_id', $sale->id)->where('payable_type', Sale::class)->sole();
        $this->assertSame($sale->total, $payment->amount);
        $this->assertSame('paid', $payment->status);
        $this->assertTrue(ActivityLog::where('action', 'order.marked_paid')->exists());

        $this->postJson("/api/v1/orders/{$sale->id}/mark-paid", ['method' => 'cash'])->assertStatus(422);
        $this->assertSame(1, Payment::where('payable_id', $sale->id)->where('payable_type', Sale::class)->count());
    }

    public function test_mark_paid_rules_and_permissions(): void
    {
        $qr = $this->oldQrSale(['APPLE' => 1]);
        $this->postJson("/api/v1/orders/{$qr->id}/mark-paid", ['method' => 'cash'])->assertStatus(422);

        $sale = $this->unpaidOrder();
        $this->postJson("/api/v1/orders/{$sale->id}/mark-paid", ['method' => 'qr'])->assertStatus(422);

        foreach (['sales', 'customer_service', 'accountant', 'auditor'] as $role) {
            $this->as($role);
            $this->postJson("/api/v1/orders/{$sale->id}/mark-paid", ['method' => 'cash'])->assertForbidden();
        }

        $this->patchJson("/api/v1/orders/{$sale->id}", ['payment_status' => 'paid'])->assertForbidden();
        $this->as('sales');
        $this->patchJson("/api/v1/orders/{$sale->id}", ['payment_status' => 'paid'])->assertStatus(422);
        $this->assertSame('unpaid', $sale->fresh()->payment_status);
    }

    public function test_an_order_number_is_never_used_again(): void
    {
        $this->sell(['APPLE' => 1]);
        $last = $this->sell(['APPLE' => 1]);
        $this->setStatus($last, 'cancelled')->assertOk();
        $this->deleteJson("/api/v1/orders/{$last->id}")->assertOk();

        $next = $this->sell(['APPLE' => 1]);
        $this->assertNotSame($last->number, $next->number);
        $this->assertGreaterThan((int) substr($last->number, 4), (int) substr($next->number, 4));
        // Archived, with its payment. Nothing is deleted.
        $this->assertDatabaseHas('payments', ['payable_id' => $last->id, 'payable_type' => Sale::class]);
        $this->assertNotNull($last->fresh()->archived_at);
    }

    public function test_bulk_delete_tells_which_orders_were_kept(): void
    {
        $open = $this->sell(['APPLE' => 1]);
        $cancelled = $this->sell(['APPLE' => 1]);
        $this->setStatus($cancelled, 'cancelled');

        $this->postJson('/api/v1/orders/bulk-delete', ['ids' => [$open->id, $cancelled->id]])->assertOk()
            ->assertJsonPath('data.deleted', 1)->assertJsonPath('data.skipped.0.name', $open->number);
        $this->assertDatabaseHas('sales', ['id' => $open->id]);
    }
}
