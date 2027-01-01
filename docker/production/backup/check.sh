#!/bin/sh
# Docker health check: unhealthy when there is no good backup of the last 26 hours.
. /usr/local/bin/common.sh
[ -f "$DIR/last-success" ] && [ $(($(date +%s) - $(cat "$DIR/last-success"))) -lt 93600 ]
