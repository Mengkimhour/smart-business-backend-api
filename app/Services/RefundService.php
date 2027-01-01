<?php

namespace App\Services;

use App\Models\Refund;
use App\Models\RefundItem;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Returns money for a completed sale. The original sale is never changed,
 * except for its payment status, so the history stays correct.
 */
class RefundService
{
    public function __construct(
        private CurrencyService $currency,
        private InventoryService $inventory,
        private DocumentNumberService $numbers,
        private CashRounding $rounding
    ) {}

    /** @param array{items: array, method: string, reason: string, external_reference?: ?string, idempotency_key?: ?string} $data */
    public function create(int $saleId, User $user, array $data): Refund
    {
        return DB::transaction(function () use ($saleId, $user, $data) {
            // The lock on the sale makes refunds of the same sale wait for each other.
            $sale = Sale::query()->whereKey($saleId)->lockForUpdate()->firstOrFail();

            if ($replay = $this->replay($sale, $data['idempotency_key'] ?? null)) {
                return $replay;
            }

            if ($sale->status !== 'completed' || ! in_array($sale->payment_status, ['paid', 'partially_refunded'], true)) {
                abort(422, 'Only a completed and paid order can be refunded.');
            }

            $items = $sale->items()->with('product')->orderBy('id')->get();
            $refunded = $this->refundedQuantities($sale->id);
            $requested = $this->validateItems($data['items'], $items, $refunded);
            $amounts = $this->amounts($sale, $items, $refunded, $requested);

            return $this->save($sale, $user, $data, $items, $requested, $amounts);
        });
    }

    /**
     * Returns everything of a paid order that is cancelled. The sale keeps its own day in the
     * reports, and this record is subtracted today. The caller has locked the sale.
     *
     * @param  array{method: string, reason: string, external_reference?: ?string}  $data
     */
    public function reverse(Sale $sale, User $user, array $data): Refund
    {
        $items = $sale->items()->with('product')->orderBy('id')->get();
        $requested = $items->mapWithKeys(fn ($item) => [$item->id => ['qty' => (string) $item->quantity, 'restock' => true]])->all();
        $amounts = $this->amounts($sale, $items, collect(), $requested);

        if ($sale->payment_status === 'partial') {
            $amounts = $this->onlyPaidPart($sale, $amounts);
        }

        return $this->save($sale, $user, $data + ['kind' => 'cancellation'], $items, $requested, $amounts);
    }

    private function save(Sale $sale, User $user, array $data, Collection $items, array $requested, array $amounts): Refund
    {
        $payment = $sale->payments()->where('status', 'paid')->orderBy('id')->first();
        $isCash = $data['method'] === 'cash';
        $reference = $data['external_reference'] ?? null;
        // Notes of 50 riel do not exist: a cash refund follows the rounding rule of the sale.
        $rounding = $isCash ? $this->rounding->adjustment(
            $amounts['total_in_currency'], (string) $sale->currency, (int) $sale->rounding_increment, $sale->rounding_method
        ) : '0.00';

        $refund = Refund::create([
            'business_id' => $sale->business_id,
            'branch_id' => $sale->branch_id,
            'sale_id' => $sale->id,
            'payment_id' => $payment?->id,
            'user_id' => $user->id,
            'number' => $this->numbers->next($sale->business_id, 'refund'),
            'kind' => $data['kind'] ?? 'refund',
            'method' => $data['method'],
            // Cash is handed over now. For other methods somebody must confirm the bank transfer.
            'status' => $isCash ? 'confirmed' : 'recorded',
            'net' => $amounts['net'],
            'tax' => $amounts['tax'],
            'total' => $amounts['total'],
            'currency' => $sale->currency,
            'exchange_rate' => $sale->exchange_rate,
            'total_in_currency' => $amounts['total_in_currency'],
            'cash_rounding' => $rounding,
            'reason' => $data['reason'],
            'external_reference' => $reference,
            'confirmed_at' => $isCash ? now() : null,
            'confirmed_by' => $isCash ? $user->id : null,
            'idempotency_key' => $data['idempotency_key'] ?? null,
        ]);

        // Sorted by product, like every other change of the stock.
        foreach ($items->sortBy('product_id') as $item) {
            if (! isset($requested[$item->id])) {
                continue;
            }

            ['qty' => $qty, 'restock' => $restock] = $requested[$item->id];
            $restock = $restock && $item->product !== null;

            RefundItem::create([
                'refund_id' => $refund->id,
                'sale_item_id' => $item->id,
                'product_id' => $item->product_id,
                'quantity' => $qty,
                'net' => $amounts['lines'][$item->id],
                'unit_cost' => $item->unit_cost,
                'restocked' => $restock,
            ]);

            if ($restock) {
                $cancelled = $refund->kind === 'cancellation';
                // The goods come back with the cost that they had when they were sold.
                $this->inventory->move(
                    $item->product, $sale->branch_id, $qty, 'in', $cancelled ? 'Order cancelled' : 'Customer return',
                    $cancelled ? $sale->number : $refund->number, $user->id, $cancelled ? $sale : $refund, (string) $item->unit_cost
                );
            }
        }

        $sale->update(['payment_status' => $amounts['is_full'] ? 'refunded' : 'partially_refunded']);

        ActivityLogger::record('refund.created', $refund, [
            'order' => $sale->number, 'total' => $refund->total, 'method' => $refund->method, 'reason' => $refund->reason, 'kind' => $refund->kind,
        ]);

        return $refund->load('items.saleItem', 'user', 'sale');
    }

