# Deploying Angkor Mart 1.0.0

This folder holds finished Docker images. You need no source code, and nothing is built on the server.

```text
internet ── 80/443 ── frontend (nginx: HTTPS, React page, pictures, reverse proxy)
                          └── backend (Laravel, PHP-FPM) ──┐
                              queue     (same image)       ├── postgres (network without internet)
                              scheduler (same image)       │
                              backup ──────────────────────┘
```

| Image | Used for | Archive |
| --- | --- | --- |
| `angkor-mart-frontend:1.0.0` | `frontend` | `angkor-mart-frontend-1.0.0.tar.gz` |
| `angkor-mart-backend:1.0.0` | `backend`, `queue`, `scheduler`, `migrate` | `angkor-mart-backend-1.0.0.tar.gz` |
| `angkor-mart-backup:1.0.0`, `postgres:16-alpine` | `backup`, `postgres` | `angkor-mart-database-1.0.0.tar.gz` |

Only `certbot/certbot:v5.12.1` comes from Docker Hub, and only when this server makes its own certificate.

Replace `shop.example.com` with your domain everywhere.

## 1. Server

| | Minimum | Recommended |
| --- | --- | --- |
| For | 1 branch, 5 users, 100 orders a day | 3 branches, 15 users, 500 orders a day |
| CPU | 2 cores, x86-64 (`linux/amd64`) | 4 cores |
| Memory | 4 GB | 8 GB |
| SSD | 40 GB | 80 GB, more with many pictures |

- All services together may use about 3 GB of memory (limits in `compose.production.yaml`).
- The images do not run on ARM servers.
- Linux with Docker Engine and the Compose plugin **2.24 or newer**. Tested with Docker 29.9 and Compose 5.6. Check: `docker version && docker compose version`.
- Open from the internet: 80 and 443 (TCP), and SSH. Ports of Docker go around `ufw`; this setup publishes only 80 and 443.

## 2. Load the images

```bash
sudo mkdir -p /opt/angkor-mart && sudo chown "$USER" /opt/angkor-mart
# copy this folder to /opt/angkor-mart, for example with scp or rsync (also the hidden file .env.production.example)
cd /opt/angkor-mart
sha256sum -c SHA256SUMS
for file in angkor-mart-*.tar.gz; do docker load -i "$file"; done
docker images | grep -E 'angkor-mart|postgres'
```

## 3. Settings

```bash
cp .env.production.example .env.production && chmod 600 .env.production
docker run --rm angkor-mart-backend:1.0.0 php artisan key:generate --show   # APP_KEY
openssl rand -hex 32                                                        # DB_PASSWORD
openssl rand -hex 32                                                        # POSTGRES_ADMIN_PASSWORD
nano .env.production
sudo install -d -m 700 /var/backups/angkor-mart
```

| Value | Meaning |
| --- | --- |
| `DOMAIN` | The name without `https://` |
| `APP_URL`, `FRONTEND_URL` | `https://` and the same name |
| `APP_KEY` | Needed. Use the **old** key when you move an existing database. |
| `DB_PASSWORD`, `POSTGRES_ADMIN_PASSWORD` | Two different long passwords. Set them before the first start: PostgreSQL saves them then. |
| `TLS` | `on`: this server does HTTPS. `off`: a proxy in front does it. |
| `MAIL_*`, `GOOGLE_*` | See sections 6 and 7 |

- Keep a copy of `.env.production` in a password manager. It is not part of the backups.
- The images hold no passwords or keys. All of them come from this file.
- After every change of this file: `am up -d --wait` (the alias is below).

## 4. Domain and first start

The DNS record of the domain (A, and AAAA for IPv6) must show this server.

```bash
alias am='docker compose -f compose.production.yaml --env-file .env.production'   # put it into ~/.bashrc
am up -d --wait
```

The database is created and migrated by itself. Now choose one of the two ways for HTTPS.

### 4a. This server does HTTPS (`TLS=on`)

Until there is a certificate, nginx only answers the check of Let's Encrypt, and everything else with 503.

```bash
am --profile tls run --rm --entrypoint certbot certbot certonly --webroot -w /var/www/acme \
    -d shop.example.com --email you@example.com --agree-tos --no-eff-email
am restart frontend
am --profile tls up -d
```

Certbot renews the certificate by itself, and nginx loads it within 6 hours. Test the renewal once:
`am --profile tls exec certbot certbot renew --dry-run --webroot -w /var/www/acme`

When HTTPS has worked for some days, set `HSTS_SECONDS=31536000`. Browsers then refuse `http://` for a year.

### 4b. Another proxy does HTTPS (`TLS=off`)

```dotenv
TLS=off
HTTP_PORT=127.0.0.1:8080
HTTPS_PORT=127.0.0.1:8443
TRUSTED_PROXY_NETWORKS=172.16.0.0/12
```

Use this only when the proxy runs on the same server: Docker shows its requests with an address from this network. For a proxy on another server, publish `HTTP_PORT=8080`, write only the network of that proxy, and block the port for everybody else in the firewall. The proxy must send these headers:

```nginx
proxy_pass http://127.0.0.1:8080;
proxy_set_header Host $host;
proxy_set_header X-Forwarded-For $remote_addr;
proxy_set_header X-Forwarded-Proto https;
client_max_body_size 10m;
```

## 5. First owner and check

```bash
am exec backend php artisan sbs:create-owner --business="Angkor Mart" --name="Owner" --email="owner@example.com"
am ps                                                 # every service "healthy"
curl -fsS https://shop.example.com/health/ready       # {"status":"ok",...}
am exec backup backup.sh                              # the first backup
```

