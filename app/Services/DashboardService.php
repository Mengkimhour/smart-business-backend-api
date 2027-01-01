<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Sale;
use App\Support\Numbers;
use Illuminate\Support\Facades\DB;

/**
 * Dashboard numbers. Money rules come from FinancialService, so the dashboard
 * and the reports always show the same values. Amounts are in USD. When a
 * branch is given, every value is for that branch only.
 */
class DashboardService
{
    public function __construct(
        private PeriodService $period,
        private FinancialService $finance,
        private StockService $stock
    ) {}

    public function summary(
        int $businessId,
        string $range,
        ?string $from,
        ?string $to,
        ?int $branchId = null
    ): array {
        $cacheKey = "dashboard:{$businessId}:{$range}:{$from}:{$to}:{$branchId}";

        return ReportCache::remember(
            $businessId,
            $cacheKey,
            fn () => $this->compute($businessId, $range, $from, $to, $branchId)
        );
    }

    private function compute(int $businessId, string $range, ?string $from, ?string $to, ?int $branchId): array
    {
        $period = $this->period->bounds($range, $from, $to);
        $previousPeriod = ['start' => $period['prev_start'], 'end' => $period['prev_end']] + $period;

        $current = $this->finance->totals($businessId, $period, $branchId);
        $previous = $this->finance->totals($businessId, $previousPeriod, $branchId);

        $change = fn ($now, $before) => $before
            ? round(($now - $before) / abs($before) * 100, 1)
            : ($now ? 100 : 0);
        $kpi = fn (string $key) => [
            'value' => $current[$key],
            'change' => $change($current[$key], $previous[$key]),
        ];

        // All orders of the period, also pending and cancelled ones.
        $orders = Sale::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId));

        $statuses = (clone $orders)
            ->whereBetween('created_at', [$period['start'], $period['end']])
            ->selectRaw("
                COUNT(*) FILTER (WHERE status = 'completed') AS completed,
                COUNT(*) FILTER (WHERE status = 'pending') AS pending,
                COUNT(*) FILTER (WHERE status = 'cancelled') AS cancelled
            ")
            ->toBase()->first();

        $customers = $this->newCustomers($businessId, $period, $branchId);
        $previousCustomers = $this->newCustomers($businessId, $previousPeriod, $branchId);

        $lines = fn () => DB::query()->fromSub($this->finance->lines($businessId, $period, $branchId), 'l');

        $byCategory = Numbers::cast($lines()
            ->leftJoin('products', 'products.id', '=', 'l.product_id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->selectRaw("COALESCE(categories.name, 'Other') AS name, ROUND(SUM(l.net), 2) AS value")
            ->groupByRaw("COALESCE(categories.name, 'Other')")
            ->orderByDesc('value')
            ->get(), 'value');

        $topProducts = $this->finance->topProducts($businessId, $period, $branchId, 5);

        $recentOrders = (clone $orders)
            ->with('customer:id,name', 'user:id,name')
            ->withCount('items')
            ->latest()
            ->latest('id')
            ->limit(6)
            ->get()
            ->map(fn ($o) => [
                'id' => $o->id,
                'number' => $o->number,
                'total' => (float) $o->total,
                'status' => $o->status,
                'payment_status' => $o->payment_status,
                'customer_name' => $o->customer_name ?? $o->customer?->name,
                'user_name' => $o->user?->name,
                'items_count' => (int) $o->items_count,
                'created_at' => $o->created_at,
            ]);

        $lowStock = $this->stock->low($businessId, $branchId);

        return [
            'kpis' => [
                'revenue' => $kpi('revenue'),
                'orders' => $kpi('orders'),
                'avgOrder' => $kpi('avgOrder'),
                'itemsSold' => $kpi('units'),
                'customers' => [
                    'value' => $customers,
                    'change' => $change($customers, $previousCustomers),
                ],
                'grossProfit' => $kpi('grossProfit'),
                'tax' => $kpi('tax'),
                'refunds' => $kpi('refunds'),
                'inventoryValue' => [
                    'value' => $this->stock->summary($businessId, $branchId)['stockValue'],
                    'change' => null,
                ],
                'lowStock' => [
                    'value' => (clone $lowStock)->count(),
                    'change' => null,
                ],
                'completedOrders' => ['value' => (int) ($statuses->completed ?? 0)],
                'pendingOrders' => ['value' => (int) ($statuses->pending ?? 0)],
                'cancelledOrders' => ['value' => (int) ($statuses->cancelled ?? 0)],
            ],
            'series' => $this->finance->series($businessId, $period, $branchId)
                ->map(fn ($row) => ['date' => $row['date'], 'revenue' => $row['revenue'], 'orders' => $row['orders']]),
            'byCategory' => $byCategory,
            'byPayment' => $this->finance->payments($businessId, $period, $branchId)
                ->map(fn ($row) => ['name' => $row['method'], 'value' => $row['amount']]),
            'topProducts' => $topProducts,
            'recentOrders' => $recentOrders,
            // Only the 6 rows and the columns that the page shows.
            'lowStockProducts' => $lowStock
                ->select('products.id', 'products.name', 'products.sku', 'products.unit', 'products.image', 'products.reorder_level')
                ->selectRaw('COALESCE(inv.stock, 0) AS stock')
                ->orderBy('stock')
                ->orderBy('products.id')
                ->limit(6)
                ->get(),
        ];
    }

    /** With a branch: new customers who have an order in that branch. */
    private function newCustomers(int $businessId, array $period, ?int $branchId): int
    {
        return Customer::withoutGlobalScopes()
            ->where('customers.business_id', $businessId)
            ->whereBetween('customers.created_at', [$period['start'], $period['end']])
            ->when($branchId !== null, fn ($q) => $q->whereExists(fn ($e) => $e->selectRaw('1')->from('sales')
                ->whereColumn('sales.customer_id', 'customers.id')
                ->where('sales.branch_id', $branchId)))
            ->count();
    }
}
