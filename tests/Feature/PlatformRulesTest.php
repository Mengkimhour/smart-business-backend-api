<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Business;
use App\Models\Category;
use App\Models\Notification;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Notifications\WeeklySummary;
use Database\Seeders\BusinessSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification as Mailer;
use Illuminate\Support\Facades\Storage;
use Laravel\Socialite\Facades\Socialite;
use Tests\Support\SmallShop;
use Tests\TestCase;

/** ISSUE-015, 026, 028, 029, 036, 037, 041, 045, 047, 050, 057, 065 and the console commands. */
class PlatformRulesTest extends TestCase
{
    use SmallShop;

    /** A real 1x1 PNG. */
    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        $this->openShop();
        $this->as('super_admin');
        config(['app.frontend_url' => 'https://shop.example']);
    }

    public function test_the_reset_email_opens_the_page_of_the_web_app(): void
    {
        Mailer::fake();
        $user = $this->staff['sales'];
        $this->postJson('/api/v1/auth/forgot-password', ['email' => strtoupper($user->email)])->assertOk();
        Mailer::assertNothingSent();
        $this->artisan('queue:work', ['--queue' => 'emails', '--stop-when-empty' => true]);

        Mailer::assertSentTo($user, ResetPassword::class, function ($mail) use ($user) {
            $url = $mail->toMail($user)->actionUrl;
            $this->assertSame('https://shop.example/#/reset-password?token='.$mail->token.'&email='.urlencode($user->email), $url);
            $this->postJson('/api/v1/auth/reset-password', ['token' => $mail->token, 'email' => $user->email,
                'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass'])->assertOk();

            return true;
        });
        $this->get('/api/v1/password/reset/abc?email=a%40b.c')->assertRedirect('https://shop.example/#/reset-password?token=abc&email=a%40b.c');
    }

    public function test_google_errors_show_no_technical_details(): void
    {
        config(['services.google.client_id' => 'x', 'services.google.client_secret' => 'y', 'services.google.redirect' => 'z']);
        Socialite::shouldReceive('driver')->andThrow(new \RuntimeException('SQLSTATE secret-host'));
        $this->getJson('/api/v1/auth/google/redirect')->assertStatus(500)->assertDontSee('secret-host');
        $location = $this->get('/api/v1/auth/google/redirect', ['Accept' => 'text/html'])->headers->get('Location');
        $this->assertSame('https://shop.example/#/login?error=google_unavailable', $location);

        config(['services.google.client_id' => null]);
        $this->get('/api/v1/auth/google/redirect', ['Accept' => 'text/html'])->assertRedirect('https://shop.example/#/login?error=google_not_configured');
        $this->get('/api/v1/auth/google/callback?state=wrong', ['Accept' => 'text/html'])->assertRedirect('https://shop.example/#/login?error=google_expired');
    }

    public function test_php_files_start_with_the_php_tag(): void
    {
        // ISSUE-025: a hidden character before <?php breaks the status code and the headers of every answer
        foreach (['app', 'bootstrap', 'config', 'database', 'public', 'routes', 'tests'] as $folder) {
            foreach (File::allFiles(base_path($folder)) as $file) {
                if ($file->getExtension() === 'php') {
                    $this->assertStringStartsWith('<?php', $file->getContents(), $file->getPathname());
                }
            }
        }
    }

    public function test_the_configuration_can_be_cached(): void
    {
        $values = config()->all();
        array_walk_recursive($values, fn ($value, $key) => $this->assertFalse(is_object($value) && ! $value instanceof \UnitEnum, "The config value \"{$key}\" stops php artisan config:cache."));
    }

    public function test_search_ignores_upper_and_lower_case_everywhere(): void
    {
        $this->customer('Sok DARA');
        foreach (['customers?search=dara', 'customers?search=DARA', 'users?search=SALES%40small', 'roles?search=cashier', 'branches?search=branch%20a'] as $path) {
            $this->getJson("/api/v1/{$path}")->assertOk()->assertJsonPath('meta.total', 1);
        }
        $this->getJson('/api/v1/search?q=aPPl')->assertOk()->assertJsonPath('data.products.0.name', 'Apple');
        $number = $this->sell(['APPLE' => 1])->number;
        $this->getJson('/api/v1/orders?search='.strtolower($number))->assertJsonPath('meta.total', 1);
    }

    public function test_every_sortable_column_works_in_both_directions(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class); // many requests on purpose
        $customers = [$this->customer('B'), $this->customer('A')];
        $this->sell(['APPLE' => 2], ['customer_id' => $customers[0]->id]);
        $columns = [
            'products' => ['name', 'sku', 'barcode', 'cost_price', 'selling_price', 'wholesale_price', 'reorder_level', 'stock', 'category_name', 'brand_name', 'supplier_name', 'status', 'created_at'],
            'categories' => ['name', 'products_count', 'status', 'created_at'],
            'brands' => ['name', 'products_count', 'status'], 'suppliers' => ['name', 'products_count', 'status'],
            'customers' => ['name', 'type', 'orders_count', 'total_spent', 'last_order_at', 'status', 'created_at'],
            'branches' => ['name', 'code', 'manager', 'users_count', 'status'],
            'expenses' => ['date', 'reference', 'amount', 'category', 'payment_method', 'status'],
            'users' => ['name', 'email', 'role_name', 'branch_name', 'status', 'last_active_at', 'created_at'],
            'roles' => ['name', 'users_count'],
            'orders' => ['number', 'total', 'status', 'created_at'],
            'purchases' => ['number', 'total', 'status', 'payment_status', 'created_at', 'expected_at'],
            'inventory/movements' => ['created_at', 'type', 'quantity'],
        ];

        foreach ($columns as $resource => $names) {
            foreach ($names as $name) {
                foreach (['asc', 'desc'] as $direction) {
                    $this->getJson("/api/v1/{$resource}?sort_by={$name}&sort_dir={$direction}")->assertOk();
                }
            }
        }

        $names = fn (string $query) => collect($this->getJson("/api/v1/{$query}")->json('data'))->pluck('name')->all();
        $this->assertSame(['Bread', 'Apple'], $names('products?sort_by=stock&sort_dir=desc'));
        $this->assertSame(['Apple', 'Bread'], $names('products?sort_by=stock&sort_dir=asc'));
        $this->assertSame(['B', 'A'], $names('customers?sort_by=total_spent&sort_dir=desc'));
        $this->getJson('/api/v1/products?sort_by=id;drop%20table%20users')->assertOk();

        // The number column of every table
        $this->sell(['APPLE' => 1]);
        $this->sell(['APPLE' => 1]);
        foreach (array_diff(array_keys($columns), ['inventory/movements']) as $resource) {
            foreach (['asc' => SORT_ASC, 'desc' => SORT_DESC] as $direction => $order) {
                $ids = collect($this->getJson("/api/v1/{$resource}?sort_by=id&sort_dir={$direction}")->assertOk()->json('data'))->pluck('id')->all();
                $sorted = $ids;
                array_multisort($sorted, $order);
                $this->assertSame($sorted, $ids, "{$resource} {$direction}");
            }
        }
    }

    public function test_notifications_are_read_per_user(): void
    {
        $shared = Notification::create(['business_id' => $this->shop->id, 'type' => 'info', 'title' => 'Hello', 'message' => 'x', 'link' => '/']);
        Notification::create(['business_id' => $this->shop->id, 'type' => 'info', 'title' => 'Two', 'message' => 'x', 'link' => '/']);
        $unread = fn () => collect($this->getJson('/api/v1/notifications')->assertOk()->json('data'))->where('read', false)->count();

        $this->as('sales');
        $this->postJson('/api/v1/notifications/read', ['ids' => [$shared->id]])->assertOk();
        $this->assertSame(1, $unread());
        $this->postJson('/api/v1/notifications/read', ['all' => true])->assertOk();
        $this->assertSame(0, $unread());

        $this->as('manager');
        $this->assertSame(2, $unread(), 'another user has not read them');
        $this->actingAsRole('sokha@sbs.com');
        $this->postJson('/api/v1/notifications/read', ['ids' => [$shared->id]])->assertOk();
        $this->assertSame(1, DB::table('notification_reads')->where('notification_id', $shared->id)->count());
    }

    public function test_low_stock_settings_are_used(): void
    {
        $this->sell(['APPLE' => 96]); // 4 left, level 5
        $this->sell(['APPLE' => 1]);  // still low: no second notification
        $this->assertSame(1, Notification::where('title', 'Low stock: Apple')->count());
        $this->sell(['APPLE' => 3]);
        $this->assertSame(1, Notification::where('title', 'Out of stock: Apple')->count());
        $this->assertSame(3, Notification::where('title', 'like', 'New order%')->count());

        $this->putJson('/api/v1/settings', ['notify_low_stock' => false, 'notify_orders' => false, 'low_stock_threshold' => 9])->assertOk();
        $this->sell(['BREAD' => 100]);
        $this->assertSame(0, Notification::where('title', 'like', '%Bread')->count());
        $this->assertSame(3, Notification::where('title', 'like', 'New order%')->count());

        $this->postJson('/api/v1/products', ['name' => 'New', 'sku' => 'NEW', 'cost_price' => 1, 'selling_price' => 2])
            ->assertCreated()->assertJsonPath('data.reorder_level', 9);
    }

    public function test_weekly_report_is_sent_only_when_it_is_switched_on(): void
    {
        Mailer::fake();
        $this->artisan('reports:weekly-summary')->assertSuccessful();
        Mailer::assertNothingSent();

        $this->shop->update(['notification_settings' => ['notify_reports' => true]]);
        $this->artisan('reports:weekly-summary')->assertSuccessful();
        Mailer::assertSentTo([$this->staff['super_admin'], $this->staff['admin']], WeeklySummary::class);
        Mailer::assertNotSentTo($this->staff['sales'], WeeklySummary::class);
    }

    public function test_the_sign_in_page_does_not_show_one_of_several_businesses(): void
    {
        Cache::flush();
        $this->getJson('/api/v1/settings/public')->assertOk()->assertJsonPath('data.business_name', null);

        Cache::flush();
        // A business with sales cannot be deleted. In this test the other ones are only hidden.
        Business::addGlobalScope('only-this-shop', fn ($q) => $q->whereKey($this->shop->id));

        try {
            $this->getJson('/api/v1/settings/public')->assertOk()->assertJsonPath('data.business_name', 'Small Shop');
        } finally {
            Business::clearBootedModels();
        }
    }

    public function test_images_are_saved_as_files(): void
    {
        Storage::fake('public');
        $data = ['name' => 'Photo', 'sku' => 'PHOTO', 'cost_price' => 1, 'selling_price' => 2];
        $product = $this->postJson('/api/v1/products', $data + ['image' => self::PNG])->assertCreated()->json('data');

        $path = Product::whereKey($product['id'])->toBase()->value('image');
        $this->assertStringStartsWith("images/{$this->shop->id}/", $path);
        Storage::disk('public')->assertExists($path);
        $this->assertStringEndsWith($path, $product['image']);

        // Saving the form again keeps the same file.
        $this->putJson("/api/v1/products/{$product['id']}", $data + ['image' => $product['image']])->assertOk();
        $this->assertSame($path, Product::whereKey($product['id'])->toBase()->value('image'));

        foreach (['data:image/svg+xml;base64,'.base64_encode('<svg onload="x"/>'), 'data:image/png;base64,'.base64_encode('no image'), 'javascript:alert(1)'] as $bad) {
            $this->putJson("/api/v1/products/{$product['id']}", $data + ['image' => $bad])->assertStatus(422)->assertJsonValidationErrors('image');
        }
        $this->putJson('/api/v1/auth/profile', ['avatar' => self::PNG])->assertOk();
        $this->assertStringNotContainsString('base64', $this->getJson('/api/v1/auth/me')->json('data.avatar'));
    }

    public function test_old_images_can_be_moved_to_files(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        DB::table('products')->where('id', $this->apple->id)->update(['image' => self::PNG]);
        $brand = Brand::create(['business_id' => $this->shop->id, 'name' => 'Broken']);
        DB::table('brands')->where('id', $brand->id)->update(['logo' => 'data:image/png;base64,AAAA']);
        $raw = fn () => DB::table('products')->where('id', $this->apple->id)->value('image');

        $this->artisan('images:migrate --dry-run');
        $this->assertSame(self::PNG, $raw());
        $this->artisan('images:migrate')->assertFailed(); // the broken one is reported and kept
        Storage::disk('public')->assertExists($raw());
        $this->assertCount(1, Storage::disk('local')->allFiles('image-backup'));
        $this->assertSame('data:image/png;base64,AAAA', DB::table('brands')->where('id', $brand->id)->value('logo'));
    }

    public function test_the_owner_command_creates_a_business_without_a_default_password(): void
    {
        $run = fn (string $password) => $this->artisan('sbs:create-owner', ['--business' => 'Real Shop', '--name' => 'Owner', '--email' => 'Owner@Real.shop'])
            ->expectsQuestion('Password of the owner', $password)->expectsQuestion('Repeat the password', $password);
        $run('short')->assertFailed();
        $run('long-password')->assertSuccessful();

        $owner = User::where('email', 'owner@real.shop')->firstOrFail();
        $this->assertSame(['*'], $owner->permissionNames());
        $this->assertNotNull($owner->branch_id);
        $this->postJson('/api/v1/auth/login', ['email' => 'owner@real.shop', 'password' => 'long-password'])->assertOk();
        $run('long-password')->assertFailed();
    }

    public function test_demo_accounts_are_never_created_in_production(): void
    {
        $this->app['env'] = 'production';
        try {
            $this->expectException(\RuntimeException::class);
            (new BusinessSeeder)->run();
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_running_the_demo_seeder_again_keeps_passwords_and_roles(): void
    {
        $user = User::where('email', 'piseth@sbs.com')->firstOrFail();
        $user->update(['password' => 'my-own-password']);
        $user->role->permissions()->sync([]);
        $this->app['auth']->forgetGuards();
        $this->seed(BusinessSeeder::class);
        $this->assertTrue(Hash::check('my-own-password', $user->fresh()->password));
        $this->assertSame(0, $user->role->permissions()->count());
    }

    public function test_reconciliation_finds_old_problems_and_changes_nothing(): void
    {
        $sale = $this->sell(['APPLE' => 1]);
        DB::table('sales')->where('id', $sale->id)->update(['mode' => 'refund', 'payment_status' => 'refunded']);
        DB::table('payments')->insert(['business_id' => $this->shop->id, 'payable_type' => Sale::class, 'payable_id' => 999999, 'method' => 'cash', 'amount' => 1, 'currency' => 'USD', 'exchange_rate' => 1, 'created_at' => now()]);
        DB::table('users')->where('id', $this->staff['sales']->id)->update(['role_id' => null]);
        $count = fn () => [DB::table('sales')->count(), DB::table('payments')->count(), DB::table('inventory_movements')->count()];
        $before = $count();

        Artisan::call('data:reconcile', ['--business' => $this->shop->id, '--json' => true]);
        $result = json_decode(Artisan::output(), true);
        foreach (['refund_mode_sales', 'reopened_orders', 'orphan_payments', 'users_without_role'] as $check) {
            $this->assertSame(1, $result[$check]['count'], $check);
        }
        $this->assertSame(0, $result['stock_restored_twice']['count']);
        $this->assertSame($before, $count());
    }

    public function test_category_lists_belong_to_the_business(): void
    {
        Category::create(['business_id' => $this->shop->id, 'name' => 'Fruit']);
        $this->getJson('/api/v1/categories')->assertOk()->assertJsonPath('meta.total', 1);
    }
}
