# What is needed from Bakong

These points could not be checked without an account at the National Bank of Cambodia. The code follows the public behaviour of the API and the `fidele007/bakong-khqr-php` package.

## To request

- A token for the Bakong Open API (test system and production), and how to renew it. The token has an end date.
- A merchant account: account ID, merchant name, merchant city.
- Confirmation that this type of account may use the API.

## To confirm

- `POST /v1/check_transaction_by_md5`: the answer for "paid", "not found" and "temporary problem", and the field names `hash`, `amount`, `currency`, `toAccountId`.
- How long after a payment the transaction can be found.
- How many requests per minute are allowed. The POS asks every few seconds for each open code.
- From which countries or IP addresses the production API can be reached.

## Not supported

- One fixed QR code for the whole shop. The system cannot know which order such a payment belongs to.
- Messages from the bank to this server (webhooks). The server asks the bank instead.
- Automatic refunds. A refund of a QR payment stays `pending` until somebody sends the money and enters the bank reference.
