<?php

namespace App\Services;

use App\Casts\StoredImage;
use App\Models\Expense;
use App\Models\Refund;
use App\Models\Sale;
use App\Support\BusinessTime;
use App\Support\Numbers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The only place that defines the money rules for the dashboard, reports and customer totals.
 *
 * - A sale counts on the day when it is paid (sales.recognized_at), not when it was saved.
 *   An order that is waiting, unpaid or paid only in part is not revenue yet.
 * - Revenue = subtotal - discount - refunds. Sales tax is not revenue.
 * - A refund, and the cancellation of a paid order, counts on the day it was made. The day of
 *   the sale never changes: 100 USD sold in January and cancelled in February is +100 in
 *   January and -100 in February.
 * - Cost = cost of the sold items - cost of returned items that went back to stock.
 * - Only approved expenses reduce the profit.
 * - All amounts are in USD.
 */
class FinancialService
{
    /** Paid sales of a period. */
    public function sales(int $businessId, array $period, ?int $branchId = null): Builder
    {
        return Sale::withoutGlobalScopes()->recognized()
            ->where('sales.business_id', $businessId)
            ->whereBetween('sales.recognized_at', [$period['start'], $period['end']])
            ->when($branchId !== null, fn ($q) => $q->where('sales.branch_id', $branchId));
    }

