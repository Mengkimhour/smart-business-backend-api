<?php

namespace Tests\Feature;

use App\Models\Business;
use Database\Seeders\Add100ProductsSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class DemoDataTest extends TestCase
{
    private const DIFFERENT = 'SELECT v.id FROM inventory v WHERE v.quantity <>
        (SELECT COALESCE(SUM(m.quantity), 0) FROM inventory_movements m WHERE m.product_id = v.product_id AND m.branch_id = v.branch_id)';

    private function counts(): array
    {
        return array_map(fn ($table) => DB::table($table)->count(), ['products', 'inventory', 'inventory_movements', 'sales', 'purchases', 'customers', 'users']);
    }

    public function test_demo_stock_is_the_sum_of_its_movements_and_seeding_again_changes_nothing(): void
    {
        Business::withoutGlobalScopes()->firstOrFail();
        $this->seed(DatabaseSeeder::class);

        $this->assertSame([], DB::select(self::DIFFERENT));
        $this->assertSame(0, DB::table('inventory_movements')->where('quantity_after', '<', 0)->count());
        $this->assertGreaterThan(100, DB::table('inventory_movements')->where('reason', 'Opening stock')->count());
        $this->assertSame(0, DB::table('inventory as v')->where('quantity', '>', 0)->whereNotExists(
            fn ($q) => $q->from('inventory_movements as m')->whereColumn('m.product_id', 'v.product_id')->where('reason', 'Opening stock'))->count());

        $before = $this->counts();
        $this->seed(DatabaseSeeder::class);
        $this->assertSame($before, $this->counts());

    }

    public function test_demo_stock_is_a_full_history(): void
    {
        $this->seed(DatabaseSeeder::class);
        foreach (['Sale', 'Order cancelled', 'Purchase received'] as $reason) {
            $this->assertDatabaseHas('inventory_movements', ['reason' => $reason]);
        }
        $this->assertSame(0, DB::table('inventory_movements')->whereNull('unit_cost')->count());
    }

    public function test_demo_data_is_refused_on_a_real_server(): void
    {
        $before = $this->counts();
        $this->app['env'] = 'production';

        foreach ([DemoDataSeeder::class, Add100ProductsSeeder::class] as $seeder) {
            try {
                app($seeder)->run();
                $this->fail("{$seeder} ran in production.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('only for the local and testing', $e->getMessage());
            }
        }
        $this->assertSame($before, $this->counts());
    }
}
