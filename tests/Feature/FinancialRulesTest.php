<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\Inventory;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Sale;
use App\Services\PeriodService;
use Illuminate\Support\Carbon;
use Tests\Support\SmallShop;
use Tests\TestCase;

/** ISSUE-006, 016, 017, 030, 031, 046, 060: every expected number here was calculated by hand. */
class FinancialRulesTest extends TestCase
{
    use SmallShop;

    protected function setUp(): void
    {
        parent::setUp();
        // 12:00 in Phnom Penh
        Carbon::setTestNow('2026-06-15 05:00:00');
        $this->openShop();
        $this->as('super_admin');
    }

    private function report(string $query = 'range=today'): array
    {
        return $this->getJson("/api/v1/reports/overview?{$query}")->assertOk()->json('data');
    }

    private function dashboard(string $query = 'range=today'): array
    {
        return $this->getJson("/api/v1/dashboard?{$query}")->assertOk()->json('data');
    }

    private function sellAt(string $utc, array $items, array $extra = []): Sale
    {
        $now = Carbon::now();
        Carbon::setTestNow($utc);
        $sale = $this->sell($items, $extra);
        Carbon::setTestNow($now);

        return $sale;
    }

    public function test_reports_and_dashboard_show_the_calculated_numbers(): void
    {
        // Sale 1: 10 apples, 10% discount. 20.00 - 2.00 = 18.00, tax 1.80, cost 10.00
        $first = $this->sell(['APPLE' => 10], ['discount_percent' => 10]);
        // Sale 2: 4 breads by card. 5.00, tax 0.50, cost 2.00
        $this->sell(['BREAD' => 4], ['payment_method' => 'card']);
        // Not revenue: an old QR order that is not paid.
        // Sale 3 is cancelled on the same day: 10.00 in and 10.00 out. Both stay visible.
        $this->oldQrSale(['APPLE' => 50]);
        $cancelled = $this->sell(['APPLE' => 5]);
        $this->patchJson("/api/v1/orders/{$cancelled->id}", ['status' => 'cancelled', 'reason' => 'Wrong order'])->assertOk();
        // Refund 2 of the 10 apples: net 3.60, tax 0.36, cost 2.00 goes back to stock
        $this->postJson("/api/v1/orders/{$first->id}/refunds", [
            'items' => [['sale_item_id' => $first->items()->value('id'), 'qty' => 2]], 'method' => 'cash', 'reason' => 'x',
        ])->assertCreated();
        // Expenses: approved 3.00 USD and 8,000 KHR (2.00 USD). Pending 100.00 does not count.
        foreach ([['amount' => 3, 'currency' => 'USD', 'status' => 'approved'], ['amount' => 8000, 'currency' => 'KHR', 'status' => 'approved'],
            ['amount' => 100, 'currency' => 'USD', 'status' => 'pending']] as $expense) {
            $this->postJson('/api/v1/expenses', $expense + ['category' => 'rent', 'date' => '2026-06-15'])->assertCreated();
        }

        $report = $this->report();
        // Revenue 18.00 + 5.00 + 10.00 - 3.60 - 10.00 = 19.40. Cost 10 + 2 + 5 - 2 - 5 = 10. Gross profit 9.40. Net 9.40 - 5 = 4.40
        $this->assertEquals(19.4, $report['sales']['revenue']);
        $this->assertEquals(13.6, $report['sales']['refunds']);
        $this->assertEquals(1.94, $report['sales']['tax']); // 1.80 + 0.50 - 0.36
        $this->assertEquals(21.34, $report['sales']['collected']);
        $this->assertEquals(3, $report['sales']['orders']);
        $this->assertEquals(12, $report['sales']['unitsSold']);
        $this->assertEquals(10, $report['profit']['cogs']);
        $this->assertEquals(9.4, $report['profit']['grossProfit']);
        $this->assertEquals(5, $report['expenses']['total']);
        $this->assertEquals(100, $report['expenses']['pending']);
        $this->assertEquals(4.4, $report['profit']['netProfit']);

        // Cash: 19.80 - 3.96 = 15.84. Card: 5.50
        $payments = collect($report['payments'])->pluck('amount', 'method')->all();
        $this->assertEquals(['cash' => 15.84, 'card' => 5.5], $payments);
        $this->assertEqualsWithDelta($report['sales']['collected'], array_sum($payments), 0.001);

        // The parts add up to the total.
        $this->assertEqualsWithDelta(19.4, collect($report['sales']['topProducts'])->sum('revenue'), 0.001);
        $this->assertEqualsWithDelta(19.4, collect($report['sales']['series'])->sum('revenue'), 0.001);

        $dashboard = $this->dashboard();
        $this->assertEquals(19.4, $dashboard['kpis']['revenue']['value']);
        $this->assertEquals(3, $dashboard['kpis']['orders']['value']);
        $this->assertEquals(9.4, $dashboard['kpis']['grossProfit']['value']);
        $this->assertEqualsWithDelta(19.4, collect($dashboard['byCategory'])->sum('value'), 0.001);

        // The same numbers directly from the database.
        $this->assertEqualsWithDelta(21.34,
            Payment::whereIn('status', ['paid', 'refunded'])->where('payable_type', Sale::class)->sum('amount') - Refund::sum('total'), 0.001);
    }

