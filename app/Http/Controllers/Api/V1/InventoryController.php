<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResource;
use App\Models\Branch;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Services\InventoryService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Inventory movements, stock adjustments, and low-stock alerts.
 */
class InventoryController extends Controller
{
    public function __construct(
        private InventoryService $inventory
    ) {}

    /**
     * Resolve and validate the branch for an inventory operation.
     */
    private function resolveBranch(Request $request, ?int $branchId = null): Branch
    {
        $user = $request->user();

        $branchId ??= $user->branch_id;

        $query = Branch::where('business_id', $user->business_id)
            ->where('status', 'active');

        if ($branchId) {
            $branch = $query->find($branchId);

            if (!$branch) {
                throw ValidationException::withMessages([
                    'branch_id' => [
                        'The selected branch is invalid, inactive, or does not belong to your business.',
                    ],
                ]);
            }

            return $branch;
        }

        $branch = $query->first();

        if (!$branch) {
            throw ValidationException::withMessages([
                'branch_id' => [
                    'No active branch is available for this business.',
                ],
            ]);
        }

        return $branch;
    }

    /**
     * List inventory movements.
     */
    public function movements(Request $request)
    {
        $q = InventoryMovement::with([
            'product:id,name,sku,image',
            'user:id,name',
        ]);

        if ($s = trim((string) $request->query('search'))) {
            $q->where(function ($w) use ($s) {
                $w->where('reference', 'like', "%{$s}%")
                    ->orWhere('reason', 'like', "%{$s}%")
                    ->orWhereHas('product', function ($p) use ($s) {
                        $p->where('name', 'like', "%{$s}%")
                            ->orWhere('sku', 'like', "%{$s}%");
                    });
            });
        }

        if (($type = $request->query('type')) && $type !== 'all') {
            $q->where('type', $type);
        }

        if ($productId = $request->query('product_id')) {
            $q->where('product_id', $productId);
        }

        if ($from = $request->query('from')) {
            $q->whereDate('created_at', '>=', $from);
        }

        if ($to = $request->query('to')) {
            $q->whereDate('created_at', '<=', $to);
        }

        $sortBy = in_array(
            $request->query('sort_by'),
            ['created_at', 'type', 'quantity'],
            true
        )
            ? $request->query('sort_by')
            : 'created_at';

        $sortDir = $request->query('sort_dir') === 'asc'
            ? 'asc'
            : 'desc';

        $q->orderBy($sortBy, $sortDir);

        $perPage = min(
            500,
            max(1, (int) $request->query('per_page', 10))
        );

        $page = $q->paginate($perPage)->through(
            fn ($m) => [
                'id' => $m->id,
                'product_id' => $m->product_id,
                'product_name' => $m->product?->name,
                'product_sku' => $m->product?->sku,
                'product_image' => $m->product?->image,
                'type' => $m->type,
                'qty' => (float) $m->quantity,
                'quantity_after' => (float) $m->quantity_after,
                'reason' => $m->reason,
                'reference' => $m->reference,
                'user_name' => $m->user?->name,
                'created_at' => $m->created_at,
            ]
        );

        return ApiResponse::paginated($page);
    }

