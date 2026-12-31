<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ResourceRequest;
use App\Http\Resources\ApiResource;
use App\Models\{
    Branch,
    Brand,
    Category,
    Customer,
    Expense,
    Inventory,
    InventoryMovement,
    Product,
    Role,
    Supplier,
    User
};
use App\Services\InventoryService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Config-driven CRUD for simple resources:
 * list, show, store, update, destroy, bulk-delete.
 *
 * Tenant isolation comes from the BelongsToBusiness global scope;
 * permissions come from route middleware.
 */
class ResourceController extends Controller
{
    private const CONFIG = [
        'products' => [
            'model' => Product::class,
            'search' => ['name', 'sku', 'barcode'],
            'filters' => ['category_id', 'brand_id', 'supplier_id', 'status'],
            'with' => ['category:id,name', 'brand:id,name', 'supplier:id,name'],
            'sort' => ['name', 'sku', 'selling_price', 'created_at', 'status'],
        ],
        'categories' => [
            'model' => Category::class,
            'search' => ['name', 'description'],
            'filters' => ['status'],
            'withCount' => ['products'],
            'sort' => ['name', 'created_at', 'status', 'products_count'],
            'defaultSort' => ['name', 'asc'],
        ],
        'brands' => [
            'model' => Brand::class,
            'search' => ['name', 'website'],
            'filters' => ['status'],
            'withCount' => ['products'],
            'sort' => ['name', 'created_at', 'status'],
            'defaultSort' => ['name', 'asc'],
        ],
        'suppliers' => [
            'model' => Supplier::class,
            'search' => ['name', 'contact_name', 'email', 'phone'],
            'filters' => ['status'],
            'withCount' => ['products'],
            'sort' => ['name', 'created_at', 'status'],
            'defaultSort' => ['name', 'asc'],
        ],
        'customers' => [
            'model' => Customer::class,
            'search' => ['name', 'email', 'phone'],
            'filters' => ['status', 'type'],
            'sort' => [
                'name',
                'type',
                'created_at',
                'status',
                'orders_count',
                'total_spent',
                'last_order_at',
            ],
        ],
        'branches' => [
            'model' => Branch::class,
            'search' => ['name', 'code', 'address', 'manager'],
            'filters' => ['status'],
            'withCount' => ['users'],
            'sort' => ['name', 'created_at', 'status'],
            'defaultSort' => ['name', 'asc'],
        ],
        'expenses' => [
            'model' => Expense::class,
            'search' => ['reference', 'category', 'note'],
            'filters' => ['status', 'category', 'branch_id'],
            'with' => ['user:id,name'],
            'sort' => ['date', 'amount', 'category', 'status', 'created_at'],
            'dateField' => 'date',
        ],
        'users' => [
            'model' => User::class,
            'search' => ['name', 'email'],
            'filters' => ['status', 'role_id', 'branch_id'],
            'with' => ['role:id,name,slug', 'branch:id,name'],
            'sort' => [
                'name',
                'email',
                'created_at',
                'status',
                'last_active_at',
            ],
        ],
        'roles' => [
            'model' => Role::class,
            'search' => ['name', 'description'],
            'with' => ['permissions:id,name'],
            'withCount' => ['users'],
            'sort' => ['id', 'name'],
            'defaultSort' => ['id', 'asc'],
        ],
    ];

    public function __construct(
        private InventoryService $inventory
    ) {}

    /**
     * Get resource configuration.
     */
    private function cfg(string $resource): array
    {
        abort_unless(
            isset(self::CONFIG[$resource]),
            404,
            'Resource not found.'
        );

        return self::CONFIG[$resource];
    }

