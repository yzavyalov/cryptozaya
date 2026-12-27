# Crypto.ZaYa — Merchant Processing 02: deposit receipts

Baseline: source snapshot 2026-12-26 and Merchant Processing 01 commit b72b44f.
Install locally only. No signing, sending, automatic sweep, platform fee
collection or spendable balance changes are introduced by this package.

## Contract

- One deposit order has one unique permanent address. The requested amount in
  merchant_transactions.sum is never overwritten. Confirmed incoming credit
  rows form the canonical receipt history; exactly one credit per
  incoming_transfer_event_id. Multiple credits may refer to a single order.
- Only a verified event beyond the configured credit boundary, bound to the
  registered API request, unique deposit wallet, merchant, user ID, order ID,
  network and requested asset, can be credited. Ambiguous addresses, wrong
  currencies, historical observations, or incoming transfers from known
  merchant wallets (including funding transfers) require review. Missing
  credit boundary or unverified events remain retryable. Main/Payout
  observations are not processed as deposit receipts.
- Legacy status 1 remains for pending/partial; status 2 when received >=
  requested. Unexplained historical status 2 with no credit is not treated as
  evidence. The new status projection returns review_required for inconsistent
  historical statuses. No expired wallet is ever recycled.
- No expiration by default. An optional MERCHANT_DEPOSIT_EXPIRY_MINUTES
  setting (0 disables expiry, 1..10080 sets expiry for newly created orders)
  stores an expiry date. Old requests keep null. Expiration does not prevent
  receipt credit. The field observed_after_expiry and count late_observed_count
  compare scanner observation registration time with expiry, not actual
  blockchain block timestamp. Do not equate delayed scanning with a late
  on-chain payment. No automatic cancellation or refund is introduced.
- Exact arithmetic uses smallest units as strings. Incoming credit ledger
  totals are not equivalent to spendable balances on Main/Payout Wallet.
- Both the explicit operator credit command for registered API orders and the
  new queue processor share the same transaction and deduplication rules.
  Automatic credit is disabled by default (MERCHANT_DEPOSIT_CREDIT_ENABLED=false).
  The previous phase master flag must also be enabled to run new queue jobs.
  Old non-API order manual handling remains unchanged.
- At-least-once queue transport; the event credit, order status and webhook
  outbox inserts are in one database transaction. Concurrent receipts are
  serialized by locks and current reads. No new outgoing chain transaction.
- New queue names merchant-credit-tron / merchant-credit-ethereum.
  Dispatch budget is divided between active queues; phase one budget remains
  unchanged while credit is disabled.

## Existing API

POST /api/deposit and GET /api/deposits/{id} keep their existing fields.
Additional fields: requested_amount, received_amount, payment_status,
receipt_count, late_observed_count, expires_at. Dates serialized in UTC.
Payment states: pending, expired, partially_paid, paid, overpaid,
review_required (inconsistent historical status). amount continues to mean
the original requested amount; status numeric remains compatible.

Example 100 USDT order: receipts 60, 40, 5 -> received totals 60, 100, 105.
The receipt arriving below/above the order amount is preserved, not discarded.

Webhook outbox:
- deposit.received: one event per credited receipt (amount = receipt amount);
  includes receipt_event_id, receipt_amount, requested_amount, received_amount,
  payment_status, receipt_count, observed_after_expiry, late_observed_count,
  expires_at.
- deposit.confirmed: exactly once when cumulative total first meets/exceeds
  requested amount (amount = cumulative actual received at that crossing;
  tx_hash identifies the receipt that crossed the threshold).
- A later overpayment generates another deposit.received, not a second
  deposit.confirmed. Existing callback events and signatures remain compatible.
  Merchant must deduplicate event_id and must not credit both event types as
  independent receipts. Delivery can be out of order: use GET status for the
  authoritative current total. Callback delivery remains disabled by existing
  setting; don't enable production delivery until the updated contract is agreed.

## Installation/check (Git Bash)

Copy the complete relative paths from the ZIP into the existing project.
Do not flatten directories. Stop on any failure; keep both master and credit
flags false. Back up the local database first. New tests isolate SQLite :memory:
and fake all HTTP. PHP 8.2 and pdo_sqlite are required.

```bash
cd /c/xampp/htdocs/crypto.zaya
PHP=/c/xampp/php/php.exe
sha256sum -c SHA256-MERCHANT-PROCESSING-02.txt
while IFS= read -r file; do
    case "$file" in *.php) "$PHP" -l "$file" || exit 1 ;; esac
done < SHA256-MERCHANT-PROCESSING-02.paths
git diff --check
"$PHP" artisan test --filter=MerchantDepositProcessorTest
"$PHP" artisan test --filter=MerchantProcessingTasksTest
"$PHP" artisan test --filter=Security10FinalTest
"$PHP" artisan test --filter=ColdPaymentReconciliationTest
```

Only after all checks pass and a local DB backup is made:

```bash
"$PHP" artisan migrate:status
"$PHP" artisan migrate --path=database/migrations/2026_12_26_170000_support_multiple_merchant_deposit_receipts.php
"$PHP" artisan config:clear
"$PHP" artisan merchant:processing
"$PHP" artisan tinker --execute='dump(config("merchant_processing.enabled"),config("merchant_processing.credit_deposits"),config("merchant_callbacks.enabled"));'
```

Expected flags false, false, false. MariaDB DDL is not atomic; the migration
adds supporting indexes before dropping old unique indexes. If migration fails,
stop and inspect the actual schema instead of rerunning blindly. Preserve all
existing credits and callbacks. Do not use migrate:fresh/rollback on financial DB.
New lookup index on merchant_transactions helps resolve the order by its
merchant/order ID; evaluate DDL lock duration on production data.

After local review, only in isolated staging: enable master/credit flags and
start the existing phase-one scheduler/workers plus the two additional workers:
```bash
php artisan queue:work merchant-processing --queue=merchant-credit-tron --timeout=120 --tries=1 --sleep=1
php artisan queue:work merchant-processing --queue=merchant-credit-ethereum --timeout=120 --tries=1 --sleep=1
```
Do not configure production credit boundaries or enable production processing
as part of this package. Review tasks are retained, not automatically reset.

## Validation status

The package was statically inspected and checksums/ZIP verified. PHP and
Composer/vendor are not available in the build environment. PHP lint, PHPUnit,
MariaDB migration, concurrent worker tests and load tests must be run locally.
The included tests are not evidence of production throughput. Test the complete
50/min lifecycle, including provider quotas, actual concurrency and failure
recovery in isolated staging before deployment. No real network calls or crypto
transactions were executed when building the patch.
