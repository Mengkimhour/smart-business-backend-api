<?php

namespace App\Services;

use App\Models\OrderCancellation;
use App\Models\Refund;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cancels orders. There are two different cases:
 *
 * - Unpaid order: it is closed and its stock comes back. No money was received.
 * - Paid order: only a user with "orders.cancel" decides. The sale keeps its day in the reports.
 *   The money that goes back is a refund record of today.
 *
 * A cashier asks for the cancellation of a paid order, and a manager approves or rejects it.
 * The sale row is locked first, so an order is cancelled only once and its stock comes back once.
 */
class OrderCancellationService
{
    private const METHODS = ['cash', 'card', 'bank_transfer'];

    public function __construct(
        private InventoryService $inventory,
        private RefundService $refunds,
        private UnresolvedPaymentService $oldPayments
    ) {}

    /** Ask a manager to cancel the order. Nothing changes yet. */
    public function request(int $saleId, User $user, string $reason): OrderCancellation
    {
        return DB::transaction(function () use ($saleId, $user, $reason) {
            $sale = $this->lock($saleId);
            $this->assertOpen($sale);

            abort_if($this->pending($sale) !== null, 409, 'Somebody already asked to cancel this order.');

            $request = $this->newRecord($sale, $user, $reason);
            ActivityLogger::record('order.cancellation_requested', $sale, ['number' => $sale->number, 'reason' => $reason]);

            return $request;
        });
    }

    /**
     * Cancel now. An order that is already cancelled is returned without another change.
     *
     * @param  array{reason: string, refund_method?: ?string, external_reference?: ?string}  $data
     */
    public function cancel(int $saleId, User $user, array $data, bool $paymentDecided = false): Sale
    {
        return DB::transaction(function () use ($saleId, $user, $data, $paymentDecided) {
            $sale = $this->lock($saleId);

            if ($sale->status === 'cancelled') {
                return $sale;
            }

            if ($this->hasMoney($sale) && ! $user->hasPermission('orders.cancel')) {
                abort(403, 'This order is paid. Ask a manager to cancel it.');
            }

            $record = $this->pending($sale) ?? $this->newRecord($sale, $user, $data['reason']);
            $this->apply($sale, $record, $user, $data, $paymentDecided);

            return $sale;
        });
    }

    /** @param array{note?: ?string, refund_method?: ?string, external_reference?: ?string} $data */
    public function approve(int $requestId, User $user, array $data): OrderCancellation
    {
        return DB::transaction(function () use ($requestId, $user, $data) {
            [$sale, $request] = $this->lockRequest($requestId);
            $this->apply($sale, $request, $user, ['reason' => $request->reason] + $data, false);

            return $request;
        });
    }

    public function reject(int $requestId, User $user, string $note): OrderCancellation
    {
        return DB::transaction(function () use ($requestId, $user, $note) {
            [$sale, $request] = $this->lockRequest($requestId);
            $request->update([
                'status' => 'rejected', 'decided_by' => $user->id, 'decided_at' => now(), 'decision_note' => $note,
                'status_after' => $sale->status, 'payment_status_after' => $sale->payment_status,
            ]);
            ActivityLogger::record('order.cancellation_rejected', $sale, ['number' => $sale->number, 'note' => $note]);

            return $request;
        });
    }

