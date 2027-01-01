<?php

namespace Database\Migrations\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class ReviewedByMigrationSupport
{
    private const FOREIGN_KEY = 'payments_reviewed_by_foreign';

    public static function up(): void
    {
        // Pause writes to payments.reviewed_by before validation and until DDL and FK creation finish.
        $driver = DB::connection()->getDriverName();
        $column = self::reviewerColumn();
        $state = self::columnState($column, $driver);

        if (! $column['nullable']) {
            throw new RuntimeException('Cannot migrate payments.reviewed_by: the column must be nullable.');
        }

        $foreignKey = self::foreignKeyState();

        if ($foreignKey === 'invalid') {
            throw new RuntimeException(
                'Cannot migrate payments.reviewed_by: an existing foreign key does not reference users.id with ON DELETE SET NULL.'
            );
        }

        if ($foreignKey === 'correct') {
            if ($state === 'target') {
                return;
            }

            throw new RuntimeException(
                'Cannot migrate payments.reviewed_by: the existing foreign key is incompatible with the column type.'
            );
        }

        if ($state === 'legacy_string' || $state === 'mysql_signed_bigint' || $state === 'target') {
            self::validateReviewerValues($driver);
        } else {
            throw new RuntimeException(
                'Cannot migrate payments.reviewed_by: unexpected column type ['.($column['type'] ?? 'unknown').'].'
            );
        }

        self::assertForeignKeyNameAvailable($driver);

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException("Cannot migrate payments.reviewed_by: unsupported database driver [$driver].");
        }

        if ($state === 'legacy_string') {
            self::normalizeEmptyValues();
            DB::statement(self::targetColumnChangeStatement($driver));
        } elseif ($state === 'mysql_signed_bigint') {
            DB::statement(self::targetColumnChangeStatement($driver));
        }

