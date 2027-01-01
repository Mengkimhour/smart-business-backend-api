#!/bin/sh
# Docker asks this for every role. 0 = healthy.
set -eu

case "${1:-web}" in
    web)
        # Through PHP-FPM, so it also finds a pool without free workers
        answer=$(SCRIPT_NAME=/index.php SCRIPT_FILENAME=/var/www/html/public/index.php REQUEST_METHOD=GET \
            REQUEST_URI=/health/ready SERVER_NAME=localhost REMOTE_ADDR=127.0.0.1 HTTP_ACCEPT=application/json \
            cgi-fcgi -bind -connect 127.0.0.1:9000)
        echo "$answer" | grep -q '"status":"ok"'
        ;;
    queue | scheduler)
        # Both write this file while they work (AppServiceProvider). One job may take 60 seconds.
        [ -n "$(find "/var/www/html/storage/framework/$1.alive" -mmin -3 2>/dev/null)" ]
        ;;
esac
