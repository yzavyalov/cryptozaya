# Merchant processing 09 — Integration documentation and isolated Sandbox Redirect

Base: feature/merchant-processing, 7ed55a1 (08B). Apply after 08A and 08B.
The existing merchant API token authenticates Sandbox and live endpoints. Use a
separate test merchant if credentials must also be separate. No live processing
flag or callback flag is changed by this patch.

## What changes

- Existing cabinet API documentation (/documentation) covers H2H and Redirect,
  supported currencies, idempotency, progress, queued payout requests, live and
  Sandbox callbacks, and cURL/PHP/Node.js examples.
- Existing Sandbox deposit supports an optional `integration_mode: "redirect"`.
  Omit the field for the old H2H simulation. Explicit H2H keeps the original
  request fingerprint and response shape. A different mode for the same
  transaction ID conflicts.
- Sandbox opens a separate /sandbox-pay/{uuid}/{capability} read-only page and
  /status endpoint. The URL is stable for the order with unchanged app key and
  configuration. It is not a live payment link and contains no payable address,
  QR, real wallet link, private key or merchant API token.
- Sandbox cabinet and authenticated API simulate cumulative received amounts.
  Exact test units are saved separately from the legacy decimal column.
- Only a successful or cancelled state creates a Sandbox callback. Partial
  amounts are visible via polling; live callbacks still report every verified
  receipt independently. No changes to the live credit or transfer logic.
- Test links expire 14 days after creation by default. Expiry disables public
  access only, not the authenticated status or test simulation. Disabled feature
  and blocked merchant hide public pages. Changing APP_KEY invalidates test links.
- Public pages are not mutation endpoints. They do not use cabinet sessions,
  prohibit external resources and framing, set no-store and no-referrer.
  Configure access-log redaction for capability paths (/pay and /sandbox-pay)
  before production exposure. Do not copy links into analytics/event logs.

## Installation

Apply only the supplied files; verify SHA256-MERCHANT-PROCESSING-09.txt first.
Run tests using PHP 8.2+ and pdo_sqlite; the new test fixture creates only an
isolated :memory: database, never the existing MySQL test or production database.
Run migration:

    php artisan migrate --path=database/migrations/2026_12_27_210000_add_sandbox_checkout_context.php
    php artisan config:clear
    php artisan route:list --path=sandbox

Migration adds nullable integration_mode, requested_units and received_units to
merchant_sandbox_transactions. Old records remain unchanged. No rollback that
drops test history is provided. Restore from backup if required.

## Configuration (off by default)

    MERCHANT_SANDBOX_CHECKOUT_ENABLED=false
    MERCHANT_SANDBOX_CHECKOUT_BASE_URL=

Use only a canonical configured base, not the incoming Host header. Public
deployments require HTTPS. Local loopback HTTP is allowed for development. For
example, after tests pass, for an explicitly local Sandbox-only browser test:

    MERCHANT_SANDBOX_CHECKOUT_ENABLED=true
    MERCHANT_SANDBOX_CHECKOUT_BASE_URL=http://localhost/crypto.zaya/public

