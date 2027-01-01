# pg_dump must not be older than the server: use the same version as the service "postgres".
FROM postgres:16-alpine
RUN apk add --no-cache rclone tini tzdata
COPY --chmod=755 *.sh /usr/local/bin/
ENTRYPOINT ["/sbin/tini", "--"]
CMD ["schedule.sh"]