`sbs:create-owner` asks for the password. There is no default account and no demo data. A new business starts with **10 % tax**: the owner must check the tax and the exchange rate on the page **Settings** before the first sale.

| Address | Meaning |
| --- | --- |
| `/health/live` | PHP answers |
| `/health/ready` | Database, migrations and storage work, otherwise 503. Use it for an uptime monitor. |

## 6. Email (SMTP)

For Gmail: switch on 2-step verification, create an [app password](https://myaccount.google.com/apppasswords) and set:

```dotenv
MAIL_MAILER=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_ENCRYPTION=tls
MAIL_USERNAME=shop@gmail.com
MAIL_PASSWORD=the 16 letters without spaces
MAIL_FROM_ADDRESS=shop@gmail.com
```

Then `am up -d --wait`, and invite your own address on the page **Users**. `am exec backend php artisan emails:status` shows what waits or failed. The server must be allowed to reach port 587.

## 7. Google sign-in

In the [Google Cloud Console](https://console.cloud.google.com/apis/credentials), open the OAuth client (type "Web application"):

- Authorized JavaScript origin: `https://shop.example.com`
- Authorized redirect URI: `https://shop.example.com/api/v1/auth/google/callback`

Set `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` and `GOOGLE_REDIRECT_URI` (exactly the same address), then `am up -d --wait`.

## 8. Migrations

The service `migrate` runs at every `am up`, before the other services start. When it fails, they do not start with the new version. By hand:

```bash
am logs migrate
am run --rm migrate
am exec backend php artisan migrate:status
```

## 9. Backups

Every day at `BACKUP_TIME` the database and the pictures are saved to `BACKUP_PATH`, read back and given checksums. 7 days, 4 weeks and 3 months stay.

```bash
am exec backup backup.sh                                     # now
am exec backup restore.sh list
am exec backup restore.sh verify daily/2027-01-02_020000     # do this once a month
```

**Copy them to another place.** Otherwise a broken disk takes the shop and its backups. Create a connection with `rclone config` (better with an encrypted `crypt` remote), copy its file to `/etc/angkor-mart-rclone.conf` (mode 600), set `RCLONE_CONFIG_FILE` and `BACKUP_REMOTE=name:folder`, then `am up -d --wait backup`.

**Restore.** `restore.sh` only fills a *new* database, never an existing one:

```bash
am stop frontend backend queue scheduler
am exec backup restore.sh database daily/2027-01-02_020000 sbs_restored
sed -i 's/^DB_DATABASE=.*/DB_DATABASE=sbs_restored/' .env.production
am up -d --wait
```

Pictures:

```bash
mkdir restored
am run --rm --no-deps -v "$PWD/restored:/restore" backup restore.sh files daily/2027-01-02_020000 /restore
docker run --rm -u 0 -v angkor-mart_uploads:/to -v "$PWD/restored:/from:ro" postgres:16-alpine sh -c 'cp -au /from/. /to/ && chown -R 82:82 /to'
```

This adds the missing pictures and leaves newer ones alone. Open some products and check their pictures.

## 10. Update

1. Copy the new archives, load them, and compare `compose.production.yaml` and `.env.production.example` with yours.
2. Run:

   ```bash
   am exec backup backup.sh
   sed -i 's/^\(FRONTEND\|BACKEND\|BACKUP\)_VERSION=.*/\1_VERSION=1.1.0/' .env.production
   am up -d --wait
   curl -fsS https://shop.example.com/health/ready
   ```

Always change the frontend and the backend together. The page is away for some seconds. Keep the old images until the new version has worked for some days.

## 11. Way back

- **The new version has no new migrations:** set the old numbers in `.env.production`, then `am up -d --wait`.
- **It has new migrations:** also restore the backup from step 2 into a new database (section 9). Sales made after that backup are then missing and must be entered again. The old database stays.
- Never use `migrate:rollback` with real data, and never `am down --volumes`: it deletes the database.

## 12. Moving existing data here

1. Stop the old system. Make a dump: `pg_dump -Fc --no-owner --no-privileges ... > old.dump`, and copy its `storage/app/public`.
2. Before the first full start, with the **old `APP_KEY`** in `.env.production`:

   ```bash
   am up -d --wait postgres
   am exec -T postgres pg_restore --exit-on-error --no-owner --role=sbs_app -U postgres -d sbs < old.dump
   am up -d --wait
   docker run --rm -u 0 -v angkor-mart_uploads:/to -v "$PWD/public:/from:ro" postgres:16-alpine sh -c 'mkdir -p /to/public && cp -a /from/. /to/public/ && chown -R 82:82 /to'
   am exec backend php artisan data:reconcile     # changes nothing; DATA_RECONCILIATION.md explains each result
   ```

## 13. Daily work

```bash
am ps
am logs -f --tail 100 backend
am logs --since 1h frontend
am restart queue
docker system df && df -h
```

Everything starts again after a crash or a restart of the server. Logs keep at most 5 files of 10 MB for each service. Recommended alarms: `/health/ready` is not 200, the certificate ends in 14 days, the disk is over 80 % full, `backup` is not healthy.

| Problem | Look at |
| --- | --- |
| `migrate` or `backend` ends at once | `am logs migrate`: it names the missing setting |
| The page shows 503 | No certificate yet (4a), or `am logs frontend` |
| "password authentication failed" | The passwords were changed after the first start. PostgreSQL still has the old ones. |
| Google says `redirect_uri_mismatch` | The address in section 7 must be the same, letter by letter |
