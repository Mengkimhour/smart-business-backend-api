<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ordered  -> can be edited, received or cancelled
 * received -> stock was added and the average cost was calculated again. Only payments can change
 * cancelled -> final
 *
 * All costs and payments are in USD.
 */
class PurchaseService
{
    public function __construct(
        private InventoryService $inventory,
        private CurrencyService $currency,
        private DocumentNumberService $numbers
    ) {}

    public function create(User $user, array $data): Purchase
    {
        $this->assertSupplier($user, (int) $data['supplier_id']);
        $branchId = $this->resolveBranch($user, $data['branch_id'] ?? null);
        [$lines, $total] = $this->lines($data['items']);
        $paid = $this->initialPayment($data, $total);

        return DB::transaction(function () use ($user, $data, $branchId, $lines, $total, $paid) {
            $purchase = Purchase::create([
                'business_id' => $user->business_id,
                'branch_id' => $branchId,
                'supplier_id' => $data['supplier_id'],
                'user_id' => $user->id,
                'number' => $this->numbers->next($user->business_id, 'purchase'),
                'total' => $total,
                'currency' => $user->business->currency,
                'exchange_rate' => $this->currency->currentRate($user->business),
                'status' => 'ordered',
                'payment_status' => 'unpaid',
                'expected_at' => $data['expected_at'] ?? null,
                'note' => $data['note'] ?? null,
            ]);
            $this->saveLines($purchase, $lines);

            if (bccomp($paid, '0', 2) > 0) {
                $this->recordPayment($purchase, $user, $paid, $data['payment_method'] ?? 'cash', $data['payment_reference'] ?? null);
            }

            return $purchase;
        });
    }

    /** Only an order that is still open can be edited. */
    public function update(int $id, User $user, array $data): Purchase
    {
        $this->assertSupplier($user, (int) $data['supplier_id']);
        [$lines, $total] = $this->lines($data['items']);

        return DB::transaction(function () use ($id, $user, $data, $lines, $total) {
            $purchase = $this->lock($id);
            $this->assertStatus($purchase, 'edited');

            if (bccomp((string) $purchase->amount_paid, $total, 2) > 0) {
                abort(422, "The new total is lower than the {$purchase->amount_paid} USD that is already paid.");
            }

            $branchId = isset($data['branch_id']) && (int) $data['branch_id'] !== $purchase->branch_id
                ? $this->resolveBranch($user, $data['branch_id'])
                : $purchase->branch_id;

            // The old lines are only marked as removed, so the change can be checked later.
            $purchase->items()->delete();
            $this->saveLines($purchase, $lines);
            $purchase->fill([
                'supplier_id' => $data['supplier_id'],
                'branch_id' => $branchId,
                'expected_at' => $data['expected_at'] ?? null,
                'note' => $data['note'] ?? null,
                'total' => $total,
            ]);
            $purchase->payment_status = $this->paymentStatus($purchase);
            $purchase->save();
            ActivityLogger::record('purchase.updated', $purchase, ['number' => $purchase->number, 'total' => $total]);

            return $purchase;
        });
    }

    /**
     * Add the quantities to the stock. The row is locked before the status is
     * checked, so the stock cannot be added twice.
     */
    public function receive(int $id, User $user): Purchase
    {
        return DB::transaction(function () use ($id, $user) {
            $purchase = $this->lock($id);

            if ($purchase->status === 'received') {
                return $purchase;
            }

            $this->assertStatus($purchase, 'received');

            // Products are always locked in the same order.
            foreach ($purchase->items()->with('product')->orderBy('product_id')->get() as $item) {
                if (! $item->product) {
                    abort(422, "Product for purchase item {$item->id} no longer exists.");
                }

                $this->inventory->move(
                    $item->product, $purchase->branch_id, (string) $item->quantity, 'in',
                    'Purchase received', $purchase->number, $user->id, $purchase, (string) $item->unit_cost
                );
            }

            $purchase->update(['status' => 'received', 'received_at' => now()]);
            ActivityLogger::record('purchase.received', $purchase, ['number' => $purchase->number, 'total' => $purchase->total]);

            return $purchase;
        });
    }

    /** Cancel an open order. Stock does not change, because nothing was received. */
    public function cancel(int $id, User $user, bool $refundReceived, ?string $reason): Purchase
    {
        return DB::transaction(function () use ($id, $refundReceived, $reason) {
            $purchase = $this->lock($id);

            if ($purchase->status === 'cancelled') {
                return $purchase;
            }

            $this->assertStatus($purchase, 'cancelled');

            if (bccomp((string) $purchase->amount_paid, '0', 2) > 0) {
                if (! $refundReceived) {
                    throw ValidationException::withMessages(['refund_received' => [
                        "{$purchase->amount_paid} USD is already paid. Confirm that the supplier returned the money.",
                    ]]);
                }

                $purchase->payments()->where('status', 'paid')->update(['status' => 'refunded', 'updated_at' => now()]);
                $purchase->payment_status = 'refunded';
            }

            $purchase->fill(['status' => 'cancelled', 'cancelled_at' => now()])->save();
            ActivityLogger::record('purchase.cancelled', $purchase, ['number' => $purchase->number, 'reason' => $reason]);

            return $purchase;
        });
    }

