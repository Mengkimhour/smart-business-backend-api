#!/usr/bin/env bash
# Runs the queue worker (compose service "queue").
#  - waits until the database has every migration; it never changes the database itself
#  - starts the worker again when it ends, and with QUEUE_WATCH=1 when the code or .env changes
#  - on "docker compose stop" the current email is finished first
cd "$(dirname "$0")/.." || exit 1

stopping=0
worker=

stop() {
    stopping=1
    [ -n "$worker" ] && kill -TERM "$worker" 2>/dev/null
}
trap stop TERM INT

say() { echo "$(date -u +%FT%TZ) $*"; }

# A plain "sleep" would delay the stop signal
pause() { sleep "$1" & wait $!; }

database_ready() { php artisan migrate:status --pending 2>/dev/null | grep -q 'No pending migrations'; }

code_state() {
    find app bootstrap/app.php config resources routes composer.lock .env -type f -printf '%p %T@\n' 2>/dev/null | sort | md5sum
}

while [ "$stopping" = 0 ]; do
    until database_ready; do
        say 'Waiting: the database is not ready. Missing tables? Run: docker compose exec -u sail laravel.test php artisan migrate'
        pause 5
        [ "$stopping" = 1 ] && exit 0
    done

    code=$(code_state)
    php artisan queue:work database --queue=emails,default --sleep=1 --tries=3 --timeout=60 --max-time=3600 &
    worker=$!
    [ "$stopping" = 1 ] && stop
    say 'Queue worker started.'

    while kill -0 "$worker" 2>/dev/null; do
        pause 3
        if [ "$stopping" = 0 ] && [ "${QUEUE_WATCH:-0}" = 1 ] && [ "$(code_state)" != "$code" ]; then
            say 'The code changed: the worker finishes its job and starts again.'
            kill -TERM "$worker" 2>/dev/null
            code=$(code_state)
        fi
    done
    wait "$worker"
    say "Queue worker ended (code $?)."
    worker=
done
