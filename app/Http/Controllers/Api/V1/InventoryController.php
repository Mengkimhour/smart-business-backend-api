<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResource;
use App\Models\Branch;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Services\InventoryService;
use App\Services\StockService;
use App\Support\ApiResponse;
use App\Support\BusinessTime;
use App\Support\CostVisibility;
use App\Support\Limits;
use App\Support\Search;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Inventory movements, stock adjustments, and low-stock alerts.
 */
class InventoryController extends Controller
{
    public function __construct(
        private InventoryService $inventory,
        private StockService $stock
    ) {}

    /**
     * Resolve and validate the branch for an inventory operation.
     */
    private function resolveBranch(Request $request, ?int $branchId = null): Branch
    {
        $user = $request->user();

        $branchId ??= $user->branch_id ?? $user->branchLimit();

        if ($branchId !== null) {
            $user->assertBranch($branchId);
        }

        $query = Branch::where('business_id', $user->business_id)
            ->where('status', 'active');

        if ($branchId) {
            $branch = $query->find($branchId);

            if (! $branch) {
                throw ValidationException::withMessages([
                    'branch_id' => [
                        'The selected branch is invalid, inactive, or does not belong to your business.',
                    ],
                ]);
            }

            return $branch;
        }

        $branch = $query->first();

        if (! $branch) {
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
        $filters = $request->validate([
            'type' => ['nullable', 'in:all,in,out,adjustment'],
            'product_id' => Limits::ID_FILTER,
            'branch_id' => Limits::ID_FILTER,
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $q = InventoryMovement::with([
            'product:id,name,sku,image',
            'user:id,name',
            'branch:id,name',
        ]);

        if ($s = trim((string) $request->query('search'))) {
            $q->where(function ($w) use ($s) {
                $pattern = Search::pattern($s);
                $w->where('reference', 'ilike', $pattern)
                    ->orWhere('reason', 'ilike', $pattern)
                    ->orWhereHas('product', fn ($p) => Search::apply($p, ['products.name', 'products.sku', 'products.barcode'], $s));
            });
        }

        foreach (['type', 'product_id', 'branch_id'] as $filter) {
            if (($value = $filters[$filter] ?? null) !== null && $value !== 'all') {
                $q->where($filter, $value);
            }
        }

        BusinessTime::whereDays($q, 'created_at', $filters['from'] ?? null, $filters['to'] ?? null);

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

        $q->orderBy($sortBy, $sortDir)->orderBy('id', $sortDir);

        $perPage = min(
            500,
            max(1, (int) $request->query('per_page', 10))
        );

        $showCost = CostVisibility::allowed($request->user());

        $page = $q->paginate($perPage)->through(
            fn ($m) => [
                'id' => $m->id,
                'product_id' => $m->product_id,
                'product_name' => $m->product?->name,
                'product_sku' => $m->product?->sku,
                'product_image' => $m->product?->image,
                'branch_id' => $m->branch_id,
                'branch_name' => $m->branch?->name,
                'type' => $m->type,
                'qty' => (float) $m->quantity,
                'quantity_before' => $m->quantity_after === null
                    ? null : (float) bcsub((string) $m->quantity_after, (string) $m->quantity, 3),
                'quantity_after' => (float) $m->quantity_after,
                'reason' => $m->reason,
                'reference' => $m->reference,
                'user_name' => $m->user?->name,
                'created_at' => $m->created_at,
            ] + ($showCost ? ['unit_cost' => $m->unit_cost === null ? null : (float) $m->unit_cost] : [])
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
            'qty' => ['required', 'numeric', 'gt:0', 'max:'.Limits::QUANTITY, 'regex:/^\d{1,9}(\.\d{1,3})?$/'],
            // A change of the stock without a reason cannot be checked later.
            'reason' => ['required', 'string', 'min:3', 'max:255'],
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
            ? '-'.$quantity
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
                $data['reason'],
                'ADJ-'.now()->format('ymdHis'),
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

    /** Active products with total stock at or below the reorder level. */
    public function lowStock(Request $request)
    {
        return ApiResponse::success(ApiResource::collection(
            $this->stock->low($request->user()->business_id, $this->branch($request))->get()
        ));
    }

    /** Totals for the cards at the top of the inventory page. */
    public function summary(Request $request)
    {
        return ApiResponse::success(CostVisibility::inventory(
            $this->stock->summary($request->user()->business_id, $this->branch($request)),
            $request->user()
        ));
    }

    private function branch(Request $request): ?int
    {
        $branch = $request->validate(['branch_id' => ['nullable', 'integer']])['branch_id'] ?? null;

        return $request->user()->branchFilter($branch === null ? null : (int) $branch);
    }
}
