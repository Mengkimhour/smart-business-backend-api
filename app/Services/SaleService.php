<?php

namespace App\Services;

use App\Contracts\BakongGateway;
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

class SaleService
{
    public function __construct(
        private CurrencyService $currency,
        private InventoryService $inventory,
        private BakongGateway $bakong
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

        $branchId = (int) ($data['branch_id'] ?? $user->branch_id);

        if (!$branchId) {
            throw ValidationException::withMessages([
                'branch_id' => ['A branch is required.']
            ]);
        }

        // Idempotency: return existing sale without creating another payment.
        if (!empty($data['idempotency_key'])) {
            $existing = Sale::where(
                'idempotency_key',
                $data['idempotency_key']
            )->first();

            if ($existing) {
                return $existing->load(
                    'items',
                    'payments',
                    'customer',
                    'user',
                    'branch'
                );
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
            $isWholesale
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

                $unit = $isWholesale && $product->wholesale_price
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
                bcmul($subtotal, (string) ($discountPct / 100), 6),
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

            // Convert total to payment currency.
            $totalInCurrency = $this->currency->fromBase(
                $total,
                $payCurrency,
                $rate
            );

            $paymentMethod = $data['payment_method'];
            $isQrPayment = $paymentMethod === 'qr';

            // QR payments must not be treated as received payments.
            $received = $isQrPayment
                ? null
                : ($data['received'] ?? null);

            // For old cash checkout requests without received,
            // assume the customer pays the exact amount.
            if ($received === null && $paymentMethod === 'cash') {
                $received = $totalInCurrency;
            }

            $decimals = $payCurrency === 'KHR' ? 0 : 2;

            if ($received !== null) {
                $received = (string) $received;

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

            $number = 'ORD-' . str_pad(
                (string) (
                    (Sale::withoutGlobalScopes()
                        ->where('business_id', $business->id)
                        ->max('id') ?? 0) + 10001
                ),
                5,
                '0',
                STR_PAD_LEFT
            );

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
                $qr = $this->bakong->createKhqr(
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
            return DB::transaction($checkout);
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

            return $existing->load(
                'items',
                'payments',
                'customer',
                'user',
                'branch'
            );
        }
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
    public function cancel(Sale $sale, User $user): Sale
    {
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
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'cancelled',
                    ]);
            }

            return $sale->fresh('items', 'payments');
        });
    }
}
