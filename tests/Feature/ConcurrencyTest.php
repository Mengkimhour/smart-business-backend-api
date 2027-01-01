<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\EmailDelivery;
use App\Models\Inventory;
use App\Models\OrderCancellation;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Refund;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use App\Models\UserInvitation;
use App\Services\EmailDeliveryService;
use App\Services\InventoryTransferService;
use App\Services\InvitationService;
use App\Services\OrderCancellationService;
use App\Services\PasswordResetService;
use App\Services\PurchaseService;
use App\Services\RefundService;
use App\Services\SaleApprovalService;
use App\Services\SaleService;
use App\Services\UnresolvedPaymentService;
use Closure;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use Tests\Seeders\DemoTestSeeder;
use Throwable;

/**
 * The same action from several PHP processes at the same moment.
 * It needs its own database, because the data is really saved.
 */
#[Group('concurrency')]
class ConcurrencyTest extends BaseTestCase
{
    private const PROCESSES = 6;

    private static bool $ready = false;

    public function createApplication()
    {
        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('The pcntl extension is needed.');
        }

        if (DB::getDatabaseName() !== 'sbs_concurrency_isolated_test') {
            $this->fail('Refusing to run against the database '.DB::getDatabaseName());
        }

        if (! self::$ready) {
            $this->artisan('migrate:fresh', ['--seeder' => DemoTestSeeder::class])->run();
            self::$ready = true;
        }
    }

    /** Runs the action in every process at once. Returns the number of successful runs. */
    private function together(Closure $action): int
    {
        DB::disconnect();
        $start = microtime(true) + 0.6;
        $children = [];

        for ($i = 0; $i < self::PROCESSES; $i++) {
            $pid = pcntl_fork();

            if ($pid === 0) {
                try {
                    DB::reconnect();
                    DB::select('select 1');
                    usleep((int) max(0, ($start - microtime(true)) * 1e6));
                    $action($i);
                    $code = 0;
                } catch (Throwable) {
                    $code = 1;
                }
                // Leave without the shutdown functions of PHPUnit.
                posix_kill(getmypid(), $code === 0 ? SIGUSR1 : SIGKILL);
                exit;
            }

            $children[] = $pid;
        }

        $succeeded = 0;

        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $succeeded += pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGUSR1 ? 1 : 0;
        }

        DB::reconnect();

        return $succeeded;
    }

    private function user(): User
    {
        return User::where('email', 'sokha@sbs.com')->firstOrFail();
    }

    private function product(string $sku, float $stock): Product
    {
        $product = Product::where('sku', $sku)->firstOrFail();
        Inventory::where('product_id', $product->id)->where('branch_id', $this->user()->branch_id)->update(['quantity' => $stock]);

        return $product;
    }

    private function stock(Product $product): float
    {
        return (float) Inventory::where('product_id', $product->id)->where('branch_id', $this->user()->branch_id)->value('quantity');
    }

    private function checkout(Product $product, float $qty, ?string $key = null): Sale
    {
        return app(SaleService::class)->checkout($this->user(), [
            'items' => [['product_id' => $product->id, 'qty' => $qty]], 'payment_method' => 'cash', 'idempotency_key' => $key,
        ]);
    }

    public function test_one_cart_sent_many_times_creates_one_sale(): void
    {
        $product = $this->product('SKU-1001', 50);
        $this->assertSame(self::PROCESSES, $this->together(fn () => $this->checkout($product, 2, 'same-cart-1')));
        $this->assertSame(1, Sale::where('idempotency_key', 'same-cart-1')->count());
        $this->assertSame(48.0, $this->stock($product));
    }

    public function test_the_last_pieces_are_sold_only_once(): void
    {
        $product = $this->product('SKU-1002', 3);
        $this->assertSame(3, $this->together(fn () => $this->checkout($product, 1)));
        $this->assertSame(0.0, $this->stock($product));
    }

    public function test_order_numbers_are_unique(): void
    {
        $product = $this->product('SKU-1004', 50);
        $before = Sale::max('id');
        $this->assertSame(self::PROCESSES, $this->together(fn () => $this->checkout($product, 1)));
        $numbers = Sale::where('id', '>', $before)->pluck('number');
        $this->assertSame([self::PROCESSES, self::PROCESSES], [$numbers->count(), $numbers->unique()->count()]);
    }

    public function test_a_sale_cannot_be_refunded_twice(): void
    {
        $product = $this->product('SKU-1005', 20);
        $sale = $this->checkout($product, 4);
        $item = $sale->items()->value('id');
        $done = $this->together(fn () => app(RefundService::class)->create($sale->id, $this->user(), [
            'items' => [['sale_item_id' => $item, 'qty' => 3]], 'method' => 'cash', 'reason' => 'x',
        ]));
        $this->assertSame(1, $done);
        $this->assertSame(1, Refund::where('sale_id', $sale->id)->count());
        $this->assertSame(19.0, $this->stock($product));
    }

    public function test_cancel_and_refund_at_the_same_time(): void
    {
        $product = $this->product('SKU-1007', 20);
        $sale = $this->checkout($product, 5);
        $item = $sale->items()->value('id');
        $done = $this->together(fn (int $i) => $i % 2
            ? app(OrderCancellationService::class)->cancel($sale->id, $this->user(), ['reason' => 'Wrong order'])
            : app(RefundService::class)->create($sale->id, $this->user(), [
                'items' => [['sale_item_id' => $item, 'qty' => 5]], 'method' => 'cash', 'reason' => 'x',
            ]));
        $this->assertGreaterThanOrEqual(1, $done);
        $this->assertSame(20.0, $this->stock($product), 'the stock comes back exactly once');
        // Whoever is first wins: the money goes back once, as a refund or as a cancellation, never as both
        $kind = Refund::where('sale_id', $sale->id)->sole()->kind;
        $this->assertSame($kind === 'cancellation' ? 'cancelled' : 'completed', $sale->fresh()->status);
        $this->assertSame((string) $sale->total, (string) Refund::where('sale_id', $sale->id)->sum('total'));
    }

    public function test_an_order_is_cancelled_only_once(): void
    {
        $product = $this->product('SKU-1005', 20);
        $sale = $this->checkout($product, 4);
        $this->together(fn () => app(OrderCancellationService::class)->cancel($sale->id, $this->user(), ['reason' => 'Wrong order']));
        $this->assertSame(20.0, $this->stock($product));
        $this->assertSame('cancelled', $sale->fresh()->status);
    }

    public function test_an_old_qr_payment_is_rejected_only_once(): void
    {
        $product = $this->product('SKU-1001', 20);
        $sale = $this->checkout($product, 4);
        $sale->update(['status' => 'pending', 'payment_status' => 'unpaid']);
        $payment = $sale->payments()->sole();
        $payment->update(['method' => 'qr', 'status' => 'pending']);

        $this->assertSame(1, $this->together(
            fn () => app(UnresolvedPaymentService::class)->review($payment, $this->user(), false, null, 'no money')
        ));
        $this->assertSame(20.0, $this->stock($product));
        $this->assertSame('cancelled', $payment->fresh()->status);
    }

    public function test_a_purchase_is_received_and_paid_once(): void
    {
        $product = $this->product('SKU-1008', 0);
        $user = $this->user();
        $purchase = app(PurchaseService::class)->create($user, [
            'supplier_id' => Supplier::where('business_id', $user->business_id)->value('id'),
            'items' => [['product_id' => $product->id, 'qty' => 7, 'cost' => 1]],
        ]);
        $this->together(fn () => app(PurchaseService::class)->receive($purchase->id, $this->user()));
        $this->assertSame(7.0, $this->stock($product));

        $this->assertSame(1, $this->together(fn () => app(PurchaseService::class)->pay($purchase->id, $this->user(), '7', 'cash', null)));
        $this->assertSame('7.00', Purchase::find($purchase->id)->amount_paid);
        $this->assertSame(1, $purchase->payments()->count());
    }

    public function test_transfers_never_move_more_than_the_stock(): void
    {
        $product = $this->product('SKU-1009', 10);
        $user = $this->user();
        $target = Branch::where('business_id', $user->business_id)->whereKeyNot($user->branch_id)->firstOrFail();
        $done = $this->together(fn () => app(InventoryTransferService::class)->transfer([
            'from_branch_id' => $user->branch_id, 'to_branch_id' => $target->id,
            'items' => [['product_id' => $product->id, 'quantity' => '4']],
        ], $user->business_id, $user->id));
        $this->assertSame(2, $done);
        $this->assertSame(2.0, $this->stock($product));
        $this->assertSame(8.0, (float) Inventory::where('product_id', $product->id)->where('branch_id', $target->id)->value('quantity'));
    }

    public function test_many_clicks_make_one_email(): void
    {
        config(['mail.default' => 'smtp', 'cache.default' => 'database', 'auth.passwords.users.throttle' => 60]);
        $admin = $this->user();
        $role = Role::withoutGlobalScopes()->where('business_id', $admin->business_id)->where('slug', 'sales')->value('id');

        $this->assertSame(1, $this->together(fn () => app(InvitationService::class)->createInvitation($admin->business_id, 'clicks@example.test', $role, $admin->id)));
        $this->assertSame(1, DB::table('jobs')->count());

        // The first email failed: everybody clicks on "Retry email"
        DB::table('jobs')->delete();
        $invitation = UserInvitation::withoutGlobalScopes()->where('email', 'clicks@example.test')->firstOrFail();
        $invitation->update(['email_status' => 'failed']);
        $this->assertSame(self::PROCESSES, $this->together(fn () => app(InvitationService::class)->resendEmail($invitation->id, $admin->business_id)));
        $this->assertSame(1, DB::table('jobs')->count());

        // Several workers, one job: only one of them gets it
        $this->assertSame(1, $this->together(fn () => Queue::connection('database')->pop('emails') ?? throw new \RuntimeException('nothing to do')));

        DB::table('jobs')->delete();
        $this->assertSame(self::PROCESSES, $this->together(fn () => app(PasswordResetService::class)->request('clicks@example.test')));
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_one_barcode_is_given_to_one_product(): void
    {
        $user = $this->user();
        $this->assertSame(1, $this->together(fn (int $i) => Product::create([
            'business_id' => $user->business_id, 'name' => "Race {$i}", 'sku' => "RACE-{$i}", 'barcode' => ' 0099 88', 'cost_price' => 1, 'selling_price' => 2,
        ])));
        $this->assertSame(1, Product::where('barcode_key', '009988')->count());
    }

    public function test_cancellations_are_asked_for_and_approved_once(): void
    {
        $product = $this->product('SKU-1008', 50);
        $sale = $this->checkout($product, 4);
        $this->assertSame(1, $this->together(fn () => app(OrderCancellationService::class)->request($sale->id, $this->user(), 'Race')));
        $id = OrderCancellation::where('sale_id', $sale->id)->where('status', 'pending')->sole()->id;

        $this->assertSame(1, $this->together(fn () => app(OrderCancellationService::class)->approve($id, $this->user(), [])));
        $this->assertSame(50.0, $this->stock($product));
        $this->assertSame(1, Refund::where('sale_id', $sale->id)->count());
    }

    public function test_an_approval_is_used_for_one_sale(): void
    {
        $product = $this->product('SKU-1009', 50);
        $cashier = User::where('email', 'piseth@sbs.com')->firstOrFail();
        $token = app(SaleApprovalService::class)->approve($cashier, [
            'email' => 'vanna@sbs.com', 'password' => config('sbs.demo_password'), 'branch_id' => $cashier->branch_id, 'discount_percent' => 20, 'reason' => 'Race',
        ])['token'];
        $this->assertSame(1, $this->together(fn () => app(SaleService::class)->checkout($cashier, [
            'items' => [['product_id' => $product->id, 'qty' => 1]], 'payment_method' => 'cash', 'discount_percent' => 20, 'approval_token' => $token,
        ])));
        $this->assertSame(49.0, $this->stock($product));
    }

    /** 10 pieces at 2.00, then six deliveries of 10 at 3, 4, 5, 6, 7 and 8: (20 + 330) / 70 = 5.00 */
    public function test_the_average_cost_counts_every_delivery(): void
    {
        $product = $this->product('SKU-1010', 10);
        Inventory::where('product_id', $product->id)->where('branch_id', '<>', $this->user()->branch_id)->update(['quantity' => 0]);
        Product::whereKey($product->id)->update(['cost_price' => 2]);
        $supplier = Supplier::firstOrFail()->id;
        $orders = array_map(fn (int $cost) => app(PurchaseService::class)->create($this->user(), [
            'supplier_id' => $supplier, 'branch_id' => $this->user()->branch_id, 'items' => [['product_id' => $product->id, 'qty' => 10, 'cost' => $cost]],
        ])->id, range(3, 8));

        $this->assertSame(self::PROCESSES, $this->together(fn (int $i) => app(PurchaseService::class)->receive($orders[$i], $this->user())));
        $this->assertSame([70.0, '5.0000'], [$this->stock($product), (string) $product->fresh()->cost_price]);
    }

    public function test_one_email_is_sent_by_one_worker(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'mail');
        $this->together(fn () => app(EmailDeliveryService::class)->once('race-1', 'invitation', null, function () use ($file) {
            file_put_contents($file, 'x', FILE_APPEND);
            usleep(200000);
        }));
        $this->assertSame('x', file_get_contents($file));
        $this->assertSame('sent', EmailDelivery::where('operation', 'race-1')->value('status'));
        unlink($file);
    }
}
