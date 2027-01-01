# pg_dump must not be older than the server: use the same version as the service "postgres".
FROM postgres:16-alpine
RUN apk upgrade --no-cache && apk add --no-cache rclone tini tzdata
COPY --chmod=755 *.sh /usr/local/bin/
ARG VERSION=dev REVISION=unknown
LABEL org.opencontainers.image.title="Angkor Mart backup" org.opencontainers.image.version="$VERSION" org.opencontainers.image.revision="$REVISION"
ENTRYPOINT ["/sbin/tini", "--"]
CMD ["schedule.sh"]