    public function pay(int $id, User $user, string $amount, string $method, ?string $reference): Purchase
    {
        return DB::transaction(function () use ($id, $user, $amount, $method, $reference) {
            $purchase = $this->lock($id);

            if ($purchase->status === 'cancelled') {
                abort(422, 'A cancelled purchase cannot be paid.');
            }

            $amount = $this->currency->round($amount, 2);
            $due = bcsub((string) $purchase->total, (string) $purchase->amount_paid, 2);

            if (bccomp($due, '0', 2) <= 0) {
                abort(422, 'This purchase is already paid.');
            }

            if (bccomp($amount, $due, 2) > 0) {
                throw ValidationException::withMessages(['amount' => ["The amount is higher than the open amount of {$due} USD."]]);
            }

            $this->recordPayment($purchase, $user, $amount, $method, $reference);

            return $purchase;
        });
    }

    /** Reason why the purchase cannot be archived, or null. */
    public function whyNotArchive(Purchase $purchase): ?string
    {
        return match (true) {
            $purchase->status === 'received' => 'Received purchases cannot be archived.',
            $purchase->status === 'ordered' && (float) $purchase->amount_paid > 0 => 'This purchase has payments. Cancel it instead.',
            default => null,
        };
    }

    /** The purchase leaves the list. Nothing is deleted, and reports still count it. */
    public function archive(int $id, User $user): void
    {
        DB::transaction(function () use ($id, $user) {
            $purchase = $this->lock($id);

            if ($purchase->archived_at) {
                return;
            }

            if ($reason = $this->whyNotArchive($purchase)) {
                abort(422, $reason);
            }

            if ($purchase->status === 'ordered') {
                $purchase->fill(['status' => 'cancelled', 'cancelled_at' => now()]);
            }

            $purchase->fill(['archived_at' => now(), 'archived_by' => $user->id])->save();
            ActivityLogger::record('purchase.archived', $purchase, [
                'number' => $purchase->number, 'total' => $purchase->total, 'amount_paid' => $purchase->amount_paid,
            ]);
        });
    }

    private function lock(int $id): Purchase
    {
        return Purchase::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    private function assertStatus(Purchase $purchase, string $action): void
    {
        if ($purchase->status !== 'ordered') {
            abort(422, "A purchase that is {$purchase->status} cannot be {$action}.");
        }
    }

    private function recordPayment(Purchase $purchase, User $user, string $amount, string $method, ?string $reference): void
    {
        $purchase->payments()->create([
            'business_id' => $purchase->business_id,
            'user_id' => $user->id,
            'method' => $method,
            'amount' => $amount,
            'currency' => CurrencyService::BASE,
            'exchange_rate' => 1,
            'reference' => $reference,
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $purchase->amount_paid = bcadd((string) $purchase->amount_paid, $amount, 2);
        $purchase->payment_status = $this->paymentStatus($purchase);
        $purchase->save();
    }

    /** The payment status always follows the money that was really recorded. */
    private function paymentStatus(Purchase $purchase): string
    {
        $paid = (string) ($purchase->amount_paid ?? '0');

        return match (true) {
            bccomp($paid, '0', 2) <= 0 => 'unpaid',
            bccomp($paid, (string) $purchase->total, 2) >= 0 => 'paid',
            default => 'partial',
        };
    }

    private function initialPayment(array $data, string $total): string
    {
        $amount = isset($data['amount_paid']) ? $this->currency->round((string) $data['amount_paid'], 2) : null;

        return match ($data['payment_status'] ?? 'unpaid') {
            'paid' => $total,
            'partial' => $amount !== null && bccomp($amount, '0', 2) > 0 && bccomp($amount, $total, 2) < 0
                ? $amount
                : throw ValidationException::withMessages([
                    'amount_paid' => ['Enter the amount that is already paid. It must be lower than the total.'],
                ]),
            default => '0.00',
        };
    }

    private function assertSupplier(User $user, int $supplierId): void
    {
        if (! Supplier::query()->where('business_id', $user->business_id)->whereKey($supplierId)->exists()) {
            throw ValidationException::withMessages([
                'supplier_id' => ['The selected supplier does not belong to your business.'],
            ]);
        }
    }

    private function resolveBranch(User $user, mixed $branchId): int
    {
        $branches = Branch::query()->where('business_id', $user->business_id)->where('status', 'active');
        $branchId = $branchId ?? $user->branch_id ?? $user->branchLimit() ?? (clone $branches)->orderBy('id')->value('id');

        if ($branchId) {
            $user->assertBranch((int) $branchId);
        }

        if (! $branchId || ! $branches->whereKey($branchId)->exists()) {
            abort(422, 'A valid active branch is required.');
        }

        return (int) $branchId;
    }

    /** @return array{0: array, 1: string} Lines and total. Only the line total is rounded, never the unit cost. */
    private function lines(array $items): array
    {
        $products = Product::query()->whereIn('id', array_column($items, 'product_id'))->get()->keyBy('id');
        $total = '0.00';
        $lines = [];

        foreach ($items as $item) {
            $product = $products->get($item['product_id'])
                ?? abort(422, "Product #{$item['product_id']} not found.");

            $qty = $this->currency->round((string) $item['qty'], 3);
            $cost = $this->currency->round((string) $item['cost'], 4);
            $line = $this->currency->round(bcmul($qty, $cost, 8), 2);
            $total = bcadd($total, $line, 2);

            $lines[] = [
                'product_id' => $product->id, 'name' => $product->name, 'sku' => $product->sku,
                'quantity' => $qty, 'unit_cost' => $cost, 'line_total' => $line,
            ];
        }

        if (bccomp($total, (string) config('sbs.max_order_total'), 2) > 0) {
            throw ValidationException::withMessages(['items' => ['The total of this purchase is too high. Check the quantities and costs.']]);
        }

        return [$lines, $total];
    }

    private function saveLines(Purchase $purchase, array $lines): void
    {
        foreach ($lines as $line) {
            PurchaseItem::create(['purchase_id' => $purchase->id] + $line);
        }
    }
}
