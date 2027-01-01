<?php

namespace Tests\Seeders;

use Database\Seeders\BusinessSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Seeder;

/** Business, roles and users only. */
class BaseTestSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([PermissionSeeder::class, BusinessSeeder::class], true);
    }
}
