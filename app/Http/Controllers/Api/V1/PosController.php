<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CheckoutRequest;
use App\Models\OrderCancellation;
use App\Models\Sale;
use App\Services\ActivityLogger;
use App\Services\OrderCancellationService;
use App\Services\SaleApprovalService;
use App\Services\SaleService;
use App\Services\UnresolvedPaymentService;
use App\Support\ApiResponse;
use App\Support\BusinessTime;
use App\Support\CostVisibility;
use App\Support\Limits;
use App\Support\Search;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Point of sale: checkout, order management, order status updates. */
class PosController extends Controller
{
    public function __construct(private SaleService $sales, private OrderCancellationService $cancellations) {}

    /**
     * Process a POS checkout.
     *
     * Recomputes totals server-side, updates inventory,
     * and records payment.
     */
    public function checkout(CheckoutRequest $request)
    {
        $sale = $this->sales->checkout($request->user(), $request->validated());

        return ApiResponse::success($this->receipt($this->load($sale->id)), 'Sale completed', 201);
    }

    /** A manager signs in at the till to allow a higher discount or wholesale prices for one sale. */
    public function approve(Request $request, SaleApprovalService $approvals)
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:72'],
            'branch_id' => ['required', 'integer'],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'wholesale' => ['nullable', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        ['token' => $token, 'approval' => $approval] = $approvals->approve($request->user(), $data);

        return ApiResponse::success([
            'approval_token' => $token,
            'approved_by' => $approval->approver->name,
            'discount_percent' => (float) $approval->discount_percent,
            'wholesale' => $approval->wholesale,
            'expires_at' => $approval->expires_at,
        ], 'Approved', 201);
    }

    /**
     * List orders with filters:
     * status, payment_status, date range, search.
     */
    public function index(Request $request)
    {
        $filters = $request->validate([
            'status' => ['nullable', 'in:all,pending,completed,cancelled'],
            'payment_status' => ['nullable', 'in:all,paid,unpaid,partial,refunded,partially_refunded'],
            'branch_id' => Limits::ID_FILTER,
            'customer_id' => Limits::ID_FILTER,
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $q = Sale::query()->forReceipt();

        // Archived orders stay in every report. They are only hidden in the normal list.
        $request->boolean('archived') ? $q->whereNotNull('sales.archived_at') : $q->whereNull('sales.archived_at');

        if ($s = trim((string) $request->query('search'))) {
            $pattern = Search::pattern($s);
            $q->where(fn ($w) => $w
                ->where('number', 'ilike', $pattern)
                ->orWhere('customer_name', 'ilike', $pattern)
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'ilike', $pattern))
            );
        }

        foreach (['status', 'payment_status', 'branch_id', 'customer_id'] as $f) {
            if (($v = $filters[$f] ?? null) !== null && $v !== 'all') {
                $q->where($f, $v);
            }
        }

        if ($request->boolean('payment_review')) {
            $q->whereHas('payments', fn ($p) => UnresolvedPaymentService::whereUnresolved($p));
        }

        if ($request->boolean('cancellation_requested')) {
            $q->whereHas('openCancellation');
        }

        BusinessTime::whereDays($q, 'created_at', $filters['from'] ?? null, $filters['to'] ?? null);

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
        return ApiResponse::success($this->receipt($this->load($id)));
    }

    /**
     * Complete an order, or cancel it (the older form of POST orders/{id}/cancel).
     * The payment status cannot be changed here.
     */
    public function update(Request $request, int $id)
    {
        $data = $request->validate([
            'status' => ['nullable', 'in:pending,completed,cancelled'],
            'payment_status' => ['prohibited'],
            'reason' => ['required_if:status,cancelled', 'nullable', 'string', 'min:3', 'max:255'],
        ]);

        if (($data['status'] ?? null) === 'cancelled') {
            $this->cancellations->cancel($id, $request->user(), ['reason' => $data['reason']]);
        } elseif (isset($data['status'])) {
            $this->sales->changeStatus(Sale::findOrFail($id), $data['status']);
        }

        return ApiResponse::success($this->receipt($this->load($id)), 'Order updated');
    }

