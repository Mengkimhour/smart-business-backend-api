# Bakong Integration Requirements

## Official documentation references
- UNVERIFIED in this repository: no official Bakong Open API documentation was fetched during this audit. All API details below are taken from the existing RealBakongGateway implementation and must be validated against official docs before activation.

## Supported features (as implemented in repo)
- Mock QR generation (MockBakongGateway) — IMPLEMENTED, MOCK ONLY.
- Dynamic individual KHQR generation via KHQR package (RealBakongGateway) — PREPARED, DISABLED by default.
- Transaction check by MD5 at SIT endpoint — PREPARED, DISABLED.

## Unsupported / unverified
- Static QR automatic verification: UNSUPPORTED.
- Production endpoint: not configured.
- Webhook/polling contracts: UNVERIFIED.
- Rate limits, token expiry, sandbox availability: UNVERIFIED.
- Whether ordinary Bakong account grants API access: UNVERIFIED (requires provider authorization).

## Additional provider authorization required
- SIT/production credentials (token) configured via environment.
- Business merchant settings: bakong_account_id, bakong_merchant_name, bakong_merchant_city.
- Only SIT host allowed by RealBakongGateway::sitBaseUrl().
- `RealBakongGateway::checkPayment()` is called by `BakongPaymentExpiryService` when SIT mode is active; mock remains the default. The real provider API path has not been successfully verified against an authorized provider environment; tests use mocks/fakes.
- `RealBakongGateway` uses a hardcoded SIT host; configured-host validation does not imply arbitrary or production host support. Production integration is not ready.

## Unverified assumptions to validate
- /v1/check_transaction_by_md5 request/response contract.
- MD5 vs full transaction hash verification.
- Amount/currency returned fields (amount, currency, toAccountId, hash).
- Error codes for not-found vs uncertain.
