<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleItem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ReportService
{
    public function __construct(private PeriodService $period) {}

    public function overview(string $range, ?string $from, ?string $to): array
    {
        $cacheKey = "reports:overview:{$range}:{$from}:{$to}";

        return Cache::remember(
            $cacheKey,
            60,
            fn () => $this->compute($range, $from, $to)
        );
    }

    private function compute(string $range, ?string $from, ?string $to): array
    {
        $b = $this->period->bounds($range, $from, $to);

        // Sales within selected period
        $sales = Sale::where('sales.status', '!=', 'cancelled')
            ->whereBetween('sales.created_at', [$b['start'], $b['end']]);

        $revenue = (float) (clone $sales)->sum('total');

        // Sale items
        $items = SaleItem::whereIn(
            'sale_id',
            (clone $sales)->select('id')
        );

        // Cost of goods sold
        $cogs = (float) (clone $items)
            ->selectRaw('COALESCE(SUM(quantity * unit_cost), 0) AS v')
            ->value('v');

        // Expenses within selected period
        $expenses = Expense::where('status', '!=', 'rejected')
            ->whereBetween('date', [
                $b['start']->toDateString(),
                $b['end']->toDateString(),
            ]);

        $expTotal = (float) (clone $expenses)->sum('amount');

        // PostgreSQL date formatting
        $fmt = $b['mode'] === 'month'
            ? 'YYYY-MM'
            : (
                $b['mode'] === 'hour'
                    ? 'YYYY-MM-DD"T"HH24'
                    : 'YYYY-MM-DD'
            );

        // Sale IDs
        $saleIds = (clone $sales)->select('id')->pluck('id');

        // COGS grouped by date
        $cogsByDate = SaleItem::join(
            'sales',
            'sales.id',
            '=',
            'sale_items.sale_id'
        )
            ->where('sales.status', '!=', 'cancelled')
            ->whereIn('sale_items.sale_id', $saleIds)
            ->selectRaw("
                TO_CHAR(sales.created_at, '{$fmt}') AS d,
                COALESCE(
                    SUM(sale_items.quantity * sale_items.unit_cost),
                    0
                ) AS v
            ")
            ->groupBy('d')
            ->pluck('v', 'd')
            ->map(fn ($v) => (float) $v);

        // Sales series grouped by date
        $series = (clone $sales)
            ->selectRaw("
                TO_CHAR(sales.created_at, '{$fmt}') AS d,
                SUM(sales.total) AS revenue,
                COUNT(*) AS orders
            ")
            ->groupBy('d')
            ->orderBy('d')
            ->get()
            ->map(function ($r) use ($cogsByDate) {
                $cogsVal = $cogsByDate[$r->d] ?? 0;

                return [
                    'date' => $r->d,
                    'revenue' => round((float) $r->revenue, 2),
                    'orders' => (int) $r->orders,
                    'cogs' => round($cogsVal, 2),
                    'profit' => round(
                        (float) $r->revenue - $cogsVal,
                        2
                    ),
                ];
            });

        return [
            'sales' => [
                'revenue' => round($revenue, 2),

                'orders' => (clone $sales)->count(),

                'unitsSold' => (float) (clone $items)->sum('quantity'),

                'avgOrder' => round(
                    (float) ((clone $sales)->avg('total') ?: 0),
                    2
                ),

                'series' => $series,

                'topProducts' => (clone $items)
                    ->selectRaw("
                        product_id AS id,
                        MAX(name) AS name,
                        MAX(sku) AS sku,
                        SUM(quantity) AS qty,
                        SUM(line_total) AS revenue,
                        SUM(line_total - quantity * unit_cost) AS profit
                    ")
                    ->groupBy('product_id')
                    ->orderByDesc('revenue')
                    ->limit(10)
                    ->get(),

                'topCustomers' => (clone $sales)
                    ->whereNotNull('customer_id')
                    ->join(
                        'customers',
                        'customers.id',
                        '=',
                        'sales.customer_id'
                    )
                    ->selectRaw("
                        customers.id AS id,
                        customers.name AS name,
                        COUNT(*) AS orders,
                        SUM(sales.total) AS revenue
                    ")
                    ->groupBy('customers.id', 'customers.name')
                    ->orderByDesc('revenue')
                    ->limit(5)
                    ->get(),
            ],

            'profit' => [
                'revenue' => round($revenue, 2),
                'cogs' => round($cogs, 2),
                'grossProfit' => round($revenue - $cogs, 2),
                'expenses' => round($expTotal, 2),
                'netProfit' => round($revenue - $cogs - $expTotal, 2),

                'margin' => $revenue
                    ? round(($revenue - $cogs) / $revenue * 100, 2)
                    : 0,

                'series' => $series,
            ],

            'inventory' => [
                'stockValue' => round(
                    (float) Inventory::join(
                        'products',
                        'products.id',
                        '=',
                        'inventory.product_id'
                    )
                        ->selectRaw(
                            'COALESCE(SUM(inventory.quantity * products.cost_price), 0) AS v'
                        )
                        ->value('v'),
                    2
                ),

                'retailValue' => round(
                    (float) Inventory::join(
                        'products',
                        'products.id',
                        '=',
                        'inventory.product_id'
                    )
                        ->selectRaw(
                            'COALESCE(SUM(inventory.quantity * products.selling_price), 0) AS v'
                        )
                        ->value('v'),
                    2
                ),

                'totalUnits' => (float) Inventory::sum('quantity'),

                'byCategory' => Inventory::join(
                    'products',
                    'products.id',
                    '=',
                    'inventory.product_id'
                )
                    ->leftJoin(
                        'categories',
                        'categories.id',
                        '=',
                        'products.category_id'
                    )
                    ->selectRaw("
                        COALESCE(categories.name, 'Other') AS name,
                        SUM(inventory.quantity * products.cost_price) AS value,
                        SUM(inventory.quantity) AS units
                    ")
                    ->groupByRaw("COALESCE(categories.name, 'Other')")
                    ->orderByDesc('value')
                    ->get(),

                'lowStock' => Product::where('products.status', 'active')
                    ->leftJoinSub(
                        'SELECT product_id, COALESCE(SUM(quantity), 0) AS stock
                         FROM inventory
                         GROUP BY product_id',
                        'inv',
                        'inv.product_id',
                        '=',
                        'products.id'
                    )
                    ->whereRaw(
                        'COALESCE(inv.stock, 0) > 0
                         AND COALESCE(inv.stock, 0) <= products.reorder_level'
                    )
                    ->count(),

                'outOfStock' => Product::where('products.status', 'active')
                    ->leftJoinSub(
                        'SELECT product_id, COALESCE(SUM(quantity), 0) AS stock
                         FROM inventory
                         GROUP BY product_id',
                        'inv2',
                        'inv2.product_id',
                        '=',
                        'products.id'
                    )
                    ->whereRaw('COALESCE(inv2.stock, 0) <= 0')
                    ->count(),
            ],

            'expenses' => [
                'total' => round($expTotal, 2),

                'count' => (clone $expenses)->count(),

                'byCategory' => (clone $expenses)
                    ->selectRaw('category AS name, SUM(amount) AS value')
                    ->groupBy('category')
                    ->orderByDesc('value')
                    ->get(),

                'list' => (clone $expenses)
                    ->with('user:id,name')
                    ->latest('date')
                    ->limit(10)
                    ->get(),
            ],

            'purchases' => [
                'total' => round(
                    (float) Purchase::where('status', '!=', 'cancelled')
                        ->whereBetween('created_at', [$b['start'], $b['end']])
                        ->sum('total'),
                    2
                ),

                'count' => Purchase::whereBetween(
                    'created_at',
                    [$b['start'], $b['end']]
                )->count(),
            ],

            'payments' => DB::table('payments')
                ->whereIn(
                    'payable_id',
                    (clone $sales)->select('id')
                )
                ->where('payable_type', Sale::class)
                ->selectRaw("
                    method,
                    SUM(amount) AS amount,
                    COUNT(*) AS count
                ")
                ->groupBy('method')
                ->get(),
        ];
    }
}
