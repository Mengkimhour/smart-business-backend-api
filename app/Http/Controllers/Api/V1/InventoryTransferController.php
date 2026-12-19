<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\InventoryTransferRequest;
use App\Models\InventoryTransfer;
use App\Services\InventoryTransferService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

class InventoryTransferController extends Controller
{
    public function __construct(
        private InventoryTransferService $transferService
    ) {}

    /**
     * List inventory transfers.
     */
    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:completed'],
            'from_branch_id' => ['nullable', 'integer', 'min:1'],
            'to_branch_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => [
                'nullable',
                'date_format:Y-m-d',
                'after_or_equal:from',
            ],
            'sort_by' => [
                'nullable',
                'in:reference,status,transferred_at,created_at',
            ],
            'sort_dir' => ['nullable', 'in:asc,desc'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = InventoryTransfer::query()
            ->with([
                'fromBranch:id,name',
                'toBranch:id,name',
                'creator:id,name',
                'items.product:id,name,sku',
            ]);

        $search = trim($filters['search'] ?? '');

        if ($search !== '') {
            $query->where('reference', 'like', "%{$search}%");
        }

        foreach ([
            'status',
            'from_branch_id',
            'to_branch_id',
        ] as $field) {
            $value = $filters[$field] ?? null;

            if ($value !== null && $value !== '' && $value !== 'all') {
                $query->where($field, $value);
            }
        }

        if (!empty($filters['from'])) {
            $query->whereDate(
                'transferred_at',
                '>=',
                $filters['from']
            );
        }

        if (!empty($filters['to'])) {
            $query->whereDate(
                'transferred_at',
                '<=',
                $filters['to']
            );
        }

        $sortBy = $filters['sort_by'] ?? 'created_at';
        $sortDirection = $filters['sort_dir'] ?? 'desc';
        $perPage = $filters['per_page'] ?? 10;

        $query->orderBy($sortBy, $sortDirection);

        return ApiResponse::paginated(
            $query->paginate($perPage)->through(
                fn (InventoryTransfer $transfer) =>
                    $this->serialize($transfer)
            )
        );
    }

    /**
     * Show transfer details.
     */
    public function show(int $id)
    {
        $transfer = InventoryTransfer::with([
            'fromBranch',
            'toBranch',
            'creator',
            'items.product',
        ])->findOrFail($id);

        return ApiResponse::success(
            $this->serialize($transfer)
        );
    }

    /**
     * Create and complete a stock transfer.
     */
    public function store(InventoryTransferRequest $request)
    {
        $user = $request->user();

        $transfer = $this->transferService->transfer(
            $request->validated(),
            (int) $user->business_id,
            $user->id
        );

        return ApiResponse::success(
            $this->serialize($transfer),
            'Inventory transfer completed.',
            201
        );
    }

    /**
     * Convert a transfer model into API response data.
     */
    private function serialize(InventoryTransfer $transfer): array
    {
        $totalQuantity = '0.000';

        $items = $transfer->items->map(
            function ($item) use (&$totalQuantity) {
                $quantity = (string) $item->quantity;

                $totalQuantity = bcadd(
                    $totalQuantity,
                    $quantity,
                    3
                );

                return [
                    'id' => $item->id,
                    'product_id' => $item->product_id,
                    'product_name' => $item->product?->name,
                    'sku' => $item->product?->sku,
                    'quantity' => $quantity,
                ];
            }
        )->values();

        return [
            'id' => $transfer->id,
            'reference' => $transfer->reference,

            'from_branch_id' => $transfer->from_branch_id,
            'from_branch_name' => $transfer->fromBranch?->name,

            'to_branch_id' => $transfer->to_branch_id,
            'to_branch_name' => $transfer->toBranch?->name,

            'status' => $transfer->status,
            'note' => $transfer->note,

            'created_by' => $transfer->created_by,
            'created_by_name' => $transfer->creator?->name,

            'items' => $items,
            'items_count' => $items->count(),
            'total_quantity' => $totalQuantity,

            'transferred_at' => $transfer->transferred_at,
            'created_at' => $transfer->created_at,
        ];
    }
}
