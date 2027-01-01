<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Business;
use App\Models\ExchangeRate;
use App\Models\User;
use App\Services\RoleSetupService;
use Exception;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Business, branches, system roles with permission sets,
 * and one demo user per role.
 */
class BusinessSeeder extends Seeder
{
    /**
     * Reset auto-increment counters so primary keys
     * stay deterministic.
     *
     * Supports MySQL and PostgreSQL.
     * Only resets sequences for empty tables.
     */
    protected function resetAutoIncrement(array $tables): void
    {
        foreach ($tables as $table) {
            if (DB::table($table)->exists()) {
                continue;
            }

            $driver = DB::getDriverName();

            // MySQL sequence reset.
            if ($driver === 'mysql') {
                try {
                    DB::statement(
                        "ALTER TABLE `{$table}` AUTO_INCREMENT = 1"
                    );
                } catch (Exception $e) {
                    // Ignore tables without auto-increment keys.
                }

                continue;
            }

            // PostgreSQL sequence reset.
            if ($driver === 'pgsql') {
                // Pivot tables such as permission_role do not have an id column.
                $hasIdColumn = DB::selectOne(
                    "SELECT EXISTS (
                        SELECT 1
                        FROM information_schema.columns
                        WHERE table_schema = current_schema()
                          AND table_name = ?
                          AND column_name = 'id'
                    ) AS has_id",
                    [$table]
                );

                if (! $hasIdColumn || ! $hasIdColumn->has_id) {
                    continue;
                }

                $result = DB::selectOne(
                    "SELECT pg_get_serial_sequence(?, 'id') AS sequence",
                    [$table]
                );

                if ($result && $result->sequence) {
                    DB::selectOne(
                        'SELECT setval(?::regclass, 1, false)',
                        [$result->sequence]
                    );
                }
            }
        }
    }

    /**
     * Seed business data, branches, roles and users.
     */
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Demo accounts are only for the local and testing environments. Use "php artisan sbs:create-owner".');
        }

        // Reset empty tables before seeding.
        $this->resetAutoIncrement([
            'businesses',
            'branches',
            'roles',
            'permission_role',
            'users',
            'categories',
            'brands',
            'suppliers',
            'customers',
            'products',
            'inventory',
            'sales',
            'sale_items',
            'payments',
            'purchases',
            'purchase_items',
            'expenses',
            'notifications',
        ]);

        // Create business.
        $business = Business::firstOrCreate(
            ['name' => 'Angkor Mart'],
            [
                'subtitle' => 'Smart Business System',
                'email' => 'hello@angkormart.com',
                'phone' => '855 23 900 100',
                'address' => 'St. 63, BKK1, Phnom Penh, Cambodia',
                'currency' => 'USD',
                'exchange_rate' => 4047,
                'tax_rate' => 10,
                'receipt_footer' => 'Thank you for shopping with us!',
                'notification_settings' => [
                    'notify_low_stock' => true,
                    'notify_orders' => true,
                    'notify_reports' => false,
                ],
            ]
        );

        // Create exchange rate.
        ExchangeRate::firstOrCreate(
            [
                'business_id' => $business->id,
                'from_currency' => 'USD',
                'to_currency' => 'KHR',
                'effective_date' => now()->toDateString(),
            ],
            ['rate' => 4047]
        );

        // Create Phnom Penh branch.
        $pp = Branch::firstOrCreate(
            [
                'business_id' => $business->id,
                'code' => 'PP-01',
            ],
            [
                'name' => 'Phnom Penh Main',
                'address' => 'St. 63, BKK1, Phnom Penh',
                'phone' => '855 23 111 222',
                'manager' => 'Vanna Ly',
            ]
        );

        // Create Siem Reap branch.
        $sr = Branch::firstOrCreate(
            [
                'business_id' => $business->id,
                'code' => 'SR-01',
            ],
            [
                'name' => 'Siem Reap',
                'address' => 'Sivatha Blvd, Siem Reap',
                'phone' => '855 63 333 444',
                'manager' => 'Malis Nguon',
            ]
        );

        $models = app(RoleSetupService::class)->createFor($business);

        // Demo users.
        $users = [
            ['Sokha Chan', 'sokha@sbs.com', 'super_admin', $pp],
            ['Dara Kim', 'dara@sbs.com', 'admin', $pp],
            ['Vanna Ly', 'vanna@sbs.com', 'manager', $pp],
            ['Sreyneang Heng', 'sreyneang@sbs.com', 'accountant', $pp],
            ['Piseth Meas', 'piseth@sbs.com', 'sales', $pp],
            ['Bopha Pich', 'bopha@sbs.com', 'inventory', $sr],
            ['Rithy Ouk', 'rithy@sbs.com', 'sales', $sr],
            ['Malis Nguon', 'malis@sbs.com', 'manager', $sr],
        ];

        foreach ($users as [$name, $email, $slug, $branch]) {
            // Existing users keep their password and role.
            User::firstOrCreate(
                ['email' => $email],
                [
                    'name' => $name,
                    'password' => config('sbs.demo_password'),
                    'business_id' => $business->id,
                    'branch_id' => $branch->id,
                    'role_id' => $models[$slug]->id,
                    'status' => 'active',
                ]
            );
        }
    }
}
