<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\ReportService;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReportTenantCacheIsolationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /**
     * Create an isolated business ("tenant") with its own branch, role,
     * user and — optionally — one sale + payment + expense.
     *
     * @return array{business: Business, user: User, branch: Branch}
     */
    private function makeTenant(string $code, float $revenue, float $expenseAmount, bool $withData = true): array
    {
        $business = Business::create([
            'name' => "{$code} Business",
            'currency' => 'USD',
            'exchange_rate' => 1,
            'tax_rate' => 0,
        ]);

        $branch = Branch::withoutGlobalScopes()->create([
            'business_id' => $business->id,
            'name' => "{$code} Main",
            'code' => $code,
            'status' => 'active',
        ]);

        $role = Role::create([
            'business_id' => $business->id,
            'name' => 'Reports User',
            'slug' => 'reports_user',
            'is_system' => false,
        ]);
        $role->permissions()->sync(Permission::whereIn('name', ['reports.view', 'branches.all', 'products.cost'])->pluck('id'));

        $user = User::create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'role_id' => $role->id,
            'name' => "{$code} User",
            'email' => strtolower($code).'@tenant-test.local',
            'password' => 'password123',
            'status' => 'active',
        ]);

        if ($withData) {
            $customer = Customer::withoutGlobalScopes()->create([
                'business_id' => $business->id,
                'name' => "{$code} Customer",
                'status' => 'active',
            ]);

            $sale = Sale::withoutGlobalScopes()->create([
                'business_id' => $business->id,
                'branch_id' => $branch->id,
                'customer_id' => $customer->id,
                'user_id' => $user->id,
                'number' => "ORD-{$code}-1",
                'mode' => 'standard',
                'subtotal' => $revenue,
                'discount' => 0,
                'discount_percent' => 0,
                'tax' => 0,
                'tax_rate' => 0,
                'total' => $revenue,
                'currency' => 'USD',
                'exchange_rate' => 1,
                'total_in_currency' => $revenue,
                'status' => 'completed',
                'payment_status' => 'paid',
            ]);

            SaleItem::create([
                'sale_id' => $sale->id,
                'product_id' => null,
                'name' => "{$code} Item",
                'sku' => "SKU-{$code}",
                'quantity' => 1,
                'unit_price' => $revenue,
                'unit_cost' => 0,
                'line_total' => $revenue,
            ]);

            Payment::withoutGlobalScopes()->create([
                'business_id' => $business->id,
                'payable_type' => Sale::class,
                'payable_id' => $sale->id,
                'user_id' => $user->id,
                'method' => 'cash',
                'amount' => $revenue,
                'received' => $revenue,
                'change_given' => 0,
                'currency' => 'USD',
                'exchange_rate' => 1,
                'status' => 'paid',
                'paid_at' => now(),
            ]);

            Expense::withoutGlobalScopes()->create([
                'business_id' => $business->id,
                'branch_id' => $branch->id,
                'user_id' => $user->id,
                'reference' => "EXP-{$code}-1",
                'category' => "{$code}-Only",
                'amount' => $expenseAmount,
                'currency' => 'USD',
                'exchange_rate' => 1,
                'payment_method' => 'cash',
                'date' => now()->toDateString(),
                'status' => 'approved',
            ]);
        }

        return ['business' => $business, 'user' => $user, 'branch' => $branch];
    }

    private function assertTenantReport(array $tenant, string $code, float $revenue, float $expenseAmount): void
    {
        $response = $this->getJson('/api/v1/reports/overview?range=last30');
        $response->assertOk()->assertJsonPath('success', true);

        $data = $response->json('data');
        $this->assertEqualsWithDelta($revenue, (float) $data['sales']['revenue'], 0.01, "{$code} revenue");
        $this->assertSame(1, (int) $data['sales']['orders'], "{$code} orders");
        $this->assertEqualsWithDelta($expenseAmount, (float) $data['expenses']['total'], 0.01, "{$code} expenses");
        $this->assertSame(
            ["{$code}-Only"],
            collect($data['expenses']['list'])->pluck('category')->all(),
            "{$code} expense list must contain only its own expenses"
        );
        $this->assertSame(
            ["{$code} Customer"],
            collect($data['sales']['topCustomers'])->pluck('name')->all(),
            "{$code} top customers must belong to {$code}"
        );
        $paymentTotal = collect($data['payments'])->sum(fn ($p) => (float) $p['amount']);
        $this->assertEqualsWithDelta($revenue, $paymentTotal, 0.01, "{$code} payments total");
    }

    public function test_cache_isolation_when_business_a_requests_first(): void
    {
        $alpha = $this->makeTenant('ALPHA', 1000, 111);
        $beta = $this->makeTenant('BETA', 2000, 222);

        Sanctum::actingAs($alpha['user']);
        $this->assertTenantReport($alpha, 'ALPHA', 1000, 111);

        Sanctum::actingAs($beta['user']);
        $this->assertTenantReport($beta, 'BETA', 2000, 222);
    }

    public function test_cache_isolation_when_business_b_requests_first(): void
    {
        $alpha = $this->makeTenant('ALPHA', 1000, 111);
        $beta = $this->makeTenant('BETA', 2000, 222);

        Sanctum::actingAs($beta['user']);
        $this->assertTenantReport($beta, 'BETA', 2000, 222);

        Sanctum::actingAs($alpha['user']);
        $this->assertTenantReport($alpha, 'ALPHA', 1000, 111);
    }

    public function test_empty_business_receives_no_other_tenant_data(): void
    {
        $alpha = $this->makeTenant('ALPHA', 1000, 111);
        $gamma = $this->makeTenant('GAMMA', 0, 0, false);

        Sanctum::actingAs($alpha['user']);
        $this->assertTenantReport($alpha, 'ALPHA', 1000, 111);

        Sanctum::actingAs($gamma['user']);
        $data = $this->getJson('/api/v1/reports/overview?range=last30')
            ->assertOk()
            ->json('data');

        $this->assertEqualsWithDelta(0, (float) $data['sales']['revenue'], 0.01);
        $this->assertSame(0, (int) $data['sales']['orders']);
        $this->assertEqualsWithDelta(0, (float) $data['profit']['netProfit'], 0.01);
        $this->assertEqualsWithDelta(0, (float) $data['expenses']['total'], 0.01);
        $this->assertSame([], $data['expenses']['list']);
        $this->assertSame([], $data['sales']['topCustomers']);
        $this->assertEqualsWithDelta(0, (float) $data['inventory']['totalUnits'], 0.01);
    }

    public function test_same_business_report_is_still_cached(): void
    {
        $alpha = $this->makeTenant('ALPHA', 1000, 111);

        Sanctum::actingAs($alpha['user']);
        $this->assertTenantReport($alpha, 'ALPHA', 1000, 111);

        $key = "reports:overview:{$alpha['business']->id}:last30::";
        $this->assertTrue(Cache::has($key), 'Report must be cached under the tenant-scoped key');

        // A new sale after caching must not appear until the TTL expires,
        // proving the second response is served from cache.
        Sale::withoutGlobalScopes()->create([
            'business_id' => $alpha['business']->id,
            'branch_id' => $alpha['branch']->id,
            'user_id' => $alpha['user']->id,
            'number' => 'ORD-ALPHA-2',
            'mode' => 'standard',
            'subtotal' => 500,
            'discount' => 0,
            'discount_percent' => 0,
            'tax' => 0,
            'tax_rate' => 0,
            'total' => 500,
            'currency' => 'USD',
            'exchange_rate' => 1,
            'total_in_currency' => 500,
            'status' => 'completed',
            'payment_status' => 'paid',
        ]);

        $this->assertTenantReport($alpha, 'ALPHA', 1000, 111);
    }

    public function test_service_applies_explicit_business_id(): void
    {
        $alpha = $this->makeTenant('ALPHA', 1000, 111);
        $beta = $this->makeTenant('BETA', 2000, 222);

        // Authenticated as ALPHA, but the explicit business_id must govern
        // every query — never another tenant's data, and never all tenants.
        Sanctum::actingAs($alpha['user']);

        $service = app(ReportService::class);

        $betaReport = $service->overview($beta['business']->id, 'last30', null, null);
        $this->assertEqualsWithDelta(2000, (float) $betaReport['sales']['revenue'], 0.01);
        $this->assertEqualsWithDelta(222, (float) $betaReport['expenses']['total'], 0.01);
        $this->assertSame(['BETA-Only'], collect($betaReport['expenses']['list'])->pluck('category')->all());

        $alphaReport = $service->overview($alpha['business']->id, 'last30', null, null);
        $this->assertEqualsWithDelta(1000, (float) $alphaReport['sales']['revenue'], 0.01);
        $this->assertEqualsWithDelta(111, (float) $alphaReport['expenses']['total'], 0.01);
    }
}