    /** Refunds made in a period. */
    public function refunds(int $businessId, array $period, ?int $branchId = null): Builder
    {
        return Refund::withoutGlobalScopes()
            ->where('refunds.business_id', $businessId)
            // Money that was never counted as revenue is not subtracted from it.
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('sales AS counted')
                ->whereColumn('counted.id', 'refunds.sale_id')->whereNotNull('counted.recognized_at'))
            ->whereBetween('refunds.created_at', [$period['start'], $period['end']])
            ->when($branchId !== null, fn ($q) => $q->where('refunds.branch_id', $branchId));
    }

    /** Approved expenses of a period. */
    public function expenses(int $businessId, array $period, ?int $branchId = null): Builder
    {
        return Expense::withoutGlobalScopes()
            ->where('expenses.business_id', $businessId)
            ->where('expenses.status', 'approved')
            ->whereBetween('expenses.date', [$period['from'], $period['to']])
            ->when($branchId !== null, fn ($q) => $q->where('expenses.branch_id', $branchId));
    }

    /** Expense totals: approved expenses, and pending ones only for information. */
    public function expenseSummary(int $businessId, array $period, ?int $branchId = null): array
    {
        $approved = $this->expenses($businessId, $period, $branchId);

        return [
            'total' => round((float) (clone $approved)->sum('amount'), 2),
            'count' => (clone $approved)->count(),
            'pending' => round((float) Expense::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->where('status', 'pending')
                ->whereBetween('date', [$period['from'], $period['to']])
                ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
                ->sum('amount'), 2),
            'byCategory' => Numbers::cast((clone $approved)
                ->selectRaw('category AS name, SUM(amount) AS value')
                ->groupBy('category')->orderByDesc('value')
                ->toBase()->get(), 'value'),
        ];
    }

    public function totals(int $businessId, array $period, ?int $branchId = null): array
    {
        $sales = $this->sales($businessId, $period, $branchId)
            ->selectRaw('COUNT(*) AS orders, COALESCE(SUM(subtotal - discount), 0) AS net, COALESCE(SUM(tax), 0) AS tax')
            ->toBase()->first();

        $refunds = $this->refunds($businessId, $period, $branchId)
            ->selectRaw('COUNT(*) AS count, COALESCE(SUM(net), 0) AS net, COALESCE(SUM(tax), 0) AS tax, COALESCE(SUM(total), 0) AS total')
            ->toBase()->first();

        $lines = DB::query()->fromSub($this->lines($businessId, $period, $branchId), 'l')
            ->selectRaw('COALESCE(SUM(qty), 0) AS units, COALESCE(SUM(cost), 0) AS cost')
            ->first();

        $revenue = (float) $sales->net - (float) $refunds->net;
        $tax = (float) $sales->tax - (float) $refunds->tax;
        $cogs = (float) $lines->cost;
        $orders = (int) $sales->orders;

        return [
            'orders' => $orders,
            'grossSales' => round((float) $sales->net, 2),
            'refunds' => round((float) $refunds->net, 2),
            'refundCount' => (int) $refunds->count,
            'revenue' => round($revenue, 2),
            'tax' => round($tax, 2),
            'collected' => round($revenue + $tax, 2),
            'cogs' => round($cogs, 2),
            'grossProfit' => round($revenue - $cogs, 2),
            'units' => (float) $lines->units,
            'avgOrder' => $orders ? round((float) $sales->net / $orders, 2) : 0.0,
        ];
    }

    /**
     * Sold lines (plus) and returned lines (minus) of a period.
     * Columns: at, sale_id, product_id, name, sku, qty, net, cost.
     */
    public function lines(int $businessId, array $period, ?int $branchId = null): QueryBuilder
    {
        // The order discount is shared between the lines in proportion to their value.
        $sold = $this->sales($businessId, $period, $branchId)
            ->join('sale_items', 'sale_items.sale_id', '=', 'sales.id')
            ->selectRaw('sales.recognized_at AS at, sales.id AS sale_id, sale_items.product_id, sale_items.name, sale_items.sku,
                sale_items.quantity AS qty,
                CASE WHEN sales.subtotal > 0
                     THEN sale_items.line_total * (sales.subtotal - sales.discount) / sales.subtotal
                     ELSE 0 END AS net,
                sale_items.quantity * sale_items.unit_cost AS cost')
            ->toBase();

        $returned = $this->refunds($businessId, $period, $branchId)
            ->join('refund_items', 'refund_items.refund_id', '=', 'refunds.id')
            ->join('sale_items', 'sale_items.id', '=', 'refund_items.sale_item_id')
            ->selectRaw('refunds.created_at AS at, refunds.sale_id, refund_items.product_id, sale_items.name, sale_items.sku,
                -refund_items.quantity AS qty,
                -refund_items.net AS net,
                CASE WHEN refund_items.restocked THEN -refund_items.quantity * refund_items.unit_cost ELSE 0 END AS cost')
            ->toBase();

        return $sold->unionAll($returned);
    }

    /** Best-selling products. Returned items are subtracted. */
    public function topProducts(int $businessId, array $period, ?int $branchId, int $limit): Collection
    {
        $rows = DB::query()->fromSub($this->lines($businessId, $period, $branchId), 'l')
            ->join('products', fn ($join) => $join->on('products.id', '=', 'l.product_id')
                ->where('products.business_id', '=', $businessId))
            ->selectRaw('l.product_id AS id, MAX(l.name) AS name, MAX(l.sku) AS sku, MAX(products.image) AS image,
                SUM(l.qty) AS qty, ROUND(SUM(l.net), 2) AS revenue, ROUND(SUM(l.net - l.cost), 2) AS profit')
            ->groupBy('l.product_id')
            ->orderByDesc('revenue')
            ->limit($limit)
            ->get()
            ->each(fn ($row) => $row->image = StoredImage::url($row->image));

        return Numbers::cast($rows, 'qty', 'revenue', 'profit');
    }

    /** Revenue, orders, cost and profit for each hour, day or month (local time). */
    public function series(int $businessId, array $period, ?int $branchId = null): Collection
    {
        $format = match ($period['mode']) {
            'month' => 'YYYY-MM',
            'hour' => 'YYYY-MM-DD"T"HH24',
            default => 'YYYY-MM-DD',
        };
        $bucket = fn (string $column) => 'TO_CHAR('.BusinessTime::sql($column).", '{$format}')";

        $sales = $this->sales($businessId, $period, $branchId)
            ->selectRaw($bucket('sales.recognized_at').' AS d, SUM(subtotal - discount) AS revenue, COUNT(*) AS orders')
            ->groupBy('d')->toBase()->get()->keyBy('d');

        $refunds = $this->refunds($businessId, $period, $branchId)
            ->selectRaw($bucket('refunds.created_at').' AS d, SUM(net) AS refunds')
            ->groupBy('d')->toBase()->pluck('refunds', 'd');

        $cost = DB::query()->fromSub($this->lines($businessId, $period, $branchId), 'l')
            ->selectRaw($bucket('l.at').' AS d, SUM(cost) AS cost')
            ->groupBy('d')->pluck('cost', 'd');

        return $sales->keys()->merge($refunds->keys())->unique()->sort()->values()
            ->map(function (string $date) use ($sales, $refunds, $cost) {
                $revenue = (float) ($sales[$date]->revenue ?? 0) - (float) ($refunds[$date] ?? 0);
                $cogs = (float) ($cost[$date] ?? 0);

                return [
                    'date' => $date,
                    'revenue' => round($revenue, 2),
                    'orders' => (int) ($sales[$date]->orders ?? 0),
                    'cogs' => round($cogs, 2),
                    'profit' => round($revenue - $cogs, 2),
                ];
            });
    }

    /** Money received per payment method (tax included), minus refunds. */
    public function payments(int $businessId, array $period, ?int $branchId = null): Collection
    {
        $received = DB::table('payments')
            ->where('business_id', $businessId)
            ->where('payable_type', Sale::class)
            ->where(fn ($q) => $q->whereIn('status', ['paid', 'refunded'])->orWhereNull('status'))
            ->whereIn('payable_id', $this->sales($businessId, $period, $branchId)->select('sales.id')->toBase())
            ->selectRaw('method, amount, 1 AS n');

        $refunded = $this->refunds($businessId, $period, $branchId)
            ->selectRaw('method, -total AS amount, 0 AS n')->toBase();

        return DB::query()->fromSub($received->unionAll($refunded), 'p')
            ->selectRaw('method, SUM(amount) AS amount, SUM(n) AS count')
            ->groupBy('method')->orderByDesc('amount')->get()
            ->map(fn ($row) => ['method' => $row->method, 'amount' => round((float) $row->amount, 2), 'count' => (int) $row->count]);
    }

    /**
     * What the rounding of riel cash added or removed, in USD and in riel. It is not revenue.
     * One rounding is often less than a cent, so only the riel amount is exact.
     */
    public function cashRounding(int $businessId, array $period, ?int $branchId = null): array
    {
        $sum = fn ($query, string $table) => $query->toBase()->selectRaw(
            "COALESCE(SUM({$table}.cash_rounding / NULLIF({$table}.exchange_rate, 0)), 0) AS usd, COALESCE(SUM({$table}.cash_rounding), 0) AS riel"
        )->first();
        $in = $sum($this->sales($businessId, $period, $branchId), 'sales');
        $out = $sum($this->refunds($businessId, $period, $branchId), 'refunds');

        // "+ 0.0": a very small negative amount must not become "-0"
        return [
            'usd' => round($in->usd - $out->usd, 2) + 0.0,
            'riel' => round($in->riel - $out->riel, 2) + 0.0,
        ];
    }

    /** Orders and money spent per customer, with the same rules as the reports. */
    public function customerTotals(int $businessId, ?int $branchId = null): QueryBuilder
    {
        $refunded = DB::table('refunds')->where('business_id', $businessId)
            ->selectRaw('sale_id, SUM(total) AS refunded')->groupBy('sale_id');

        return Sale::withoutGlobalScopes()->recognized()
            ->where('sales.business_id', $businessId)
            ->when($branchId !== null, fn ($q) => $q->where('sales.branch_id', $branchId))
            ->whereNotNull('sales.customer_id')
            ->leftJoinSub($refunded, 'r', 'r.sale_id', '=', 'sales.id')
            ->selectRaw("sales.customer_id, COUNT(*) FILTER (WHERE sales.status <> 'cancelled') AS orders_count,
                SUM(sales.total - COALESCE(r.refunded, 0)) AS total_spent, MAX(sales.recognized_at) AS last_order_at")
            ->groupBy('sales.customer_id')
            ->toBase();
    }
}
