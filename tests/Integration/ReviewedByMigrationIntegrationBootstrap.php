<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$requiredEnvironment = static function (string $name): string {
    $value = getenv($name);

    if ($value === false || $value === '') {
        throw new RuntimeException(
            "Missing required integration-test environment variable [$name]."
        );
    }

    return $value;
};

$driver = $requiredEnvironment('REVIEWED_BY_ITEST_DRIVER');
$hostMarker = $requiredEnvironment('REVIEWED_BY_ITEST_HOST');
$targetMarker = $requiredEnvironment('REVIEWED_BY_ITEST_TARGET');

$dbConnection = $requiredEnvironment('DB_CONNECTION');
$dbHost = $requiredEnvironment('DB_HOST');
$dbDatabase = $requiredEnvironment('DB_DATABASE');
$dbPort = $requiredEnvironment('DB_PORT');
$dbUsername = $requiredEnvironment('DB_USERNAME');
$dbPassword = $requiredEnvironment('DB_PASSWORD');
$appEnvironment = $requiredEnvironment('APP_ENV');

if (! in_array($driver, ['pgsql', 'mysql'], true)) {
    throw new RuntimeException('The integration-test driver must be pgsql or mysql.');
}

if ($dbConnection !== $driver || $targetMarker !== $dbDatabase) {
    throw new RuntimeException(
        'The integration-test driver/database markers do not match DB configuration.'
    );
}

if (! preg_match('/\Areviewed_by_itest_([a-f0-9]{8})\z/', $targetMarker, $matches)) {
    throw new RuntimeException(
        'The integration-test target is not a run-specific disposable database.'
    );
}

$runId = $matches[1];
$expectedHost = $driver === 'pgsql'
    ? "reviewedby-pg-$runId"
    : "reviewedby-mysql-$runId";
$expectedPort = $driver === 'pgsql' ? '5432' : '3306';
$expectedUsername = 'reviewer_test';

if ($hostMarker !== $expectedHost || $dbHost !== $expectedHost) {
    throw new RuntimeException(
        'The integration-test host does not match the unique disposable target.'
    );
}

if ($dbPort !== $expectedPort || $dbUsername !== $expectedUsername) {
    throw new RuntimeException(
        'The integration-test port or username does not match the disposable target.'
    );
}

if ($appEnvironment !== 'testing') {
    throw new RuntimeException('APP_ENV must be testing for the integration suite.');
}

if (! in_array($driver, PDO::getAvailableDrivers(), true)) {
    throw new RuntimeException("The required PDO driver [$driver] is not installed.");
}

$projectRoot = dirname(__DIR__, 2);

require_once $projectRoot.'/vendor/autoload.php';

$app = require $projectRoot.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (app()->environment() !== 'testing') {
    throw new RuntimeException('Laravel did not boot in the testing environment.');
}

