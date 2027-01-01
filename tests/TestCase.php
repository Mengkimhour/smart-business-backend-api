<?php

namespace Tests;

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Sanctum\Sanctum;
use Tests\Seeders\BaseTestSeeder;
use Tests\Seeders\DemoTestSeeder;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function createApplication()
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        // The tests delete every table. With a cached config they would do that in the real database.
        $database = (string) $app['config']->get('database.connections.'.$app['config']->get('database.default').'.database');
        if ($app->configurationIsCached() || ! $app->environment('testing') || ! str_contains($database, 'test')) {
            throw new \RuntimeException("The tests were stopped to protect the database \"{$database}\". Run \"php artisan config:clear\" and use a database with \"test\" in its name.");
        }

        return $app;
    }

    /** The seed data that is in the test database now. */
    private static ?string $seededWith = null;

    /**
     * The test database is created and seeded once, before the first test.
     * Every test then runs in a transaction that is rolled back, so each test
     * starts with the same data. This is much faster than seeding every time.
     */
    protected function beforeRefreshingDatabase()
    {
        if (self::$seededWith !== $this->seeder()) {
            RefreshDatabaseState::$migrated = false;
            self::$seededWith = $this->seeder();
        }
    }

    protected function seeder()
    {
        return $this->shouldSeedDemoData() ? DemoTestSeeder::class : BaseTestSeeder::class;
    }

    protected function shouldSeedDemoData(): bool
    {
        return true;
    }

    protected function actingAsRole(string $email = 'sokha@sbs.com'): User
    {
        $user = User::where('email', $email)->firstOrFail();

        Sanctum::actingAs($user, ['*']);

        return $user;
    }
}
