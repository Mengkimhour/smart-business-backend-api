<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CheckoutRequest;
use App\Models\Sale;
use App\Services\ActivityLogger;
use App\Services\Bakong\BakongPaymentService;
use App\Services\SaleService;
use App\Support\ApiResponse;
use App\Support\BusinessTime;
use App\Support\Search;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Point of sale: checkout, order management, order status updates. */
class PosController extends Controller
{
    public function __construct(private SaleService $sales) {}

    /**
     * Process a POS checkout.
     *
     * Recomputes totals server-side, updates inventory,
     * and records payment.
     */
    public function checkout(CheckoutRequest $request)
    {
        $sale = $this->sales->checkout(
            $request->user(),
            $request->validated()
        );

        $sale->loadMissing('payments');

        return ApiResponse::success(
            $this->receipt($sale, true),
            $sale->status === 'pending'
                ? 'QR payment created. Awaiting payment verification.'
                : 'Sale completed',
            201
        );
    }

    /**
     * List orders with filters:
     * status, payment_status, date range, search.
     */
    public function index(Request $request)
    {
        $q = Sale::with(
            'customer:id,name',
            'user:id,name',
            'branch:id,name',
            'items:id,sale_id,product_id,name,sku,quantity,unit_price,unit_cost,line_total',
            'payments'
        )->withSum('refunds', 'total');

        if ($s = trim((string) $request->query('search'))) {
            $pattern = Search::pattern($s);
            $q->where(fn ($w) => $w
                ->where('number', 'ilike', $pattern)
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'ilike', $pattern))
            );
        }

        foreach ([
            'status',
            'payment_status',
            'branch_id',
            'customer_id',
        ] as $f) {
            if (($v = $request->query($f)) && $v !== 'all') {
                $q->where($f, $v);
            }
        }

        if ($request->boolean('payment_review')) {
            $q->whereHas('payments', fn ($p) => $p->where('status', 'needs_review'));
        }

        $dates = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);
        BusinessTime::whereDays($q, 'created_at', $dates['from'] ?? null, $dates['to'] ?? null);

        $sort = in_array(
            $request->query('sort_by'),
            ['id', 'number', 'total', 'status', 'created_at'],
            true
        ) ? $request->query('sort_by') : 'created_at';

        $q->orderBy(
            $sort,
            $request->query('sort_dir') === 'asc' ? 'asc' : 'desc'
        )->orderByDesc('id');

        return ApiResponse::paginated(
            $q->paginate(
                min(500, max(1, (int) $request->query('per_page', 10)))
            )->through(fn ($s) => $this->receipt($s))
        );
    }

    public function show(int $id)
    {
        return ApiResponse::success(
            $this->receipt(
                Sale::with(
                    'customer',
                    'user',
                    'branch',
                    'items',
                    'payments'
                )->findOrFail($id)
            )
        );
    }

    /**
     * Update order status.
     *
     * Payment status cannot be changed directly through this endpoint.
     * Cancelling an order restores stock and synchronizes payment refunds.
     */
    public function update(Request $request, int $id)
    {
        $data = $request->validate([
            'status' => [
                'nullable',
                'in:pending,completed,cancelled',
            ],
            'payment_status' => ['prohibited'],
        ]);

        $sale = Sale::with(
            'items.product',
            'payments'
        )->findOrFail($id);

        if (($data['status'] ?? null) === 'cancelled') {
            $sale = $this->sales->cancel(
                $sale,
                $request->user()
            );
        } elseif (isset($data['status'])) {
            $sale = $this->sales->changeStatus($sale, $data['status'], $request->user());
        }

        return ApiResponse::success(
            $this->receipt(
                $sale->fresh(
                    'customer',
                    'user',
                    'branch',
                    'items',
                    'payments'
                )
            ),
            'Order updated'
        );
    }

    /** Record that an unpaid order was paid by cash, card or bank transfer. */
    public function markPaid(Request $request, int $id)
    {
        $data = $request->validate([
            'method' => ['required', 'in:cash,card,bank_transfer'],
            'reference' => ['nullable', 'string', 'max:80'],
        ]);

        $sale = $this->sales->markPaid(Sale::findOrFail($id), $request->user(), $data['method'], $data['reference'] ?? null);

        return ApiResponse::success(
            $this->receipt($sale->fresh('customer', 'user', 'branch', 'items', 'payments')),
            'Order marked as paid'
        );
    }

    /** What the POS needs to know before a sale: can this server take QR payments? */
    public function config(Request $request, BakongPaymentService $bakong)
    {
        return ApiResponse::success([
            'qr' => $bakong->availability($request->user()->business),
        ]);
    }

    public function destroy(int $id)
    {
        $sale = Sale::with('payments')->findOrFail($id);

        abort_if($sale->status !== 'cancelled', 422, 'Only cancelled orders can be deleted.');
        abort_if($this->hasOpenPayment($sale), 409, 'The payment of this order still needs a review.');

        $this->deleteCancelled($sale);

        return ApiResponse::success(null, 'Deleted');
    }

    public function bulkDestroy(Request $request)
    {
        $ids = $request->validate([
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['integer'],
        ])['ids'];

        $sales = Sale::with('payments')->whereIn('id', $ids)->get();
        [$deletable, $kept] = $sales->partition(
            fn (Sale $sale) => $sale->status === 'cancelled' && ! $this->hasOpenPayment($sale)
        );

        $deletable->each(fn (Sale $sale) => $this->deleteCancelled($sale));

        return ApiResponse::success([
            'deleted' => $deletable->count(),
            'skipped' => $kept->map(fn (Sale $sale) => [
                'id' => $sale->id, 'name' => $sale->number, 'reason' => 'Only cancelled orders can be deleted.',
            ])->values(),
        ], $deletable->count().' deleted, '.$kept->count().' not deleted');
    }

    private function hasOpenPayment(Sale $sale): bool
    {
        return $sale->payments->contains(fn ($payment) => $payment->status === 'needs_review');
    }

    /** The order goes away together with its payments. A short summary stays in the activity log. */
    private function deleteCancelled(Sale $sale): void
    {
        DB::transaction(function () use ($sale) {
            ActivityLogger::record('order.deleted', $sale, [
                'number' => $sale->number, 'total' => $sale->total, 'payment_status' => $sale->payment_status,
            ]);
            $sale->payments()->delete();
            $sale->delete();
        });
    }

    /**
     * Format sale receipt.
     *
     * QR data is included only for the initial checkout response
     * and only while the QR payment is pending.
     */
    private function receipt(
        Sale $s,
        bool $includeQrData = false
    ): array {
        $pay = $s->relationLoaded('payments')
            ? $s->payments->first()
            : null;

        return [
            'id' => $s->id,
            'number' => $s->number,
            'mode' => $s->mode,
            'customer_id' => $s->customer_id,
            'customer_name' => $s->customer?->name,
            'user_id' => $s->user_id,
            'user_name' => $s->user?->name,

            'branch_id' => $s->branch_id,
            'branch_name' => $s->branch?->name,

            'items' => $s->items->map(fn ($i) => [
                'id' => $i->id,
                'product_id' => $i->product_id,
                'name' => $i->name,
                'sku' => $i->sku,
                'qty' => (float) $i->quantity,
                'price' => (float) $i->unit_price,
                'cost' => (float) $i->unit_cost,
            ])->values(),

            'items_count' => (float) $s->items->sum('quantity'),

            'subtotal' => (float) $s->subtotal,
            'discount' => (float) $s->discount,
            'tax' => (float) $s->tax,
            'total' => (float) $s->total,

            'currency' => $s->currency,
            'exchange_rate' => (float) $s->exchange_rate,
            'total_in_currency' => (float) $s->total_in_currency,

            'payment_method' => $pay?->method,
            'payment_id' => $pay?->id,
            'payment_record_status' => $pay?->status,

            ...(
                $includeQrData
                && $pay?->method === 'qr'
                && $pay?->status === 'pending'
                    ? [
                        'qr_data' => $pay->qr_data,
                        'qr_reference' => $pay->qr_reference,
                        'expired_at' => $pay->expired_at,
                    ]
                    : []
            ),

            // "received" and "change" are in the payment currency, not in USD.
            'payment_currency' => $pay?->currency ?? $s->currency,
            'received' => $pay && $pay->received !== null
                ? (float) $pay->received
                : null,

            'change' => $pay
                ? (float) $pay->change_given
                : null,

            'status' => $s->status,
            'payment_status' => $s->payment_status,
            'refunded_total' => (float) ($s->refunds_sum_total ?? $s->refunds()->sum('total')),
            'created_at' => $s->created_at,
        ];
    }
}
