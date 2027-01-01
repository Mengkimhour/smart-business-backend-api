<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class SaleService
{
    public function __construct(
        private CurrencyService $currency,
        private InventoryService $inventory,
        private DocumentNumberService $numbers,
        private NotificationService $notifications,
        private SaleApprovalService $approvals,
        private CashRounding $rounding
    ) {}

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

        $branchId = (int) ($data['branch_id'] ?? $user->branch_id ?? $user->branchLimit());

        if (! $branchId) {
            throw ValidationException::withMessages([
                'branch_id' => ['A branch is required.'],
            ]);
        }

        $user->assertBranch($branchId);

        $fingerprint = $this->fingerprint($data, $branchId);

        // Idempotency: return existing sale without creating another payment.
        if (! empty($data['idempotency_key'])) {
            $existing = Sale::where(
                'idempotency_key',
                $data['idempotency_key']
            )->first();

            if ($existing) {
                return $this->replay($existing, $fingerprint, $data);
            }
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

            if (! $branch) {
                throw ValidationException::withMessages([
                    'branch_id' => ['Invalid or inactive branch.'],
                ]);
            }

            $approval = $this->approvals->check(
                $user, $branchId, number_format($discountPct, 2, '.', ''), $isWholesale, $data['approval_token'] ?? null
            );
            $customer = $this->customer($data['customer_id'] ?? null);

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

                if (! $product) {
                    throw ValidationException::withMessages([
                        'items' => ['Product not found or inactive.'],
                    ]);
                }

                $qty = $this->currency->round($item['qty'], 3);

                if (bccomp($qty, '0', 3) <= 0) {
                    throw ValidationException::withMessages([
                        'items' => ['Quantity must be greater than zero.'],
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

            if (bccomp($total, (string) config('sbs.max_order_total'), 2) > 0) {
                throw ValidationException::withMessages([
                    'items' => ['The total of this order is too high. Check the quantities.'],
                ]);
            }

            $this->assertExpectedTotal($data['expected_total'] ?? null, $total, count($lines));

            // Convert total to payment currency.
            $totalInCurrency = $this->currency->fromBase(
                $total,
                $payCurrency,
                $rate
            );

            $paymentMethod = $data['payment_method'];

            $decimals = $this->currency->decimals($payCurrency);

            // Only cash in riel can be rounded. The total of the order stays exact.
            $increment = $paymentMethod === 'cash' ? (int) $business->cash_rounding_increment : 0;
            $roundingDifference = $this->rounding->adjustment(
                (string) $totalInCurrency, $payCurrency, $increment, $business->cash_rounding_method
            );
            $payable = bcadd((string) $totalInCurrency, $roundingDifference, $decimals);

            // "received" is always in the payment currency. Only cash can be
            // more than the total. Card and bank transfer are the exact amount.
            $received = $this->currency->round(
                (string) ($paymentMethod === 'cash' ? $data['received'] ?? $payable : $payable),
                $decimals
            );

            if (bccomp($received, $payable, $decimals) < 0) {
                throw ValidationException::withMessages([
                    'received' => [
                        'Amount received is less than the total.',
                    ],
                ]);
            }

            $change = bcsub($received, $payable, $decimals);

            $number = $this->numbers->next($business->id, 'sale');

            // Create sale.
            $sale = Sale::create([
                'business_id' => $business->id,
                'branch_id' => $branchId,
                'customer_id' => $customer?->id,
                'customer_name' => $customer?->name,
                'customer_phone' => $customer?->phone,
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
                'cash_rounding' => $roundingDifference,
                'rounding_increment' => $payCurrency === 'KHR' ? $increment : 0,
                'rounding_method' => $payCurrency === 'KHR' && $increment > 0 ? $business->cash_rounding_method : null,

                'status' => 'completed',
                'payment_status' => 'paid',

                'idempotency_key' => $data['idempotency_key'] ?? null,
                'idempotency_fingerprint' => $fingerprint,
                'note' => $data['note'] ?? null,
            ]);

            if ($approval) {
                $this->approvals->attach($approval, $sale);
            }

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
                    '-'.$line['qty'],
                    'out',
                    'Sale',
                    $sale->number,
                    $user->id,
                    $sale
                );
            }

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

                'status' => 'paid',
                'paid_at' => now(),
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

            // The sale is saved. A notification problem must not look like a failed sale.
            rescue(fn () => $this->notifications->newOrder($sale));

            return $sale;
        } catch (QueryException $exception) {
            $idempotencyKey = $data['idempotency_key'] ?? null;

            if (
                empty($idempotencyKey) ||
                ! $this->isIdempotencyKeyViolation($exception)
            ) {
                throw $exception;
            }

            // The failed transaction has already been rolled back.
            $existing = Sale::withoutGlobalScope('business')
                ->where('business_id', $business->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if (! $existing) {
                throw $exception;
            }

            return $this->replay($existing, $fingerprint, $data);
        }
    }

    /** A walk-in customer has no ID. An ID that does not exist is an error, never a walk-in sale. */
    private function customer(mixed $id): ?Customer
    {
        if ($id === null) {
            return null;
        }

        return Customer::query()->whereKey($id)->where('status', 'active')->first()
            ?? throw ValidationException::withMessages(['customer_id' => ['This customer does not exist or is not active.']]);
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
        $sameTotal = ! isset($data['expected_total'])
            || abs((float) $data['expected_total'] - (float) $existing->total) <= 0.01 * count($data['items']) + 0.001;

        if (! $sameCart || ! $sameCurrency || ! $sameTotal) {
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
        'pending' => ['completed'],
        'completed' => [],
        'cancelled' => [],
    ];

    /** Complete an order. Cancelling has its own service, because it needs a reason and a permission. */
    public function changeStatus(Sale $sale, string $status): Sale
    {
        return DB::transaction(function () use ($sale, $status) {
            $sale = Sale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();

            if ($sale->status === $status) {
                return $sale;
            }

            if (! in_array($status, self::TRANSITIONS[$sale->status] ?? [], true)) {
                abort(422, "An order that is {$sale->status} cannot be changed to {$status}.");
            }

            if ($status === 'completed' && $this->hasOldQrPayment($sale)) {
                abort(422, 'Approve the old QR payment of this order to complete it.');
            }

            $sale->update(['status' => $status]);

            return $sale;
        });
    }

    /**
     * Record that an unpaid order was paid by cash, card or bank transfer.
     * Old QR orders are not included: their payment has its own review.
     */
    public function markPaid(Sale $sale, User $user, string $method, ?string $reference): Sale
    {
        return DB::transaction(function () use ($sale, $user, $method, $reference) {
            $sale = Sale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();

            if ($sale->status === 'cancelled') {
                abort(422, 'A cancelled order cannot be paid.');
            }

            // "partial" exists only on old orders. The rest of the money completes the payment.
            if (! in_array($sale->payment_status, ['unpaid', 'partial'], true)) {
                abort(422, 'This order is already paid.');
            }

            if ($this->hasOldQrPayment($sale)) {
                abort(422, 'Approve or reject the old QR payment of this order.');
            }

            $paid = (string) $sale->payments()->where('status', 'paid')->sum('amount');
            $due = bcsub((string) $sale->total, $paid, 2);
            $due = bccomp($due, '0', 2) > 0 ? $due : '0.00';

            $sale->payments()->create([
                'business_id' => $sale->business_id,
                'user_id' => $user->id,
                'method' => $method,
                'amount' => $due,
                'received' => bccomp($paid, '0', 2) > 0
                    ? $this->currency->fromBase($due, (string) $sale->currency, (string) $sale->exchange_rate)
                    : $sale->total_in_currency ?? $sale->total,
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

    /** Payments from the time when the shop used Bakong KHQR. */
    private function hasOldQrPayment(Sale $sale): bool
    {
        return $sale->payments()->where('method', UnresolvedPaymentService::HISTORICAL_METHOD)->exists();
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
}
