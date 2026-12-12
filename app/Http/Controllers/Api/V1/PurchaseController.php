<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Supplier;
use App\Services\CurrencyService;
use App\Services\InventoryService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseController extends Controller
{
    public function __construct(
        private InventoryService $inventory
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
                    ->where('number', 'like', "%$s%")
                    ->orWhereHas(
                        'supplier',
                        fn ($c) => $c->where(
                            'name',
                            'like',
                            "%$s%"
                        )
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

        if ($from = $request->query('from')) {
            $q->whereDate('created_at', '>=', $from);
        }

        if ($to = $request->query('to')) {
            $q->whereDate('created_at', '<=', $to);
        }

        $q->orderBy(
            in_array(
                $request->query('sort_by'),
                ['number', 'total', 'status', 'created_at', 'expected_at'],
                true
            )
                ? $request->query('sort_by')
                : 'created_at',
            $request->query('sort_dir') === 'asc'
                ? 'asc'
                : 'desc'
        );

        return ApiResponse::paginated(
            $q->paginate(
                min(500, (int) $request->query('per_page', 10))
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
                    'items'
                )->findOrFail($id)
            )
        );
    }

    public function store(
        Request $request,
        CurrencyService $currency
    ) {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer'],
            'branch_id' => ['nullable', 'integer'],
            'expected_at' => ['nullable', 'date'],
            'payment_status' => [
                'nullable',
                'in:paid,unpaid,partial',
            ],
            'note' => ['nullable', 'string', 'max:500'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
            'items.*.cost' => ['required', 'numeric', 'min:0'],
        ]);

        $user = $request->user();
        $business = $user->business;

        // Ensure the supplier belongs to the authenticated user's business.
        $supplierExists = Supplier::where(
            'business_id',
            $user->business_id
        )
            ->whereKey($data['supplier_id'])
            ->exists();

        if (!$supplierExists) {
            throw ValidationException::withMessages([
                'supplier_id' => [
                    'The selected supplier does not belong to your business.'
                ],
            ]);
        }

        $branchId = $data['branch_id']
            ?? $user->branch_id
            ?? Branch::where('business_id', $user->business_id)
                ->where('status', 'active')
                ->value('id');

        $validBranch = $branchId
            ? Branch::whereKey($branchId)
                ->where('business_id', $user->business_id)
                ->where('status', 'active')
                ->exists()
            : false;

        if (!$validBranch) {
            abort(422, 'A valid active branch is required.');
        }

        $purchase = DB::transaction(function () use (
            $data,
            $user,
            $business,
            $branchId
        ) {
            $total = '0.00';
            $lines = [];

            $productIds = array_column(
                $data['items'],
                'product_id'
            );

            $products = Product::whereIn(
                'id',
                $productIds
            )->get()->keyBy('id');

            foreach ($data['items'] as $item) {
                $product = $products->get(
                    $item['product_id']
                );

                if (!$product) {
                    abort(
                        422,
                        "Product #{$item['product_id']} not found."
                    );
                }

                $quantity = number_format(
                    (float) $item['qty'],
                    3,
                    '.',
                    ''
                );

                $cost = number_format(
                    (float) $item['cost'],
                    2,
                    '.',
                    ''
                );

                $lineTotal = bcmul(
                    $quantity,
                    $cost,
                    2
                );

                $total = bcadd(
                    $total,
                    $lineTotal,
                    2
                );

                $lines[] = [
                    'product' => $product,
                    'qty' => $quantity,
                    'cost' => $cost,
                    'line' => $lineTotal,
                ];
            }

            $purchase = Purchase::create([
                'branch_id' => $branchId,
                'supplier_id' => $data['supplier_id'],
                'user_id' => $user->id,

                'number' => 'PO-' . str_pad(
                    (string) (
                        (Purchase::withoutGlobalScopes()
                            ->where(
                                'business_id',
                                $user->business_id
                            )
                            ->max('id') ?? 0) + 5001
                    ),
                    4,
                    '0',
                    STR_PAD_LEFT
                ),

                'total' => $total,
                'currency' => $business->currency,
                'exchange_rate' => $business->exchange_rate,

                'status' => 'ordered',
                'payment_status' => $data['payment_status']
                    ?? 'unpaid',

                'expected_at' => $data['expected_at'] ?? null,
                'note' => $data['note'] ?? null,
            ]);

            foreach ($lines as $line) {
                PurchaseItem::create([
                    'purchase_id' => $purchase->id,
                    'product_id' => $line['product']->id,
                    'name' => $line['product']->name,
                    'sku' => $line['product']->sku,
                    'quantity' => $line['qty'],
                    'unit_cost' => $line['cost'],
                    'line_total' => $line['line'],
                ]);
            }

            return $purchase;
        });

        return ApiResponse::success(
            $this->serialize(
                $purchase->load(
                    'supplier',
                    'branch',
                    'items'
                )
            ),
            'Created',
            201
        );
    }

    /**
     * Receive a purchase and add its quantities to inventory.
     *
     * The purchase row is locked before checking its status.
     * This prevents duplicate stock additions from concurrent requests.
     */
    public function receive(Request $request, int $id)
    {
        $purchase = DB::transaction(function () use (
            $id,
            $request
        ) {
            $purchase = Purchase::query()
                ->whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($purchase->status === 'received') {
                return $purchase;
            }

            $items = $purchase->items()
                ->with('product')
                ->get();

            foreach ($items as $item) {
                if (!$item->product) {
                    abort(
                        422,
                        "Product for purchase item {$item->id} no longer exists."
                    );
                }

                $this->inventory->move(
                    $item->product,
                    $purchase->branch_id,
                    (string) $item->quantity,
                    'in',
                    'Purchase received',
                    $purchase->number,
                    $request->user()->id,
                    $purchase
                );
            }

            $purchase->update([
                'status' => 'received',
                'received_at' => now(),
            ]);

            return $purchase;
        });

        return ApiResponse::success(
            $this->serialize(
                $purchase->fresh(
                    'supplier',
                    'branch',
                    'items'
                )
            ),
            'Purchase received'
        );
    }

    public function destroy(int $id)
    {
        $purchase = Purchase::findOrFail($id);

        abort_if(
            $purchase->status === 'received',
            422,
            'Received purchases cannot be deleted.'
        );

        $purchase->delete();

        return ApiResponse::success(
            null,
            'Deleted'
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
            'note' => $purchase->note,

            'expected_at' => $purchase->expected_at,
            'received_at' => $purchase->received_at,
            'created_at' => $purchase->created_at,
        ];
    }
}
