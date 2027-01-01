<?php

namespace Tests\Feature;

use App\Models\Sale;
use App\Services\CashRounding;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SmallShop;
use Tests\TestCase;

/** PRA-020: riel cash is rounded when the owner switched it on. */
class CashRoundingTest extends TestCase
{
    use SmallShop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openShop(taxRate: 0, rate: 4047);
        $this->as('super_admin');
    }

    private function rounding(int $increment, string $method = 'nearest'): void
    {
        $this->shop->update(['cash_rounding_increment' => $increment, 'cash_rounding_method' => $method]);
    }

    /** @return array<int, array{string, int, string, string}> */
    public static function amounts(): array
    {
        return [
            ['90118', 100, 'nearest', '-18.00'], ['90150', 100, 'nearest', '50.00'], ['90149', 100, 'nearest', '-49.00'], ['90100', 100, 'nearest', '0.00'],
            ['90118', 100, 'up', '82.00'], ['90118', 100, 'down', '-18.00'], ['40', 100, 'nearest', '-40.00'], ['90118', 500, 'nearest', '-118.00'], ['90118', 0, 'nearest', '0.00'],
        ];
    }

    #[DataProvider('amounts')]
    public function test_the_calculation(string $amount, int $increment, string $method, string $difference): void
    {
        $this->assertSame($difference, app(CashRounding::class)->adjustment($amount, 'KHR', $increment, $method));
        $this->assertSame('0.00', app(CashRounding::class)->adjustment($amount, 'USD', $increment, $method));
    }

    public function test_it_is_off_until_the_owner_switches_it_on(): void
    {
        $this->assertSame(0, (int) $this->shop->fresh()->cash_rounding_increment);
        $sale = $this->sell(['APPLE' => 1, 'BREAD' => 1], ['currency' => 'KHR', 'received' => 20000]);   // 3.25 x 4047 = 13,153
        $this->assertSame(['13153.00', '0.00'], [(string) $sale->total_in_currency, (string) $sale->cash_rounding]);

        $this->putJson('/api/v1/settings', ['cash_rounding_increment' => 100, 'cash_rounding_method' => 'nearest'])->assertOk();
        $this->assertSame(100, (int) $this->shop->fresh()->cash_rounding_increment);
        $this->putJson('/api/v1/settings', ['cash_rounding_increment' => 7])->assertStatus(422);
        $this->as('manager');
        $this->putJson('/api/v1/settings', ['cash_rounding_increment' => 500])->assertForbidden();
    }

    public function test_the_exact_total_stays_and_the_difference_is_separate(): void
    {
        $this->rounding(100);
        $answer = $this->checkout(['APPLE' => 1, 'BREAD' => 1], ['currency' => 'KHR', 'received' => 20000])->assertCreated();
        $answer->assertJsonPath('data.total', 3.25)->assertJsonPath('data.total_in_currency', 13153)
            ->assertJsonPath('data.cash_rounding', 47)->assertJsonPath('data.payable_in_currency', 13200)->assertJsonPath('data.change', 6800);

        // The rounded amount is enough. One riel less is not.
        $this->checkout(['APPLE' => 1, 'BREAD' => 1], ['currency' => 'KHR', 'received' => 13199])->assertStatus(422);

        $report = $this->getJson('/api/v1/reports/overview?range=today')->json('data.sales');
        $this->assertSame(3.25, (float) $report['revenue']);
        $this->assertSame(0.01, round((float) $report['cashRounding'], 2));
        $this->assertSame(47.0, (float) $report['cashRoundingRiel']);
    }

    public function test_the_report_keeps_a_rounding_of_less_than_a_cent(): void
    {
        // 3.25 x 4,047 = 13,152.75 -> 13,153 -> 13,150: three riel are $0.0007
        $this->rounding(50);
        $sale = $this->sell(['APPLE' => 1, 'BREAD' => 1], ['currency' => 'KHR']);
        $this->assertSame(-3.0, (float) $sale->cash_rounding);

        $body = $this->getJson('/api/v1/reports/overview?range=today')->assertOk();
        $this->assertSame(-3.0, (float) $body->json('data.sales.cashRoundingRiel'));
        $this->assertStringNotContainsString('"cashRounding":-0', $body->getContent());
    }

    public function test_only_riel_cash_is_rounded(): void
    {
        $this->rounding(100);
        foreach ([['currency' => 'USD'], ['currency' => 'KHR', 'payment_method' => 'card'], ['currency' => 'KHR', 'payment_method' => 'bank_transfer']] as $payment) {
            $this->assertSame('0.00', (string) $this->sell(['APPLE' => 1, 'BREAD' => 1], $payment)->cash_rounding);
        }
    }

    public function test_cancelling_gives_back_what_the_customer_paid(): void
    {
        $this->rounding(100);
        $sale = $this->sell(['APPLE' => 1, 'BREAD' => 1], ['currency' => 'KHR']);
        $this->rounding(0);
        $this->postJson("/api/v1/orders/{$sale->id}/cancel", ['reason' => 'Wrong order'])->assertOk();

        $refund = $sale->refunds()->sole();
        $this->assertSame(13200.0, (float) $refund->total_in_currency + (float) $refund->cash_rounding);
        $report = $this->getJson('/api/v1/reports/overview?range=today')->json('data.sales');
        $this->assertSame(0.0, round((float) $report['cashRounding'], 4));
        $this->assertSame(0.0, (float) $report['cashRoundingRiel']);
        $this->assertSame(1, Sale::count());
    }
}
