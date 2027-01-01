# Installing on a server

One Ubuntu server with Docker runs everything: nginx (web page, HTTPS), PHP-FPM (API), queue worker, scheduler, PostgreSQL and the daily backup. Only nginx is open to the internet.

```text
internet ── 80/443 ── web (nginx) ── app (PHP-FPM) ─┐
                                     queue          ├── postgres (network without internet)
                                     scheduler      │
                                     backup ────────┘
```

Replace `shop.example.com` with your own domain everywhere.

## What you need

- Ubuntu 24.04 with at least 2 CPU cores, 4 GB memory and 40 GB disk
- [Docker Engine with the Compose plugin](https://docs.docker.com/engine/install/ubuntu/), version 2.24 or newer
- A domain whose DNS record (A, and AAAA for IPv6) shows the address of the server
- A Gmail app password, and the Google OAuth client if you use Google sign-in
- A second place for backups, see [BACKUP.md](BACKUP.md)

## First installation

1. Open only SSH and the web. Ports that Docker publishes go around `ufw`, so this system publishes only 80 and 443.

   ```bash
   sudo ufw allow OpenSSH && sudo ufw allow 80/tcp && sudo ufw allow 443/tcp && sudo ufw enable
   ```

2. Put both projects next to each other, for example in `/opt/sbs`:

   ```bash
   sudo mkdir -p /opt/sbs && sudo chown "$USER" /opt/sbs && cd /opt/sbs
   git clone <address of the backend> smart-business-backend-api
   git clone <address of the frontend> smart-business-frontend
   cd smart-business-backend-api
   sudo install -d -m 700 -o root -g root /var/backups/sbs
   ```

3. Create the settings. The file holds passwords, so only you may read it.

   ```bash
   cp .env.production.example .env.production && chmod 600 .env.production
   alias sbs='docker compose -f compose.production.yaml --env-file .env.production'
   sbs build
   docker run --rm sbs-api:latest php artisan key:generate --show     # APP_KEY
   openssl rand -hex 32                                               # DB_PASSWORD
   openssl rand -hex 32                                               # POSTGRES_ADMIN_PASSWORD
   nano .env.production
   ```

   Keep a copy of `.env.production` in a password manager. Without `APP_KEY`, encrypted values cannot be read after a restore.

4. Start. With `TLS=on` and no certificate, nginx answers only the check of Let's Encrypt.

   ```bash
   sbs up -d --wait
   sbs --profile tls run --rm --entrypoint certbot certbot certonly --webroot -w /var/www/acme \
       -d shop.example.com --email you@example.com --agree-tos --no-eff-email
   sbs restart web
   sbs --profile tls up -d
   ```

   Certbot now renews the certificate by itself, and nginx loads the new one within 6 hours. Test the renewal once: `sbs --profile tls exec certbot certbot renew --dry-run --webroot -w /var/www/acme`.

5. Create the business and its owner. The command asks for the password; there is no default.

   ```bash
   sbs exec app php artisan sbs:create-owner --business="My Shop" --name="Owner" --email="owner@example.com"
   ```

6. In the Google Cloud Console set the redirect address `https://shop.example.com/api/v1/auth/google/callback`.

7. Check it:

   ```bash
   sbs ps                                                   # every service "healthy", migrate "exited (0)"
   curl -fsS https://shop.example.com/health/ready          # {"status":"ok",...}
   curl -sI http://shop.example.com | head -n 3             # 301 to https
   sbs exec backup backup.sh                                # the first backup
   sbs exec app php artisan emails:status
   ```

8. When HTTPS has worked for some days, set `HSTS_SECONDS=31536000` and run `sbs up -d`. Browsers then refuse `http://` for this domain for a year, so do not do this earlier.

## Every update

```bash
sbs exec backup backup.sh                       # 1. always first
docker tag sbs-api:latest sbs-api:previous && docker tag sbs-web:latest sbs-web:previous
git pull && git -C ../smart-business-frontend pull
sbs build
sbs up -d --wait                                # migrations run first; the other services start after them
sbs exec app php artisan data:reconcile         # only reads
```

The page is away for some seconds while the containers change. Update the backend and the frontend together.

**Going back.** If nothing was sold with the new version: `RELEASE=previous` in `.env.production`, restore the backup into a new database ([BACKUP.md](BACKUP.md)), then `sbs up -d`. Do not use `migrate:rollback` on real data: it deletes what the newer tables hold.

## Moving an existing installation here

1. Stop the old system, so that nobody sells. Make a dump there: `pg_dump -Fc --no-owner --no-privileges ... > old.dump`, and copy `storage/app/public`.
2. Start only the database: `sbs up -d --wait postgres`.
3. Load the dump as the application user, into the empty database:
   `sbs exec -T postgres pg_restore --exit-on-error --no-owner --role=sbs_app -U postgres -d sbs < old.dump`
4. Use the **same `APP_KEY`** as the old system. Then `sbs up -d --wait`.
5. `docker run --rm -v sbs_uploads:/to -v "$PWD/public:/from:ro" alpine sh -c 'mkdir -p /to/public && cp -a /from/. /to/public/ && chown -R 82:82 /to'`
6. `sbs exec app php artisan data:reconcile` and compare the totals of some days with the old reports.

## Behind Cloudflare or another proxy

Visitors then seem to have the address of the proxy, and the sign-in limits would count all of them together. Write the networks of the proxy into `TRUSTED_PROXY_NETWORKS` (Cloudflare: <https://www.cloudflare.com/ips/>). Only these may tell the real address; `X-Forwarded-For` of everybody else is ignored. Also block all other addresses on ports 80 and 443 in the firewall of the server.

If the proxy does HTTPS and talks to this server without it, set `TLS=off`.

Limits: sign-in 20 per minute for one address and 5 wrong passwords for one account; signed-in users 300 requests per minute each and 3000 for one address, because a whole shop often shares one. All are in `.env.production`.

## Health and logs

| Address | Meaning |
| --- | --- |
| `/health/live` | PHP answers. |
| `/health/ready` | The database answers and files can be saved. Otherwise 503. Use this one for an uptime monitor. |

`sbs ps` shows the health of every service. All of them start again after a crash or a restart of the server. The queue worker restarts while the database is away and continues by itself.

```bash
sbs logs -f --tail 100 app            # errors of the application
sbs logs --since 1h web               # requests, without the secret parts of addresses
docker system df && df -h             # disk
```

Each service keeps at most 5 log files of 10 MB. Outside Docker, Laravel writes one file per day to `storage/logs` and keeps 14 (`LOG_DAILY_DAYS`). Passwords, tokens and password hashes are removed from every line.

Set up at least these alarms, for example with a free uptime service: `/health/ready` is not 200, the certificate ends in less than 14 days, the disk is over 80 % full, and `docker inspect -f '{{.State.Health.Status}}' sbs-backup-1` is not `healthy`.

## Security of the setup

- The application uses the database account `sbs_app` without administrator rights. It owns its tables only.
- PostgreSQL has no port, and its network has no way to the internet.
- The code in the containers belongs to root. PHP runs as `www-data` and can only write to `storage/`.
- Containers run without extra Linux rights and with limits for CPU, memory and processes.
- The entry script refuses to start with `APP_DEBUG=true`, without `APP_KEY` or with a common database password.
- Keep the server itself updated: `sudo apt install unattended-upgrades`. Build again every month to get new base images: `sbs build --pull && sbs up -d --wait`.
