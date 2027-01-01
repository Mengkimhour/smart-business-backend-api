#!/bin/sh
# Brings a backup back into a NEW database or an EMPTY folder. It never changes existing data.
#   restore.sh list
#   restore.sh verify   daily/2027-01-01_020000
#   restore.sh database daily/2027-01-01_020000 sbs_restored
#   restore.sh files    daily/2027-01-01_020000 /restore
set -eu
. /usr/local/bin/common.sh

backup() {
    folder="$DIR/$1"
    [ -f "$folder/SHA256SUMS" ] || { log "there is no backup $1"; exit 1; }
    (cd "$folder" && sha256sum -c SHA256SUMS) || { log 'the files were changed or are damaged'; exit 1; }
}

case "${1:-}" in
    list)
        cd "$DIR" && du -sh daily/* weekly/* monthly/* 2>/dev/null
        ;;
    verify)
        # A real restore into a database that is removed again
        backup "$2"
        name="sbs_verify_$$"
        createdb "$name"
        trap 'dropdb --if-exists "$name"' EXIT
        pg_restore --exit-on-error --no-owner -d "$name" "$folder/database.dump"
        psql -d "$name" -Atc "SELECT 'orders ' || COUNT(*) || ', total ' || COALESCE(SUM(total), 0) FROM sales UNION ALL SELECT 'payments ' || COUNT(*) FROM payments UNION ALL SELECT 'stock movements ' || COUNT(*) FROM inventory_movements"
        tar -tzf "$folder/files.tar.gz" | grep -vc '/$' | sed 's/^/files /' || true
        log "$1 $2: good"
        ;;
    database)
        backup "$2"
        echo "$3" | grep -Eq '^[a-z][a-z0-9_]{2,40}$' || { log 'use a simple name, for example sbs_restored'; exit 1; }
        # createdb stops when the database exists
        createdb --owner="$APP_DB_USER" "$3"
        pg_restore --exit-on-error --no-owner --role="$APP_DB_USER" -d "$3" "$folder/database.dump"
        psql -d "$3" -qc "REVOKE ALL ON DATABASE \"$3\" FROM PUBLIC"
        log "restored into the new database $3. Set DB_DATABASE=$3 and start the application."
        ;;
    files)
        backup "$2"
        [ -d "$3" ] && [ -z "$(ls -A "$3")" ] || { log "$3 must be an empty folder"; exit 1; }
        tar -C "$3" -xzf "$folder/files.tar.gz"
        log "files are in $3"
        ;;
    *)
        sed -n '2,6p' "$0"
        exit 1
        ;;
esac