function reviewedByMigrationIntegrationAssertSafeTarget(bool $requireEmpty): void
{
    $driver = getenv('REVIEWED_BY_ITEST_DRIVER');
    $hostMarker = getenv('REVIEWED_BY_ITEST_HOST');
    $targetMarker = getenv('REVIEWED_BY_ITEST_TARGET');
    $dbPassword = getenv('DB_PASSWORD');

    if (! is_string($driver)
        || ! is_string($hostMarker)
        || ! is_string($targetMarker)
        || ! is_string($dbPassword)
        || ! preg_match('/\Areviewed_by_itest_([a-f0-9]{8})\z/', $targetMarker, $matches)) {
        throw new RuntimeException('The disposable database markers are invalid.');
    }

    $runId = $matches[1];
    $expectedHost = $driver === 'pgsql'
        ? "reviewedby-pg-$runId"
        : ($driver === 'mysql' ? "reviewedby-mysql-$runId" : null);
    $expectedPort = $driver === 'pgsql' ? '5432' : '3306';
    $expectedUsername = 'reviewer_test';

    if ($expectedHost === null
        || $hostMarker !== $expectedHost
        || getenv('DB_CONNECTION') !== $driver
        || getenv('DB_HOST') !== $expectedHost
        || getenv('DB_DATABASE') !== $targetMarker
        || getenv('DB_PORT') !== $expectedPort
        || getenv('DB_USERNAME') !== $expectedUsername
        || getenv('APP_ENV') !== 'testing') {
        throw new RuntimeException('The integration environment no longer matches its target.');
    }

    if (config('database.default') !== $driver) {
        throw new RuntimeException('Laravel resolved an unexpected database driver.');
    }

    $connectionConfig = config("database.connections.$driver");

    if (! is_array($connectionConfig)
        || ! empty($connectionConfig['url'])
        || array_key_exists('read', $connectionConfig)
        || array_key_exists('write', $connectionConfig)
        || ($connectionConfig['host'] ?? null) !== $expectedHost
        || (string) ($connectionConfig['port'] ?? '') !== $expectedPort
        || ($connectionConfig['database'] ?? null) !== $targetMarker
        || ($connectionConfig['username'] ?? null) !== $expectedUsername) {
        throw new RuntimeException('Laravel database configuration is not the marked target.');
    }

    $configuredPassword = (string) ($connectionConfig['password'] ?? '');

    if (! hash_equals($dbPassword, $configuredPassword)) {
        throw new RuntimeException(
            "Laravel's resolved database password does not match DB_PASSWORD."
        );
    }

    if ($driver === 'pgsql' && ($connectionConfig['search_path'] ?? null) !== 'public') {
        throw new RuntimeException(
            'PostgreSQL configuration must use the public search path.'
        );
    }

    $connection = DB::connection($driver);

    if ($connection->getDriverName() !== $driver
        || $connection->getDatabaseName() !== $targetMarker) {
        throw new RuntimeException('Laravel connected to an unexpected database target.');
    }

    $pdo = $connection->getPdo();

    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== $driver) {
        throw new RuntimeException('The actual PDO driver does not match the test marker.');
    }

    if ($driver === 'pgsql') {
        $identity = $connection->selectOne(
            "SELECT current_database() AS database_name,
                    current_user AS database_user,
                    version() AS server_version,
                    current_schema() AS current_schema,
                    current_schemas(false)::text AS explicit_schemas,
                    (SELECT rolsuper
                     FROM pg_catalog.pg_roles
                     WHERE rolname = current_user) AS is_superuser,
                    (SELECT rolcreatedb
                     FROM pg_catalog.pg_roles
                     WHERE rolname = current_user) AS can_create_database,
                    (SELECT rolcreaterole
                     FROM pg_catalog.pg_roles
                     WHERE rolname = current_user) AS can_create_roles,
                    (SELECT rolreplication
                     FROM pg_catalog.pg_roles
                     WHERE rolname = current_user) AS can_replicate,
                    (SELECT rolbypassrls
                     FROM pg_catalog.pg_roles
                     WHERE rolname = current_user) AS can_bypass_rls,
                    (SELECT owner.rolname
                     FROM pg_catalog.pg_database AS d
                     JOIN pg_catalog.pg_roles AS owner ON owner.oid = d.datdba
                     WHERE d.datname = current_database()) AS database_owner"
        );

        $searchPath = $connection->selectOne('SHOW search_path');

        $isTrue = static fn (mixed $value): bool => in_array(
            $value,
            [true, 1, '1', 't', 'true'],
            true
        );

        if (($identity->database_name ?? null) !== $targetMarker
            || ($identity->database_user ?? null) !== 'reviewer_test'
            || ($identity->database_owner ?? null) !== 'reviewer_test'
            || ! preg_match('/\APostgreSQL 16\./', $identity->server_version ?? '')
            || ($identity->current_schema ?? null) !== 'public'
            || ($identity->explicit_schemas ?? null) !== '{public}'
            || trim((string) ($searchPath->search_path ?? '')) !== 'public'
            || $isTrue($identity->is_superuser)
            || $isTrue($identity->can_create_database)
            || $isTrue($identity->can_create_roles)
            || $isTrue($identity->can_replicate)
            || $isTrue($identity->can_bypass_rls)) {
            throw new RuntimeException(
                'PostgreSQL identity, role, version, schema, or search_path is unsafe.'
            );
        }

        if ($requireEmpty) {
            $objects = $connection->selectOne(
                "SELECT to_regclass('public.users') AS users_table,
                        to_regclass('public.payments') AS payments_table,
                        to_regclass('public.other_payments') AS other_payments_table,
                        EXISTS (
                            SELECT 1
                            FROM pg_catalog.pg_namespace
                            WHERE nspname = 'reviewedby_wrong_schema'
                        ) AS wrong_schema_exists,
                        EXISTS (
                            SELECT 1
                            FROM pg_catalog.pg_class AS relation
                            JOIN pg_catalog.pg_namespace AS namespace
                              ON namespace.oid = relation.relnamespace
                            WHERE namespace.nspname = 'public'
                        ) AS public_has_objects"
            );

            if (($objects->users_table ?? null) !== null
                || ($objects->payments_table ?? null) !== null
                || ($objects->other_payments_table ?? null) !== null
                || $isTrue($objects->wrong_schema_exists)
                || $isTrue($objects->public_has_objects)) {
                throw new RuntimeException(
                    'The scratch PostgreSQL database already contains fixture objects.'
                );
            }
        }
    } elseif ($driver === 'mysql') {
        $identity = $connection->selectOne(
            'SELECT DATABASE() AS database_name,
                    CURRENT_USER() AS database_user,
                    VERSION() AS server_version'
        );

        if (($identity->database_name ?? null) !== $targetMarker
            || ($identity->database_user ?? null) !== 'reviewer_test@%'
            || ! preg_match('/\A8\.4(?:\.|$)/', $identity->server_version ?? '')) {
            throw new RuntimeException(
                'MySQL identity, version, or database does not match the scratch target.'
            );
        }

        $accountPattern = '(?:`reviewer_test`|\'reviewer_test\'|reviewer_test)\s*@\s*(?:`%`|\'%\'|%)';
        $databasePattern = '(?:\x60'.preg_quote($targetMarker, '/').'\x60|\x27'.preg_quote($targetMarker, '/').'\x27|'.preg_quote($targetMarker, '/').')';
        $expectedPrivileges = [
            'ALTER',
            'CREATE',
            'DELETE',
            'DROP',
            'INDEX',
            'INSERT',
            'REFERENCES',
            'SELECT',
            'UPDATE',
        ];
        sort($expectedPrivileges);

        $globalUsageGrantCount = 0;
        $scratchDatabaseGrantCount = 0;
        $grantRows = $connection->select('SHOW GRANTS FOR CURRENT_USER');

        foreach ($grantRows as $grantRow) {
            $grantValues = array_values((array) $grantRow);
            $grantLine = trim((string) ($grantValues[0] ?? ''));

            if (preg_match(
                '/\AGRANT\s+USAGE\s+ON\s+\*\.\*\s+TO\s+'.$accountPattern.'\z/i',
                $grantLine
            )) {
                $globalUsageGrantCount++;

                continue;
            }

            if (preg_match(
                '/\AGRANT\s+(.+?)\s+ON\s+'.$databasePattern.'\.\*\s+TO\s+'.$accountPattern.'\z/i',
                $grantLine,
                $matches
            )) {
                $actualPrivileges = array_map(
                    static fn (string $privilege): string => strtoupper(
                        preg_replace('/\s+/', ' ', trim($privilege)) ?? ''
                    ),
                    explode(',', $matches[1])
                );
                sort($actualPrivileges);

                if ($actualPrivileges !== $expectedPrivileges) {
                    throw new RuntimeException(
                        'MySQL test account has unexpected privileges on the scratch database.'
                    );
                }

                $scratchDatabaseGrantCount++;

                continue;
            }

            throw new RuntimeException(
                'MySQL test account has a global, administrative, role, or out-of-scope grant.'
            );
        }

        if ($globalUsageGrantCount !== 1 || $scratchDatabaseGrantCount !== 1) {
            throw new RuntimeException(
                'MySQL test account grants do not exactly match the required scratch-database privileges.'
            );
        }

        if ($requireEmpty) {
            $objects = $connection->selectOne(
                "SELECT COUNT(*) AS table_count
                 FROM information_schema.tables
                 WHERE table_schema = DATABASE()
                   AND table_name IN ('users', 'payments', 'other_payments')"
            );

            if ((int) ($objects->table_count ?? 0) !== 0) {
                throw new RuntimeException(
                    'The scratch MySQL database already contains fixture tables.'
                );
            }
        }
    } else {
        throw new RuntimeException('The integration driver is unsupported.');
    }
}

reviewedByMigrationIntegrationAssertSafeTarget(true);
