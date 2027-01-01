<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Purchase;
use App\Services\PurchaseService;
use App\Support\ApiResponse;
use App\Support\BusinessTime;
use App\Support\Search;
use Illuminate\Http\Request;

class PurchaseController extends Controller
{
    public function __construct(
        private PurchaseService $purchases
    ) {}

    public function index(Request $request)
    {
        $q = Purchase::with(
            'supplier:id,name',
            'branch:id,name',
            'items'
        );

        if ($s = trim((string) $request->query('search'))) {
            $q->where(
                fn ($w) => $w
                    ->where('number', 'ilike', Search::pattern($s))
                    ->orWhereHas(
                        'supplier',
                        fn ($c) => $c->where('name', 'ilike', Search::pattern($s))
                    )
            );
        }

        foreach (
            ['status', 'payment_status', 'supplier_id', 'branch_id']
            as $f
        ) {
            if (
                ($v = $request->query($f))
                && $v !== 'all'
            ) {
                $q->where($f, $v);
            }
        }

        $dates = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);
        BusinessTime::whereDays($q, 'created_at', $dates['from'] ?? null, $dates['to'] ?? null);

        $q->orderBy(
            in_array(
                $request->query('sort_by'),
                ['id', 'number', 'total', 'status', 'payment_status', 'created_at', 'expected_at'],
                true
            )
                ? $request->query('sort_by')
                : 'created_at',
            $request->query('sort_dir') === 'asc'
                ? 'asc'
                : 'desc'
        )->orderByDesc('id');

        return ApiResponse::paginated(
            $q->paginate(
                min(500, max(1, (int) $request->query('per_page', 10)))
            )->through(
                fn ($p) => $this->serialize($p)
            )
        );
    }

    public function show(int $id)
    {
        return ApiResponse::success(
            $this->serialize(
                Purchase::with(
                    'supplier',
                    'branch',
                    'items',
                    'payments'
                )->findOrFail($id)
            )
        );
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules() + [
            'payment_status' => ['nullable', 'in:paid,unpaid,partial'],
            'amount_paid' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'in:cash,card,bank_transfer,qr'],
            'payment_reference' => ['nullable', 'string', 'max:80'],
        ]);

        return $this->respond($this->purchases->create($request->user(), $data), 'Created', 201);
    }

    public function update(Request $request, int $id)
    {
        return $this->respond(
            $this->purchases->update($id, $request->user(), $request->validate($this->rules())),
            'Purchase updated'
        );
    }

    /** Receive a purchase and add its quantities to inventory. */
    public function receive(Request $request, int $id)
    {
        return $this->respond($this->purchases->receive($id, $request->user()), 'Purchase received');
    }

    public function cancel(Request $request, int $id)
    {
        $data = $request->validate([
            'refund_received' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->respond($this->purchases->cancel(
            $id, $request->user(), (bool) ($data['refund_received'] ?? false), $data['reason'] ?? null
        ), 'Purchase cancelled');
    }

    /** Record a payment to the supplier, in USD. */
    public function pay(Request $request, int $id)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'method' => ['required', 'in:cash,card,bank_transfer,qr'],
            'reference' => ['nullable', 'string', 'max:80'],
        ]);

        return $this->respond($this->purchases->pay(
            $id, $request->user(), (string) $data['amount'], $data['method'], $data['reference'] ?? null
        ), 'Payment saved');
    }

    public function destroy(int $id)
    {
        $this->purchases->delete(Purchase::findOrFail($id));

        return ApiResponse::success(null, 'Deleted');
    }

    public function bulkDestroy(Request $request)
    {
        $ids = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
        ])['ids'];

        $deleted = 0;
        $skipped = [];

        foreach (Purchase::whereIn('id', $ids)->orderBy('id')->get() as $purchase) {
            if ($reason = $this->purchases->whyNotDelete($purchase)) {
                $skipped[] = ['id' => $purchase->id, 'name' => $purchase->number, 'reason' => $reason];

                continue;
            }

            $this->purchases->delete($purchase);
            $deleted++;
        }

        return ApiResponse::success(
            ['deleted' => $deleted, 'skipped' => $skipped],
            $skipped === [] ? "$deleted deleted" : "$deleted deleted, ".count($skipped).' not deleted'
        );
    }

    private function rules(): array
    {
        return [
            'supplier_id' => ['required', 'integer'],
            'branch_id' => ['nullable', 'integer'],
            'expected_at' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'numeric', 'gt:0', 'max:9999999', 'decimal:0,3'],
            'items.*.cost' => ['required', 'numeric', 'min:0', 'max:99999999', 'decimal:0,4'],
        ];
    }

    private function respond(Purchase $purchase, string $message, int $status = 200)
    {
        return ApiResponse::success(
            $this->serialize($purchase->fresh('supplier', 'branch', 'items', 'payments')), $message, $status
        );
    }

    private function serialize(Purchase $purchase): array
    {
        return [
            'id' => $purchase->id,
            'number' => $purchase->number,

            'supplier_id' => $purchase->supplier_id,
            'supplier_name' => $purchase->supplier?->name,

            'branch_id' => $purchase->branch_id,
            'branch_name' => $purchase->branch?->name,

            'items' => $purchase->items->map(
                fn ($item) => [
                    'product_id' => $item->product_id,
                    'name' => $item->name,
                    'sku' => $item->sku,
                    'qty' => (float) $item->quantity,
                    'cost' => (float) $item->unit_cost,
                    'line_total' => (float) $item->line_total,
                ]
            )->values(),

            'items_count' => (float) $purchase->items->sum(
                'quantity'
            ),

            'total' => (float) $purchase->total,
            'currency' => $purchase->currency,
            'exchange_rate' => (float) $purchase->exchange_rate,

            'status' => $purchase->status,
            'payment_status' => $purchase->payment_status,
            'amount_paid' => (float) $purchase->amount_paid,
            'amount_due' => $purchase->status === 'cancelled'
                ? 0.0 : (float) bcsub((string) $purchase->total, (string) $purchase->amount_paid, 2),
            'payments' => $purchase->relationLoaded('payments') ? $purchase->payments->map(fn ($payment) => [
                'id' => $payment->id, 'amount' => (float) $payment->amount, 'method' => $payment->method,
                'reference' => $payment->reference, 'status' => $payment->status, 'paid_at' => $payment->paid_at,
            ])->values() : [],
            'note' => $purchase->note,

            'expected_at' => $purchase->expected_at,
            'received_at' => $purchase->received_at,
            'cancelled_at' => $purchase->cancelled_at,
            'created_at' => $purchase->created_at,
        ];
    }
}
