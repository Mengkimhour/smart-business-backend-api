#!/bin/sh
# shellcheck disable=SC2034
# Shared by the backup scripts.
umask 077
DIR=${BACKUP_DIR:-/backups}
UPLOADS=${UPLOADS_DIR:-/uploads}

log() { echo "$(date -u +%FT%TZ) backup: $*"; }

# A number between 1 and 1000, or the default. A typing mistake must never delete all backups.
number() {
    case "$1" in '' | *[!0-9]* | 0*) echo "$2" ;; *) [ "$1" -le 1000 ] && echo "$1" || echo "$2" ;; esac
}
