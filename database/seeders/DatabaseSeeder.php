<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Permissions and currencies are needed everywhere.
        $this->call(PermissionSeeder::class);

        // Demo business, demo users and demo products: never on a real server.
        if (app()->environment('local', 'testing')) {
            $this->call([BusinessSeeder::class, DemoDataSeeder::class, Add100ProductsSeeder::class]);
        } else {
            $this->command?->info('No demo data was created. Run "php artisan sbs:create-owner" to create your business.');
        }
    }
}