    /**
     * Manually adjust stock for a product.
     */
    public function adjust(Request $request)
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'min:1'],
            'type' => ['required', 'in:in,out'],
            'qty' => ['required', 'numeric', 'gt:0'],
            'reason' => ['nullable', 'string', 'max:255'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
        ]);

        // Product global scope restricts this lookup to the user's business.
        $product = Product::findOrFail($data['product_id']);

        // Explicitly verify that the selected branch belongs to the same business.
        $branch = $this->resolveBranch(
            $request,
            isset($data['branch_id'])
                ? (int) $data['branch_id']
                : null
        );

        $quantity = number_format(
            (float) $data['qty'],
            3,
            '.',
            ''
        );

        $delta = $data['type'] === 'out'
            ? '-' . $quantity
            : $quantity;

        DB::transaction(function () use (
            $product,
            $branch,
            $delta,
            $data,
            $request
        ) {
            $this->inventory->move(
                $product,
                $branch->id,
                $delta,
                'adjustment',
                $data['reason'] ?: 'Manual adjustment',
                'ADJ-' . now()->format('ymdHis'),
                $request->user()->id
            );
        });

        $updatedProduct = Product::withSum(
            'inventory as stock',
            'quantity'
        )->findOrFail($product->id);

        return ApiResponse::success(
            new ApiResource($updatedProduct),
            'Stock adjusted'
        );
    }

    public function transfer(Request $request)
    {
        $data = $request->validate([
            'source_branch_id' => ['required', 'integer', 'min:1', 'different:destination_branch_id'],
            'destination_branch_id' => ['required', 'integer', 'min:1', 'different:source_branch_id'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $source = $this->resolveBranch($request, (int) $data['source_branch_id']);
        $destination = $this->resolveBranch($request, (int) $data['destination_branch_id']);
        $reference = 'TRF-' . now()->format('ymdHis') . '-' . substr((string) $request->user()->id, 0, 3);

        DB::transaction(function () use ($data, $source, $destination, $reference, $request) {
            foreach ($data['items'] as $item) {
                $product = Product::findOrFail((int) $item['product_id']);
                $quantity = number_format((float) $item['quantity'], 3, '.', '');

                $this->inventory->move(
                    $product,
                    $source->id,
                    '-' . $quantity,
                    'out',
                    'Inventory transfer to ' . $destination->name . ($data['note'] ? ': ' . $data['note'] : ''),
                    $reference,
                    $request->user()->id
                );
                $this->inventory->move(
                    $product,
                    $destination->id,
                    $quantity,
                    'in',
                    'Inventory transfer from ' . $source->name . ($data['note'] ? ': ' . $data['note'] : ''),
                    $reference,
                    $request->user()->id
                );
            }
        });

        return ApiResponse::success(
            $this->transferPayload($reference, $request),
            'Inventory transfer created',
            201
        );
    }

    public function transfers(Request $request)
    {
        $references = InventoryMovement::query()
            ->where('reference', 'like', 'TRF-%')
            ->with(['branch:id,name,code', 'product:id,name,sku,image'])
            ->orderByDesc('created_at')
            ->get()
            ->groupBy('reference');

        $data = $references->map(function ($movements, $reference) use ($request) {
            return $this->transferPayload((string) $reference, $request, $movements);
        })->values();

        return ApiResponse::success($data);
    }

    public function transferShow(Request $request, string $id)
    {
        $payload = $this->transferPayload($id, $request);
        if (!$payload) {
            abort(404, 'Transfer not found');
        }
        return ApiResponse::success($payload);
    }

    private function transferPayload(string $reference, Request $request, ?\Illuminate\Support\Collection $provided = null): ?array
    {
        $movements = $provided ?: InventoryMovement::with([
            'branch:id,name,code',
            'product:id,name,sku,image',
        ])
            ->where('reference', $reference)
            ->orderBy('id')
            ->get();

        if ($movements->isEmpty()) {
            return null;
        }

        $out = $movements->firstWhere('type', 'out');
        $in = $movements->firstWhere('type', 'in');
        $first = $movements->first();

        $items = $movements
            ->filter(fn ($movement) => $movement->type === 'out')
            ->map(fn ($movement) => [
                'product_id' => $movement->product_id,
                'product_name' => $movement->product?->name,
                'product_sku' => $movement->product?->sku,
                'quantity' => (float) $movement->quantity * -1,
            ])
            ->values();

        return [
            'id' => $reference,
            'reference' => $reference,
            'source_branch' => $out?->branch ? ['id' => $out->branch->id, 'name' => $out->branch->name, 'code' => $out->branch->code] : null,
            'destination_branch' => $in?->branch ? ['id' => $in->branch->id, 'name' => $in->branch->name, 'code' => $in->branch->code] : null,
            'source_branch_id' => $out?->branch_id,
            'destination_branch_id' => $in?->branch_id,
            'items' => $items,
            'note' => $first->reason ? preg_split('/: /', $first->reason, 2)[1] ?? null : null,
            'status' => 'completed',
            'date' => $first->created_at,
            'created_at' => $first->created_at,
        ];
    }

    /**
     * List products with stock at or below reorder level.
     */
    public function lowStock(Request $request)
    {
        $businessId = $request->user()->business_id;

        $sub = DB::table('inventory')
            ->select('product_id')
            ->selectRaw('COALESCE(SUM(quantity), 0) AS stock')
            ->where('business_id', $businessId)
            ->groupBy('product_id');

        $items = Product::where('products.status', 'active')
            ->select('products.*')
            ->selectRaw('COALESCE(inv.stock, 0) AS stock')
            ->leftJoinSub(
                $sub,
                'inv',
                'inv.product_id',
                '=',
                'products.id'
            )
            ->whereRaw(
                'COALESCE(inv.stock, 0) <= products.reorder_level'
            )
            ->orderBy('stock')
            ->get();

        return ApiResponse::success(
            ApiResource::collection($items)
        );
    }
}