Adjust the base to your actual local site (an existing virtual host or artisan
serve on http://127.0.0.1:8000 also works for loopback). Run config:clear.
Do not enable merchant_payment_links, merchant_checkout, merchant_processing,
merchant_callbacks or sandbox_callbacks just to test this page. Keep all real
operations disabled. The original live deposit endpoint can still create actual
wallets even when payment presentation is disabled: use /api/sandbox/* only.

## Sandbox API contract

All API calls use Authorization: Bearer <merchant token>, Accept: application/json
and JSON content type for POST. Existing unpaid and paid merchants may use Sandbox;
blocked merchants may not. IDs are scoped to a merchant. Sandbox IDs are UUIDs.
Live deposit IDs are numeric.

POST /api/sandbox/deposit

    {
      "transaction_id":"checkout-test-001",
      "user_id":123,
      "currency":"USDT (trc20)",
      "amount":"12.50",
      "integration_mode":"redirect"
    }

201 new / 200 exact retry. Conflicting request: 409 IDEMPOTENCY_CONFLICT.
Unsupported mode (including Redirect withdrawals): 422 INVALID_INTEGRATION_MODE.
If checkout disabled or base invalid: 503 SANDBOX_CHECKOUT_DISABLED for new
Redirect requests. Existing matching requests remain queryable. With public
access expired or disabled, checkout_url is null.
Response includes sandbox:true, operation_id, transaction_id, user_id, type,
network, currency, amount, status, address:null, payment_reference, txHash:null,
integration_mode, checkout_url, requested_amount, received_amount,
remaining_amount, payment_status. Only the Redirect variant adds these fields.

GET /api/sandbox/transactions/{id}

POST /api/sandbox/transactions/{id}/simulate

    {"received_amount":"5.00"}

This is a **cumulative total**, not a new receipt or an incremental amount.
Example: requested 12.50, first 5.00, then 12.50 = paid (not 17.50).
- 0 initially: status created / payment_status pending.
- 5.00: created / partially_paid / remaining 7.5.
- 12.50: successful / paid / remaining 0.
- More than 12.50 while created: successful / overpaid / remaining 0.
- Same cumulative total is idempotent. Decreases, or changes after terminal
  success/cancellation, return 409 STATUS_CONFLICT.
- To test exact payment and overpayment, use different test orders.
- Positive decimal strings only; 8 integer digits max. ETH sandbox precision
  8 fractional digits, TRX and supported tokens 6. JSON floats are refused.
- POST /confirm fills the requested amount exactly when still created. Terminal
  successful confirm is replay-safe.
- POST /cancel closes a created order, including a partially paid test.
- Partial simulation does not generate a callback. Successful or cancelled
  transition queues one event in the existing sandbox outbox, including test
  progress fields and sandbox:true. Actual HTTP delivery requires separate
  operator approval and sandbox_callbacks.enabled. New feature cannot turn
  callback delivery on.
- GET public status contains only sandbox, network, currency, requested_amount,
  received_amount, remaining_amount, payment_status. No tenant/order details.
  No POST operation is available on public routes.
- Traditional Sandbox withdrawal remains POST /api/sandbox/withdraw with the
  same required fields plus a network-valid recipient address. Test confirm/
  cancel behavior remains unchanged.

## Live integration notes

POST /api/deposit and GET /api/deposits/{id}: existing immutable order context
selects H2H or Redirect (configured in merchant cabinet), unique per-order
address, exact amount strings. H2H payment object is optional depending on
feature availability and legacy order context. QR is address-only. Use network,
currency and remaining amount next to QR. Redirect uses checkout_url. A null
checkout_url or payment error is not successful payment.

POST /api/withdraw and GET /api/withdrawals/{id}: payout intake returns a UUID
and 202 when queued. Poll queued/processing/submitted; unknown/review_required
requires reconciliation, not a second payment. Confirmed and failed terminal
statuses are distinct. Reserve/settle through existing processing queues only.

Callbacks: X-Callback-Id, X-Callback-Timestamp, X-Callback-Signature are bound to
the raw bytes. The secret is the 64-character hexadecimal string as text.
Hash HMAC-SHA256 with ID + newline + timestamp + newline + raw body. Verify
clock skew (e.g. maximum 300 seconds), constant-time signature, correct
environment, then durably deduplicate event ID and only return 2xx after commit.
Live deposit.received is emitted for each verified receipt; deposit.confirmed
marks the first crossing of the requested amount and must not credit that
receipt again. Read order status from the API to reconcile. Sandbox events
must never be used for real accounting. Retries may arrive out of order or
repeat; bounded retries mean polling/reconciliation remains necessary.

## Verification

    php artisan test --filter=MerchantSandboxCheckoutTest
    php artisan test --filter=Security10FinalTest
    php artisan test --filter=MerchantCheckoutTest
    php artisan test --filter=MerchantH2HPaymentTest
    php artisan test --filter=MerchantCabinetIntegrationTest
    php artisan test --filter=MerchantFinanceCabinetTest

New tests cover test-only checkout, replay, invalid modes, disabled/unsafe
origin, public read-only projection, cross-merchant isolation, partial/exact/
overpaid/cancelled, expiry, blocked merchant, amount precision and terminal
callback deduplication. No Node gateways or external HTTP calls are required.
Local packaging/JS syntax checks only; PHP runtime tests must be run in XAMPP.

Manual browser check after migration and test-only opt-in:
1. Open cabinet Sandbox, select a test merchant and Redirect deposit.
2. Enter 12.50 USDT (trc20), unique transaction ID and test user ID.
3. Open test checkout in a second tab. It must say TEST ONLY.
4. In the authenticated cabinet set received total 5.00, then 12.50. The public
   tab should update within about 10 seconds. Create a different order with
   total 15.00 to test overpayment; use another for cancellation.
5. Check only one terminal callback per order, no real transfers.
6. Disable Sandbox checkout again if it is no longer needed. No live flags,
   callback approvals, scan boundaries, service fee wallets or funding
   settings should be changed during this test.

Remaining limitations: the test page deliberately has no payment QR or real
deep link; only authenticated API/cabinet may simulate received totals; partial
events are only polled. Live wallet brand artwork and additional unimplemented
adapters remain separate work. Production load and real chain confirmation
have not been certified by these tests.
