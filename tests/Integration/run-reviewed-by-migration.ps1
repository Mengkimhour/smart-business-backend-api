
$ErrorActionPreference = 'Stop'

if ([Environment]::OSVersion.Platform -ne [PlatformID]::Win32NT) {
    throw 'The integration runner requires Windows.'
}

$expectedRepoRoot = [System.IO.Path]::GetFullPath(
    'C:\Projects\smart-business-backend-api'
).TrimEnd('\')

$currentDirectory = (Resolve-Path -LiteralPath (Get-Location).Path).Path
$gitRootOutput = & git -C $currentDirectory rev-parse --show-toplevel
$gitExitCode = $LASTEXITCODE

if ($gitExitCode -ne 0 -or [string]::IsNullOrWhiteSpace($gitRootOutput)) {
    throw 'Could not determine the Git repository root.'
}

$repo = [System.IO.Path]::GetFullPath($gitRootOutput.Trim()).TrimEnd('\')

if (-not [string]::Equals(
    $repo,
    $expectedRepoRoot,
    [System.StringComparison]::OrdinalIgnoreCase
)) {
    throw "Refusing to run outside the expected repository root: $expectedRepoRoot"
}

$requiredFiles = @(
    'artisan',
    'composer.json',
    'vendor\autoload.php',
    'database\migrations\Support\ReviewedByMigrationSupport.php',
    'database\migrations\2026_12_23_070820_change_reviewed_by_to_foreign_key_on_payments_table.php',
    'database\migrations\2026_12_27_000001_reconcile_payments_reviewed_by_foreign_key.php',
    'tests\Integration\ReviewedByMigrationIntegrationBootstrap.php',
    'tests\Integration\ReviewedByMigrationIntegrationTest.php'
)

foreach ($relativePath in $requiredFiles) {
    if (-not (Test-Path -LiteralPath (Join-Path $repo $relativePath) -PathType Leaf)) {
        throw "Required repository file is missing: $relativePath"
    }
}

if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
    throw 'Docker CLI is unavailable.'
}

$dockerServerVersion = docker info --format '{{.ServerVersion}}'
if ($LASTEXITCODE -ne 0 -or [string]::IsNullOrWhiteSpace($dockerServerVersion)) {
    throw 'Docker daemon is unavailable.'
}

$dockerOsType = docker info --format '{{.OSType}}'
if ($LASTEXITCODE -ne 0 -or $dockerOsType.Trim() -ne 'linux') {
    throw 'Linux containers are required.'
}

$dockerMemoryOutput = docker info --format '{{.MemTotal}}'
if ($LASTEXITCODE -ne 0 -or [string]::IsNullOrWhiteSpace($dockerMemoryOutput)) {
    throw 'Could not determine Docker memory capacity.'
}

$dockerMemoryBytes = 0L
if (-not [long]::TryParse($dockerMemoryOutput.Trim(), [ref] $dockerMemoryBytes)) {
    throw 'Docker returned an invalid memory capacity.'
}

if ($dockerMemoryBytes -lt 3GB) {
    throw 'At least 3 GiB of Docker memory is required for the tmpfs database stores.'
}

$dockerCpuOutput = docker info --format '{{.NCPU}}'
if ($LASTEXITCODE -ne 0) {
    throw 'Could not determine Docker CPU capacity.'
}

$dockerCpuCount = 0
if (-not [int]::TryParse($dockerCpuOutput.Trim(), [ref] $dockerCpuCount) -or $dockerCpuCount -lt 2) {
    throw 'At least two Docker CPUs are required.'
}

foreach ($image in @('postgres:16', 'mysql:8.4', 'sail-8.5/app')) {
    docker image inspect $image *> $null

    if ($LASTEXITCODE -ne 0) {
        throw "Required image is not already available locally: $image"
    }
}

$runId = [guid]::NewGuid().ToString('N').Substring(0, 8)
$resourceLabel = "reviewedby.integration.run=$runId"

$network = "reviewedby-it-$runId"
$pgName = "reviewedby-pg-$runId"
$mysqlName = "reviewedby-mysql-$runId"
$pgRunnerName = "reviewedby-runner-pg-$runId"
$mysqlRunnerName = "reviewedby-runner-mysql-$runId"

$pgAlias = "reviewedby-pg-$runId"
$mysqlAlias = "reviewedby-mysql-$runId"
$pgDb = "reviewed_by_itest_$runId"
$mysqlDb = "reviewed_by_itest_$runId"

$tempDirectory = Join-Path $env:TEMP "reviewedby-it-$runId"
$pgServerEnvFile = Join-Path $tempDirectory 'pg-server.env'
$pgInitSqlFile = Join-Path $tempDirectory 'pg-init.sql'
$mysqlServerEnvFile = Join-Path $tempDirectory 'mysql-server.env'
$mysqlInitSqlFile = Join-Path $tempDirectory 'mysql-init.sql'
$pgRunnerEnvFile = Join-Path $tempDirectory 'pg-runner.env'
$mysqlRunnerEnvFile = Join-Path $tempDirectory 'mysql-runner.env'
$emptyEnvFile = Join-Path $tempDirectory 'empty.env'

$utf8NoBom = [System.Text.UTF8Encoding]::new($false)

$script:resourceLabel = $resourceLabel
$script:network = $network
$script:tempDirectory = $tempDirectory
$script:currentSid = [System.Security.Principal.WindowsIdentity]::GetCurrent().User
$script:utf8NoBom = $utf8NoBom
$script:scriptExitCode = 0
$script:pgTestExitCode = $null
$script:mysqlTestExitCode = $null

function New-PrivateDirectory {
    param(
        [Parameter(Mandatory = $true)]
        [string] $Path
    )

    if (-not ('ReviewedByMigrationNativeDirectory' -as [type])) {
        $nativeSource = @'
using System;
using System.ComponentModel;
using System.Runtime.InteropServices;

public static class ReviewedByMigrationNativeDirectory
{
    [StructLayout(LayoutKind.Sequential)]
    private struct SecurityAttributes
    {
        public int Length;
        public IntPtr SecurityDescriptor;
        [MarshalAs(UnmanagedType.Bool)]
        public bool InheritHandle;
    }

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true, EntryPoint = "CreateDirectoryW")]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool CreateDirectory(
        string path,
        ref SecurityAttributes securityAttributes
    );

    public static void CreateWithSecurity(string path, byte[] securityDescriptor)
    {
        IntPtr descriptor = Marshal.AllocHGlobal(securityDescriptor.Length);

        try
        {
            Marshal.Copy(securityDescriptor, 0, descriptor, securityDescriptor.Length);
            SecurityAttributes attributes = new SecurityAttributes();
            attributes.Length = Marshal.SizeOf(typeof(SecurityAttributes));
            attributes.SecurityDescriptor = descriptor;
            attributes.InheritHandle = false;

            if (!CreateDirectory(path, ref attributes))
            {
                throw new Win32Exception(Marshal.GetLastWin32Error());
            }
        }
        finally
        {
            Marshal.FreeHGlobal(descriptor);
        }
    }
}
'@
        Add-Type -TypeDefinition $nativeSource -ErrorAction Stop
    }

    $acl = [System.Security.AccessControl.DirectorySecurity]::new()
    $acl.SetAccessRuleProtection($true, $false)
    $acl.SetOwner($script:currentSid)

    $inheritance = [System.Security.AccessControl.InheritanceFlags]::ContainerInherit `
        -bor [System.Security.AccessControl.InheritanceFlags]::ObjectInherit

    $rule = [System.Security.AccessControl.FileSystemAccessRule]::new(
        $script:currentSid,
        [System.Security.AccessControl.FileSystemRights]::FullControl,
        $inheritance,
        [System.Security.AccessControl.PropagationFlags]::None,
        [System.Security.AccessControl.AccessControlType]::Allow
    )

    $acl.AddAccessRule($rule)

    [ReviewedByMigrationNativeDirectory]::CreateWithSecurity(
        $Path,
        $acl.GetSecurityDescriptorBinaryForm()
    )

    $actualAcl = Get-Acl -LiteralPath $Path -ErrorAction Stop
    $actualOwner = $actualAcl.GetOwner([System.Security.Principal.SecurityIdentifier])
    $item = Get-Item -LiteralPath $Path -Force -ErrorAction Stop
    $expectedAccess = $acl.GetSecurityDescriptorSddlForm(
        [System.Security.AccessControl.AccessControlSections]::Access
    )
    $actualAccess = $actualAcl.GetSecurityDescriptorSddlForm(
        [System.Security.AccessControl.AccessControlSections]::Access
    )

    if (-not $item.PSIsContainer -or
        ($item.Attributes -band [System.IO.FileAttributes]::ReparsePoint) -ne 0 -or
        $actualOwner.Value -ne $script:currentSid.Value -or
        -not $actualAcl.AreAccessRulesProtected -or
        $actualAccess -ne $expectedAccess) {
        throw 'The private temporary directory ACL is not restricted to the current user.'
    }
}

function New-PrivateFile {
    param(
        [Parameter(Mandatory = $true)]
        [string] $Path
    )

    $acl = [System.Security.AccessControl.FileSecurity]::new()
    $acl.SetAccessRuleProtection($true, $false)
    $acl.SetOwner($script:currentSid)

    $rule = [System.Security.AccessControl.FileSystemAccessRule]::new(
        $script:currentSid,
        [System.Security.AccessControl.FileSystemRights]::FullControl,
        [System.Security.AccessControl.AccessControlType]::Allow
    )

    $acl.AddAccessRule($rule)

    $stream = [System.IO.FileStream]::new(
        $Path,
        [System.IO.FileMode]::CreateNew,
        [System.Security.AccessControl.FileSystemRights]::FullControl,
        [System.IO.FileShare]::None,
        4096,
        [System.IO.FileOptions]::None,
        $acl
    )
    $stream.Dispose()
}

function Write-PrivateTextFile {
    param(
        [Parameter(Mandatory = $true)]
        [string] $Path,

        [Parameter(Mandatory = $true)]
        [string] $Content
    )

    New-PrivateFile -Path $Path
    [System.IO.File]::WriteAllText($Path, $Content, $script:utf8NoBom)
}

function Write-PrivateEnvironmentFile {
    param(
        [Parameter(Mandatory = $true)]
        [string] $Path,

        [Parameter(Mandatory = $true)]
        [string[]] $Lines
    )

    Write-PrivateTextFile -Path $Path -Content (($Lines -join "`n") + "`n")
}

function New-TemporaryHexSecret {
    $bytes = New-Object byte[] 32
    $generator = [System.Security.Cryptography.RandomNumberGenerator]::Create()

    try {
        $generator.GetBytes($bytes)
    }
    finally {
        $generator.Dispose()
    }

    return [System.BitConverter]::ToString($bytes).Replace('-', '').ToLowerInvariant()
}

function Wait-ForContainerHealth {
    param(
        [Parameter(Mandatory = $true)]
        [string] $ContainerName
    )

    $deadline = (Get-Date).AddMinutes(3)

    while ((Get-Date) -lt $deadline) {
        $health = docker inspect --format '{{.State.Health.Status}}' $ContainerName
        $inspectExitCode = $LASTEXITCODE

        if ($inspectExitCode -ne 0) {
            throw "Could not inspect health for container $ContainerName."
        }

        $health = $health.Trim()

        if ($health -eq 'healthy') {
            return
        }

        if ($health -eq 'unhealthy') {
            throw "Container $ContainerName became unhealthy."
        }

        Start-Sleep -Seconds 2
    }

    throw "Container $ContainerName did not become healthy within three minutes."
}

function Remove-RunContainers {
    param(
        [Parameter(Mandatory = $true)]
        [string[]] $Names
    )

    foreach ($containerName in $Names) {
        $containerIds = @(
            docker container ls --all --quiet `
                --filter "name=^/$($containerName)$" `
                --filter "label=$script:resourceLabel"
        )

        if ($LASTEXITCODE -ne 0) {
            [Console]::Error.WriteLine("Could not look up test container $containerName.")
            if ($script:scriptExitCode -eq 0) {
                $script:scriptExitCode = 1
            }
            continue
        }

        foreach ($containerId in $containerIds) {
            if ([string]::IsNullOrWhiteSpace($containerId)) {
                continue
            }

            docker container rm --force $containerId | Out-Null
            if ($LASTEXITCODE -ne 0) {
                [Console]::Error.WriteLine("Could not remove test container $containerName.")
                if ($script:scriptExitCode -eq 0) {
                    $script:scriptExitCode = 1
                }
            }
        }
    }
}

function Remove-RunNetwork {
    $networkIds = @(
        docker network ls --quiet `
            --filter "name=^$($script:network)$" `
            --filter "label=$script:resourceLabel"
    )

    if ($LASTEXITCODE -ne 0) {
        [Console]::Error.WriteLine("Could not look up test network $script:network.")
        if ($script:scriptExitCode -eq 0) {
            $script:scriptExitCode = 1
        }
        return
    }

    foreach ($networkId in $networkIds) {
        if ([string]::IsNullOrWhiteSpace($networkId)) {
            continue
        }

        docker network rm $networkId | Out-Null
        if ($LASTEXITCODE -ne 0) {
            [Console]::Error.WriteLine("Could not remove test network $script:network.")
            if ($script:scriptExitCode -eq 0) {
                $script:scriptExitCode = 1
            }
        }
    }
}

function Remove-PrivateTemporaryDirectory {
    if (-not (Test-Path -LiteralPath $script:tempDirectory -PathType Container)) {
        return
    }

    try {
        $directory = Get-Item -LiteralPath $script:tempDirectory -Force -ErrorAction Stop

        if (-not $directory.PSIsContainer -or
            ($directory.Attributes -band [System.IO.FileAttributes]::ReparsePoint) -ne 0) {
            throw 'The private temporary path is not a normal directory.'
        }

        $items = @(Get-ChildItem -LiteralPath $script:tempDirectory -Force -ErrorAction Stop)

        foreach ($item in $items) {
            if ($item.PSIsContainer -or
                ($item.Attributes -band [System.IO.FileAttributes]::ReparsePoint) -ne 0) {
                throw 'Unexpected directory or reparse point found in the private temporary directory.'
            }
        }

        foreach ($item in $items) {
            Remove-Item -LiteralPath $item.FullName -Force -ErrorAction Stop
        }

        Remove-Item -LiteralPath $directory.FullName -Force -ErrorAction Stop
    }
    catch {
        [Console]::Error.WriteLine('Could not remove the private temporary directory.')
        if ($script:scriptExitCode -eq 0) {
            $script:scriptExitCode = 1
        }
    }
}

try {
    New-PrivateDirectory -Path $tempDirectory

    $pgPassword = New-TemporaryHexSecret
    $pgBootstrapPassword = New-TemporaryHexSecret
    $mysqlPassword = New-TemporaryHexSecret
    $mysqlRootPassword = New-TemporaryHexSecret

    $pgInitSql = @"
CREATE ROLE reviewer_test
    LOGIN
    PASSWORD '$pgPassword'
    NOSUPERUSER
    NOCREATEDB
    NOCREATEROLE
    NOREPLICATION
    NOBYPASSRLS;
ALTER ROLE reviewer_test SET search_path = public;
CREATE DATABASE "$pgDb" OWNER reviewer_test;
"@

    Write-PrivateTextFile -Path $pgInitSqlFile -Content $pgInitSql

    $mysqlInitSql = @"
CREATE USER 'reviewer_test'@'%' IDENTIFIED BY '$mysqlPassword';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES
        ON $mysqlDb.* TO 'reviewer_test'@'%';
"@

    Write-PrivateTextFile -Path $mysqlInitSqlFile -Content $mysqlInitSql

    Write-PrivateEnvironmentFile -Path $pgServerEnvFile -Lines @(
        'POSTGRES_USER=reviewedby_bootstrap'
        "POSTGRES_PASSWORD=$pgBootstrapPassword"
        'POSTGRES_HOST_AUTH_METHOD=scram-sha-256'
        'POSTGRES_DB=postgres'
    )

    Write-PrivateEnvironmentFile -Path $mysqlServerEnvFile -Lines @(
        "MYSQL_ROOT_PASSWORD=$mysqlRootPassword"
        'MYSQL_ROOT_HOST=localhost'
        "MYSQL_DATABASE=$mysqlDb"
        "REVIEWED_BY_ITEST_MYSQL_PASSWORD=$mysqlPassword"
    )

    Write-PrivateEnvironmentFile -Path $pgRunnerEnvFile -Lines @(
        'APP_ENV=testing'
        'APP_DEBUG=false'
        'LOG_CHANNEL=stderr'
        'CACHE_DRIVER=array'
        'SESSION_DRIVER=array'
        'QUEUE_CONNECTION=sync'
        'DB_CONNECTION=pgsql'
        "DB_HOST=$pgAlias"
        'DB_PORT=5432'
        "DB_DATABASE=$pgDb"
        'DB_USERNAME=reviewer_test'
        "DB_PASSWORD=$pgPassword"
        'REVIEWED_BY_ITEST_DRIVER=pgsql'
        "REVIEWED_BY_ITEST_HOST=$pgAlias"
        "REVIEWED_BY_ITEST_TARGET=$pgDb"
    )

    Write-PrivateEnvironmentFile -Path $mysqlRunnerEnvFile -Lines @(
        'APP_ENV=testing'
        'APP_DEBUG=false'
        'LOG_CHANNEL=stderr'
        'CACHE_DRIVER=array'
        'SESSION_DRIVER=array'
        'QUEUE_CONNECTION=sync'
        'DB_CONNECTION=mysql'
        "DB_HOST=$mysqlAlias"
        'DB_PORT=3306'
        "DB_DATABASE=$mysqlDb"
        'DB_USERNAME=reviewer_test'
        "DB_PASSWORD=$mysqlPassword"
        'REVIEWED_BY_ITEST_DRIVER=mysql'
        "REVIEWED_BY_ITEST_HOST=$mysqlAlias"
        "REVIEWED_BY_ITEST_TARGET=$mysqlDb"
    )

    docker network create --internal --label $resourceLabel $network | Out-Null
    if ($LASTEXITCODE -ne 0) {
        throw "Could not create the isolated network $network."
    }

    docker run --detach `
        --name $pgName `
        --label $resourceLabel `
        --network $network `
        --network-alias $pgAlias `
        --tmpfs /var/lib/postgresql/data:rw,nosuid,size=1g `
        --shm-size 256m `
        --health-cmd "pg_isready -q -h 127.0.0.1 -U reviewer_test -d $pgDb" `
        --health-interval 2s `
        --health-timeout 3s `
        --health-retries 60 `
        --health-start-period 10s `
        --mount "type=bind,source=$pgInitSqlFile,target=/docker-entrypoint-initdb.d/10-reviewedby-test.sql,readonly" `
        --env-file $pgServerEnvFile `
        postgres:16 | Out-Null

    if ($LASTEXITCODE -ne 0) {
        throw "Could not start disposable PostgreSQL 16 container $pgName."
    }

    docker run --detach `
        --name $mysqlName `
        --label $resourceLabel `
        --network $network `
        --network-alias $mysqlAlias `
        --tmpfs /var/lib/mysql:rw,nosuid,size=1g `
        --health-cmd 'MYSQL_PWD=$REVIEWED_BY_ITEST_MYSQL_PASSWORD mysqladmin ping --protocol=TCP -h 127.0.0.1 -u reviewer_test --silent' `
        --health-interval 2s `
        --health-timeout 3s `
        --health-retries 60 `
        --health-start-period 10s `
        --env-file $mysqlServerEnvFile `
        --mount "type=bind,source=$mysqlInitSqlFile,target=/docker-entrypoint-initdb.d/10-reviewedby-grants.sql,readonly" `
        mysql:8.4 | Out-Null

    if ($LASTEXITCODE -ne 0) {
        throw "Could not start disposable MySQL 8.4 container $mysqlName."
    }

    Wait-ForContainerHealth -ContainerName $pgName
    Wait-ForContainerHealth -ContainerName $mysqlName

    $testingEnvFile = Join-Path $repo '.env.testing'
    if (Test-Path -LiteralPath $testingEnvFile) {
        throw 'Refusing to run while the repository .env.testing file exists.'
    }

    $emptyEnvFile = Join-Path $tempDirectory 'empty.env'
    New-PrivateFile -Path $emptyEnvFile

    docker run --rm `
        --name $pgRunnerName `
        --label $resourceLabel `
        --network $network `
        --mount "type=bind,source=$repo,target=/var/www/html,readonly" `
        --mount "type=bind,source=$emptyEnvFile,target=/var/www/html/.env,readonly" `
        --tmpfs /var/www/html/storage:rw,size=128m `
        --tmpfs /var/www/html/bootstrap/cache:rw,size=64m `
        --tmpfs /tmp:rw,size=64m `
        --workdir /var/www/html `
        --user 0:0 `
        --env-file $pgRunnerEnvFile `
        --entrypoint sh `
        sail-8.5/app `
        -lc 'mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache /tmp/phpunit-cache && php vendor/bin/phpunit --no-configuration --bootstrap tests/Integration/ReviewedByMigrationIntegrationBootstrap.php --do-not-cache-result tests/Integration/ReviewedByMigrationIntegrationTest.php'

    $script:pgTestExitCode = $LASTEXITCODE

    docker run --rm `
        --name $mysqlRunnerName `
        --label $resourceLabel `
        --network $network `
        --mount "type=bind,source=$repo,target=/var/www/html,readonly" `
        --mount "type=bind,source=$emptyEnvFile,target=/var/www/html/.env,readonly" `
        --tmpfs /var/www/html/storage:rw,size=128m `
        --tmpfs /var/www/html/bootstrap/cache:rw,size=64m `
        --tmpfs /tmp:rw,size=64m `
        --workdir /var/www/html `
        --user 0:0 `
        --env-file $mysqlRunnerEnvFile `
        --entrypoint sh `
        sail-8.5/app `
        -lc 'mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache /tmp/phpunit-cache && php vendor/bin/phpunit --no-configuration --bootstrap tests/Integration/ReviewedByMigrationIntegrationBootstrap.php --do-not-cache-result tests/Integration/ReviewedByMigrationIntegrationTest.php'

    $script:mysqlTestExitCode = $LASTEXITCODE

    if ($script:pgTestExitCode -ne 0) {
        $script:scriptExitCode = $script:pgTestExitCode
    }

    if ($script:mysqlTestExitCode -ne 0 -and $script:scriptExitCode -eq 0) {
        $script:scriptExitCode = $script:mysqlTestExitCode
    }
}
catch {
    [Console]::Error.WriteLine($_.Exception.Message)

    if ($script:scriptExitCode -eq 0) {
        if ($script:pgTestExitCode -is [int] -and $script:pgTestExitCode -ne 0) {
            $script:scriptExitCode = $script:pgTestExitCode
        }
        elseif ($script:mysqlTestExitCode -is [int] -and $script:mysqlTestExitCode -ne 0) {
            $script:scriptExitCode = $script:mysqlTestExitCode
        }
        else {
            $script:scriptExitCode = 1
        }
    }
}
finally {
    Remove-RunContainers -Names @(
        $mysqlRunnerName,
        $pgRunnerName,
        $mysqlName,
        $pgName
    )

    Remove-RunNetwork
    Remove-PrivateTemporaryDirectory
}

exit $script:scriptExitCode
