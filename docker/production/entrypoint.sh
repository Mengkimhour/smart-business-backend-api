#!/bin/sh
# Starts one role of the application image: web, queue, scheduler or migrate. Anything else runs as a command.
set -eu
cd /var/www/html

fail() { echo "sbs: $*" >&2; exit 1; }

check_settings() {
    [ -n "${APP_KEY:-}" ] || fail 'APP_KEY is empty. Create one with "php artisan key:generate --show" (see DEPLOYMENT.md).'
    [ "${APP_ENV:-}" = production ] || fail 'APP_ENV must be "production".'
    case "${APP_DEBUG:-false}" in false | 0 | '') ;; *) fail 'APP_DEBUG must be false. It would show secrets to visitors.' ;; esac
    case "${DB_PASSWORD:-}" in '' | password | secret | change-me* | CHANGE*) fail 'DB_PASSWORD is empty or a common word.' ;; esac
}

prepare() {
    check_settings
    php artisan config:cache >/dev/null
    php artisan route:cache >/dev/null
    php artisan event:cache >/dev/null
    php artisan view:cache >/dev/null
}

case "${1:-web}" in
    web)
        prepare
        exec php-fpm --nodaemonize
        ;;
    queue)
        prepare
        # Ends after an hour, or when the database connection is lost. Docker starts it again.
        exec php artisan queue:work database --queue=emails,default --sleep=1 --tries=3 --timeout=60 --max-time=3600
        ;;
    scheduler)
        prepare
        exec php artisan schedule:work
        ;;
    migrate)
        prepare
        # --isolated: only one container changes the database, also when two start at once. Its lock is in
        # the database, so the very first run, on an empty database, works without it.
        if php artisan migrate:status >/dev/null 2>&1; then
            php artisan migrate --force --isolated
        else
            php artisan migrate --force
        fi
        exec php artisan db:seed --class=PermissionSeeder --force
        ;;
    *)
        exec "$@"
        ;;
esac
