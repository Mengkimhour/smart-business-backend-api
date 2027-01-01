<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ResourceRequest;
use App\Http\Resources\ApiResource;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AccessControlService;
use App\Services\ActivityLogger;
use App\Services\CostService;
use App\Services\DeletionGuard;
use App\Services\ExpenseService;
use App\Services\FinancialService;
use App\Services\InventoryService;
use App\Services\StockService;
use App\Support\ApiResponse;
use App\Support\BusinessTime;
use App\Support\CostVisibility;
use App\Support\Limits;
use App\Support\Search;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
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
            'sort' => ['name', 'sku', 'barcode', 'cost_price', 'selling_price', 'wholesale_price', 'reorder_level', 'created_at', 'status'],
            'sortMap' => [
                'stock' => 'COALESCE(inv.stock, 0)',
                'category_name' => 'categories.name',
                'brand_name' => 'brands.name',
                'supplier_name' => 'suppliers.name',
            ],
        ],
        'categories' => [
            'model' => Category::class,
            'search' => ['name', 'description'],
            'filters' => ['status'],
            'withCount' => ['products'],
            'sort' => ['name', 'created_at', 'status'],
            'sortMap' => ['products_count' => 'products_count'],
            'defaultSort' => ['name', 'asc'],
        ],
        'brands' => [
            'model' => Brand::class,
            'search' => ['name', 'website'],
            'filters' => ['status'],
            'withCount' => ['products'],
            'sort' => ['name', 'created_at', 'status'],
            'sortMap' => ['products_count' => 'products_count'],
            'defaultSort' => ['name', 'asc'],
        ],
        'suppliers' => [
            'model' => Supplier::class,
            'search' => ['name', 'contact_name', 'email', 'phone'],
            'filters' => ['status'],
            'withCount' => ['products'],
            'sort' => ['name', 'created_at', 'status'],
            'sortMap' => ['products_count' => 'products_count'],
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
            ],
            'sortMap' => [
                'orders_count' => 'COALESCE(agg.orders_count, 0)',
                'total_spent' => 'COALESCE(agg.total_spent, 0)',
                'last_order_at' => 'agg.last_order_at',
            ],
        ],
        'branches' => [
            'model' => Branch::class,
            'search' => ['name', 'code', 'address', 'manager'],
            'filters' => ['status'],
            'withCount' => ['users'],
            'sort' => ['name', 'code', 'manager', 'created_at', 'status'],
            'sortMap' => ['users_count' => 'users_count'],
            'defaultSort' => ['name', 'asc'],
        ],
        'expenses' => [
            'model' => Expense::class,
            'search' => ['reference', 'category', 'note'],
            'filters' => ['status', 'category', 'branch_id'],
            'with' => ['user:id,name'],
            'sort' => ['date', 'reference', 'amount', 'category', 'payment_method', 'status', 'created_at'],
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
            'sortMap' => [
                'role_name' => '(SELECT roles.name FROM roles WHERE roles.id = users.role_id)',
                'branch_name' => '(SELECT branches.name FROM branches WHERE branches.id = users.branch_id)',
            ],
        ],
        'roles' => [
            'model' => Role::class,
            'search' => ['name', 'description'],
            'with' => ['permissions:id,name'],
            'withCount' => ['users'],
            'sort' => ['id', 'name'],
            'sortMap' => ['users_count' => 'users_count'],
            'defaultSort' => ['id', 'asc'],
        ],
    ];

    public function __construct(
        private InventoryService $inventory,
        private StockService $stock,
        private FinancialService $finance,
        private ExpenseService $expenses,
        private AccessControlService $access,
        private DeletionGuard $deletion,
        private CostService $costs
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

        // With one branch nobody has to be assigned to it. With more, staff need their own branch.
        if ($user->branch_id || $user->branchLimit() !== null) {
            $branch = Branch::where(
                'business_id',
                $user->business_id
            )
                ->where('status', 'active')
                ->find($user->branch_id ?? $user->branchLimit());

            if (! $branch) {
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
            // Total stock, or the stock of one branch. Staff of one branch only see the stock of that branch.
            $sub = $this->stock->perProduct($request->user()->business_id, $this->stockBranch($request));

            $q->select('products.*')
                ->leftJoinSub(
                    $sub,
                    'inv',
                    'inv.product_id',
                    '=',
                    'products.id'
                )
                ->selectRaw('COALESCE(inv.stock, 0) AS stock')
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
            // Same rules as the reports: paid orders, minus refunds.
            $sub = $this->finance->customerTotals($request->user()->business_id, $request->user()->branchLimit());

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
            }, 'branch:id,name']);
        }

        if ($resource === 'users') {
            $q->with('role:id,name,slug', 'branch:id,name');
        }

        if ($resource === 'roles') {
            $q->with('permissions:id,name')->withCount('users');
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
        $q = $this->filtered($resource, $request);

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
     * All rows that match the filters, for a CSV file.
     * The number of rows is limited, so one export cannot stop the server.
     */
    public function export(Request $request, string $resource)
    {
        return ApiResponse::success(ApiResource::collection(
            $this->filtered($resource, $request)->limit(20000)->get()
        ));
    }

    /** Query with search, filters, dates and sorting from the request. */
    private function filtered(string $resource, Request $request)
    {
        $cfg = $this->cfg($resource);
        $q = $this->query($resource, $request);
        $table = (new $cfg['model'])->getTable();

        if ($search = trim((string) $request->query('search'))) {
            Search::apply($q, array_map(fn ($column) => "$table.$column", $cfg['search']), $search);
        }

        $request->validate(array_fill_keys(
            array_filter($cfg['filters'] ?? [], fn ($f) => str_ends_with($f, '_id')), Limits::ID_FILTER
        ));

        foreach ($cfg['filters'] ?? [] as $f) {
            $v = $request->query($f);
            abort_if(is_array($v), 422, "The filter $f is not valid.");

            if ($v !== null && $v !== '' && $v !== 'all') {
                $q->where("$table.$f", $v);
            }
        }

        $stockStatus = $resource === 'products' ? $request->query('stock_status') : null;

        match ($stockStatus) {
            'out_of_stock' => $q->whereRaw('COALESCE(inv.stock, 0) <= 0'),
            'low_stock' => $q->whereRaw('COALESCE(inv.stock, 0) > 0 AND COALESCE(inv.stock, 0) <= products.reorder_level'),
            'in_stock' => $q->whereRaw('COALESCE(inv.stock, 0) > products.reorder_level'),
            default => null,
        };

        $dates = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        if (isset($cfg['dateField'])) {
            // A calendar date without a time.
            $q->when($dates['from'] ?? null, fn ($w, $day) => $w->where("$table.{$cfg['dateField']}", '>=', $day))
                ->when($dates['to'] ?? null, fn ($w, $day) => $w->where("$table.{$cfg['dateField']}", '<=', $day));
        } else {
            BusinessTime::whereDays($q, "$table.created_at", $dates['from'] ?? null, $dates['to'] ?? null);
        }

        $this->sort($q, $cfg, $table, $request);

        return $q;
    }

    private function stockBranch(Request $request): ?int
    {
        $requested = $request->isMethod('get')
            ? $request->validate(['branch_id' => Limits::ID_FILTER])['branch_id'] ?? null : null;
        $requested = $requested === null || $requested === 'all' ? null : (int) $requested;
        $user = $request->user();

        // Somebody without a branch may still look at the products, but sees no stock.
        return $requested === null ? $user->branchLimit() : $user->branchFilter($requested);
    }

    private function sort($q, array $cfg, string $table, Request $request): void
    {
        $sortBy = is_string($request->query('sort_by')) ? $request->query('sort_by') : '';

        // The order of the rows would show who is cheap and who is expensive.
        if ($sortBy === 'cost_price' && ! CostVisibility::allowed($request->user())) {
            $sortBy = '';
        }

        $direction = $request->query('sort_dir') === 'desc' ? 'desc' : 'asc';

        if (isset($cfg['sortMap'][$sortBy])) {
            // Only fixed SQL from the list above is used here, never text from the request.
            $q->orderByRaw("{$cfg['sortMap'][$sortBy]} {$direction} NULLS LAST");
        } elseif ($sortBy === 'id' || in_array($sortBy, $cfg['sort'], true)) {
            $q->orderBy("$table.$sortBy", $direction);
        } else {
            [$column, $direction] = $cfg['defaultSort'] ?? ['created_at', 'desc'];
            $q->orderBy("$table.$column", $direction);
        }

        // A second sort key keeps the pages stable when values are equal.
        $q->orderBy("$table.id", $direction);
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
            && ! in_array('*', $request->user()->permissionNames(), true)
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

        if ($resource === 'users' && isset($data['role_id'])) {
            $this->access->assertCanAssignRole($request->user(), (int) $data['role_id']);
        }

        if ($resource === 'users') {
            $data['branch_id'] = $this->access->branchFor($request->user(), (int) $data['role_id'], isset($data['branch_id']) ? (int) $data['branch_id'] : null);
        }

        if ($resource === 'roles') {
            $this->access->assertCanSetDiscount($request->user(), $data['max_discount_percent'] ?? null);
            $this->access->assertCanSetPermissions($request->user(), null, $data['permission_ids'] ?? []);
            $this->assertRoleNameIsFree($request->user()->business_id, $data['name']);
        }

        $model = $this->saveUnique(fn () => DB::transaction(function () use (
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
                $data = $this->expenses->forCreate($data, $request->user());
            }

            if ($resource === 'products') {
                // The "low stock" value in Settings is the default for new products.
                $data['reorder_level'] ??= $request->user()->business->low_stock_threshold ?? 0;
            }

            $model = $cfg['model']::create($data);

            if (
                $resource === 'roles'
                && $permissionIds !== null
            ) {
                $model->permissions()->sync($permissionIds);
                ActivityLogger::record('role.created', $model, ['permissions' => $permissionIds]);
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
        }));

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

        if ($resource === 'roles' && $model->business_id === null) {
            return ApiResponse::error('Shared roles cannot be changed.', 403);
        }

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
            && (int) $data['role_id'] !== (int) $model->role_id
            && ! in_array('*', $request->user()->permissionNames(), true)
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

        if ($resource === 'users' && isset($data['role_id']) && (int) $data['role_id'] !== (int) $model->role_id) {
            $this->access->assertCanAssignRole($request->user(), (int) $data['role_id']);
        }

        // Preserve the existing password if no new password is supplied.
        if (
            $resource === 'users'
            && empty($data['password'])
        ) {
            unset($data['password']);
        }

        if ($resource === 'users') {
            $this->assertUserChange($request->user(), $model, $data);

            $roleId = (int) ($data['role_id'] ?? $model->role_id);
            $branchId = array_key_exists('branch_id', $data) ? $data['branch_id'] : $model->branch_id;

            // Old accounts without a branch can still get a new name or phone number.
            if ($roleId !== (int) $model->role_id || (int) $branchId !== (int) $model->branch_id) {
                $data['branch_id'] = $this->access->branchFor($request->user(), $roleId, $branchId ? (int) $branchId : null);
            }
        }

        if ($resource === 'roles' && array_key_exists('max_discount_percent', $data)
            && (float) $data['max_discount_percent'] !== (float) $model->max_discount_percent) {
            $this->access->assertCanSetDiscount($request->user(), $data['max_discount_percent'], $model);
        }

        if ($resource === 'expenses') {
            $data = $this->expenses->forUpdate($data, $model, $request->user());
        }

        if ($resource === 'roles' && isset($data['permission_ids'])) {
            $this->access->assertCanSetPermissions($request->user(), $model, $data['permission_ids']);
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

        $this->saveUnique(fn () => DB::transaction(function () use (
            $model,
            $resource,
            $data,
            $permissionIds,
            $request
        ) {
            // "stock" and the joined names are not columns of the table.
            $model = $model->newQuery()->when($resource === 'products', fn ($q) => $q->lockForUpdate())->findOrFail($model->id);
            $before = $model->only(['status', 'role_id', 'email']);

            if ($model instanceof Product && isset($data['cost_price'])) {
                $this->costs->setManually($model, (string) $model->cost_price, number_format((float) $data['cost_price'], 4, '.', ''), $request->user()->id);
                unset($data['cost_price']);
            }

            $model->update($data);

            if ($resource === 'users') {
                $this->afterUserUpdate($request->user(), $model, $before, isset($data['password']));
            }

            if (
                $resource === 'roles'
                && $permissionIds !== null
            ) {
                $changes = $model->permissions()->sync($permissionIds);

                if ($changes['attached'] || $changes['detached']) {
                    ActivityLogger::record('role.permissions_changed', $model, [
                        'added' => array_values($changes['attached']), 'removed' => array_values($changes['detached']),
                    ]);
                }
            }
        }));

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

        $model = $model->newQuery()->findOrFail($id);

        if ($problem = $this->deletion->check($model, $request->user())) {
            return ApiResponse::error($problem[1], $problem[0]);
        }

        $this->remove($model);

        return ApiResponse::success(null, 'Deleted');
    }

    /**
     * Delete several records. Records that must stay are skipped, and the
     * answer tells the user which ones and why.
     */
    public function bulkDestroy(Request $request, string $resource)
    {
        $cfg = $this->cfg($resource);

        $ids = array_unique($request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
        ])['ids']);

        $table = (new $cfg['model'])->getTable();
        $allowed = $this->query($resource, $request)->whereIn("$table.id", $ids)->pluck("$table.id");

        $deleted = 0;
        $skipped = [];

        foreach ($cfg['model']::query()->whereIn('id', $allowed)->orderBy('id')->get() as $model) {
            if ($problem = $this->deletion->check($model, $request->user())) {
                $skipped[] = ['id' => $model->id, 'name' => $model->name ?? $model->reference, 'reason' => $problem[1]];

                continue;
            }

            $this->remove($model);
            $deleted++;
        }

        // Nothing was deleted only because of missing rights: this is an error, not a success.
        if ($deleted === 0 && $resource === 'users' && $skipped !== []) {
            return ApiResponse::error($skipped[0]['reason'], 403);
        }

        return ApiResponse::success(
            ['deleted' => $deleted, 'skipped' => $skipped, 'not_found' => count($ids) - $deleted - count($skipped)],
            $skipped === [] ? "$deleted deleted" : "$deleted deleted, ".count($skipped).' not deleted'
        );
    }

    private function remove(Model $model): void
    {
        DB::transaction(function () use ($model) {
            if ($model instanceof User) {
                $model->tokens()->delete();
            }

            if ($model instanceof Product) {
                // The delete check allows only products that never had stock. Their empty stock rows go too.
                Inventory::withoutGlobalScopes()->where('product_id', $model->id)->delete();
            }

            ActivityLogger::record(Str::snake(class_basename($model)).'.deleted', $model, [
                'name' => $model->name ?? $model->reference,
            ]);
            $model->delete();
        });
    }

    /** Two people can save the same code at the same moment. The database accepts only the first one. */
    private function saveUnique(\Closure $save): mixed
    {
        try {
            return $save();
        } catch (UniqueConstraintViolationException $e) {
            foreach (['barcode_key' => 'barcode', 'sku' => 'sku', 'code' => 'code', 'email' => 'email'] as $column => $field) {
                if (str_contains($e->getMessage(), "_{$column}_unique")) {
                    throw ValidationException::withMessages([$field => ["This {$field} is already used."]]);
                }
            }

            throw $e;
        }
    }

    private function assertRoleNameIsFree(int $businessId, string $name): void
    {
        if (Role::query()->where('business_id', $businessId)->where('slug', Str::slug($name, '_'))->exists()) {
            throw ValidationException::withMessages(['name' => ['A role with this name already exists.']]);
        }
    }

    /** Rules for changing a user account. */
    private function assertUserChange(User $actor, User $target, array $data): void
    {
        if ($reason = $this->access->whyNotManage($actor, $target)) {
            abort(403, $reason);
        }

        $newRole = (int) ($data['role_id'] ?? $target->role_id) !== (int) $target->role_id;
        $deactivated = ($data['status'] ?? $target->status) !== 'active' && $target->isActive();

        if ($actor->id === $target->id && ($newRole || $deactivated)) {
            abort(403, 'You cannot change your own role or deactivate your own account.');
        }

        if (($newRole || $deactivated) && $this->access->isLastSuperAdmin($target)) {
            abort(403, 'The last active super admin cannot be deactivated or get another role.');
        }
    }

    private function afterUserUpdate(User $actor, User $user, array $before, bool $newPassword): void
    {
        // A new password or a deactivated account ends all open sessions of that user.
        if ($newPassword || ! $user->isActive()) {
            $user->tokens()
                ->when($actor->id === $user->id, fn ($q) => $q->whereKeyNot($actor->currentAccessToken()?->id))
                ->delete();
        }

        $changes = array_diff_assoc($user->only(array_keys($before)), $before);

        if ($changes || $newPassword) {
            ActivityLogger::record('user.updated', $user, $changes + ($newPassword ? ['password' => 'changed'] : []));
        }
    }
}
