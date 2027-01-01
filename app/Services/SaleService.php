<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\Bakong\BakongPaymentService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaleService
{
    public function __construct(
        private CurrencyService $currency,
        private InventoryService $inventory,
        private DocumentNumberService $numbers,
        private NotificationService $notifications
    ) {}

    /**
     * The Bakong classes are loaded only when a QR payment needs them. A wrong
     * Bakong setting must never stop cash, card or bank transfer sales.
     */
    private function bakong(): BakongPaymentService
    {
        return app(BakongPaymentService::class);
    }

    /**
     * Create a sale and deduct inventory.
     *
     * Lock order:
     * 1. Business
     * 2. Branch
     * 3. Products (sorted by ID)
     * 4. Inventory (through InventoryService)
     */
    public function checkout(User $user, array $data): Sale
    {
        $business = $user->business;

        $branchId = (int) ($data['branch_id'] ?? $user->branch_id);

        if (!$branchId) {
            throw ValidationException::withMessages([
                'branch_id' => ['A branch is required.']
            ]);
        }

        $fingerprint = $this->fingerprint($data, $branchId);

        // Idempotency: return existing sale without creating another payment.
        if (!empty($data['idempotency_key'])) {
            $existing = Sale::where(
                'idempotency_key',
                $data['idempotency_key']
            )->first();

            if ($existing) {
                return $this->replay($existing, $fingerprint, $data);
            }
        }

        if ($data['payment_method'] === 'qr') {
            $this->bakong()->assertAvailable($business);
        }

        $payCurrency = $this->currency->normalize(
            $data['currency'] ?? $business->currency
        );

        $rate = $this->currency->currentRate($business);
        $taxRate = (string) $business->tax_rate;

        $discountPct = min(
            100,
            max(0, (float) ($data['discount_percent'] ?? 0))
        );

        $isWholesale = ($data['mode'] ?? 'standard') === 'wholesale';

        $checkout = function () use (
            $user,
            $business,
            $branchId,
            $data,
            $payCurrency,
            $rate,
            $taxRate,
            $discountPct,
            $isWholesale,
            $fingerprint
        ) {
            /*
             * LOCK ORDER 1: Business
             *
             * Serialize sale-number generation across all branches
             * belonging to the same business.
             */
            Business::query()
                ->whereKey($business->id)
                ->lockForUpdate()
                ->firstOrFail();

            /*
             * LOCK ORDER 2: Branch
             *
             * Lock the branch before products and inventory.
             */
            $branch = Branch::query()
                ->whereKey($branchId)
                ->where('business_id', $business->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if (!$branch) {
                throw ValidationException::withMessages([
                    'branch_id' => ['Invalid or inactive branch.']
                ]);
            }

            $subtotal = '0.00';
            $lines = [];

            /*
             * LOCK ORDER 3: Products
             *
             * Sort product IDs to keep deterministic lock ordering.
             */
            $productIds = array_values(array_unique(
                array_map(
                    'intval',
                    array_column($data['items'], 'product_id')
                )
            ));

            sort($productIds, SORT_NUMERIC);

            $products = Product::query()
                ->whereIn('id', $productIds)
                ->where('business_id', $business->id)
                ->where('status', 'active')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($data['items'] as $item) {
                $product = $products->get($item['product_id']);

                if (!$product) {
                    throw ValidationException::withMessages([
                        'items' => ['Product not found or inactive.']
                    ]);
                }

                $qty = $this->currency->round($item['qty'], 3);

                if (bccomp($qty, '0', 3) <= 0) {
                    throw ValidationException::withMessages([
                        'items' => ['Quantity must be greater than zero.']
                    ]);
                }

                $unit = $isWholesale && bccomp((string) ($product->wholesale_price ?? '0'), '0', 2) > 0
                    ? (string) $product->wholesale_price
                    : (string) $product->selling_price;

                $lineTotal = $this->currency->round(
                    bcmul($unit, $qty, 6),
                    2
                );

                $subtotal = bcadd($subtotal, $lineTotal, 2);

                $lines[] = compact(
                    'product',
                    'qty',
                    'unit',
                    'lineTotal'
                );
            }

            // Calculate discount, tax, and total.
            $discount = $this->currency->round(
                bcmul($subtotal, bcdiv(number_format($discountPct, 2, '.', ''), '100', 6), 8),
                2
            );

            $taxable = bcsub($subtotal, $discount, 2);

            $tax = $this->currency->round(
                bcmul(
                    $taxable,
                    bcdiv($taxRate, '100', 6),
                    6
                ),
                2
            );

            $total = bcadd($taxable, $tax, 2);

            $this->assertExpectedTotal($data['expected_total'] ?? null, $total, count($lines));

            // Convert total to payment currency.
            $totalInCurrency = $this->currency->fromBase(
                $total,
                $payCurrency,
                $rate
            );

            $paymentMethod = $data['payment_method'];
            $isQrPayment = $paymentMethod === 'qr';

            $decimals = $this->currency->decimals($payCurrency);

            // "received" is always in the payment currency. Only cash can be
            // more than the total. Card and bank transfer are the exact amount,
            // and a QR payment is not received yet.
            $received = match ($paymentMethod) {
                'qr' => null,
                'cash' => $data['received'] ?? $totalInCurrency,
                default => $totalInCurrency,
            };

            if ($received !== null) {
                $received = $this->currency->round((string) $received, $decimals);

                if (
                    bccomp(
                        $received,
                        (string) $totalInCurrency,
                        $decimals
                    ) < 0
                ) {
                    throw ValidationException::withMessages([
                        'received' => [
                            'Amount received is less than the total.'
                        ]
                    ]);
                }
            }

            $change = $received !== null
                ? bcsub(
                    $received,
                    (string) $totalInCurrency,
                    $decimals
                )
                : '0';

            $customerId = !empty($data['customer_id'])
                ? Customer::whereKey($data['customer_id'])->value('id')
                : null;

            $number = $this->numbers->next($business->id, 'sale');

            // QR sales remain pending until payment verification.
            $saleStatus = $isQrPayment ? 'pending' : 'completed';
            $salePaymentStatus = $isQrPayment ? 'unpaid' : 'paid';

            // Create sale.
            $sale = Sale::create([
                'business_id' => $business->id,
                'branch_id' => $branchId,
                'customer_id' => $customerId,
                'user_id' => $user->id,

                'number' => $number,
                'mode' => $data['mode'] ?? 'standard',

                'subtotal' => $subtotal,
                'discount' => $discount,
                'discount_percent' => $discountPct,
                'tax' => $tax,
                'tax_rate' => $taxRate,
                'total' => $total,

                'currency' => $payCurrency,
                'exchange_rate' => $rate,
                'total_in_currency' => $totalInCurrency,

                'status' => $saleStatus,
                'payment_status' => $salePaymentStatus,

                'idempotency_key' => $data['idempotency_key'] ?? null,
                'idempotency_fingerprint' => $fingerprint,
                'note' => $data['note'] ?? null,
            ]);

            // Create sale items and deduct stock once.
            foreach ($lines as $line) {
                SaleItem::create([
                    'sale_id' => $sale->id,
                    'product_id' => $line['product']->id,
                    'name' => $line['product']->name,
                    'sku' => $line['product']->sku,
                    'quantity' => $line['qty'],
                    'unit_price' => $line['unit'],
                    'unit_cost' => $line['product']->cost_price,
                    'line_total' => $line['lineTotal'],
                ]);

                $this->inventory->move(
                    $line['product'],
                    $branchId,
                    '-' . $line['qty'],
                    'out',
                    'Sale',
                    $sale->number,
                    $user->id,
                    $sale
                );
            }

            $qr = null;

            if ($isQrPayment) {
                $qr = $this->bakong()->createKhqr(
                    (string) $totalInCurrency,
                    $payCurrency,
                    $number,
                    $business
                );
            }

            // Use the MD5 returned by the KHQR gateway.
            $qrMd5 = $qr['md5'] ?? null;

            // Create payment linked to this sale.
            $sale->payments()->create([
                'business_id' => $business->id,
                'user_id' => $user->id,
                'method' => $paymentMethod,

                // Store payment amount in the base currency (USD).
                'amount' => $total,
                'received' => $received,
                'change_given' => $change,
                'currency' => $payCurrency,
                'exchange_rate' => $rate,

                'status' => $isQrPayment ? 'pending' : 'paid',

                'qr_data' => $qr['qr_data'] ?? null,
                'qr_reference' => $qr['qr_reference'] ?? null,
                'qr_md5' => $qrMd5,
                'expired_at' => $qr['expires_at'] ?? null,

                'paid_at' => $isQrPayment ? null : now(),
            ]);

            return $sale->load(
                'items',
                'payments',
                'customer',
                'user',
                'branch'
            );
        };

        try {
            $sale = DB::transaction($checkout);

            if ($sale->status === 'completed') {
                // The sale is saved. A notification problem must not look like a failed sale.
                rescue(fn () => $this->notifications->newOrder($sale));
            }

            return $sale;
        } catch (QueryException $exception) {
            $idempotencyKey = $data['idempotency_key'] ?? null;

            if (
                empty($idempotencyKey) ||
                !$this->isIdempotencyKeyViolation($exception)
            ) {
                throw $exception;
            }

            // The failed transaction has already been rolled back.
            $existing = Sale::withoutGlobalScope('business')
                ->where('business_id', $business->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if (!$existing) {
                throw $exception;
            }

            return $this->replay($existing, $fingerprint, $data);
        }
    }

    /** What the customer buys and how they pay. The same checkout always has the same value. */
    private function fingerprint(array $data, int $branchId): string
    {
        $items = array_map(fn ($item) => [
            (int) $item['product_id'],
            $this->currency->round((string) $item['qty'], 3),
        ], array_values($data['items']));
        sort($items);

        return hash('sha256', json_encode([
            $items,
            $branchId,
            (int) ($data['customer_id'] ?? 0),
            $data['payment_method'],
            ($data['mode'] ?? 'standard') === 'wholesale',
        ]));
    }

    /** A retry returns the saved order. A changed cart with the same key is refused. */
    private function replay(Sale $existing, string $fingerprint, array $data): Sale
    {
        $sameCart = $existing->idempotency_fingerprint === null
            || hash_equals($existing->idempotency_fingerprint, $fingerprint);
        $sameCurrency = ($data['currency'] ?? $existing->currency) === $existing->currency;
        // A different discount gives a different total. One cent per line is a rounding difference.
        $sameTotal = !isset($data['expected_total'])
            || abs((float) $data['expected_total'] - (float) $existing->total) <= 0.01 * count($data['items']) + 0.001;

        if (!$sameCart || !$sameCurrency || !$sameTotal) {
            throw new ConflictHttpException(
                "This checkout was already saved as {$existing->number}. Check that order before you sell again."
            );
        }

        return $existing->load('items', 'payments', 'customer', 'user', 'branch');
    }

    /**
     * The POS sends the total that the cashier sees. When a price or the tax
     * changed in the meantime, the sale stops before any money is taken.
     */
    private function assertExpectedTotal(mixed $expected, string $total, int $lines): void
    {
        if ($expected === null) {
            return;
        }

        $difference = bcsub($this->currency->round((string) $expected, 2), $total, 2);

        // One cent per line is allowed for rounding in the browser.
        if (bccomp(ltrim($difference, '-'), bcmul('0.01', (string) $lines, 2), 2) > 0) {
            throw ValidationException::withMessages([
                'expected_total' => ["The price changed. The total is now {$total} USD. Refresh the products and check the cart."],
            ]);
        }
    }

    /**
     * Allowed status changes. "cancelled" is final, because the stock has
     * already been returned.
     */
    private const TRANSITIONS = [
        'pending' => ['completed', 'cancelled'],
        'completed' => ['cancelled'],
        'cancelled' => [],
    ];

    /** Change the status of an order. The check runs while the row is locked. */
    public function changeStatus(Sale $sale, string $status, User $user): Sale
    {
        if ($status === 'cancelled') {
            return $this->cancel($sale, $user);
        }

        return DB::transaction(function () use ($sale, $status) {
            $sale = Sale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();

            if ($sale->status === $status) {
                return $sale;
            }

            if (!in_array($status, self::TRANSITIONS[$sale->status] ?? [], true)) {
                abort(422, "An order that is {$sale->status} cannot be changed to {$status}.");
            }

            if ($status === 'completed' && $sale->payments()->where('method', 'qr')->exists()) {
                abort(422, 'QR payment must be verified before completing this sale.');
            }

            $sale->update(['status' => $status]);

            return $sale;
        });
    }

    /**
     * Record that an unpaid order was paid by cash, card or bank transfer.
     * QR orders are not included: their payment must be verified by the bank.
     */
    public function markPaid(Sale $sale, User $user, string $method, ?string $reference): Sale
    {
        return DB::transaction(function () use ($sale, $user, $method, $reference) {
            $sale = Sale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();

            if ($sale->status === 'cancelled') {
                abort(422, 'A cancelled order cannot be paid.');
            }

            if ($sale->payment_status !== 'unpaid') {
                abort(422, 'This order is already paid.');
            }

            if ($sale->payments()->where('method', 'qr')->exists()) {
                abort(422, 'A QR payment must be verified by the bank or reviewed on the payment.');
            }

            $sale->payments()->create([
                'business_id' => $sale->business_id,
                'user_id' => $user->id,
                'method' => $method,
                'amount' => $sale->total,
                'received' => $sale->total_in_currency ?? $sale->total,
                'change_given' => 0,
                'currency' => $sale->currency,
                'exchange_rate' => $sale->exchange_rate,
                'reference' => $reference,
                'status' => 'paid',
                'paid_at' => now(),
            ]);

            $sale->update(['payment_status' => 'paid', 'status' => 'completed']);
            ActivityLogger::record('order.marked_paid', $sale, ['method' => $method, 'reference' => $reference]);

            return $sale;
        });
    }

    /**
     * Detect duplicate idempotency-key violations in PostgreSQL.
     */
    private function isIdempotencyKeyViolation(
        QueryException $exception
    ): bool {
        $errorInfo = $exception->errorInfo ?? [];

        $sqlState = (string) (
            $errorInfo[0] ?? $exception->getCode()
        );

        $message = strtolower(
            (string) (
                $errorInfo[2] ?? $exception->getMessage()
            )
        );

        return $sqlState === '23505'
            && str_contains(
                $message,
                'sales_business_id_idempotency_key_unique'
            );
    }

    /**
     * Cancel a sale and restore its inventory.
     *
     * Locking the sale row prevents concurrent cancellation requests
     * from restoring the same inventory more than once.
     */
    public function cancel(Sale $sale, User $user, bool $askBank = true): Sale
    {
        // Ask the bank first: the customer may have paid a second ago.
        if ($askBank) {
            $this->bakong()->assertCanCancel($sale);
        }

        return DB::transaction(function () use ($sale, $user) {

            // Reload and lock the sale row.
            $sale = Sale::query()
                ->whereKey($sale->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Check status after acquiring the lock.
            if ($sale->status === 'cancelled') {
                return $sale->load('items', 'payments');
            }

            if ($sale->refunds()->exists()) {
                abort(422, 'This order has refunds. Refund the remaining items instead of cancelling it.');
            }

            // Keep payment locks after the sale lock, matching confirmation
            // and expiry transactions.
            $sale->payments()
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // Reload items and products inside the transaction.
            $items = $sale->items()
                ->with('product')
                ->get();

            foreach ($items as $item) {
                // Product may have been deleted because the
                // sale_items.product_id foreign key uses nullOnDelete.
                if (!$item->product) {
                    continue;
                }

                // Restore stock for this sale item.
                $this->inventory->move(
                    $item->product,
                    $sale->branch_id,
                    (string) $item->quantity,
                    'in',
                    'Order cancelled',
                    $sale->number,
                    $user->id,
                    $sale
                );
            }

            // Determine whether the sale was paid before cancellation.
            $wasPaid = $sale->payment_status === 'paid';

            // Update the sale.
            $sale->update([
                'status' => 'cancelled',
                'payment_status' => $wasPaid
                    ? 'refunded'
                    : $sale->payment_status,
            ]);

            // Update associated paid payments.
            // Include legacy records whose payment status is null.
            if ($wasPaid) {
                $sale->payments()
                    ->where(function ($query) {
                        $query->where('status', 'paid')
                            ->orWhereNull('status');
                    })
                    ->update([
                        'status' => 'refunded',
                    ]);
            } else {
                // Cancel pending payments.
                $sale->payments()
                    ->whereIn('status', ['pending', 'needs_review'])
                    ->update([
                        'status' => 'cancelled',
                    ]);
            }

            return $sale->fresh('items', 'payments');
        });
    }
}