        Schema::table('payments', function ($table): void {
            $table->foreign('reviewed_by', self::FOREIGN_KEY)
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });
    }

    private static function assertForeignKeyNameAvailable(string $driver): void
    {
        foreach (Schema::getIndexes('payments') as $index) {
            if (strtolower($index['name']) === self::FOREIGN_KEY) {
                throw new RuntimeException(
                    'Cannot create the payments.reviewed_by foreign key: its name is already used by an index on payments. Rename or remove the conflicting index, then rerun the migration.'
                );
            }
        }

        if ($driver === 'pgsql') {
            $collision = DB::selectOne(
                "SELECT 1
                FROM pg_catalog.pg_constraint
                WHERE conname = ?
                  AND conrelid = to_regclass('payments')",
                [self::FOREIGN_KEY]
            );
        } elseif ($driver === 'mysql') {
            $database = DB::connection()->getDatabaseName();

            if ($database === null) {
                throw new RuntimeException(
                    'Cannot verify the payments.reviewed_by foreign-key name: the MySQL database name is unavailable.'
                );
            }

            $collision = DB::selectOne(
                'SELECT 1
                FROM information_schema.TABLE_CONSTRAINTS
                WHERE CONSTRAINT_SCHEMA = ?
                  AND CONSTRAINT_NAME = ?
                LIMIT 1',
                [$database, self::FOREIGN_KEY]
            );
        } else {
            return;
        }

        if ($collision !== null) {
            throw new RuntimeException(
                'Cannot create the payments.reviewed_by foreign key: its name is already used by another constraint. Rename or remove the conflicting constraint, then rerun the migration.'
            );
        }
    }

    /** True on a supported database when no payment has a saved reviewer. */
    public static function canRollBackSafely(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql'], true)
            && ! DB::table('payments')->whereNotNull('reviewed_by')->exists();
    }

    public static function down(): void
    {
        $driver = DB::connection()->getDriverName();
        $column = self::reviewerColumn();
        $state = self::columnState($column, $driver);

        if (! $column['nullable'] || ! in_array($state, ['target', 'mysql_signed_bigint'], true)) {
            throw new RuntimeException(
                'Cannot roll back payments.reviewed_by: the column is not in a supported nullable integer state.'
            );
        }

        $foreignKey = self::foreignKeyState();
        $reviewerForeignKeys = self::reviewerForeignKeys();

        if ($foreignKey === 'invalid') {
            throw new RuntimeException(
                'Cannot roll back payments.reviewed_by: an unexpected foreign key is present.'
            );
        }

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException("Cannot roll back payments.reviewed_by: unsupported database driver [$driver].");
        }

        if ($foreignKey === 'correct') {
            $foreignKeyName = $reviewerForeignKeys[0]['name'] ?? self::FOREIGN_KEY;

            Schema::table('payments', function ($table) use ($foreignKeyName): void {
                $table->dropForeign($foreignKeyName);
            });
        }

        DB::statement(self::legacyColumnChangeStatement($driver));
    }

    public static function validateReviewerValues(?string $driver = null): void
    {
        $driver = $driver ?? DB::connection()->getDriverName();
        $maximum = $driver === 'mysql' ? '18446744073709551615' : '9223372036854775807';
        $malformedPaymentIds = [];
        $orphanPaymentIds = [];
        $malformedCount = 0;
        $orphanCount = 0;

        DB::table('payments')
            ->select(['id', 'reviewed_by'])
            ->whereNotNull('reviewed_by')
            ->orderBy('id')
            ->chunkById(500, function ($payments) use (
                $maximum,
                &$malformedPaymentIds,
                &$orphanPaymentIds,
                &$malformedCount,
                &$orphanCount
            ): void {
                $candidateIds = [];
                $paymentReviewerIds = [];

                foreach ($payments as $payment) {
                    $value = (string) $payment->reviewed_by;

                    if ($value === '') {
                        continue;
                    }

                    $normalizedId = self::normalizeReviewerId($value, $maximum);

                    if ($normalizedId === null) {
                        $malformedCount++;
                        self::appendProblemId($malformedPaymentIds, $payment->id);

                        continue;
                    }

                    $candidateIds[$normalizedId] = true;
                    $paymentReviewerIds[$payment->id] = $normalizedId;
                }

                if ($candidateIds === []) {
                    return;
                }

                $existingUserIds = [];

                foreach (DB::table('users')->whereIn('id', array_keys($candidateIds))->pluck('id') as $userId) {
                    $normalizedId = self::normalizeReviewerId((string) $userId, $maximum);

                    if ($normalizedId !== null) {
                        $existingUserIds[$normalizedId] = true;
                    }
                }

                foreach ($paymentReviewerIds as $paymentId => $reviewerId) {
                    if (! isset($existingUserIds[$reviewerId])) {
                        $orphanCount++;
                        self::appendProblemId($orphanPaymentIds, $paymentId);
                    }
                }
            });

        if ($malformedCount > 0 || $orphanCount > 0) {
            $problems = [];

            if ($malformedCount > 0) {
                $problems[] = sprintf(
                    '%d malformed reviewer value(s) on payment ID(s): %s',
                    $malformedCount,
                    implode(', ', $malformedPaymentIds)
                );
            }

            if ($orphanCount > 0) {
                $problems[] = sprintf(
                    '%d reviewer ID(s) without a matching user on payment ID(s): %s',
                    $orphanCount,
                    implode(', ', $orphanPaymentIds)
                );
            }

            throw new RuntimeException('Cannot migrate payments.reviewed_by: '.implode('; ', $problems).'.');
        }
    }

    public static function normalizeEmptyValues(): void
    {
        DB::table('payments')
            ->where('reviewed_by', '')
            ->update(['reviewed_by' => null]);
    }

    public static function targetColumnChangeStatement(string $driver): string
    {
        return match ($driver) {
            'pgsql' => 'ALTER TABLE payments ALTER COLUMN reviewed_by TYPE BIGINT USING reviewed_by::BIGINT',
            'mysql' => 'ALTER TABLE payments MODIFY reviewed_by BIGINT UNSIGNED NULL',
            default => throw new RuntimeException("Cannot migrate payments.reviewed_by: unsupported database driver [$driver]."),
        };
    }

    public static function legacyColumnChangeStatement(string $driver): string
    {
        return match ($driver) {
            'pgsql' => 'ALTER TABLE payments ALTER COLUMN reviewed_by TYPE VARCHAR(255) USING reviewed_by::VARCHAR(255)',
            'mysql' => 'ALTER TABLE payments MODIFY reviewed_by VARCHAR(255) NULL',
            default => throw new RuntimeException("Cannot roll back payments.reviewed_by: unsupported database driver [$driver]."),
        };
    }

    private static function reviewerColumn(): array
    {
        foreach (Schema::getColumns('payments') as $column) {
            if (strtolower($column['name']) === 'reviewed_by') {
                return $column;
            }
        }

        throw new RuntimeException('Cannot migrate payments.reviewed_by: the column does not exist.');
    }

    private static function columnState(array $column, string $driver): string
    {
        $typeName = strtolower($column['type_name'] ?? '');
        $fullType = strtolower($column['type'] ?? $typeName);

        if (in_array($typeName, ['varchar', 'character varying'], true)) {
            return 'legacy_string';
        }

        if ($driver === 'mysql' && $typeName === 'bigint') {
            return str_contains($fullType, 'unsigned') ? 'target' : 'mysql_signed_bigint';
        }

        if ($driver === 'pgsql' && in_array($typeName, ['bigint', 'int8'], true)) {
            return 'target';
        }

        if ($driver === 'sqlite' && in_array($typeName, ['integer', 'int', 'bigint'], true)) {
            return 'target';
        }

        return 'unexpected';
    }

    private static function foreignKeyState(): string
    {
        $reviewerForeignKeys = self::reviewerForeignKeys();

        if ($reviewerForeignKeys === []) {
            return 'missing';
        }

        if (count($reviewerForeignKeys) !== 1) {
            return 'invalid';
        }

        $foreignKey = $reviewerForeignKeys[0];
        $driver = DB::connection()->getDriverName();
        $expectedSchema = self::expectedUsersSchema($driver);

        if (in_array($driver, ['pgsql', 'mysql'], true) && $expectedSchema === null) {
            return 'invalid';
        }

        $validated = $driver !== 'pgsql'
            || self::postgresForeignKeyIsValidated($foreignKey['name'] ?? null);

        return self::foreignKeyMatchesExpectedDefinition($foreignKey, $expectedSchema, $validated)
            ? 'correct'
            : 'invalid';
    }

    private static function foreignKeyMatchesExpectedDefinition(
        array $foreignKey,
        ?string $expectedSchema,
        bool $validated
    ): bool {
        return ($foreignKey['columns'] ?? []) === ['reviewed_by']
            && ($foreignKey['foreign_table'] ?? null) === 'users'
            && ($foreignKey['foreign_columns'] ?? []) === ['id']
            && ($foreignKey['on_delete'] ?? null) === 'set null'
            && ($expectedSchema === null || ($foreignKey['foreign_schema'] ?? null) === $expectedSchema)
            && $validated;
    }

    private static function expectedUsersSchema(string $driver): ?string
    {
        if ($driver === 'pgsql') {
            $result = DB::selectOne(
                "SELECT ns.nspname AS target_schema
                FROM pg_catalog.pg_class AS rel
                JOIN pg_catalog.pg_namespace AS ns ON ns.oid = rel.relnamespace
                WHERE rel.oid = to_regclass('users')"
            );

            return $result->target_schema ?? null;
        }

        if ($driver === 'mysql') {
            return DB::connection()->getDatabaseName();
        }

        return null;
    }

    private static function postgresForeignKeyIsValidated(?string $constraintName): bool
    {
        if ($constraintName === null) {
            return false;
        }

        $constraint = DB::selectOne(
            "SELECT convalidated
            FROM pg_catalog.pg_constraint
            WHERE conname = ?
              AND conrelid = to_regclass('payments')
              AND contype = 'f'",
            [$constraintName]
        );

        return $constraint !== null && self::postgresValidationFlag($constraint->convalidated);
    }

    private static function postgresValidationFlag(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }

    private static function reviewerForeignKeys(): array
    {
        return array_values(array_filter(
            Schema::getForeignKeys('payments'),
            static fn (array $foreignKey): bool => in_array(
                'reviewed_by',
                array_map('strtolower', $foreignKey['columns'] ?? []),
                true
            )
        ));
    }

    private static function normalizeReviewerId(string $value, string $maximum): ?string
    {
        if (! preg_match('/\A[0-9]+\z/', $value)) {
            return null;
        }

        $normalized = ltrim($value, '0');
        $normalized = $normalized === '' ? '0' : $normalized;

        if (strlen($normalized) > strlen($maximum)
            || (strlen($normalized) === strlen($maximum) && strcmp($normalized, $maximum) > 0)) {
            return null;
        }

        return $normalized;
    }

    private static function appendProblemId(array &$problemIds, int|string $paymentId): void
    {
        if (count($problemIds) < 10) {
            $problemIds[] = (string) $paymentId;
        }
    }
}