    /** An old order that was paid only in part: no more goes back than the customer paid. */
    private function onlyPaidPart(Sale $sale, array $amounts): array
    {
        $paid = (string) $sale->payments()->where('status', 'paid')->sum('amount');
        $share = bccomp((string) $sale->total, '0', 2) > 0 ? bcdiv($paid, (string) $sale->total, 10) : '0';
        $net = $this->currency->round(bcmul($amounts['net'], $share, 12), 2);

        return [
            'net' => $net, 'tax' => bcsub($this->currency->round($paid, 2), $net, 2), 'total' => $this->currency->round($paid, 2),
            'total_in_currency' => $this->currency->fromBase($paid, (string) $sale->currency, (string) $sale->exchange_rate),
            'lines' => $this->split($net, array_map(fn ($line) => (string) $line, $amounts['lines'])),
        ] + $amounts;
    }

    /** Record that the card, bank or QR refund really arrived. The bank reference is the proof. */
    public function confirm(int $refundId, User $user, string $reference): Refund
    {
        return DB::transaction(function () use ($refundId, $user, $reference) {
            $refund = Refund::query()->whereKey($refundId)->lockForUpdate()->firstOrFail();

            if ($refund->status === 'confirmed') {
                abort(422, 'This refund is already confirmed.');
            }

            $refund->update([
                'status' => 'confirmed', 'external_reference' => $reference,
                'confirmed_at' => now(), 'confirmed_by' => $user->id,
            ]);

            // Only now the payment of a cancelled order really went back.
            if ($refund->kind === 'cancellation') {
                $refund->sale()->firstOrFail()->payments()->where('status', 'paid')->update(['status' => 'refunded', 'updated_at' => now()]);
            }

            ActivityLogger::record('refund.confirmed', $refund, ['reference' => $reference]);

            return $refund->load('items.saleItem', 'user', 'sale');
        });
    }

    /** Returned quantity per sale item. */
    public function refundedQuantities(int $saleId): Collection
    {
        return RefundItem::query()
            ->join('refunds', 'refunds.id', '=', 'refund_items.refund_id')
            ->where('refunds.sale_id', $saleId)
            ->groupBy('refund_items.sale_item_id')
            ->selectRaw('refund_items.sale_item_id, SUM(refund_items.quantity) AS qty')
            ->toBase()->pluck('qty', 'sale_item_id')
            ->map(fn ($qty) => (string) $qty);
    }

    /** The same request sent twice returns the first refund. */
    private function replay(Sale $sale, ?string $key): ?Refund
    {
        $existing = $key ? Refund::query()->where('idempotency_key', $key)->first() : null;

        if ($existing && $existing->sale_id !== $sale->id) {
            abort(409, 'This request was already used for another refund.');
        }

        return $existing?->load('items.saleItem', 'user', 'sale');
    }

