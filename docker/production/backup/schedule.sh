#!/bin/sh
# Waits for BACKUP_TIME every day. Starts at once when the last good backup is older than a day.
set -eu
. /usr/local/bin/common.sh

time=${BACKUP_TIME:-02:00}
echo "$time" | grep -Eq '^([01][0-9]|2[0-3]):[0-5][0-9]$' || { log "BACKUP_TIME must look like 02:00"; exit 1; }
trap 'exit 0' TERM INT

age() { [ -f "$DIR/last-success" ] && echo $(($(date +%s) - $(cat "$DIR/last-success"))) || echo 999999; }
run() { backup.sh || log 'next try in 15 minutes'; }

until pg_isready -q; do sleep 2 & wait $!; done
# A new installation has no tables yet
until [ "$(psql -Atqc "SELECT to_regclass('public.sales') IS NOT NULL")" = t ]; do sleep 5 & wait $!; done

log "every day at $time ($(date +%Z))"
last=
while true; do
    today=$(date +%F)
    if [ "$(age)" -gt 90000 ]; then
        run
        [ "$(age)" -gt 90000 ] && { sleep 900 & wait $!; }
    elif [ "$(date +%H:%M)" = "$time" ] && [ "$last" != "$today" ]; then
        run
        last=$today
    fi
    sleep 20 & wait $!
done
