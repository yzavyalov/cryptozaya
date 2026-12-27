# Merchant processing 07A — merchant integration cabinet

Base: feature/merchant-processing, commit 188b863 (06B). This is the first
cabinet slice. No payment processing or gateway flags are changed.

## Cabinet

The existing My merchants page lists only merchants linked to the signed-in
user through merchant_user. Open merchant leads to
/my-merchants/{id}/integration. Blocked/deleted merchants are read-only.
Admin role alone does not grant token access to an unrelated merchant.
The legacy MyMerchants Livewire token mutation methods are removed; the
existing livewire view is read-only. This is intentional: no credential may
travel in a Livewire component snapshot.

A merchant member must have the verified cabinet session, current password
and a CSRF-protected POST to generate, reveal, download or change settings.
These POST endpoints share a six-per-minute rate limit per authenticated
identity. A supplied merchant ID is rechecked against membership under lock.
No password is intentionally flashed into session or old form input.

## Credentials

The existing merchants.token SHA-256 hash remains the only API authentication
credential lookup. The new merchant_integration_settings table holds a
Laravel Crypt-encrypted copy of the randomly generated 32-byte token, bound
to its merchant ID, and a public revision identifier. The hash and ciphertext
are written in the same DB transaction. A replacement requires explicit
confirmation and the current revision; a stale duplicate form cannot rotate a
fresh token again. Every reveal verifies both the bound merchant and current
API hash. Existing hash-only tokens remain valid but cannot be recovered;
their owners must deliberately rotate to obtain a retrievable token.

Token responses use no-store, no-referrer, frame blocking and a standalone
page with restrictive CSP; no third-party JS, no session flash, no token in
the URL, no token or hash on a regular merchant page. Copy uses the clipboard
API or manual selection; download is a plain text attachment. A password is
required for each action. Downloaded TXT files are unencrypted; merchants
must store them securely. The copy is decryptable with the application's
APP_KEY; protect the database and application key separately. APP_KEY rotation
must preserve the old decryption key or the token will need replacement.
Never print actual tokens to terminal logs or screenshots. Production must
use HTTPS, APP_DEBUG=false, and avoid logging credential response bodies.

## Integration settings

Preferences: h2h (default), redirect; wallet checkbox list. The wallet list
is a preference catalog only; link adapters and supported combinations by
network/asset are implemented and verified in stage 08. This package does
not change /api/deposit output, create hosted payment pages or produce links.

Requested live callback URL is a separate HTTPS-only field. Saving it does
not alter the legacy cburl, operator-configured callback URL, HMAC secret,
outbox or dispatch switches. Cabinet displays the operator-configured URL
(if any). Operator provisioning remains necessary. The existing separate
sandbox is linked. No new outbound HTTP requests are made.

## Install and test

After validating archive checksums and PHP syntax, run
MerchantCabinetIntegrationTest, Security10FinalTest, MerchantDepositProcessorTest
and MerchantPayoutExecutionTest, plus previous regression suites.

Only after tests pass, apply:
    php artisan migrate --path=database/migrations/2026_12_27_180000_create_merchant_integration_settings.php
    php artisan optimize:clear

This migration creates a new table; it does not rewrite existing token hashes.
The migration refuses destructive rollback because it preserves issued
credentials and integration preferences. Back up before deployment.
Open My merchants in the browser, use an isolated test merchant, generate
the token, show it, copy it, download it, replace it, verify the old API
token is rejected, save H2H/Redirect preferences, and verify another member
cannot read it. Do not rotate credentials of merchants already using API
without coordinating cutover.

Tests use an explicit isolated in-memory SQLite connection and mock the
security-question configuration lookup while retaining the cabinet session
middleware. No production DB/HTTP is used in the test fixtures.
PHP/Composer and Laravel dependencies are unavailable in the packaging
environment, so PHP feature tests and browser render were not executed here.

Next: 07B balances, wallet role views, funding requests and policy controls.
08 delivers H2H/Redirect responses, public payment page, QR and wallet links.
Real testnet settlement and the 50 tx/min target still require testing.
