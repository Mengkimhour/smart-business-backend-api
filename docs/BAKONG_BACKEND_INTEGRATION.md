# Bakong QR payments (KHQR)

> **Not ready for real money.** The code was tested only with a fake gateway and with prepared answers. Nobody has made a payment with a real Bakong app yet, because that needs a token and a merchant account from the National Bank of Cambodia. Keep QR payments off in production until the [live test](#live-test-before-you-switch-it-on) was successful.

## Modes

| `BAKONG_DRIVER` | Where it works | What it does |
| --- | --- | --- |
| `mock` (default) | `local`, `testing` | Fake codes. Every page and receipt says that it is a test. |
| `sit` | `local`, `staging` | Real KHQR codes, checked on the Bakong test system. Needs `BAKONG_TOKEN`. |
| `production` | `production`, and only with `BAKONG_PRODUCTION_ENABLED=true` | Real money. Never verified. |

Every other combination switches QR off. Cash, card and bank transfer always work, also when the Bakong settings are wrong. `GET /pos/config` tells the POS whether QR is available and why not.

Each business must also fill in **Settings → General → Bakong QR payment**: account ID, merchant name and city.

## How a payment works

1. The POS creates the order: status `pending`, payment `unpaid`. The stock is reserved. The order is not revenue yet.
2. The customer scans the code. It is valid for 5 minutes.
3. The POS asks `POST /payments/{id}/check` every few seconds. The server asks the bank by the MD5 of the code.
4. The payment is accepted only when amount, currency, receiving account and code are all the same. One bank transaction can be used only once.
5. The scheduler (`bakong:expire-pending`, every minute) checks open payments:
   - paid: the order is completed
   - surely not paid and expired: the order is cancelled and the stock comes back
   - no clear answer `BAKONG_REVIEW_AFTER_MINUTES` (30) after the end: status `needs_review`
6. A manager (`payments.approve` or `payments.reject`) decides about `needs_review` in **Orders → Review payment**, after a look at the bank account. An approval needs the bank reference and a note.

A QR order cannot be marked as paid by hand. Before an open QR order is cancelled, the server asks the bank once more.

## Code

| File | Task |
| --- | --- |
| `app/Services/Bakong/BakongPaymentService.php` | Is QR available, check, cancel, review |
| `app/Services/Bakong/RealBakongGateway.php` | Bakong API (`sit` and `production`). Only the two official hosts are allowed. |
| `app/Services/Bakong/MockBakongGateway.php` | Fake gateway |
| `app/Services/Bakong/BakongPaymentExpiryService.php` | Work of the scheduler |
| `tests/Feature/QrPaymentLifecycleTest.php` | Tests with a fake gateway and prepared bank answers |

## Live test before you switch it on

See [BAKONG_INTEGRATION_REQUIREMENTS.md](BAKONG_INTEGRATION_REQUIREMENTS.md) for what you need from the bank.

1. On a staging server set `APP_ENV=staging`, `BAKONG_DRIVER=sit`, `BAKONG_TOKEN`, and the merchant details. Start the scheduler.
2. Pay a small amount in USD and one in KHR with a Bakong app. The POS must change to paid without any click.
3. Let one code expire without a payment. The order must be cancelled and the stock must come back.
4. Pay in the last seconds of a code, and close the POS before the answer. The order must still be completed.
5. Stop the network of the server for some minutes during a payment. The payment must end as paid or in the review list, never as cancelled.
6. Compare every payment with the bank statement.
7. Only then set `BAKONG_DRIVER=production`, `BAKONG_BASE_URL=https://api-bakong.nbc.gov.kh` and `BAKONG_PRODUCTION_ENABLED=true`, and repeat step 2 with a very small real amount.