    public function test_an_unpaid_old_qr_order_counts_only_after_the_approval(): void
    {
        $sale = $this->oldQrSale(['APPLE' => 1]);
        $this->assertEquals(0, $this->report()['sales']['revenue']);
        $this->assertEquals(0, $this->dashboard()['kpis']['revenue']['value']);

        $this->postJson('/api/v1/payments/'.$sale->payments()->value('id').'/review', [
            'decision' => 'approve', 'reference' => 'BANK-1', 'note' => 'seen on the bank statement',
        ])->assertOk();
        $this->assertEquals(2, $this->report()['sales']['revenue']);
        $this->assertEquals(2, $this->dashboard()['kpis']['revenue']['value']);
    }

    public function test_the_previous_period_has_the_same_length_and_no_overlap(): void
    {
        $this->sellAt('2026-06-14 05:00:00', ['APPLE' => 5]);  // yesterday: 10.00
        $this->sell(['APPLE' => 10]);                           // today: 20.00
        $this->assertEquals(100, $this->dashboard()['kpis']['revenue']['change']);

        $period = app(PeriodService::class)->bounds('last7');
        $this->assertSame(['2026-06-09', '2026-06-15', 7], [$period['from'], $period['to'], $period['days']]);
        $this->assertSame('2026-06-01 17:00:00', $period['prev_start']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-06-08 16:59:59', $period['prev_end']->format('Y-m-d H:i:s'));
    }

    public function test_a_refund_counts_on_the_day_of_the_refund(): void
    {
        $sale = $this->sellAt('2026-06-14 05:00:00', ['APPLE' => 5]);
        $this->postJson("/api/v1/orders/{$sale->id}/refunds", [
            'items' => [['sale_item_id' => $sale->items()->value('id'), 'qty' => 5]], 'method' => 'cash', 'reason' => 'x',
        ])->assertCreated();

        $this->assertEquals(10, $this->report('range=yesterday')['sales']['revenue']);
        $this->assertEquals(-10, $this->report()['sales']['revenue']);
        $this->assertEquals(0, $this->report('range=last7')['sales']['revenue']);
    }

    public function test_today_starts_at_midnight_in_cambodia(): void
    {
        $this->sellAt('2026-06-14 16:59:00', ['APPLE' => 1]); // 23:59 on 14 June
        $this->sellAt('2026-06-14 17:01:00', ['APPLE' => 2]); // 00:01 on 15 June

        $this->assertEquals(4, $this->report()['sales']['revenue']);
        $this->assertEquals(2, $this->report('range=yesterday')['sales']['revenue']);
        $this->assertSame('2026-06-15T00', $this->report()['sales']['series'][0]['date']);
        $this->getJson('/api/v1/orders?from=2026-06-15&to=2026-06-15')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_the_branch_filter_changes_every_number(): void
    {
        Inventory::create(['business_id' => $this->shop->id, 'branch_id' => $this->branchB->id, 'product_id' => $this->apple->id, 'quantity' => 4]);
        $this->sell(['APPLE' => 10]);
        $this->sell(['APPLE' => 1], ['branch_id' => $this->branchB->id]);
        Expense::create(['business_id' => $this->shop->id, 'branch_id' => $this->branchA->id, 'reference' => 'E-1', 'category' => 'rent',
            'amount' => 7, 'date' => '2026-06-15', 'status' => 'approved']);

        $all = $this->dashboard();
        $b = $this->dashboard("range=today&branch_id={$this->branchB->id}");
        $this->assertEquals(22, $all['kpis']['revenue']['value']);
        $this->assertEquals(2, $b['kpis']['revenue']['value']);
        $this->assertEquals(1, $b['kpis']['orders']['value']);
        $this->assertEquals(3, $b['kpis']['inventoryValue']['value']); // 3 apples x 1.00
        $this->assertEquals(2, collect($b['topProducts'])->sum('revenue'));
        $this->assertCount(1, $b['recentOrders']);
        $this->assertEquals(2, $b['kpis']['lowStock']['value']); // 3 apples (level 5) and no bread

        $report = $this->report("range=today&branch_id={$this->branchB->id}");
        $this->assertEquals([2, 0, 1], [$report['sales']['revenue'], $report['expenses']['total'], $report['profit']['netProfit']]);
        $this->assertEquals(7, $this->report("range=today&branch_id={$this->branchA->id}")['expenses']['total']);
    }

    public function test_customer_totals_use_the_same_rules(): void
    {
        $customer = $this->customer();
        $sale = $this->sell(['APPLE' => 10], ['customer_id' => $customer->id]); // 22.00
        $this->oldQrSale(['APPLE' => 1], extra: ['customer_id' => $customer->id]);
        $this->postJson("/api/v1/orders/{$sale->id}/refunds", [
            'items' => [['sale_item_id' => $sale->items()->value('id'), 'qty' => 5]], 'method' => 'cash', 'reason' => 'x',
        ])->assertCreated();

        $this->getJson("/api/v1/customers/{$customer->id}")->assertOk()
            ->assertJsonPath('data.orders_count', 1)->assertJsonPath('data.total_spent', '11.00');
    }

    public function test_khr_expenses_are_converted_by_the_server(): void
    {
        $expense = $this->postJson('/api/v1/expenses', [
            'category' => 'rent', 'amount' => 4000000, 'currency' => 'KHR', 'exchange_rate' => 1, 'date' => '2026-06-15',
        ])->assertCreated()->json('data');
        $this->assertSame(['1000.00', '4000000.00', 'KHR'], [$expense['amount'], $expense['amount_in_currency'], $expense['currency']]);
        $this->assertEquals(-1000, $this->report()['profit']['netProfit']);

        // The rate of the original day stays when the expense is edited later.
        $this->putJson('/api/v1/settings', ['exchange_rate' => 5000])->assertOk();
        $this->putJson("/api/v1/expenses/{$expense['id']}", ['category' => 'rent', 'amount' => 2000000, 'currency' => 'KHR', 'date' => '2026-06-15'])
            ->assertOk()->assertJsonPath('data.amount', '500.00');
    }

    public function test_the_export_has_every_expense_but_the_page_only_the_newest(): void
    {
        foreach (range(1, 12) as $amount) {
            $this->postJson('/api/v1/expenses', ['category' => 'rent', 'amount' => $amount, 'currency' => 'USD', 'date' => '2026-06-15'])->assertCreated();
        }

        $page = $this->report()['expenses'];
        $this->assertCount(10, $page['list']);
        $export = $this->getJson('/api/v1/reports/export?range=today')->assertOk()->json('data.expenses');
        $this->assertCount(12, $export['list']);
        $this->assertEquals([12, 78], [$export['count'], array_sum(array_column($export['list'], 'amount'))]);
        // The two answers do not share one cache entry
        $this->assertCount(10, $this->report()['expenses']['list']);
    }

    public function test_sums_are_numbers_and_not_text(): void
    {
        // The page adds these values. "5.00" + "18.00" would be the text "5.0018.00".
        $customer = $this->customer();
        $this->sell(['APPLE' => 10, 'BREAD' => 4], ['customer_id' => $customer->id]);
        $this->postJson('/api/v1/expenses', ['category' => 'rent', 'amount' => 5, 'currency' => 'USD', 'date' => '2026-06-15', 'status' => 'approved'])->assertCreated();
        [$dashboard, $report] = [$this->dashboard(), $this->report()];
        $lists = [
            $dashboard['byCategory'], $dashboard['topProducts'], $report['sales']['topProducts'], $report['sales']['topCustomers'],
            $report['inventory']['byCategory'], $report['expenses']['byCategory'],
        ];

        foreach ($lists as $rows) {
            $this->assertNotEmpty($rows);
            foreach (['value', 'units', 'qty', 'revenue', 'profit', 'orders'] as $column) {
                if (array_key_exists($column, $rows[0])) {
                    $this->assertIsNotString($rows[0][$column], $column);
                }
            }
        }
        $this->assertEquals($dashboard['kpis']['revenue']['value'], array_sum(array_column($dashboard['byCategory'], 'value')));
    }
}
