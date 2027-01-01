<?php

namespace App\Services;

use App\Models\Purchase;
use App\Support\Numbers;
use Illuminate\Support\Facades\DB;

/** Report page data. Money rules come from FinancialService. Amounts are in USD. */
class ReportService
{
    public function __construct(
        private PeriodService $period,
        private FinancialService $finance,
        private StockService $stock
    ) {}

    public function overview(int $businessId, string $range, ?string $from, ?string $to, ?int $branchId = null, bool $allExpenses = false): array
    {
        $cacheKey = "reports:overview:{$businessId}:{$range}:{$from}:{$to}".($branchId !== null ? ":{$branchId}" : '').($allExpenses ? ':all' : '');

        return ReportCache::remember(
            $businessId,
            $cacheKey,
            fn () => $this->compute($businessId, $range, $from, $to, $branchId, $allExpenses)
        );
    }

    private function compute(int $businessId, string $range, ?string $from, ?string $to, ?int $branchId, bool $allExpenses): array
    {
        $period = $this->period->bounds($range, $from, $to);
        $totals = $this->finance->totals($businessId, $period, $branchId);
        $series = $this->finance->series($businessId, $period, $branchId);
        $expenses = $this->finance->expenses($businessId, $period, $branchId);
        $expenseSummary = $this->finance->expenseSummary($businessId, $period, $branchId);
        $expenseTotal = $expenseSummary['total'];
        $rounding = $this->finance->cashRounding($businessId, $period, $branchId);

        return [
            'period' => ['from' => $period['from'], 'to' => $period['to']],

            'sales' => [
                'revenue' => $totals['revenue'],
                'grossSales' => $totals['grossSales'],
                'refunds' => $totals['refunds'],
                'refundCount' => $totals['refundCount'],
                'tax' => $totals['tax'],
                'collected' => $totals['collected'],
                'cashRounding' => $rounding['usd'],
                'cashRoundingRiel' => $rounding['riel'],
                'orders' => $totals['orders'],
                'unitsSold' => $totals['units'],
                'avgOrder' => $totals['avgOrder'],
                'series' => $series,
                'topProducts' => $this->finance->topProducts($businessId, $period, $branchId, 10),
                'topCustomers' => $this->topCustomers($businessId, $period, $branchId),
            ],

            'profit' => [
                'revenue' => $totals['revenue'],
                'cogs' => $totals['cogs'],
                'grossProfit' => $totals['grossProfit'],
                'expenses' => $expenseTotal,
                'netProfit' => round($totals['grossProfit'] - $expenseTotal, 2),
                'tax' => $totals['tax'],
                'margin' => $totals['revenue'] > 0
                    ? round($totals['grossProfit'] / $totals['revenue'] * 100, 2)
                    : 0,
                'series' => $series,
            ],

            'inventory' => $this->stock->summary($businessId, $branchId),

            'expenses' => [
                ...$expenseSummary,
                'list' => (clone $expenses)
                    ->with(['user' => fn ($user) => $user
                        ->where('users.business_id', $businessId)
                        ->select('users.id', 'users.name')])
                    ->latest('date')
                    ->latest('id')
                    // The page shows the last 10. An export needs every row, so the rows match the total.
                    ->when(! $allExpenses, fn ($q) => $q->limit(10))
                    ->get(),
            ],

            'purchases' => $this->purchases($businessId, $period, $branchId),

            'payments' => $this->finance->payments($businessId, $period, $branchId),
        ];
    }

    /** Refunds are subtracted, so the totals match the revenue number. */
    private function topCustomers(int $businessId, array $period, ?int $branchId)
    {
        $sales = $this->finance->sales($businessId, $period, $branchId)
            ->whereNotNull('sales.customer_id')
            ->selectRaw('sales.customer_id, 1 AS orders, sales.subtotal - sales.discount AS net')->toBase();

        $refunds = $this->finance->refunds($businessId, $period, $branchId)
            ->join('sales', 'sales.id', '=', 'refunds.sale_id')
            ->whereNotNull('sales.customer_id')
            ->selectRaw('sales.customer_id, 0 AS orders, -refunds.net AS net')->toBase();

        return Numbers::cast(DB::query()->fromSub($sales->unionAll($refunds), 'c')
            ->join('customers', 'customers.id', '=', 'c.customer_id')
            ->where('customers.business_id', $businessId)
            ->selectRaw('customers.id AS id, customers.name AS name, SUM(c.orders) AS orders, SUM(c.net) AS revenue')
            ->groupBy('customers.id', 'customers.name')
            ->orderByDesc('revenue')
            ->limit(5)
            ->get(), 'orders', 'revenue');
    }

    private function purchases(int $businessId, array $period, ?int $branchId): array
    {
        $purchases = Purchase::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('status', '!=', 'cancelled')
            ->whereBetween('created_at', [$period['start'], $period['end']])
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId));

        return [
            'total' => round((float) (clone $purchases)->sum('total'), 2),
            'count' => $purchases->count(),
        ];
    }
}
