#!/bin/sh
# One backup: database + uploaded files. It counts only after both were read back successfully.
set -eu
# shellcheck source=common.sh
. /usr/local/bin/common.sh

stamp=$(date +%Y-%m-%d_%H%M%S)
work="$DIR/.working-$stamp"
mkdir -p "$DIR/daily" "$DIR/weekly" "$DIR/monthly"
chmod 700 "$DIR/daily" "$DIR/weekly" "$DIR/monthly"
chmod 700 "$DIR" 2>/dev/null || log "note: $DIR belongs to another user. Make sure that only administrators can read it."

finish() {
    code=$?
    rm -rf "$work"
    if [ "$code" != 0 ]; then
        log "FAILED. The older backups are still there. Nothing was deleted."
        date -u +%FT%TZ >"$DIR/last-failure"
    fi
}
trap finish EXIT
mkdir "$work"

log "start $stamp"
# The custom format is compressed, and pg_restore can check it and restore single tables
pg_dump --format=custom --compress=6 --no-owner --no-privileges --file="$work/database.dump"
pg_restore --list "$work/database.dump" | grep -q 'TABLE DATA public sales ' || { log 'the dump has no orders table'; exit 1; }

tar -C "$UPLOADS" -czf "$work/files.tar.gz" .
tar -tzf "$work/files.tar.gz" >/dev/null

(cd "$work" && sha256sum database.dump files.tar.gz >SHA256SUMS && sha256sum -c SHA256SUMS >/dev/null)
chmod 600 "$work"/*
chmod 700 "$work"

# The folder gets its name only when it is complete
target="$DIR/daily/$stamp"
mv "$work" "$target"

# The same files again under weekly/ (Sunday) and monthly/ (day 1). Hard links need no extra space.
# Only the first backup of that day, so that extra backups do not push older weeks and months out.
copy_to() { ls -d "$DIR/$1/$(date +%F)"_* >/dev/null 2>&1 || cp -al "$target" "$DIR/$1/$stamp"; }
[ "$(date +%u)" = 7 ] && copy_to weekly
[ "$(date +%d)" = 01 ] && copy_to monthly
# The first backup is also the first weekly and monthly one
[ -n "$(ls "$DIR/weekly")" ] || copy_to weekly
[ -n "$(ls "$DIR/monthly")" ] || copy_to monthly

date +%s >"$DIR/last-success"
log "saved $target ($(du -sh "$target" | cut -f1))"

# Only folders with a backup name are ever removed, and everything of the newest days stays.
# Days are counted, not folders: three backups on one day are still one day.
prune() {
    keep=$(number "$2" "$3")
    names=$(find "$DIR/$1" -mindepth 1 -maxdepth 1 -type d -exec basename {} \; | grep -E '^[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{6}$' || true)
    oldest_day=$(echo "$names" | cut -c1-10 | sort -ru | sed -n "${keep}p")
    [ -n "$oldest_day" ] || return 0
    echo "$names" | sort | awk -v day="$oldest_day" 'substr($0, 1, 10) < day' | while read -r old; do
        [ -n "$old" ] || continue
        rm -rf "${DIR:?}/$1/$old"
        log "removed $1/$old (keeps the newest $keep)"
    done
}
prune daily "${BACKUP_KEEP_DAILY:-7}" 7
prune weekly "${BACKUP_KEEP_WEEKLY:-4}" 4
prune monthly "${BACKUP_KEEP_MONTHLY:-3}" 3

# A copy on another computer. "copy" never deletes anything there.
if [ -n "${BACKUP_REMOTE:-}" ]; then
    rclone copy --config /run/secrets/rclone.conf "$target" "$BACKUP_REMOTE/$stamp"
    rclone check --config /run/secrets/rclone.conf --one-way "$target" "$BACKUP_REMOTE/$stamp"
    log "copied to the other server"
else
    log 'WARNING: BACKUP_REMOTE is empty. A broken server would take the backups with it.'
fi
