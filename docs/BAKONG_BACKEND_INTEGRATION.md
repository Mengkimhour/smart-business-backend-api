# Bakong Backend Integration

## 1. Existing architecture discovered

Backend payment stack (Laravel 10, PostgreSQL):
- Contract: app/Contracts/BakongGateway.php — createKhqr(amount, currency, reference, Business), checkPayment(qrMd5).
- Providers: app/Services/Bakong/MockBakongGateway.php (default), RealBakongGateway.php (disabled unless BAKONG_DRIVER=sit + local), UnavailableBakongGateway.php.
- Provider wiring: app/Providers/BakongServiceProvider.php — testing env always Mock; driver mock → Mock; sit+local → Real; otherwise throws.
- Confirmation: app/Services/Bakong/MockPaymentConfirmationService.php (mock only).
- Expiry: app/Services/Bakong/BakongPaymentExpiryService.php (pending → paid/expired, inventory restore).
- Controller: app/Http/Controllers/Api/V1/PaymentController.php (index/show/mockConfirm).
- Command: app/Console/Commands/ExpireBakongPayments.php signature bakong:expire-pending.
- Account verification: app/Services/Bakong/MockBakongAccountVerifier.php (always mock).

## 2. Mock implementation (IMPLEMENTED)
- Mock gateway validates amount/currency/reference, returns MOCK-KHQR payload with md5, expires_at +5 min.
- checkPayment returns pending by default.
- simulateSuccessfulPayment only for exact reference/amount/currency.
- Mock confirmation only allowed local/testing with driver mock (404 otherwise).

## 3. Gateway architecture (IMPLEMENTED, provider isolated)
- Interface-based; services receive BakongGateway via DI.
- RealBakongGateway exists but is disabled by default and restricted to SIT host when enabled.
- Real gateway uses KHQR package to generate individual KHQR and POSTs to SIT /v1/check_transaction_by_md5 with token from config(services.bakong.token).
- Note: `RealBakongGateway::checkPayment()` is invoked by `BakongPaymentExpiryService` when the SIT driver is active. Mock remains the default. The real provider API path has not been successfully verified against an authorized provider environment; tests in this repository use mocks/fakes and do not establish real SIT connectivity.
- Note: `RealBakongGateway` uses a hardcoded SIT host. Configured-host validation does not mean arbitrary hosts or production hosts are supported. Production integration is not ready.

## 4. QR type support
- Real gateway generates dynamic individual KHQR (BakongKHQR::generateIndividual) with billNumber=reference and expiration.
- Mock gateway generates MOCK-KHQR (not a real Bakong QR).
- Static QR verification: NOT implemented; if configured QR cannot be verified, treat as unsupported (UNVERIFIED/UNSUPPORTED).

## 5. Open API requirements (UNVERIFIED in this repo)
- Token from config services.bakong.token (env BAKONG_TOKEN assumed).
- Base URL config services.bakong.base_url; restricted to https://sit-api-bakong.nbc.gov.kh.
- Endpoints used: /v1/check_transaction_by_md5 (POST, md5). No other endpoints invented.
- Sandbox vs production: only SIT URL hardcoded; production host not configured.

## 6. Verification lifecycle
- States: pending, paid, expired, (failed/uncertain handled in service), refunded, cancelled (DB constraints).
- Expiry job: pending QR payments past expired_at; re-verifies via checkPayment; paid only if matchesExpectedPayment (amount/currency/account/hash); otherwise expire + restore inventory.
- Idempotent confirmation; duplicate transaction hash unique at DB.

## 7. Manual fallback (IMPLEMENTED, mock mode)
- mockConfirm endpoint allows authorized cashier manual confirmation in local/testing with driver mock.
- Recorded as MOCK- transaction hash; distinguishable from provider verification (no provider-verified path active).

## 8. Database changes
- payments.transaction_hash unique.
- payments.qr_md5, qr_data, qr_reference, expired_at, bakong fields on businesses.
- Status check constraints (sales, payments).
- No destructive changes made in this audit.

## 9. Security considerations
- Business tenant scoping on payments, sales, inventory.
- Row locking in confirmation/expiry.
- No secrets in logs (exception class/message only).
- Mock mode forced in tests.

## 10. Tests and verification
- Focused suites run: PaymentBusinessScopingTest (5/5), NotificationMarkReadTest (7/7), ExpenseUserTenantIsolationTest (2/2), ReportTenantCacheIsolationTest + ResourceUserTenantAssignmentTest (14/14), Phase10DashboardTest (10/10).
- BakongPaymentConfirmationTest full run not completed due to environment deadlock/cache permission.

## 11. Features still disabled / requires authorization
- RealBakongGateway: DISABLED by default; requires SIT credentials and local env.
- Provider verification: PREPARED but disabled (checkPayment implemented for SIT only; never invoked in tests).
- Static QR automatic verification: UNSUPPORTED.
- Production Bakong endpoint: not configured.
- Real-money transactions: not performed.

## 12. Remaining steps before authorized real integration
- Obtain official Bakong Open API authorization and token.
- Confirm supported QR type (dynamic KHQR) and verification endpoint contracts.
- Implement provider verification state machine and audit fields.
- Add integration tests using Http::fake only.
- Security review of token storage and rotation.
