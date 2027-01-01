<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\InventoryMovement;
use App\Models\Payment;
use App\Models\Sale;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use KHQR\BakongKHQR;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Finder;
use Tests\Support\SmallShop;
use Tests\TestCase;

/**
 * Bakong KHQR was removed. New payments are cash, card or bank transfer. Old QR
 * payments stay in the history, and only a person decides about open ones.
 */
class BakongRemovalTest extends TestCase
{
    use SmallShop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openShop();
        $this->as('super_admin');
        Http::preventStrayRequests();
    }

    private function review(Sale $sale, array $data)
    {
        return $this->postJson("/api/v1/payments/{$sale->payments()->value('id')}/review", $data);
    }

    public function test_the_application_starts_without_any_bakong_configuration(): void
    {
        $this->assertNull(config('services.bakong'));
        $this->assertArrayNotHasKey('bakong', config('sbs.permission_groups'));
        $this->assertFalse(class_exists(BakongKHQR::class));
        foreach (['composer.json', 'composer.lock', '.env.example', 'phpunit.xml'] as $file) {
            $this->assertStringNotContainsStringIgnoringCase('bakong', file_get_contents(base_path($file)), $file);
        }
        $this->getJson('/api/v1/health')->assertOk();
    }

    public function test_no_application_code_uses_a_bakong_class_or_setting(): void
    {
        foreach (Finder::create()->files()->in([app_path(), config_path(), base_path('routes')])->name('*.php') as $file) {
            $this->assertDoesNotMatchRegularExpression(
                '/(services\.bakong|BAKONG_|bakong_|Bakong[A-Z]\w+|KHQR\\\\)/', $file->getContents(), $file->getRelativePathname()
            );
        }
    }

    public function test_the_old_endpoints_and_the_schedule_are_gone(): void
    {
        $sale = $this->oldQrSale(['APPLE' => 1]);
        $id = $sale->payments()->value('id');
        $this->postJson("/api/v1/payments/{$id}/check")->assertNotFound();
        $this->postJson("/api/v1/payments/{$id}/mock-confirm")->assertNotFound();
        $this->getJson('/api/v1/pos/config')->assertNotFound();
        $this->postJson('/api/v1/settings/bakong/verify')->assertNotFound();

        $uris = collect(Route::getRoutes())->map->uri()->implode(' ');
        $this->assertDoesNotMatchRegularExpression('/bakong|khqr|mock-confirm|pos\/config/i', $uris);
        $this->assertArrayNotHasKey('bakong:expire-pending', Artisan::all());
        $tasks = collect(app(Schedule::class)->events())->pluck('command')->implode(' ');
        $this->assertStringContainsString('sanctum:prune-expired', $tasks);
        $this->assertStringContainsString('reports:weekly-summary', $tasks);
        $this->assertDoesNotMatchRegularExpression('/bakong|payment/i', $tasks);
    }

    public static function removedMethods(): array
    {
        return array_map(fn ($m) => [$m], ['qr', 'QR', 'bakong', 'khqr', 'bakong_khqr', 'bakong_payment', 'qr_payment', '']);
    }

    #[DataProvider('removedMethods')]
    public function test_a_removed_payment_method_is_refused_and_changes_nothing(string $method): void
    {
        $this->checkout(['APPLE' => 1], ['payment_method' => $method, 'idempotency_key' => 'old-client-1'])
            ->assertStatus(422)->assertJsonValidationErrors('payment_method');

        // It is not saved as cash or as anything else.
        $this->assertSame([0, 0, 0], [Sale::count(), Payment::count(), InventoryMovement::count()]);
        $this->assertSame(100.0, $this->stock($this->apple));
    }

    public function test_no_other_form_accepts_a_qr_payment(): void
    {
        $sale = $this->sell(['APPLE' => 2]);
        $this->postJson("/api/v1/orders/{$sale->id}/refunds", [
            'items' => [['sale_item_id' => $sale->items()->value('id'), 'qty' => 1]], 'method' => 'qr', 'reason' => 'x',
        ])->assertStatus(422)->assertJsonValidationErrors('method');
        $this->postJson('/api/v1/purchases', ['payment_method' => 'qr'])->assertStatus(422)->assertJsonValidationErrors('payment_method');
        $expense = ['category' => 'rent', 'amount' => 5, 'date' => '2026-06-15'];
        $this->postJson('/api/v1/expenses', $expense + ['payment_method' => 'qr'])->assertStatus(422)->assertJsonValidationErrors('payment_method');

        // An old expense can still be edited without a change of its history.
        $id = $this->postJson('/api/v1/expenses', $expense + ['payment_method' => 'cash'])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/expenses/{$id}", $expense + ['payment_method' => 'qr'])->assertStatus(422);
        DB::table('expenses')->where('id', $id)->update(['payment_method' => 'qr']);
        $this->putJson("/api/v1/expenses/{$id}", $expense + ['payment_method' => 'qr', 'note' => 'fixed'])->assertOk()
            ->assertJsonPath('data.payment_method', 'qr');
    }

    public static function sales(): array
    {
        // 2 apples: 4.00 + 10% tax = 4.40 USD = 17,600 KHR
        return [
            'cash USD' => ['cash', 'USD', 4.4, 10, 5.6], 'cash KHR' => ['cash', 'KHR', 17600, 20000, 2400],
            'card USD' => ['card', 'USD', 4.4, null, 0], 'card KHR' => ['card', 'KHR', 17600, null, 0],
            'bank transfer USD' => ['bank_transfer', 'USD', 4.4, null, 0], 'bank transfer KHR' => ['bank_transfer', 'KHR', 17600, null, 0],
        ];
    }

    #[DataProvider('sales')]
    public function test_a_sale_is_saved_once_with_the_right_amounts(string $method, string $currency, float $total, ?float $received, float $change): void
    {
        $extra = array_filter(['payment_method' => $method, 'currency' => $currency, 'received' => $received]) + ['idempotency_key' => "cart-{$method}-{$currency}"];
        $sale = $this->checkout(['APPLE' => 2], $extra)->assertCreated()
            ->assertJsonPath('data.payment_method', $method)->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.payment_status', 'paid')->json('data');
        $this->assertEquals([$total, $received ?? $total, $change, $currency], [$sale['total_in_currency'], $sale['received'], $sale['change'], $sale['payment_currency']]);

        // The second click returns the same order.
        $this->checkout(['APPLE' => 2], $extra)->assertCreated()->assertJsonPath('data.id', $sale['id']);
        $payment = Payment::sole();
        $this->assertSame([$method, 'paid', '4.40', $currency], [$payment->method, $payment->status, $payment->amount, $payment->currency]);
        $this->assertSame([1, 98.0], [Sale::count(), $this->stock($this->apple)]);
        $this->assertSame(1, InventoryMovement::where('type', 'out')->count());

        $report = $this->getJson('/api/v1/reports/overview?range=today')->assertOk()->json('data');
        $this->assertEquals(4, $report['sales']['revenue']);
        $this->assertEquals([['method' => $method, 'amount' => 4.4]], collect($report['payments'])->map(fn ($p) => ['method' => $p['method'], 'amount' => $p['amount']])->all());

        $this->patchJson("/api/v1/orders/{$sale['id']}", ['status' => 'cancelled', 'reason' => 'Wrong order'])->assertOk();
        $this->patchJson("/api/v1/orders/{$sale['id']}", ['status' => 'cancelled', 'reason' => 'Wrong order'])->assertOk();
        $this->assertSame(100.0, $this->stock($this->apple));
        $this->assertSame(1, InventoryMovement::where('type', 'in')->count());
        $this->assertEquals(0, $this->getJson('/api/v1/reports/overview?range=today')->json('data.sales.revenue'));
    }

    public function test_paid_qr_sales_stay_readable_and_keep_their_method(): void
    {
        $sale = $this->oldQrSale(['APPLE' => 5], 'paid'); // 10.00 + 1.00 tax
        $id = $sale->payments()->value('id');

        $this->getJson("/api/v1/orders/{$sale->id}")->assertOk()->assertJsonPath('data.payment_method', 'qr')
            ->assertJsonPath('data.payment_status', 'paid')->assertJsonPath('data.payment_unresolved', false);
        $this->getJson("/api/v1/payments/{$id}")->assertOk()->assertJsonPath('data.method', 'qr')
            ->assertJsonPath('data.qr_reference', "REF-{$sale->number}")->assertJsonMissingPath('data.qr_data');

        $report = $this->getJson('/api/v1/reports/overview?range=today')->assertOk()->json('data');
        $this->assertEquals(10, $report['sales']['revenue']);
        $this->assertEquals(['qr' => 11], collect($report['payments'])->pluck('amount', 'method')->all());
        $this->assertSame('qr', $this->getJson('/api/v1/dashboard?range=today')->assertOk()->json('data.byPayment.0.name'));

        // The money goes back in one of the three methods. The old payment does not change.
        $this->postJson("/api/v1/orders/{$sale->id}/refunds", [
            'items' => [['sale_item_id' => $sale->items()->value('id'), 'qty' => 1]], 'method' => 'bank_transfer', 'reason' => 'x',
        ])->assertCreated();
        $this->assertSame(['qr', 'paid', '11.00'], array_values(Payment::findOrFail($id)->only('method', 'status', 'amount')));
        $this->assertSame(96.0, $this->stock($this->apple));
    }

    public static function openStatuses(): array
    {
        return [['pending'], ['needs_review']];
    }

    #[DataProvider('openStatuses')]
    public function test_nothing_decides_about_an_open_qr_payment_by_itself(string $status): void
    {
        $sale = $this->oldQrSale(['APPLE' => 3], $status);
        $this->travel(3)->days();
        $this->artisan('schedule:run')->assertSuccessful();

        $this->patchJson("/api/v1/orders/{$sale->id}", ['status' => 'cancelled', 'reason' => 'Wrong order'])->assertStatus(409);
        $this->patchJson("/api/v1/orders/{$sale->id}", ['status' => 'completed'])->assertStatus(422);
        $this->postJson("/api/v1/orders/{$sale->id}/mark-paid", ['method' => 'cash'])->assertStatus(422);
        $this->deleteJson("/api/v1/orders/{$sale->id}")->assertStatus(422);

        $this->assertSame(['pending', 'unpaid'], array_values($sale->fresh()->only('status', 'payment_status')));
        $this->assertSame($status, $sale->payments()->sole()->status);
        $this->assertSame(97.0, $this->stock($this->apple), 'the stock stays reserved');
        $this->getJson('/api/v1/orders?payment_review=1')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.payment_unresolved', true);
    }

    #[DataProvider('openStatuses')]
    public function test_a_manager_approves_with_a_bank_reference(string $status): void
    {
        $sale = $this->oldQrSale(['APPLE' => 1], $status);
        $this->review($sale, ['decision' => 'approve', 'note' => 'seen'])->assertStatus(422)->assertJsonValidationErrors('reference');
        $this->review($sale, ['decision' => 'approve', 'reference' => 'BANK-1', 'note' => 'seen in the bank app'])
            ->assertOk()->assertJsonPath('data.sale.status', 'completed')->assertJsonPath('data.payment.method', 'qr');
        $payment = $sale->payments()->sole();
        $this->assertSame(['paid', 'BANK-1', $this->staff['super_admin']->id], [$payment->status, $payment->reference, (int) $payment->reviewed_by]);
        $this->assertSame(99.0, $this->stock($this->apple));
        $this->assertTrue(ActivityLog::where('action', 'payment.approved')->exists());

        $second = $this->oldQrSale(['APPLE' => 1], $status);
        $this->review($second, ['decision' => 'approve', 'reference' => 'BANK-1', 'note' => 'again'])->assertStatus(422);
        $this->assertSame($status, $second->payments()->sole()->status);
    }

    #[DataProvider('openStatuses')]
    public function test_a_manager_rejects_and_the_stock_comes_back_once(string $status): void
    {
        $sale = $this->oldQrSale(['APPLE' => 1], $status);
        $this->review($sale, ['decision' => 'reject', 'note' => 'no money'])->assertOk()->assertJsonPath('data.sale.status', 'cancelled');
        $this->review($sale, ['decision' => 'reject', 'note' => 'again'])->assertStatus(422);
        $this->assertSame('cancelled', $sale->payments()->sole()->status);
        $this->assertSame(100.0, $this->stock($this->apple));
    }

    public function test_a_late_payment_of_a_closed_order_does_not_change_the_stock_again(): void
    {
        $sale = $this->oldQrSale(['APPLE' => 1], 'needs_review');
        $sale->update(['status' => 'cancelled']);
        $this->review($sale, ['decision' => 'approve', 'reference' => 'B', 'note' => 'x'])->assertStatus(422);
        $this->deleteJson("/api/v1/orders/{$sale->id}")->assertStatus(409);
        $this->review($sale, ['decision' => 'reject', 'note' => 'money returned'])->assertOk();
        $this->assertSame('refunded', $sale->payments()->sole()->status);
        $this->assertSame(99.0, $this->stock($this->apple));
    }

    public function test_review_needs_the_permission_the_business_and_an_old_qr_payment(): void
    {
        $sale = $this->oldQrSale(['APPLE' => 1]);
        $cash = $this->sell(['APPLE' => 1]);
        $this->review($cash, ['decision' => 'reject', 'note' => 'x'])->assertNotFound();
        $this->review($this->oldQrSale(['APPLE' => 1], 'paid'), ['decision' => 'reject', 'note' => 'x'])->assertStatus(422);

        foreach (['manager', 'sales', 'accountant', 'auditor'] as $role) {
            $this->as($role);
            $this->review($sale, ['decision' => 'reject', 'note' => 'x'])->assertForbidden();
        }
        $this->actingAsRole('sokha@sbs.com'); // another business
        $this->postJson('/api/v1/payments/'.Payment::withoutGlobalScopes()->where('payable_id', $sale->id)->where('method', 'qr')->value('id').'/review', ['decision' => 'reject', 'note' => 'x'])->assertNotFound();
    }

    public function test_the_reconciliation_report_lists_open_payments_and_changes_nothing(): void
    {
        $this->withoutMockingConsoleOutput();
        $open = $this->oldQrSale(['APPLE' => 3, 'BREAD' => 2], 'pending', ['currency' => 'KHR']);
        $closed = $this->oldQrSale(['APPLE' => 1], 'expired');
        $closed->update(['status' => 'cancelled']);
        $this->oldQrSale(['APPLE' => 1], 'paid');
        $this->sell(['APPLE' => 1]);
        $before = [Payment::orderBy('id')->get()->toJson(), Sale::orderBy('id')->get()->toJson(), InventoryMovement::count()];

        Artisan::call('payments:unresolved', ['--json' => true, '--business' => $this->shop->id]);
        $rows = collect(json_decode(Artisan::output(), true))->keyBy('order_id');

        $this->assertSame([$open->id, $closed->id], $rows->keys()->all());
        $row = $rows[$open->id];
        $this->assertSame(['pending', "REF-{$open->number}", 'KHR'], [$row['payment_status'], $row['transaction_reference'], $row['currency']]);
        $this->assertEquals($open->total_in_currency, $row['amount']);
        $this->assertSame('APPLE x 3, BREAD x 2', $row['reserved_inventory']);
        $this->assertNotEmpty($row['created_at']);
        $this->assertNull($rows[$closed->id]['reserved_inventory']);
        $this->assertSame($before, [Payment::orderBy('id')->get()->toJson(), Sale::orderBy('id')->get()->toJson(), InventoryMovement::count()]);

        Artisan::call('payments:unresolved', ['--business' => 999999]);
        $this->assertStringContainsString('Nothing to reconcile', Artisan::output());
    }

    public function test_settings_ignore_the_old_merchant_fields(): void
    {
        $this->putJson('/api/v1/settings', ['business_name' => 'New name', 'bakong_account_id' => 'shop@bank'])->assertOk()
            ->assertJsonPath('data.business_name', 'New name')->assertJsonMissingPath('data.bakong_account_id');
        $this->getJson('/api/v1/settings')->assertOk()->assertJsonMissingPath('data.bakong_verification_status');
        $this->getJson('/api/v1/settings/public')->assertOk()->assertJsonMissingPath('data.bakong_account_id');
    }

    public function test_the_migration_keeps_the_money_history_and_can_be_undone(): void
    {
        $this->oldQrSale(['APPLE' => 1], 'paid');
        $this->oldQrSale(['APPLE' => 1]);
        $history = fn () => [
            DB::table('payments')->orderBy('id')->get()->toJson(), DB::table('sales')->orderBy('id')->get()->toJson(),
            DB::table('inventory')->orderBy('id')->get()->toJson(), DB::table('inventory_movements')->orderBy('id')->get()->toJson(),
        ];
        $before = $history();
        $columns = fn () => preg_grep('/bakong/', Schema::getColumnListing('businesses'));
        $functions = fn () => DB::table('pg_proc')->where('proname', 'like', '%bakong%')->count();
        $permission = fn () => DB::table('permissions')->where('name', 'bakong.update')->count();
        $this->assertSame([[], 0, 0], [$columns(), $functions(), $permission()]);

        $migration = require database_path('migrations/2027_01_01_000010_remove_bakong_settings.php');
        $migration->down();
        $this->assertCount(6, $columns());
        $this->assertSame([1, 1], [$functions(), $permission()]);
        DB::table('businesses')->where('id', $this->shop->id)->update(['bakong_account_id' => 'shop@bank', 'bakong_merchant_name' => 'Shop']);

        $migration->up();
        $this->assertSame([[], 0, 0], [$columns(), $functions(), $permission()]);
        $this->assertSame('shop@bank', ActivityLog::withoutGlobalScopes()->where('action', 'bakong.settings_archived')->sole()->properties['bakong_account_id']);

        $migration->down();
        $this->assertSame('shop@bank', DB::table('businesses')->where('id', $this->shop->id)->value('bakong_account_id'));
        $migration->up();
        $this->assertSame($before, $history());
        foreach (['qr_data', 'qr_md5', 'qr_reference', 'transaction_hash', 'expired_at', 'review_notes'] as $column) {
            $this->assertTrue(Schema::hasColumn('payments', $column), $column);
        }
    }
}