    /** @return array<int, array{qty: string, restock: bool}> keyed by sale item ID */
    private function validateItems(array $input, Collection $items, Collection $refunded): array
    {
        $byId = $items->keyBy('id');
        $requested = [];

        foreach (array_values($input) as $index => $row) {
            $item = $byId->get((int) $row['sale_item_id']);
            $qty = $this->currency->round((string) $row['qty'], 3);

            if (! $item) {
                throw ValidationException::withMessages(["items.$index.sale_item_id" => ['This item is not part of the order.']]);
            }

            $left = bcsub((string) $item->quantity, $refunded[$item->id] ?? '0', 3);

            if (bccomp($qty, '0', 3) <= 0 || bccomp($qty, $left, 3) > 0) {
                $left = rtrim(rtrim($left, '0'), '.') ?: '0';
                throw ValidationException::withMessages([
                    "items.$index.qty" => ["You can return at most {$left} of {$item->name}."],
                ]);
            }

            $requested[$item->id] = ['qty' => $qty, 'restock' => (bool) ($row['restock'] ?? true)];
        }

        return $requested;
    }

    /**
     * The refund is calculated as "everything returned so far" minus "already
     * refunded". Many small refunds therefore always add up to the exact total.
     */
    private function amounts(Sale $sale, Collection $items, Collection $refunded, array $requested): array
    {
        $gross = '0';
        $isFull = true;
        $weights = [];

        foreach ($items as $item) {
            $new = $requested[$item->id]['qty'] ?? '0';
            $returned = bcadd($refunded[$item->id] ?? '0', $new, 3);

            if (bccomp($returned, (string) $item->quantity, 3) < 0) {
                $isFull = false;
            }

            $unit = bcdiv((string) $item->line_total, (string) $item->quantity, 10);
            $gross = bcadd($gross, bcmul($unit, $returned, 10), 10);

            if (bccomp($new, '0', 3) > 0) {
                $weights[$item->id] = bcmul($unit, $new, 10);
            }
        }

        $subtotal = (string) $sale->subtotal;
        $taxable = bcsub($subtotal, (string) $sale->discount, 2);
        $share = fn (string $amount) => match (true) {
            $isFull => $this->currency->round($amount, 2),
            bccomp($subtotal, '0', 2) <= 0 => '0.00',
            default => $this->currency->round(bcdiv(bcmul($amount, $gross, 12), $subtotal, 10), 2),
        };

        $previous = Refund::query()->where('sale_id', $sale->id)
            ->selectRaw('COALESCE(SUM(net), 0) AS net, COALESCE(SUM(tax), 0) AS tax, COALESCE(SUM(total_in_currency), 0) AS in_currency')
            ->toBase()->first();

        $netSoFar = $share($taxable);
        $taxSoFar = $share((string) $sale->tax);
        $inCurrency = $isFull
            ? (string) $sale->total_in_currency
            : $this->currency->fromBase(bcadd($netSoFar, $taxSoFar, 2), $sale->currency, (string) $sale->exchange_rate);

        $minus = function (string $soFar, $before): string {
            $value = bcsub($soFar, (string) $before, 2);

            return bccomp($value, '0', 2) < 0 ? '0.00' : $value;
        };

        $net = $minus($netSoFar, $previous->net);
        $tax = $minus($taxSoFar, $previous->tax);

        return [
            'net' => $net,
            'tax' => $tax,
            'total' => bcadd($net, $tax, 2),
            'total_in_currency' => $minus($inCurrency, $previous->in_currency),
            'lines' => $this->split($net, $weights),
            'is_full' => $isFull,
        ];
    }

    /** Share the amount between the lines. The last line takes the rounding difference. */
    private function split(string $amount, array $weights): array
    {
        $sum = array_reduce($weights, fn ($carry, $weight) => bcadd($carry, $weight, 10), '0');
        $left = $amount;
        $last = array_key_last($weights);
        $lines = [];

        foreach ($weights as $id => $weight) {
            $part = $id === $last || bccomp($sum, '0', 10) === 0
                ? ($id === $last ? $left : '0.00')
                : $this->currency->round(bcdiv(bcmul($amount, $weight, 12), $sum, 10), 2);
            $part = bccomp($part, $left, 2) > 0 ? $left : $part;
            $lines[$id] = $part;
            $left = bcsub($left, $part, 2);
        }

        return $lines;
    }
}