    /**
     * Resolve the active branch for the authenticated user.
     *
     * An assigned branch must belong to the user's business
     * and must be active.
     */
    private function resolveStockBranch(Request $request): Branch
    {
        $user = $request->user();

        if ($user->branch_id) {
            $branch = Branch::where(
                'business_id',
                $user->business_id
            )
                ->where('status', 'active')
                ->find($user->branch_id);

            if (!$branch) {
                throw ValidationException::withMessages([
                    'branch_id' => [
                        'Your assigned branch is unavailable or inactive.',
                    ],
                ]);
            }

            return $branch;
        }

        $branch = Branch::where(
            'business_id',
            $user->business_id
        )
            ->where('status', 'active')
            ->first();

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
     * Set the target stock for one branch.
     *
     * Lock order:
     * 1. Branch
     * 2. Inventory
     *
     * Keep this order consistent with InventoryService::move().
     */
    private function setProductBranchStock(
        Product $product,
        int $branchId,
        string $targetStock,
        int $userId
    ): void {
        // Lock and validate the branch first.
        $branch = Branch::query()
            ->whereKey($branchId)
            ->where('business_id', $product->business_id)
            ->lockForUpdate()
            ->first();

        if (!$branch) {
            throw ValidationException::withMessages([
                'branch_id' => [
                    'The selected branch does not belong to this business.',
                ],
            ]);
        }

        // Lock inventory after acquiring the branch lock.
        $inventory = Inventory::query()
            ->where('business_id', $product->business_id)
            ->where('product_id', $product->id)
            ->where('branch_id', $branch->id)
            ->lockForUpdate()
            ->first();

        $currentStock = (string) (
            $inventory?->quantity ?? '0.000'
        );

        $delta = bcsub(
            $targetStock,
            $currentStock,
            3
        );

        if (bccomp($delta, '0', 3) === 0) {
            return;
        }

        $this->inventory->move(
            $product,
            $branch->id,
            $delta,
            'adjustment',
            'Stock update',
            null,
            $userId
        );
    }

    /**
     * Build resource query.
     */
    private function query(string $resource, Request $request)
    {
        $cfg = $this->cfg($resource);

        $q = $cfg['model']::query();

        if ($resource === 'users') {
            $q->where(
                'business_id',
                $request->user()->business_id
            );
        }

        if ($resource === 'roles') {
            $q->where(function ($w) use ($request) {
                $w->whereNull('business_id')
                    ->orWhere(
                        'business_id',
                        $request->user()->business_id
                    );
            });
        }

        if ($resource === 'products') {
            $sub = '
                SELECT product_id,
                       COALESCE(SUM(quantity), 0) AS stock
                FROM inventory
                GROUP BY product_id
            ';

            $q->select('products.*')
                ->leftJoinSub(
                    $sub,
                    'inv',
                    'inv.product_id',
                    '=',
                    'products.id'
                )
                ->addSelect('inv.stock')
                ->leftJoin(
                    'categories',
                    'categories.id',
                    '=',
                    'products.category_id'
                )
                ->addSelect('categories.name as category_name')
                ->leftJoin(
                    'brands',
                    'brands.id',
                    '=',
                    'products.brand_id'
                )
                ->addSelect('brands.name as brand_name')
                ->leftJoin(
                    'suppliers',
                    'suppliers.id',
                    '=',
                    'products.supplier_id'
                )
                ->addSelect('suppliers.name as supplier_name');
        }

        if ($resource === 'customers') {
            $sub = "
                SELECT customer_id,
                       COUNT(*) AS orders_count,
                       COALESCE(SUM(total), 0) AS total_spent,
                       MAX(created_at) AS last_order_at
                FROM sales
                WHERE status != 'cancelled'
                  AND customer_id IS NOT NULL
                GROUP BY customer_id
            ";

            $q->select('customers.*')
                ->leftJoinSub(
                    $sub,
                    'agg',
                    'agg.customer_id',
                    '=',
                    'customers.id'
                )
                ->addSelect(DB::raw(
                    'COALESCE(agg.orders_count,0) as orders_count,
                     COALESCE(agg.total_spent,0) as total_spent,
                     agg.last_order_at'
                ));
        }

        if ($resource === 'categories') {
            $q->withCount(['products']);
        }

        if ($resource === 'brands') {
            $q->withCount(['products']);
        }

        if ($resource === 'suppliers') {
            $q->withCount(['products']);
        }

        if ($resource === 'expenses') {
            $q->with(['user' => function ($relation) use ($request) {
                $relation->where('users.business_id', $request->user()->business_id)
                    ->select('users.id', 'users.name');
            }]);
        }

        if ($resource === 'users') {
            $q->with('role:id,name,slug', 'branch:id,name');
        }

        if ($resource === 'roles') {
            $q->with('permissions:id,name');
        }

        if ($resource === 'branches') {
            $q->withCount(['users']);
        }

        return $q;
    }

    /**
     * List resources.
     */
    public function index(Request $request, string $resource)
    {
        $cfg = $this->cfg($resource);

        $q = $this->query($resource, $request);

        if ($search = trim((string) $request->query('search'))) {
            $searchColumns = $cfg['search'];

            if ($resource === 'products') {
                $searchColumns = [
                    'products.name',
                    'products.sku',
                    'products.barcode',
                ];
            }

            $q->where(function ($w) use (
                $searchColumns,
                $search
            ) {
                foreach ($searchColumns as $col) {
                    $w->orWhere(
                        $col,
                        'like',
                        "%{$search}%"
                    );
                }
            });
        }

        $table = $cfg['model']::query()
            ->getModel()
            ->getTable();

        foreach ($cfg['filters'] ?? [] as $f) {
            $v = $request->query($f);

            if ($v !== null && $v !== '' && $v !== 'all') {
                $q->where("$table.$f", $v);
            }
        }

        if (
            $resource === 'products'
            && ($ss = $request->query('stock_status'))
        ) {
            $reorder = DB::getTablePrefix()
                . 'products.reorder_level';

            if ($ss === 'out_of_stock') {
                $q->whereRaw('COALESCE(inv.stock, 0) <= 0');
            } elseif ($ss === 'low_stock') {
                $q->whereRaw('COALESCE(inv.stock, 0) > 0')
                    ->whereRaw(
                        'COALESCE(inv.stock, 0) <= ' . $reorder
                    );
            } else {
                $q->whereRaw(
                    'COALESCE(inv.stock, 0) > ' . $reorder
                );
            }
        }

        $dateField = $cfg['dateField'] ?? 'created_at';

        if ($from = $request->query('from')) {
            $q->whereDate($dateField, '>=', $from);
        }

        if ($to = $request->query('to')) {
            $q->whereDate($dateField, '<=', $to);
        }

        [$sortBy, $sortDir] = [
            $request->query('sort_by'),
            strtolower(
                $request->query('sort_dir', 'asc')
            ) === 'desc' ? 'desc' : 'asc',
        ];

        if ($sortBy && in_array($sortBy, $cfg['sort'], true)) {
            $q->orderBy("$table.$sortBy", $sortDir);
        } else {
            [$dcol, $ddir] = $cfg['defaultSort']
                ?? ['created_at', 'desc'];

            $q->orderBy($dcol, $ddir);
        }

        $perPage = min(
            500,
            max(1, (int) $request->query('per_page', 10))
        );

        return ApiResponse::paginated(
            ApiResource::collection(
                $q->paginate($perPage)
            )
        );
    }

    /**
     * Show one resource.
     */
    public function show(
        Request $request,
        int $id,
        string $resource
    ) {
        return ApiResponse::success(
            new ApiResource(
                $this->query($resource, $request)->findOrFail($id)
            )
        );
    }

    /**
     * Create a resource.
     */
    public function store(
        ResourceRequest $request,
        string $resource
    ) {
        $cfg = $this->cfg($resource);

        $data = $request->validated();

        // Prevent unauthorized super-admin role creation.
        if (
            $resource === 'roles'
            && isset($data['name'])
            && Str::slug($data['name'], '_') === 'super_admin'
            && $request->user()->role?->slug !== 'super_admin'
        ) {
            return ApiResponse::error(
                'You cannot create a super-admin role.',
                403
            );
        }

        // Prevent business admins from assigning privileged roles (I-1 defense-in-depth).
        if (
            $resource === 'users'
            && isset($data['role_id'])
            && !in_array('*', $request->user()->permissionNames(), true)
        ) {
            $targetRole = Role::withoutGlobalScopes()
                ->whereKey($data['role_id'])
                ->where('business_id', $request->user()->business_id)
                ->first();

            if ($targetRole) {
                $normalizedSlug = str_replace('-', '_', strtolower(trim((string) $targetRole->slug)));
                if (in_array($normalizedSlug, ['super_admin', 'admin'], true)) {
                    return ApiResponse::error(
                        'This role cannot be assigned by business administrators.',
                        422
                    );
                }
            }
        }

        $model = DB::transaction(function () use (
            $cfg,
            $resource,
            $data,
            $request
        ) {
            $permissionIds = $data['permission_ids'] ?? null;

            unset($data['permission_ids']);

            $stock = $data['stock'] ?? null;

            unset($data['stock']);

            if ($resource === 'roles') {
                $data += [
                    'business_id' => $request->user()->business_id,
                    'slug' => Str::slug($data['name'], '_'),
                ];
            }

            if ($resource === 'users') {
                $data['business_id'] =
                    $request->user()->business_id;
            }

            if ($resource === 'expenses') {
                $data += [
                    'reference' => 'EXP-' . str_pad(
                        (string) ((Expense::max('id') ?? 0) + 3001),
                        5,
                        '0',
                        STR_PAD_LEFT
                    ),
                    'user_id' => $request->user()->id,
                    'currency' => $request->user()->business->currency,
                    'exchange_rate' =>
                        $request->user()->business->exchange_rate,
                ];
            }

            $model = $cfg['model']::create($data);

            if (
                $resource === 'roles'
                && $permissionIds !== null
            ) {
                $model->permissions()->sync($permissionIds);
            }

            // Record initial stock in the user's active branch.
            if (
                $resource === 'products'
                && $stock !== null
                && (float) $stock > 0
            ) {
                $branch = $this->resolveStockBranch($request);

                $this->inventory->move(
                    $model,
                    $branch->id,
                    number_format((float) $stock, 3, '.', ''),
                    'in',
                    'Opening stock',
                    null,
                    $request->user()->id
                );
            }

            return $model;
        });

        $q = $this->query($resource, $request);

        return ApiResponse::success(
            new ApiResource(
                $q->findOrFail($model->id)
            ),
            'Created',
            201
        );
    }

    /**
     * Update a resource.
     */
    public function update(
        ResourceRequest $request,
        int $id,
        string $resource
    ) {
        $model = $this->query(
            $resource,
            $request
        )->findOrFail($id);

        // Protect the Super Admin role.
        if (
            $resource === 'roles'
            && $model->slug === 'super_admin'
            && $request->user()->role?->slug !== 'super_admin'
        ) {
            return ApiResponse::error(
                'You cannot edit the Super Admin role.',
                403
            );
        }

        $data = $request->validated();

        // Prevent business admins from assigning privileged roles (I-1 defense-in-depth).
        if (
            $resource === 'users'
            && isset($data['role_id'])
            && !in_array('*', $request->user()->permissionNames(), true)
        ) {
            $targetRole = Role::withoutGlobalScopes()
                ->whereKey($data['role_id'])
                ->where('business_id', $request->user()->business_id)
                ->first();

            if ($targetRole) {
                $normalizedSlug = str_replace('-', '_', strtolower(trim((string) $targetRole->slug)));
                if (in_array($normalizedSlug, ['super_admin', 'admin'], true)) {
                    return ApiResponse::error(
                        'This role cannot be assigned by business administrators.',
                        422
                    );
                }
            }
        }

        // Preserve the existing password if no new password is supplied.
        if (
            $resource === 'users'
            && empty($data['password'])
        ) {
            unset($data['password']);
        }

        // System role names cannot be changed by ordinary users.
        if (
            $resource === 'roles'
            && $model->is_system
            && isset($data['name'])
        ) {
            unset($data['name']);
        }

        $permissionIds = $data['permission_ids'] ?? null;

        unset($data['permission_ids']);

        $stock = $data['stock'] ?? null;

        unset($data['stock']);

        DB::transaction(function () use (
            $model,
            $resource,
            $data,
            $permissionIds,
            $stock,
            $request
        ) {
            $model->update($data);

            if (
                $resource === 'roles'
                && $permissionIds !== null
            ) {
                $model->permissions()->sync($permissionIds);
            }

            // Set stock to the requested target quantity
            // for the current user's branch.
            if (
                $resource === 'products'
                && $stock !== null
            ) {
                $branch = $this->resolveStockBranch($request);

                $this->setProductBranchStock(
                    $model,
                    $branch->id,
                    number_format((float) $stock, 3, '.', ''),
                    $request->user()->id
                );
            }
        });

        return ApiResponse::success(
            new ApiResource(
                $this->query(
                    $resource,
                    $request
                )->findOrFail($model->id)
            )
        );
    }

    /**
     * Delete one resource.
     */
    public function destroy(
        Request $request,
        int $id,
        string $resource
    ) {
        $model = $this->query($resource, $request)
            ->findOrFail($id);

        if (
            $resource === 'roles'
            && $model->is_system
        ) {
            return ApiResponse::error(
                'System roles cannot be deleted.',
                403
            );
        }

        if (
            $resource === 'users'
            && $model->id === $request->user()->id
        ) {
            return ApiResponse::error(
                'You cannot delete your own account.',
                403
            );
        }

        $model->delete();

        return ApiResponse::success(null, 'Deleted');
    }

    /**
     * Delete multiple resources.
     */
    public function bulkDestroy(
        Request $request,
        string $resource
    ) {
        $cfg = $this->cfg($resource);

        $ids = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ])['ids'];

        $table = $cfg['model']::query()
            ->getModel()
            ->getTable();

        $q = $this->query($resource, $request)
            ->whereIn("$table.id", $ids);

        if ($resource === 'roles') {
            $q->where('is_system', false);
        }

        if ($resource === 'users') {
            $q->where('id', '!=', $request->user()->id);
        }

        $count = $q->count();

        $q->delete();

        return ApiResponse::success(
            ['deleted' => $count],
            'Deleted'
        );
    }
}
