# Merchant processing 08B — hosted Redirect checkout

Base: feature/merchant-processing, commit da57ffb (08A including the local
PHPUnit helper rename). Install over that version; no existing test is replaced.
One new migration adds nullable checkout token hash, encrypted copy and access
expiry to merchant_deposit_requests. Existing H2H and historic orders are unchanged.

## API behavior

POST /api/deposit and GET /api/deposits/{operation_id} keep existing authenticated
merchant fields, status, idempotency hash, address and progress.
For a NEW Redirect order (selected by merchant settings), with both presentation
and hosted checkout enabled, create returns additional fields:

    {"integration_mode":"redirect","checkout_url":"https://checkout.example.test/pay/<64 lowercase hex characters>","checkout_access_until":"... UTC ..."}

No wallet payment links or QR in the authenticated Redirect response; those are
rendered by the hosted page. Legacy top-level address remains for API compatibility.
A repeat of the same request returns the same link, not a new order or wallet,
even if merchant preferences have since changed. Changed order arguments conflict.
H2H orders retain their 08A response.
With presentation enabled but hosted checkout disabled, a NEW Redirect order
fails with REDIRECT_NOT_AVAILABLE (409), before wallet generation.
With presentation disabled, legacy deposit behavior is unchanged.
Both switches are presentation-only. No new deposit-intake, queue or broadcast
authorization is created. The authenticated status endpoint continues reporting
the deposit after public access expires.

## Configuration (do not enable during installation)

config/merchant_checkout.php:
- MERCHANT_CHECKOUT_ENABLED=false (separate switch, requires MERCHANT_PAYMENT_LINKS_ENABLED=true)
- MERCHANT_CHECKOUT_BASE_URL: explicit canonical HTTPS origin, no path, query,
  fragment or userinfo; never taken from incoming request Host.
- MERCHANT_CHECKOUT_RETURN_URLS: JSON object keyed by merchant ID, optional,
  operator-approved HTTPS URLs. Example only: {"1":"https://shop.example.test/orders"}.
  URL is captured at creation; if the operator changes/removes it, old orders no
  longer display the return link. No browser/body supplied return URL is used.
- access_minutes: 20160 (14 days), PUBLIC ACCESS ONLY, independent of deposit
  expiry and receipt tracking. Expired access is not renewed by replay; merchants
  can still use authenticated order status. Never delete or reuse deposit addresses.

No settings are changed by this archive. Configure HTTPS and production log
redaction before enabling. In particular redact /pay/<token> and /pay/<token>/status
from nginx/proxy/app access logs, APM and error reporting: the URL is a bearer
capability. Share only with the intended payer and never in public analytics.
A payer with the link can read public payment instructions for that order.
API tokens and wallet keys are unrelated and never exposed on the page.

## Public page

GET /pay/{token}, GET /pay/{token}/status, no login or mutation. Uses opaque random
256-bit capabilities (unique SHA-256 index, authenticated encrypted copy bound to
merchant and order). Invalid, expired, disabled or revoked/blocked merchant
capability returns unavailable; no numeric public deposit IDs. Public endpoints
use no cabinet session middleware; route throttle 300 requests per minute per
Laravel route throttle identity (normally IP for unsigned-in payers).
Expected request patterns and shared NAT behavior require load testing.

Responsive white/blue page uses the existing CryptoZaYa logo, standalone markup,
nonce CSP, no external JS/fonts/QR/analytics, no-store, no-referrer, frame denial.
Wallet choices are from the order snapshot; 08A links reused. The wallet buttons
show names and neutral initials (TW/MM/TL), not third-party branded logos; add
approved locally hosted official images later. TronLink remains manual-open, not
a prefilled payment. All user-supplied values are escaped; data URI is generated
locally, no external QR server. The address QR does not encode amount or token;
the page displays required asset/network separately.

Polling: initial and every 10 seconds when visible. A compact read-only status
projection and hash revision trigger reload only when state changes; no QR is
generated during polls. On failure hide payment controls until reconnect. Payment
controls are initially hidden until live status is checked (JavaScript required).
Paid and overpaid states suppress payment buttons and offer explicit approved return
button. The return link is not an authenticated proof of payment. Merchants must
rely on the authenticated API/callback. Partial uses exact remaining decimal units;
expired/review states suppress instructions. A copied address/link cannot be
revoked on-chain; continued verified receipt processing remains authoritative.

The new service does not call blockchain providers, send or credit transactions.
Deposit creation still uses the previous wallet-provisioning gateway. Status is
derived from existing credit rows; no new balance mutation or queue is introduced.

## Tests and deployment

MerchantCheckoutTest: 12 feature cases with isolated in-memory SQLite fixture,
mocked wallet gateway, fake HTTP. Test public access, idempotency, privacy,
partial/exact/overpayment, expiration, flags, wrong merchant/cipher/wallet, return
URL, origin and H2H compatibility.
Run all prior merchant and security/cold-wallet suites as regressions.
PHP and Composer dependencies unavailable in archive assembly environment, so
PHP lint, Laravel tests, rendered browser UI, real mobile wallet apps and
performance are not yet verified. Checkout JS was checked using node --check.
After validation apply only the new migration, clear configuration cache, verify
new routes and both presentation flags/processing switches remain disabled.
No production deployment or real transfers in this block.
