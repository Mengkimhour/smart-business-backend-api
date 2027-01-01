<?php

namespace Tests\Feature;

use Database\Migrations\Support\ReviewedByMigrationSupport;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\MySqlGrammar;
use Illuminate\Database\Schema\Grammars\PostgresGrammar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../database/migrations/Support/ReviewedByMigrationSupport.php';

class ReviewedByMigrationTest extends TestCase
{
    private $app;

    private $previousFacadeApplication;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $this->app = require __DIR__.'/../../bootstrap/app.php';
        $this->app->make(Kernel::class)->bootstrap();
        $this->app['config']->set('database.default', 'sqlite');
        $this->app['config']->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);

        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
        });

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->string('reviewed_by')->nullable();
        });
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        DB::purge('sqlite');
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacadeApplication);
        // The application of this test set its own handlers.
        restore_error_handler();
        restore_exception_handler();

        parent::tearDown();
    }

    public function test_valid_ids_are_accepted_and_empty_values_can_be_normalized(): void
    {
        DB::table('users')->insert(['id' => 7]);
        DB::table('payments')->insert([
            ['id' => 1, 'reviewed_by' => '7'],
            ['id' => 2, 'reviewed_by' => ''],
            ['id' => 3, 'reviewed_by' => '0007'],
        ]);

        ReviewedByMigrationSupport::validateReviewerValues('sqlite');
        ReviewedByMigrationSupport::normalizeEmptyValues();

        $this->assertSame('7', (string) DB::table('payments')->where('id', 1)->value('reviewed_by'));
        $this->assertNull(DB::table('payments')->where('id', 2)->value('reviewed_by'));
        $this->assertSame('0007', DB::table('payments')->where('id', 3)->value('reviewed_by'));
    }

    public function test_malformed_values_fail_before_any_normalization(): void
    {
        DB::table('users')->insert(['id' => 7]);
        DB::table('payments')->insert([
            ['id' => 1, 'reviewed_by' => 'not-a-user-id'],
            ['id' => 2, 'reviewed_by' => ''],
        ]);

        try {
            ReviewedByMigrationSupport::up();
            $this->fail('Expected malformed reviewer data to abort validation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('malformed reviewer value', $exception->getMessage());
        }

        $this->assertSame('not-a-user-id', DB::table('payments')->where('id', 1)->value('reviewed_by'));
        $this->assertSame('', DB::table('payments')->where('id', 2)->value('reviewed_by'));
    }

    public function test_whitespace_only_reviewer_values_are_rejected_without_modification(): void
    {
        DB::table('payments')->insert(['id' => 1, 'reviewed_by' => " \t "]);

        try {
            ReviewedByMigrationSupport::up();
            $this->fail('Expected whitespace-only reviewer data to abort validation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('malformed reviewer value', $exception->getMessage());
        }

        $this->assertSame(" \t ", DB::table('payments')->where('id', 1)->value('reviewed_by'));
    }

    public function test_reviewer_ids_over_platform_limits_are_rejected_without_numeric_coercion(): void
    {
        $oversizedIds = [
            'pgsql' => '9223372036854775808',
            'mysql' => '18446744073709551616',
        ];

        foreach ($oversizedIds as $driver => $reviewerId) {
            DB::table('payments')->delete();
            DB::table('payments')->insert(['id' => 1, 'reviewed_by' => $reviewerId]);

            try {
                ReviewedByMigrationSupport::validateReviewerValues($driver);
                $this->fail("Expected the [$driver] reviewer ID overflow to fail validation.");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('malformed reviewer value', $exception->getMessage());
            }

            $this->assertSame($reviewerId, DB::table('payments')->where('id', 1)->value('reviewed_by'));
        }
    }

    public function test_orphan_ids_fail_validation(): void
    {
        DB::table('payments')->insert(['id' => 1, 'reviewed_by' => '99']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('without a matching user');

        ReviewedByMigrationSupport::up();
    }

    public function test_foreign_key_name_collision_with_an_index_fails_before_conversion(): void
    {
        DB::table('users')->insert(['id' => 7]);
        DB::table('payments')->insert(['id' => 1, 'reviewed_by' => '7']);
        Schema::table('payments', function (Blueprint $table): void {
            $table->index('reviewed_by', 'payments_reviewed_by_foreign');
        });

        try {
            ReviewedByMigrationSupport::up();
            $this->fail('Expected the foreign-key name collision to abort the migration.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('already used by an index', $exception->getMessage());
        }

        $column = collect(Schema::getColumns('payments'))
            ->first(static fn (array $column): bool => $column['name'] === 'reviewed_by');

        $this->assertSame('varchar', $column['type_name']);
        $this->assertSame('7', DB::table('payments')->where('id', 1)->value('reviewed_by'));
    }

    public function test_follow_up_is_safe_when_the_original_migration_already_created_the_target_schema(): void
    {
        Schema::drop('payments');

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->foreign('reviewed_by', 'payments_reviewed_by_foreign')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });

        DB::table('users')->insert(['id' => 7]);
        DB::table('payments')->insert(['id' => 1, 'reviewed_by' => 7]);

        $migration = require __DIR__.'/../../database/migrations/2026_12_27_000001_reconcile_payments_reviewed_by_foreign_key.php';
        $migration->up();

        $this->assertCount(1, Schema::getForeignKeys('payments'));
        $this->assertSame('set null', Schema::getForeignKeys('payments')[0]['on_delete']);

        DB::table('users')->where('id', 7)->delete();

        $this->assertNull(DB::table('payments')->where('id', 1)->value('reviewed_by'));
    }

    public function test_unexpected_foreign_key_state_fails_closed(): void
    {
        Schema::drop('payments');

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->foreign('reviewed_by', 'payments_reviewed_by_foreign')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not reference users.id with ON DELETE SET NULL');

        ReviewedByMigrationSupport::up();
    }

    public function test_follow_up_rollback_fails_with_forward_only_guidance(): void
    {
        $migration = require __DIR__.'/../../database/migrations/2026_12_27_000001_reconcile_payments_reviewed_by_foreign_key.php';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/forward-only.*separately reviewed corrective migration/');

        $migration->down();
    }

    public function test_target_column_and_foreign_key_definitions_compile_for_postgres_and_mysql(): void
    {
        $mysqlSql = $this->targetSchemaSql(
            new MySqlConnection(static fn () => null, 'db', '', []),
            new MySqlGrammar
        );
        $postgresSql = $this->targetSchemaSql(
            new PostgresConnection(static fn () => null, 'db', '', []),
            new PostgresGrammar
        );

        $this->assertStringContainsString('`reviewed_by` bigint unsigned null', $mysqlSql);
        $this->assertStringContainsString('"reviewed_by" bigint null', $postgresSql);
        $this->assertStringContainsString('on delete set null', $mysqlSql);
        $this->assertStringContainsString('on delete set null', $postgresSql);
        $this->assertSame(
            'ALTER TABLE payments MODIFY reviewed_by BIGINT UNSIGNED NULL',
            ReviewedByMigrationSupport::targetColumnChangeStatement('mysql')
        );
        $this->assertSame(
            'ALTER TABLE payments ALTER COLUMN reviewed_by TYPE BIGINT USING reviewed_by::BIGINT',
            ReviewedByMigrationSupport::targetColumnChangeStatement('pgsql')
        );
    }

    public function test_postgres_bigint_schema_metadata_is_recognized(): void
    {
        $columnState = new \ReflectionMethod(ReviewedByMigrationSupport::class, 'columnState');

        $this->assertSame(
            'target',
            $columnState->invoke(null, [
                'name' => 'reviewed_by',
                'type_name' => 'int8',
                'type' => 'bigint',
                'nullable' => true,
            ], 'pgsql')
        );
    }

    public function test_foreign_key_check_rejects_wrong_schema_and_unvalidated_constraints(): void
    {
        $matchesExpectedDefinition = new \ReflectionMethod(
            ReviewedByMigrationSupport::class,
            'foreignKeyMatchesExpectedDefinition'
        );
        $postgresValidationFlag = new \ReflectionMethod(
            ReviewedByMigrationSupport::class,
            'postgresValidationFlag'
        );
        $foreignKey = [
            'columns' => ['reviewed_by'],
            'foreign_schema' => 'public',
            'foreign_table' => 'users',
            'foreign_columns' => ['id'],
            'on_delete' => 'set null',
        ];

        $this->assertTrue($matchesExpectedDefinition->invoke(null, $foreignKey, 'public', true));
        $this->assertFalse($matchesExpectedDefinition->invoke(null, $foreignKey, 'other_schema', true));
        $this->assertFalse($matchesExpectedDefinition->invoke(null, $foreignKey, 'public', false));
        $this->assertTrue($postgresValidationFlag->invoke(null, 't'));
        $this->assertFalse($postgresValidationFlag->invoke(null, 'f'));
    }

    public function test_rollback_statements_stringify_ids_without_claiming_to_restore_legacy_formatting(): void
    {
        $this->assertSame(
            'ALTER TABLE payments MODIFY reviewed_by VARCHAR(255) NULL',
            ReviewedByMigrationSupport::legacyColumnChangeStatement('mysql')
        );
        $this->assertSame(
            'ALTER TABLE payments ALTER COLUMN reviewed_by TYPE VARCHAR(255) USING reviewed_by::VARCHAR(255)',
            ReviewedByMigrationSupport::legacyColumnChangeStatement('pgsql')
        );
    }

    private function targetSchemaSql($connection, $grammar): string
    {
        $connection->setSchemaGrammar($grammar);

        $blueprint = new Blueprint('payments');
        $blueprint->create();
        $blueprint->id();
        $blueprint->unsignedBigInteger('reviewed_by')->nullable();
        $blueprint->foreign('reviewed_by', 'payments_reviewed_by_foreign')
            ->references('id')
            ->on('users')
            ->nullOnDelete();

        return implode(' ', $blueprint->toSql($connection, $grammar));
    }
}
