<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\RefundRequest;
use App\Models\Refund;
use App\Models\Sale;
use App\Services\RefundService;
use App\Support\ApiResponse;
use App\Support\BusinessTime;
use App\Support\Search;
use Illuminate\Http\Request;

/** Refunds of completed orders. */
class RefundController extends Controller
{
    public function __construct(private RefundService $refunds) {}

    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'sale_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:all,recorded,confirmed'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $q = Refund::with('items.saleItem', 'user:id,name', 'sale:id,number')->orderByDesc('id');

        if ($search = trim((string) ($filters['search'] ?? ''))) {
            $pattern = Search::pattern($search);
            $q->where(fn ($w) => $w->where('number', 'ilike', $pattern)
                ->orWhereHas('sale', fn ($s) => $s->where('number', 'ilike', $pattern)));
        }

        if (! empty($filters['sale_id'])) {
            $q->where('sale_id', $filters['sale_id']);
        }

        if (($filters['status'] ?? 'all') !== 'all') {
            $q->where('status', $filters['status']);
        }

        BusinessTime::whereDays($q, 'created_at', $filters['from'] ?? null, $filters['to'] ?? null);

        return ApiResponse::paginated($q->paginate($filters['per_page'] ?? 10)->through(self::present(...)));
    }

    public function show(int $id)
    {
        return ApiResponse::success(self::present(Refund::with('items.saleItem', 'user', 'sale')->findOrFail($id)));
    }

    /** What can still be returned for one order. */
    public function options(int $id)
    {
        $sale = Sale::with('items', 'payments')->findOrFail($id);
        $refunded = $this->refunds->refundedQuantities($sale->id);

        return ApiResponse::success([
            'id' => $sale->id,
            'number' => $sale->number,
            'refundable' => $sale->status === 'completed' && in_array($sale->payment_status, ['paid', 'partially_refunded'], true),
            'payment_method' => $sale->payments->first()?->method,
            'total' => (float) $sale->total,
            'subtotal' => (float) $sale->subtotal,
            'discount' => (float) $sale->discount,
            'tax' => (float) $sale->tax,
            'currency' => $sale->currency,
            'exchange_rate' => (float) $sale->exchange_rate,
            'refunded_total' => (float) $sale->refunds()->sum('total'),
            'items' => $sale->items->map(fn ($item) => [
                'sale_item_id' => $item->id,
                'name' => $item->name,
                'sku' => $item->sku,
                'qty' => (float) $item->quantity,
                'refunded_qty' => (float) ($refunded[$item->id] ?? 0),
                'price' => (float) $item->unit_price,
                'line_total' => (float) $item->line_total,
            ])->values(),
        ]);
    }

    public function store(RefundRequest $request, int $id)
    {
        $refund = $this->refunds->create($id, $request->user(), $request->validated());

        return ApiResponse::success(self::present($refund), 'Refund saved', $refund->wasRecentlyCreated ? 201 : 200);
    }

    public function confirm(Request $request, int $id)
    {
        $data = $request->validate(['external_reference' => ['required', 'string', 'max:100']]);

        return ApiResponse::success(
            self::present($this->refunds->confirm($id, $request->user(), $data['external_reference'])),
            'Refund confirmed'
        );
    }

    public static function present(Refund $refund): array
    {
        return [
            'id' => $refund->id,
            'number' => $refund->number,
            'sale_id' => $refund->sale_id,
            'sale_number' => $refund->sale?->number,
            'kind' => $refund->kind,
            'method' => $refund->method,
            'status' => $refund->status,
            'net' => (float) $refund->net,
            'tax' => (float) $refund->tax,
            'total' => (float) $refund->total,
            'currency' => $refund->currency,
            'exchange_rate' => (float) $refund->exchange_rate,
            'total_in_currency' => (float) $refund->total_in_currency,
            'cash_rounding' => (float) $refund->cash_rounding,
            'reason' => $refund->reason,
            'external_reference' => $refund->external_reference,
            'confirmed_at' => $refund->confirmed_at,
            'user_name' => $refund->user?->name,
            'created_at' => $refund->created_at,
            'items' => $refund->items->map(fn ($item) => [
                'sale_item_id' => $item->sale_item_id,
                'product_id' => $item->product_id,
                'name' => $item->saleItem?->name,
                'sku' => $item->saleItem?->sku,
                'qty' => (float) $item->quantity,
                'net' => (float) $item->net,
                'restocked' => $item->restocked,
            ])->values(),
        ];
    }
}
