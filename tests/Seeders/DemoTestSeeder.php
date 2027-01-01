<?php

namespace Tests\Seeders;

use Database\Seeders\DemoDataSeeder;

/** Business, roles, users, products and 60 days of sales. */
class DemoTestSeeder extends BaseTestSeeder
{
    public function run(): void
    {
        parent::run();
        $this->call(DemoDataSeeder::class, true);
    }
}
