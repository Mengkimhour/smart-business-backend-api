# Smart Business System: backend API

Laravel 13 REST API for sales (POS), orders, refunds, inventory, purchases, expenses and reports.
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

- Docker with Docker Compose, **or** PHP 8.3 or newer (`pdo_pgsql`, `mbstring`, `intl`, `gd`, `bcmath`, `zip`; `pcntl` for the worker) and Composer 2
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
| `TRUSTED_PROXIES` | Proxies that may tell the real address of a visitor. Empty: none. |
| `LOG_DAILY_DAYS` | How long files in `storage/logs` stay (14 days). |
| `CACHE_DRIVER` | `database`. Use a shared cache when you run more than one server. |
| `API_REQUESTS_PER_MINUTE` | Limit for one signed-in user (300). |
| `SIGN_IN_REQUESTS_PER_MINUTE` | Limit for sign-ins and password resets from one address (20). |
| `QUEUE_CONNECTION` | `database`. Emails wait in the table `jobs` for the queue worker. |
| `MAIL_*` | Needed for invitations, password resets and the weekly summary. `MAIL_MAILER=log` only writes emails to `storage/logs/mail.log`. |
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

`MAIL_MAILER=log` only writes emails to `storage/logs/mail.log` (for development: outside production the links in this file work), and invitations are then not sent. To send real emails with a Gmail account:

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

Every email has one row in `email_deliveries` (no address, no text), so the same email is never sent twice. An email is tried three times: at once, after 15 seconds and after 60 more seconds. If the answer of the mail server is lost after the email was sent, it is not tried again; its result is "unknown" (`php artisan emails:resolve`). The times always follow this order: `MAIL_TIMEOUT` (15) < one job (60) < `QUEUE_RETRY_AFTER` (120). A wrong SMTP password or a refused address fails at once, because trying again cannot help. "Sent" means that the mail server took the email. It does not prove that it is in the inbox.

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

[docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) installs everything on one Ubuntu server with `compose.production.yaml`: nginx with HTTPS, PHP-FPM, queue worker, scheduler, PostgreSQL and daily backups. Never use `compose.yaml` or `php artisan serve` on a server; they are for development.

**Only for the update from the version before 2027-01-01:**

- `php artisan data:reconcile` lists old records that need a person to look at them. It never changes anything. See [docs/DATA_RECONCILIATION.md](docs/DATA_RECONCILIATION.md).
- `php artisan images:migrate --dry-run`, then `php artisan images:migrate`, moves images out of the database into `storage/app/public`.
- Sign-in tokens made before the update have no end date. To sign everybody out once: `php artisan auth:sign-out-everybody`. It asks before it does anything.
- Staff now work in their own branch only, and managers and cashiers have a highest discount. Check the branch of every person on the **Users** page before you open the shop.

## Backup and rollback

See [docs/BACKUP.md](docs/BACKUP.md). To go back after a failed update, install the old version and restore the backup. `php artisan migrate:rollback` works on an empty or test database, but on a real database it deletes what the newer tables contain (refunds, cancellations, purchase payments, cost history). It also cannot bring back text that `images:migrate` replaced. So use the backup, not the rollback.

## Rules that the numbers follow

- All amounts are stored in USD. Riel amounts are kept next to them with the rate of that day. Days and months are those of `BUSINESS_TIMEZONE`.
- **Revenue** = subtotal − discount of paid, completed orders − refunds. Tax is shown separately and is not revenue.
- **Day of the revenue** = the day the order is completely paid, not the day it was created. An order from 31 January that is paid on 2 February belongs to February. An unpaid or partly paid order is not revenue yet.
- **Cancelling a paid order** is a refund of the whole amount on the day of the cancellation. The sale stays on its own day: a sale of $100 in January that is cancelled in February gives January +$100 and February −$100.
- **Net profit** = revenue − cost of the sold goods − approved expenses. Pending and rejected expenses do not count.
- **Cost** = weighted average of all received goods, one for all branches: 10 pieces at $2 and 10 at $4 cost $3 each. The cost is copied to the sale, so later purchases never change old profit. Returned goods come back with the cost of their sale. Every change is in `product_cost_changes`.
- **Riel cash** can be rounded (Settings → Financial), for example to the nearest 100: 90,118 ៛ → 90,100 ៛. It is off until the owner switches it on. The exact total stays; the difference is saved and shown separately, and is not revenue.
- Stock changes only through sales, refunds, received purchases, adjustments and transfers. Every change is in the stock history.
- Orders, purchases, payments, refunds and stock movements are never deleted. They can be archived and stay in every report. PostgreSQL refuses a DELETE on these tables.

## Who may do what

| Rule | Default | Where to change it |
| --- | --- | --- |
| Highest discount without approval | Cashier 10 %, manager 30 %, admin and owner 100 %, others 0 % | **Roles**, or `discount_limits` in `config/sbs.php` |
| Discount above the limit, or wholesale prices without `sales.wholesale` | A manager signs in at the till. The approval works once, for 10 minutes. | |
| Cancel a paid order | `orders.cancel` (manager, admin, owner). A cashier sends a request with a reason. | **Roles** |
| Work in every branch | `branches.all` (owner, admin, accountant, auditor). Everybody else sees and changes only the own branch. Stock may be sent from the own branch to another one. | **Roles** |
| See cost prices, profit and stock value | `products.cost` (owner, admin, manager, accountant, auditor, purchasing, inventory) | **Roles** |

Ask your accountant to confirm the tax rule before you use the reports for a tax declaration.

## Payment methods

A sale, a refund, a purchase or an expense is paid by `cash`, `card` or `bank_transfer`, in USD or KHR. Every other method gets a 422 answer.

Bakong KHQR was removed on 2027-01-01. Old payments keep the method `qr` and stay in the orders, receipts and reports as "Bakong KHQR (old)". `php artisan payments:unresolved` lists old QR payments without a final result. It only reads. See [docs/DATA_RECONCILIATION.md](docs/DATA_RECONCILIATION.md#old-qr-payments).

## Known limits

- **Card and bank transfer are recorded, not checked.** The cashier must see the money in the card terminal or the bank app before the sale is completed.
- **An email can not be sent exactly once.** When the mail server does not answer after it got the whole email, nobody knows if it was accepted. The system then does not send it again by itself, shows "unknown", and a person decides (`php artisan emails:resolve`, or **Retry email** for invitations).
- **A refund of a card or bank transfer is made outside of this system.** It stays "not confirmed" until somebody confirms it with the reference of the bank.
- **One server.** Two application servers would need a shared cache and shared storage for pictures.
- Security updates: PHP 8.5 until 31 December 2029, Laravel 13 until 17 March 2028.
