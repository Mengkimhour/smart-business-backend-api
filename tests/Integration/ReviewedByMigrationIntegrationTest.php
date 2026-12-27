<?php

namespace Tests\Integration;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ReviewedByMigrationIntegrationTest extends TestCase
{
    private string $projectRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectRoot = dirname(__DIR__, 2);
        $this->dropFixtureObjects();
    }

    protected function tearDown(): void
    {
        $this->dropFixtureObjects();

        parent::tearDown();
    }

    public function test_legacy_values_convert_and_foreign_key_is_created(): void
    {
        $this->createLegacySchema();

        DB::table('users')->insert(['id' => 7]);
        DB::table('payments')->insert([
            ['id' => 1, 'reviewed_by' => '7'],
            ['id' => 2, 'reviewed_by' => ''],
        ]);

        $this->runMigration(
            '2026_12_23_070820_change_reviewed_by_to_foreign_key_on_payments_table.php'
        );

        $this->assertTargetColumnAndForeignKey();

        self::assertSame(
            '7',
            (string) DB::table('payments')->where('id', 1)->value('reviewed_by')
        );
        self::assertNull(
            DB::table('payments')->where('id', 2)->value('reviewed_by')
        );

        DB::table('users')->where('id', 7)->delete();

        self::assertNull(
            DB::table('payments')->where('id', 1)->value('reviewed_by')
        );
    }

    public function test_whitespace_only_reviewer_value_is_rejected_without_changes(): void
    {
        $this->createLegacySchema();

        DB::table('payments')->insert(['id' => 1, 'reviewed_by' => '   ']);
        $before = $this->paymentSnapshot();

        $this->expectMigrationFailure(
            fn () => $this->runMigration(
                '2026_12_27_000001_reconcile_payments_reviewed_by_foreign_key.php'
            ),
            'Cannot migrate payments.reviewed_by: 1 malformed reviewer value(s) on payment ID(s): 1.'
        );

        self::assertSame($before, $this->paymentSnapshot());
    }

    public function test_malformed_reviewer_value_is_rejected_without_changes(): void
    {
        $this->createLegacySchema();

        DB::table('payments')->insert(['id' => 1, 'reviewed_by' => '7x']);
        $before = $this->paymentSnapshot();

        $this->expectMigrationFailure(
            fn () => $this->runMigration(
                '2026_12_27_000001_reconcile_payments_reviewed_by_foreign_key.php'
            ),
            'Cannot migrate payments.reviewed_by: 1 malformed reviewer value(s) on payment ID(s): 1.'
        );

        self::assertSame($before, $this->paymentSnapshot());
    }

    public function test_orphan_reviewer_id_is_rejected_without_changes(): void
    {
        $this->createLegacySchema();

        DB::table('payments')->insert(['id' => 1, 'reviewed_by' => '123']);
        $before = $this->paymentSnapshot();

        $this->expectMigrationFailure(
            fn () => $this->runMigration(
                '2026_12_27_000001_reconcile_payments_reviewed_by_foreign_key.php'
            ),
            'Cannot migrate payments.reviewed_by: 1 reviewer ID(s) without a matching user on payment ID(s): 1.'
        );

        self::assertSame($before, $this->paymentSnapshot());
    }

    public function test_postgres_bigint_overflow_is_rejected_without_changes(): void
    {
        $this->requireDriver('pgsql');
        $this->createLegacySchema();

        DB::table('payments')->insert([
            'id' => 1,
            'reviewed_by' => '9223372036854775808',
        ]);
        $before = $this->paymentSnapshot();

        $this->expectMigrationFailure(
            fn () => $this->runMigration(
                '2026_12_27_000001_reconcile_payments_reviewed_by_foreign_key.php'
            ),
            'Cannot migrate payments.reviewed_by: 1 malformed reviewer value(s) on payment ID(s): 1.'
        );

        self::assertSame($before, $this->paymentSnapshot());
    }

    public function test_mysql_unsigned_bigint_overflow_is_rejected_without_changes(): void
    {
        $this->requireDriver('mysql');
        $this->createLegacySchema();

        DB::table('payments')->insert([
            'id' => 1,
            'reviewed_by' => '18446744073709551616',
        ]);
        $before = $this->paymentSnapshot();

        $this->expectMigrationFailure(
            fn () => $this->runMigration(
                '2026_12_27_000001_reconcile_payments_reviewed_by_foreign_key.php'
            ),
            'Cannot migrate payments.reviewed_by: 1 malformed reviewer value(s) on payment ID(s): 1.'
        );

        self::assertSame($before, $this->paymentSnapshot());
    }

    public function test_leading_zero_reviewer_id_matches_user_and_converts_to_numeric_id(): void
    {
        $this->createLegacySchema();

        DB::table('users')->insert(['id' => 7]);
        DB::table('payments')->insert(['id' => 1, 'reviewed_by' => '0007']);

        self::assertSame(
            '0007',
            (string) DB::table('payments')->where('id', 1)->value('reviewed_by')
        );

        $this->runMigration(
            '2026_12_27_000001_reconcile_payments_reviewed_by_foreign_key.php'
        );

        $this->assertTargetColumnAndForeignKey();
        self::assertSame(
            '7',
            (string) DB::table('payments')->where('id', 1)->value('reviewed_by')
        );
        self::assertSame(
            7,
            (int) DB::table('users')->where('id', 7)->value('id')
        );
    }

    public function test_postgres_wrong_schema_foreign_key_is_rejected_without_changes(): void
    {
        $this->requireDriver('pgsql');

        $this->createUsersTable();

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->bigInteger('reviewed_by')->nullable();
        });

        DB::statement('CREATE SCHEMA reviewedby_wrong_schema');
        DB::statement(
            'CREATE TABLE reviewedby_wrong_schema.users (id BIGINT PRIMARY KEY)'
        );

        DB::table('users')->insert(['id' => 7]);
        DB::statement(
            'INSERT INTO reviewedby_wrong_schema.users (id) VALUES (7)'
        );
        DB::table('payments')->insert(['id' => 1, 'reviewed_by' => 7]);

        DB::statement(
            'ALTER TABLE payments
             ADD CONSTRAINT payments_reviewed_by_foreign
             FOREIGN KEY (reviewed_by)
             REFERENCES reviewedby_wrong_schema.users(id)
             ON DELETE SET NULL'
        );

        $before = $this->paymentSnapshot();
        $foreignKeys = Schema::getForeignKeys('payments');

        self::assertCount(1, $foreignKeys);
        self::assertSame(
            'reviewedby_wrong_schema',
            $foreignKeys[0]['foreign_schema'] ?? null
        );

        $this->expectMigrationFailure(
            fn () => $this->runMigration(
                '2026_12_27_000001_reconcile_payments_reviewed_by_foreign_key.php'
            ),
            'Cannot migrate payments.reviewed_by: an existing foreign key does not reference users.id with ON DELETE SET NULL.'
        );

        self::assertSame($before, $this->paymentSnapshot());
    }

    public function test_postgres_not_valid_foreign_key_is_rejected_without_changes(): void
    {
        $this->requireDriver('pgsql');

        $this->createUsersTable();

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->bigInteger('reviewed_by')->nullable();
        });

        DB::table('payments')->insert(['id' => 1, 'reviewed_by' => 99]);

        DB::statement(
            'ALTER TABLE payments
             ADD CONSTRAINT payments_reviewed_by_foreign
             FOREIGN KEY (reviewed_by)
             REFERENCES public.users(id)
             ON DELETE SET NULL
             NOT VALID'
        );

        $before = $this->paymentSnapshot();
        self::assertFalse($this->postgresConstraintIsValidated());

        $this->expectMigrationFailure(
            fn () => $this->runMigration(
                '2026_12_27_000001_reconcile_payments_reviewed_by_foreign_key.php'
            ),
            'Cannot migrate payments.reviewed_by: an existing foreign key does not reference users.id with ON DELETE SET NULL.'
        );

        self::assertSame($before, $this->paymentSnapshot());
        self::assertFalse($this->postgresConstraintIsValidated());
    }

    public function test_postgres_follow_up_repairs_bigint_column_without_foreign_key(): void
    {
        $this->requireDriver('pgsql');

        $this->createUsersTable();

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->bigInteger('reviewed_by')->nullable();
        });

        DB::table('users')->insert(['id' => 7]);
        DB::table('payments')->insert(['id' => 1, 'reviewed_by' => 7]);

        self::assertCount(0, Schema::getForeignKeys('payments'));

        $this->runMigration(
            '2026_12_27_000001_reconcile_payments_reviewed_by_foreign_key.php'
        );

        $this->assertTargetColumnAndForeignKey();
        self::assertSame(
            '7',
            (string) DB::table('payments')->where('id', 1)->value('reviewed_by')
        );
    }

    public function test_mysql_signed_bigint_without_foreign_key_is_repaired_and_retry_is_idempotent(): void
    {
        $this->requireDriver('mysql');

        $this->createUsersTable();

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->bigInteger('reviewed_by')->nullable();
        });

        DB::table('users')->insert(['id' => 7]);
        DB::table('payments')->insert(['id' => 1, 'reviewed_by' => 7]);

        $this->runMigration(
            '2026_12_27_000001_reconcile_payments_reviewed_by_foreign_key.php'
        );

        $this->assertTargetColumnAndForeignKey();
        $afterFirstRun = $this->paymentSnapshot();

        $this->runMigration(
            '2026_12_27_000001_reconcile_payments_reviewed_by_foreign_key.php'
        );

        self::assertSame($afterFirstRun, $this->paymentSnapshot());
        $this->assertTargetColumnAndForeignKey();
    }

    public function test_fixed_foreign_key_name_collision_is_rejected_without_changes(): void
    {
        $driver = DB::connection()->getDriverName();

        $this->createLegacySchema();

        DB::table('users')->insert(['id' => 7]);
        DB::table('payments')->insert(['id' => 1, 'reviewed_by' => '7']);

        if ($driver === 'pgsql') {
            DB::statement(
                'ALTER TABLE payments
                 ADD CONSTRAINT payments_reviewed_by_foreign
                 CHECK (id > 0)'
            );
        } else {
            Schema::create('other_payments', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable();
            });

            Schema::table('other_payments', function (Blueprint $table): void {
                $table->foreign('user_id', 'payments_reviewed_by_foreign')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            });
        }

        $before = $this->paymentSnapshot();

        $this->expectMigrationFailure(
            fn () => $this->runMigration(
                '2026_12_23_070820_change_reviewed_by_to_foreign_key_on_payments_table.php'
            ),
            'already used'
        );

        self::assertSame($before, $this->paymentSnapshot());

        if ($driver === 'pgsql') {
            $collision = DB::selectOne(
                "SELECT 1
                 FROM pg_catalog.pg_constraint
                 WHERE conname = ?
                   AND conrelid = to_regclass('payments')
                   AND contype = 'c'",
                ['payments_reviewed_by_foreign']
            );

            self::assertNotNull($collision);
        } else {
            $otherForeignKeys = Schema::getForeignKeys('other_payments');

            self::assertCount(1, $otherForeignKeys);
            self::assertSame(
                'payments_reviewed_by_foreign',
                $otherForeignKeys[0]['name']
            );
        }
    }

    public function test_follow_up_is_a_no_op_for_an_already_correct_schema(): void
    {
        $this->createCorrectTargetSchema();

        DB::table('users')->insert(['id' => 7]);
        DB::table('payments')->insert(['id' => 1, 'reviewed_by' => 7]);

        $before = $this->paymentSnapshot();

        $this->runMigration(
            '2026_12_27_000001_reconcile_payments_reviewed_by_foreign_key.php'
        );

        self::assertSame($before, $this->paymentSnapshot());
        $this->assertTargetColumnAndForeignKey();
    }

    private function createLegacySchema(): void
    {
        $this->createUsersTable();

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->string('reviewed_by')->nullable();
        });
    }

    private function createUsersTable(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
        });
    }

    private function createCorrectTargetSchema(): void
    {
        $this->createUsersTable();

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('reviewed_by')->nullable();
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->foreign('reviewed_by', 'payments_reviewed_by_foreign')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });
    }

    private function runMigration(string $migrationFile): void
    {
        $migration = require $this->projectRoot
            .'/database/migrations/'.$migrationFile;

        $migration->up();
    }

    private function assertTargetColumnAndForeignKey(): void
    {
        $driver = DB::connection()->getDriverName();
        $column = $this->reviewedByColumn();
        $typeName = strtolower($column['type_name'] ?? '');
        $fullType = strtolower($column['type'] ?? $typeName);
        $foreignKeys = Schema::getForeignKeys('payments');

        self::assertTrue($column['nullable']);
        self::assertCount(1, $foreignKeys);

        $foreignKey = $foreignKeys[0];

        if ($driver === 'pgsql') {
            self::assertContains($typeName, ['bigint', 'int8']);
            self::assertSame('public', $foreignKey['foreign_schema'] ?? null);
        } else {
            self::assertSame('bigint', $typeName);
            self::assertStringContainsString('unsigned', $fullType);
            self::assertSame(
                DB::connection()->getDatabaseName(),
                $foreignKey['foreign_schema'] ?? null
            );
        }

        self::assertSame(['reviewed_by'], $foreignKey['columns']);
        self::assertSame('users', $foreignKey['foreign_table']);
        self::assertSame(['id'], $foreignKey['foreign_columns']);
        self::assertSame('set null', $foreignKey['on_delete']);
    }

    private function reviewedByColumn(): array
    {
        foreach (Schema::getColumns('payments') as $column) {
            if (strtolower($column['name']) === 'reviewed_by') {
                return $column;
            }
        }

        self::fail('payments.reviewed_by does not exist.');

        return [];
    }

    private function paymentSnapshot(): array
    {
        $rows = DB::table('payments')
            ->select(['id', 'reviewed_by'])
            ->orderBy('id')
            ->get()
            ->map(static function (object $row): array {
                return [
                    'id' => (string) $row->id,
                    'reviewed_by' => $row->reviewed_by === null
                        ? null
                        : (string) $row->reviewed_by,
                ];
            })
            ->all();

        return [
            'column' => $this->reviewedByColumn(),
            'rows' => $rows,
            'foreign_keys' => Schema::getForeignKeys('payments'),
        ];
    }

    private function postgresConstraintIsValidated(): bool
    {
        $constraint = DB::selectOne(
            "SELECT convalidated
             FROM pg_catalog.pg_constraint
             WHERE conname = ?
               AND conrelid = to_regclass('payments')
               AND contype = 'f'",
            ['payments_reviewed_by_foreign']
        );

        self::assertNotNull($constraint);

        return in_array(
            $constraint->convalidated,
            [true, 1, '1', 't', 'true'],
            true
        );
    }

    private function expectMigrationFailure(callable $migration, string $message): void
    {
        try {
            $migration();
        } catch (QueryException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());

            return;
        } catch (RuntimeException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());

            return;
        }

        self::fail('Expected the migration to fail with: '.$message);
    }

    private function requireDriver(string $expectedDriver): void
    {
        if (DB::connection()->getDriverName() !== $expectedDriver) {
            self::markTestSkipped("This integration case requires [$expectedDriver].");
        }
    }

    private function dropFixtureObjects(): void
    {
        \reviewedByMigrationIntegrationAssertSafeTarget(false);

        Schema::dropIfExists('other_payments');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('users');

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP SCHEMA IF EXISTS reviewedby_wrong_schema CASCADE');
        }
    }
}