    /** Cancel an order now. A paid order needs the permission orders.cancel; the service checks it. */
    public function cancel(Request $request, int $id)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'refund_method' => ['nullable', 'in:cash,card,bank_transfer'],
            'external_reference' => ['nullable', 'string', 'max:100'],
        ]);

        $this->cancellations->cancel($id, $request->user(), $data);

        return ApiResponse::success($this->receipt($this->load($id)), 'Order cancelled');
    }

    /** Ask a manager to cancel an order. */
    public function requestCancellation(Request $request, int $id)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        $this->cancellations->request($id, $request->user(), $data['reason']);

        return ApiResponse::success($this->receipt($this->load($id)), 'Cancellation requested', 201);
    }

    public function cancellationRequests(Request $request)
    {
        $filters = $request->validate([
            'status' => ['nullable', 'in:all,pending,approved,rejected'],
            'sale_id' => ['nullable', 'integer'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return ApiResponse::paginated(
            OrderCancellation::with('sale:id,number,total', 'requester:id,name', 'decider:id,name', 'refund:id,number,status,total')
                ->when(($filters['status'] ?? 'all') !== 'all', fn ($q) => $q->where('status', $filters['status']))
                ->when($filters['sale_id'] ?? null, fn ($q, $sale) => $q->where('sale_id', $sale))
                ->orderByDesc('id')->paginate($filters['per_page'] ?? 20)->through($this->cancellation(...))
        );
    }

    public function decideCancellation(Request $request, int $id, string $decision)
    {
        $approve = $decision === 'approve';
        $data = $request->validate([
            'note' => [$approve ? 'nullable' : 'required', 'string', 'max:255'],
            'refund_method' => ['nullable', 'in:cash,card,bank_transfer'],
            'external_reference' => ['nullable', 'string', 'max:100'],
        ]);

        $request = $approve
            ? $this->cancellations->approve($id, $request->user(), $data)
            : $this->cancellations->reject($id, $request->user(), $data['note']);

        return ApiResponse::success($this->cancellation($request->load('sale', 'requester', 'decider', 'refund')), $approve ? 'Order cancelled' : 'Request rejected');
    }

    private function cancellation(OrderCancellation $c): array
    {
        return [
            'id' => $c->id, 'sale_id' => $c->sale_id, 'sale_number' => $c->sale?->number, 'total' => (float) $c->sale?->total,
            'status' => $c->status, 'reason' => $c->reason,
            'requested_by' => $c->requester?->name, 'requested_at' => $c->created_at,
            'decided_by' => $c->decider?->name, 'decided_at' => $c->decided_at, 'decision_note' => $c->decision_note,
            'status_before' => $c->status_before, 'payment_status_before' => $c->payment_status_before,
            'status_after' => $c->status_after, 'payment_status_after' => $c->payment_status_after,
            'refund' => $c->refund ? [
                'id' => $c->refund->id, 'number' => $c->refund->number, 'status' => $c->refund->status, 'total' => (float) $c->refund->total,
            ] : null,
            'stock_returned' => $c->stock_returned,
        ];
    }

    /** Record that an unpaid order was paid by cash, card or bank transfer. */
    public function markPaid(Request $request, int $id)
    {
        $data = $request->validate([
            'method' => ['required', 'in:cash,card,bank_transfer'],
            'reference' => ['nullable', 'string', 'max:80'],
        ]);

        $this->sales->markPaid(Sale::findOrFail($id), $request->user(), $data['method'], $data['reference'] ?? null);

        return ApiResponse::success($this->receipt($this->load($id)), 'Order marked as paid');
    }

    /** Archive a cancelled order. It leaves the list, but nothing is deleted. */
    public function destroy(Request $request, int $id)
    {
        $sale = Sale::with('payments')->findOrFail($id);

        abort_if($sale->status !== 'cancelled', 422, 'Only cancelled orders can be archived.');
        abort_if($this->hasOpenPayment($sale), 409, 'The payment of this order still needs a review.');

        $this->archive($sale, $request->user()->id);

        return ApiResponse::success(null, 'Archived');
    }

    public function bulkDestroy(Request $request)
    {
        $ids = $request->validate([
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['integer'],
        ])['ids'];

        $sales = Sale::with('payments')->whereIn('id', $ids)->whereNull('archived_at')->get();
        [$closed, $kept] = $sales->partition(
            fn (Sale $sale) => $sale->status === 'cancelled' && ! $this->hasOpenPayment($sale)
        );

        $closed->each(fn (Sale $sale) => $this->archive($sale, $request->user()->id));

        return ApiResponse::success([
            'deleted' => $closed->count(),
            'skipped' => $kept->map(fn (Sale $sale) => [
                'id' => $sale->id, 'name' => $sale->number, 'reason' => 'Only cancelled orders can be archived.',
            ])->values(),
        ], $closed->count().' archived, '.$kept->count().' not archived');
    }

    private function hasOpenPayment(Sale $sale): bool
    {
        return $sale->payments->contains(fn ($payment) => UnresolvedPaymentService::isUnresolved($payment));
    }

    private function archive(Sale $sale, int $userId): void
    {
        DB::transaction(function () use ($sale, $userId) {
            $sale->update(['archived_at' => now(), 'archived_by' => $userId]);
            ActivityLogger::record('order.archived', $sale, [
                'number' => $sale->number, 'total' => $sale->total, 'payment_status' => $sale->payment_status,
            ]);
        });
    }

    private function load(int $id): Sale
    {
        return Sale::query()->forReceipt()->findOrFail($id);
    }

    /** Format sale receipt. */
    private function receipt(Sale $s): array
    {
        $pay = $s->relationLoaded('payments')
            ? $s->payments->sortBy('id')->first()
            : null;
        $showCost = CostVisibility::allowed(request()->user());

        return [
            'id' => $s->id,
            'number' => $s->number,
            'mode' => $s->mode,
            'customer_id' => $s->customer_id,
            // The name on the day of the sale. A new name of the customer does not change old receipts.
            'customer_name' => $s->customer_name ?? $s->customer?->name,
            'user_id' => $s->user_id,
            'user_name' => $s->user?->name,

            'branch_id' => $s->branch_id,
            'branch_name' => $s->branch?->name,

            'items' => $s->items->map(fn ($i) => array_filter([
                'id' => $i->id,
                'product_id' => $i->product_id,
                'name' => $i->name,
                'sku' => $i->sku,
                'qty' => (float) $i->quantity,
                'price' => (float) $i->unit_price,
                'cost' => $showCost ? (float) $i->unit_cost : null,
            ], fn ($value, $key) => $key !== 'cost' || $value !== null, ARRAY_FILTER_USE_BOTH))->values(),

            'items_count' => (float) $s->items->sum('quantity'),

            'subtotal' => (float) $s->subtotal,
            'discount' => (float) $s->discount,
            'tax' => (float) $s->tax,
            'total' => (float) $s->total,
            'discount_percent' => (float) $s->discount_percent,
            'approved_by' => $s->approval?->approver?->name,

            'currency' => $s->currency,
            'exchange_rate' => (float) $s->exchange_rate,
            'total_in_currency' => (float) $s->total_in_currency,
            // Riel cash only: what was added to (or taken from) the total, and what the customer paid.
            'cash_rounding' => (float) $s->cash_rounding,
            'payable_in_currency' => (float) bcadd((string) $s->total_in_currency, (string) $s->cash_rounding, 2),

            'payment_method' => $pay?->method,
            'payment_id' => $pay?->id,
            'payment_record_status' => $pay?->status,

            // Only true for an old QR payment that a manager still has to decide about.
            'payment_unresolved' => $pay !== null && UnresolvedPaymentService::isUnresolved($pay),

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
            // Loaded together with the order (Sale::scopeForReceipt), so a list needs no extra queries.
            'refunded_total' => (float) $s->refunds_sum_total,
            'refund_unconfirmed' => (bool) $s->refund_unconfirmed,

            'created_at' => $s->created_at,
            'paid_at' => $s->paid_at,
            'completed_at' => $s->completed_at,
            'cancelled_at' => $s->cancelled_at,
            'cancelled_by' => $s->canceller?->name,
            'cancel_reason' => $s->cancel_reason,
            'archived_at' => $s->archived_at,
            'cancellation_request' => $s->openCancellation ? [
                'id' => $s->openCancellation->id, 'reason' => $s->openCancellation->reason,
                'requested_by' => $s->openCancellation->requester?->name, 'requested_at' => $s->openCancellation->created_at,
            ] : null,
        ];
    }
}
