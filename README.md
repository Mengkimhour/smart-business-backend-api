# Smart Business System: backend API

Laravel 10 REST API for sales (POS), orders, refunds, inventory, purchases, expenses and reports.
The web page is in a separate project: `smart-business-frontend`.

- [Requirements](#requirements)
- [Start on your computer](#start-on-your-computer)
- [Environment values](#environment-values)
- [Google sign-in](#google-sign-in)
- [Emails](#emails)
- [Tests](#tests)
- [Deployment](#deployment)
- [Backup and rollback](#backup-and-rollback)
- [Rules that the numbers follow](#rules-that-the-numbers-follow)
- [Known limits](#known-limits)

## Requirements

- Docker with Docker Compose, **or** PHP 8.2 or newer (`pdo_pgsql`, `mbstring`, `intl`, `gd`, `bcmath`) and Composer 2
- PostgreSQL 16. MySQL and SQLite are not supported.

## Start on your computer

With Docker you do not need PHP on your computer:

```bash
cp .env.example .env          # then change DB_PASSWORD
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:/app" -w /app composer:2 install --ignore-platform-reqs
docker compose up -d --build
docker compose exec -u sail laravel.test php artisan key:generate
docker compose exec -u sail laravel.test php artisan migrate --seed
docker compose exec -u sail laravel.test php artisan storage:link
```

The API answers on <http://localhost:8000/api/v1/settings/public>. The API description is on `/docs/api` (only in the local environment).

Set `WWWUSER` and `WWWGROUP` in `.env` to your own IDs (`id -u`, `id -g`) if they are not 1000.

Without Docker: install PostgreSQL 16, set `DB_HOST=127.0.0.1` in `.env`, then run `composer install` and the same `php artisan` commands. Start the server with `php artisan serve`, the scheduler with `php artisan schedule:work` and the queue worker with `php artisan queue:work database --queue=emails,default --sleep=1 --tries=3 --timeout=60`. Without the worker no email is sent.

**Demo data.** In the `local` environment `--seed` creates a demo business and one user for each role, for example `sokha@sbs.com` (owner), `vanna@sbs.com` (manager) and `piseth@sbs.com` (cashier). They share one password: `DEMO_USER_PASSWORD` from `.env`, or the default in `config/sbs.php` when it is empty. Demo data is never created in any other environment.

## Environment values

`.env.example` has every value with a comment. The important ones:

| Value | Meaning |
| --- | --- |
| `APP_ENV` | `production` on a real server. It switches off demo data. |
| `APP_DEBUG` | Always `false` on a real server. |
| `APP_URL` | Public address of the API. Image addresses start with it. |
| `FRONTEND_URL` | Public address of the web page. Used for CORS, password emails and Google sign-in. |
| `BUSINESS_TIMEZONE` | Reports calculate days in this timezone (`Asia/Phnom_Penh`). |
| `DB_*` | PostgreSQL connection. |
| `CACHE_DRIVER` | `database`. Use a shared cache when you run more than one server. |
| `API_REQUESTS_PER_MINUTE` | Limit for one signed-in user (300). |
| `SIGN_IN_REQUESTS_PER_MINUTE` | Limit for sign-ins and password resets from one address (20). |
| `QUEUE_CONNECTION` | `database`. Emails wait in the table `jobs` for the queue worker. |
| `MAIL_*` | Needed for invitations, password resets and the weekly summary. `MAIL_MAILER=log` only writes emails to `storage/logs`. |
| `GOOGLE_*` | Google sign-in. The page shows a clear message when it is empty. |
| `DEMO_USER_PASSWORD` | Password of the demo users (local only). |

## Google sign-in

1. In Google Cloud Console create an OAuth client of the type "Web application". Its redirect address must be exactly `GOOGLE_REDIRECT_URI`, on your computer `http://localhost:8000/api/v1/auth/google/callback`.
2. Put `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET` in `.env`.

Google only says who somebody is. It never gives access by itself:

| Person | What happens |
| --- | --- |
| Google account already connected to a user | Signs in as this user. Business, branch and role stay the same. |
| User with the same Gmail or Google Workspace address | The account is connected at the first sign-in. |
| User with any other address | Signs in with the password once and uses **Profile → Google account → Connect Google**. The Google email can be different. |
| Invited person | Opens the link from **Users → Invitations** and joins with Google or a password. Gets the role and branch of the invitation. |
| Everybody else | Refused (`invitation_required`) |

Invitations work once, for 7 days, only for the invited email, and never for administrator roles. The link is sent by email when `MAIL_*` is set up. The page shows the state of the email (queued, sending, sent, failed), and the new link can be copied at once. A failed email can be sent again with the same link.

## Emails

`MAIL_MAILER=log` only writes emails to `storage/logs`, and invitations are then not sent. To send real emails with a Gmail account:

1. Switch on 2-Step Verification in the Google account and create an app password at <https://myaccount.google.com/apppasswords>. The normal Gmail password does not work.
2. Change `.env`:

   ```
   MAIL_MAILER=smtp
   MAIL_HOST=smtp.gmail.com
   MAIL_PORT=587
   MAIL_ENCRYPTION=tls
   MAIL_USERNAME=your.address@gmail.com
   MAIL_PASSWORD="the 16 letters of the app password"
   MAIL_FROM_ADDRESS=your.address@gmail.com
   ```

3. On a server with `config:cache`, run `php artisan config:cache` again. Then run `php artisan queue:restart`, because the worker keeps the old values.

The link in the email starts with `FRONTEND_URL`. With `http://localhost:5173` it opens only on your own computer. Other people need a public address.

### Queue worker

No request waits for the mail server. The API saves a job in the table `jobs` and answers; the compose service `queue` sends the email. When the worker is off, emails wait and nothing is lost.

| Email | Job |
| --- | --- |
| Invitation, also sent again | `SendInvitationEmail`. Holds only the number of the invitation. Sends nothing when the invitation is used, revoked or expired. |
| Password reset | `SendPasswordResetEmail` (encrypted). Queued for every address, also without an account, so nobody can find out who has one. Not sent after 60 minutes or when a newer request exists. |
| Weekly summary | `WeeklySummary` (encrypted). |

An email is tried three times: at once, after 15 seconds and after 60 more seconds. A wrong SMTP password or a refused address fails at once, because trying again cannot help. "Sent" means that the mail server took the email. It does not prove that it is in the inbox.

```bash
docker compose up -d                                                      # start everything, also the worker
docker compose exec -u sail laravel.test php artisan migrate              # the worker waits until this is done
docker compose up -d queue                                                # start only the worker
docker compose restart queue                                              # start it again (the current email is finished first)
docker compose logs -f queue                                              # what the worker does
docker compose exec -u sail laravel.test php artisan emails:status        # waiting, oldest, failed
docker compose exec -u sail laravel.test php artisan queue:failed         # failed jobs
docker compose exec -u sail laravel.test php artisan queue:retry <uuid>   # try one again
docker compose exec -u sail laravel.test php artisan queue:forget <uuid>  # remove one
```

- **Invitations:** use the button **Retry email** in **Users → Invitations** instead of `queue:retry`. Both send the same link, and never twice.
- **Password resets:** do not retry old ones. The person asks for a new link. A retry after 60 minutes sends nothing.
- During development the worker starts again when the code or `.env` changes (`QUEUE_WATCH=1`).

**An email does not arrive:**

1. `emails:status` shows a growing number of ready emails: the worker is off, or it waits for a migration. See `docker compose ps` and `docker compose logs queue`.
2. The invitation shows **Failed**. The page names the reason: sign-in refused (`MAIL_USERNAME`, app password), address refused, no connection or timeout (`MAIL_HOST`, `MAIL_PORT`, firewall). The same reason is in `storage/logs/laravel.log` ("Email not sent."), without address, link or password.
3. The invitation shows **Sent**, but there is no email: look in the spam folder and in the "Sent" folder of the Gmail account. Gmail also sends a message back when an address does not exist.
4. No state is shown: `MAIL_MAILER` is `log`.

## Tests

The tests delete everything in their database, so they use their own databases. Create them once:

```bash
docker compose exec postgres sh -c 'createdb -U "$POSTGRES_USER" sbs_feature_test; createdb -U "$POSTGRES_USER" sbs_concurrency_isolated_test'
```

Then:

```bash
docker compose exec -u sail laravel.test vendor/bin/phpunit                                # all rules
docker compose exec -u sail laravel.test vendor/bin/phpunit -c phpunit.concurrency.xml     # requests at the same time
tests/Integration/run-reviewed-by-migration.sh                                             # one old migration, own throw-away database (Windows: the .ps1 file)
```

GitHub runs them on every push (`.github/workflows/tests.yml`). The browser tests are in the frontend project.

## Deployment

First installation:

1. Set the environment values above. Create the key with `php artisan key:generate` and keep a copy: without it, encrypted values cannot be read.
2. `composer install --no-dev --optimize-autoloader`
3. `php artisan migrate --force`
4. `php artisan sbs:create-owner` creates the business, its roles, the first branch and the owner. It asks for the password; there is no default.
5. `php artisan storage:link`
6. `php artisan config:cache && php artisan route:cache`
7. Start the scheduler. Add this line to cron:

   ```text
   * * * * * cd /path/to/backend && php artisan schedule:run >> /dev/null 2>&1
   ```

   It removes old sign-in tokens (every day), queues the weekly summary (Monday, 08:00) and writes a warning to the log when emails wait too long.
8. Start the queue worker with a program that starts it again when it ends, for example Supervisor:

   ```ini
   [program:sbs-queue]
   command=php /path/to/backend/artisan queue:work database --queue=emails,default --sleep=1 --tries=3 --timeout=60 --max-time=3600
   user=www-data
   autostart=true
   autorestart=true
   stopsignal=TERM
   stopwaitsecs=75
   redirect_stderr=true
   stdout_logfile=/var/log/sbs-queue.log
   ```

   Keep `--timeout` below `retry_after` (90 seconds) in `config/queue.php`, or an email can be sent twice. With Docker use the service `queue` of `compose.yaml` with `QUEUE_WATCH=0`.

Every update:

1. Make a [backup](#backup-and-rollback).
2. `php artisan down`
3. Install the new version, then `composer install --no-dev --optimize-autoloader`
4. `php artisan migrate --force`
5. `php artisan config:cache && php artisan route:cache`
6. `php artisan queue:restart`, so the worker uses the new code. It finishes the current email first.
7. `php artisan up`

Update the backend and the frontend together.

**Only for the update from the version before 2027-01-01:**

- `php artisan data:reconcile` lists old records that need a person to look at them. It never changes anything. See [docs/DATA_RECONCILIATION.md](docs/DATA_RECONCILIATION.md).
- `php artisan images:migrate --dry-run`, then `php artisan images:migrate`, moves images out of the database into `storage/app/public`.
- Sign-in tokens made before the update have no end date. To sign everybody out once: `php artisan tinker --execute="DB::table('personal_access_tokens')->delete();"`

## Backup and rollback

A backup has two parts: the database and the uploaded images.

```bash
docker compose exec -T postgres sh -c 'pg_dump -Fc -U "$POSTGRES_USER" "$POSTGRES_DB"' > sbs-$(date +%F-%H%M).dump
tar czf sbs-files-$(date +%F-%H%M).tar.gz storage/app/public
```

Test the backup in a **new, empty** database:

```bash
docker compose exec postgres sh -c 'createdb -U "$POSTGRES_USER" sbs_restore_test'
docker compose exec -T postgres sh -c 'pg_restore --no-owner -U "$POSTGRES_USER" -d sbs_restore_test' < sbs-2027-01-01-0800.dump
```

To go back after a failed update, install the old version and restore the backup. `php artisan migrate:rollback` works on an empty or test database, but on a real database it deletes what the newer tables contain (refunds, purchase payments, read marks). It also cannot bring back text that `images:migrate` replaced. So use the backup, not the rollback.

## Rules that the numbers follow

- All amounts are stored in USD. Riel amounts are kept next to them with the rate of that day.
- **Revenue** = subtotal − discount of paid, completed orders − refunds. Tax is shown separately and is not revenue.
- **Net profit** = revenue − cost of the sold goods − approved expenses. Pending and rejected expenses do not count.
- A refund counts on the day of the refund. An unpaid order does not count.
- Stock changes only through sales, refunds, received purchases, adjustments and transfers. Every change is in the stock history.
- `cancelled` is final. An order with payments or history is never deleted.

Ask your accountant to confirm the tax rule before you use the reports for a tax declaration.

## Payment methods

A sale, a refund, a purchase or an expense is paid by `cash`, `card` or `bank_transfer`, in USD or KHR. Every other method gets a 422 answer.

Bakong KHQR was removed on 2027-01-01. Old payments keep the method `qr` and stay in the orders, receipts and reports as "Bakong KHQR (old)". `php artisan payments:unresolved` lists old QR payments without a final result. It only reads. See [docs/DATA_RECONCILIATION.md](docs/DATA_RECONCILIATION.md#old-qr-payments).

## Known limits

- **Card and bank transfer are recorded, not checked.** The cashier must see the money in the card terminal or the bank app before the sale is completed.
- **Laravel 10 no longer gets security updates.** `composer audit` lists problems that are only fixed in Laravel 12. Plan this upgrade before a public launch.
