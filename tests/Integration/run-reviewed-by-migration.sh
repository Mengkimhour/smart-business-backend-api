#!/usr/bin/env bash
# Linux and macOS version of run-reviewed-by-migration.ps1 (PostgreSQL part).
# Starts its own throw-away PostgreSQL 16 in Docker, runs the migration test, and removes everything.
# It never uses the database from .env.
# Needs: docker, "composer install", and the images postgres:16 and sail-8.5/app.
set -euo pipefail

repo="$(cd "$(dirname "$0")/../.." && pwd)"
image="${PHP_IMAGE:-sail-8.5/app}"
id="$(od -An -N4 -tx1 /dev/urandom | tr -d ' \n')"
password="$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')"
network="reviewedby-it-$id"
server="reviewedby-pg-$id"
database="reviewed_by_itest_$id"
label="reviewedby.integration.run=$id"
work="$(mktemp -d)"

[ -f "$repo/vendor/autoload.php" ] || { echo "Run \"composer install\" first." >&2; exit 1; }
[ ! -e "$repo/.env.testing" ] || { echo "Refusing to run while .env.testing exists." >&2; exit 1; }

cleanup() {
    docker rm -f "$server" >/dev/null 2>&1 || true
    docker network rm "$network" >/dev/null 2>&1 || true
    rm -rf "$work"
}
trap cleanup EXIT

: > "$work/empty.env"
printf 'POSTGRES_USER=reviewedby_bootstrap\nPOSTGRES_PASSWORD=%s\nPOSTGRES_DB=postgres\n' "$password" > "$work/server.env"
# The test refuses to run as a superuser
cat > "$work/init.sql" <<SQL
CREATE ROLE reviewer_test LOGIN PASSWORD '$password' NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS;
ALTER ROLE reviewer_test SET search_path = public;
CREATE DATABASE "$database" OWNER reviewer_test;
SQL
chmod 755 "$work"
chmod 644 "$work/init.sql"
cat > "$work/runner.env" <<ENV
APP_ENV=testing
APP_DEBUG=false
LOG_CHANNEL=stderr
CACHE_DRIVER=array
SESSION_DRIVER=array
QUEUE_CONNECTION=sync
DB_CONNECTION=pgsql
DB_HOST=$server
DB_PORT=5432
DB_DATABASE=$database
DB_USERNAME=reviewer_test
DB_PASSWORD=$password
REVIEWED_BY_ITEST_DRIVER=pgsql
REVIEWED_BY_ITEST_HOST=$server
REVIEWED_BY_ITEST_TARGET=$database
ENV

docker network create --internal --label "$label" "$network" >/dev/null
docker run --detach --name "$server" --label "$label" --network "$network" \
    --tmpfs /var/lib/postgresql/data:rw,nosuid,size=512m \
    --mount "type=bind,source=$work/init.sql,target=/docker-entrypoint-initdb.d/10-init.sql,readonly" --env-file "$work/server.env" postgres:16 >/dev/null

for _ in $(seq 1 60); do
    # -h: the first start of the image listens only on the socket
    docker exec "$server" pg_isready -q -h 127.0.0.1 -U reviewer_test -d "$database" && ready=1 && break
    sleep 1
done
[ "${ready:-0}" = 1 ] || { echo "PostgreSQL did not start." >&2; exit 1; }

# Hide the .env of the project, if there is one
hide=()
[ ! -e "$repo/.env" ] || hide=(--mount "type=bind,source=$work/empty.env,target=/app/.env,readonly")

docker run --rm --label "$label" --network "$network" --env-file "$work/runner.env" \
    --mount "type=bind,source=$repo,target=/app,readonly" \
    ${hide[@]+"${hide[@]}"} \
    --tmpfs /app/storage:rw,size=128m --tmpfs /app/bootstrap/cache:rw,size=64m --tmpfs /tmp:rw,size=64m \
    --workdir /app --user 0:0 --entrypoint sh "$image" -c \
    'mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs &&
     php vendor/bin/phpunit --no-configuration --bootstrap tests/Integration/ReviewedByMigrationIntegrationBootstrap.php \
         --do-not-cache-result tests/Integration/ReviewedByMigrationIntegrationTest.php'