    private function apply(Sale $sale, OrderCancellation $record, User $user, array $data, bool $paymentDecided): void
    {
        $this->assertOpen($sale);

        if (! $paymentDecided) {
            $this->oldPayments->assertDecided($sale);
        }

        $sale->payments()->orderBy('id')->lockForUpdate()->get();
        $refund = $this->hasMoney($sale) ? $this->returnMoneyAndStock($sale, $user, $data) : null;

        if (! $refund) {
            $this->returnStock($sale, $user);
            $sale->payments()->whereIn('status', ['pending', 'needs_review'])->update(['status' => 'cancelled', 'updated_at' => now()]);
        }

        $sale->update([
            'status' => 'cancelled', 'cancelled_by' => $user->id, 'cancel_reason' => $record->reason, 'cancelled_at' => now(),
        ]);

        $record->update([
            'status' => 'approved', 'decided_by' => $user->id, 'decided_at' => now(), 'decision_note' => $data['note'] ?? null,
            'status_after' => $sale->status, 'payment_status_after' => $sale->payment_status, 'refund_id' => $refund?->id,
            'stock_returned' => $sale->items()->whereNotNull('product_id')->orderBy('id')->get()
                ->map(fn ($item) => ['product_id' => $item->product_id, 'name' => $item->name, 'quantity' => (string) $item->quantity])->all(),
        ]);

        ActivityLogger::record('order.cancelled', $sale, [
            'number' => $sale->number, 'reason' => $record->reason, 'requested_by' => $record->requested_by,
            'status_before' => $record->status_before, 'payment_status_before' => $record->payment_status_before,
            'refund' => $refund?->number, 'refund_total' => $refund?->total,
        ]);
    }

    private function returnMoneyAndStock(Sale $sale, User $user, array $data): Refund
    {
        $paidWith = $sale->payments()->where('status', 'paid')->orderBy('id')->value('method');
        // Old QR payments cannot be sent back with the same method.
        $method = $data['refund_method'] ?? (in_array($paidWith, self::METHODS, true) ? $paidWith : 'bank_transfer');

        $refund = $this->refunds->reverse($sale, $user, [
            'method' => $method, 'reason' => $data['reason'], 'external_reference' => $data['external_reference'] ?? null,
        ]);

        // A card or bank refund is not finished before somebody confirms it with the bank reference.
        if ($refund->status === 'confirmed') {
            $sale->payments()->where(fn ($q) => $q->where('status', 'paid')->orWhereNull('status'))
                ->update(['status' => 'refunded', 'updated_at' => now()]);
        }

        return $refund;
    }

    private function returnStock(Sale $sale, User $user): void
    {
        foreach ($sale->items()->with('product')->get()->sortBy('product_id') as $item) {
            if ($item->product) {
                $this->inventory->move(
                    $item->product, $sale->branch_id, (string) $item->quantity, 'in', 'Order cancelled',
                    $sale->number, $user->id, $sale, (string) $item->unit_cost
                );
            }
        }
    }

    private function assertOpen(Sale $sale): void
    {
        abort_if($sale->status === 'cancelled', 422, 'This order is already cancelled.');
        abort_if($sale->refunds()->exists(), 422, 'This order has refunds. Refund the remaining items instead of cancelling it.');
    }

    private function hasMoney(Sale $sale): bool
    {
        return in_array($sale->payment_status, ['paid', 'partial', 'partially_refunded'], true);
    }

    private function lock(int $saleId): Sale
    {
        return Sale::query()->whereKey($saleId)->lockForUpdate()->firstOrFail();
    }

    /** @return array{0: Sale, 1: OrderCancellation} The sale is always locked first. */
    private function lockRequest(int $requestId): array
    {
        $sale = $this->lock((int) OrderCancellation::query()->findOrFail($requestId)->sale_id);
        $request = OrderCancellation::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();

        if ($request->status !== 'pending') {
            throw ValidationException::withMessages(['status' => ['This request was already decided.']]);
        }

        return [$sale, $request];
    }

    private function pending(Sale $sale): ?OrderCancellation
    {
        return OrderCancellation::query()->where('sale_id', $sale->id)->where('status', 'pending')->lockForUpdate()->first();
    }

    private function newRecord(Sale $sale, User $user, string $reason): OrderCancellation
    {
        return OrderCancellation::create([
            'business_id' => $sale->business_id, 'branch_id' => $sale->branch_id, 'sale_id' => $sale->id, 'status' => 'pending',
            'reason' => $reason, 'requested_by' => $user->id,
            'status_before' => $sale->status, 'payment_status_before' => $sale->payment_status,
        ]);
    }
}
