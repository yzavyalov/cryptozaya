# Merchant processing 03A — sweep reservation and fee quote

Prerequisite: stage 02, commit 9e9cb78 (multiple verified receipts).
This package does not sign, broadcast, fund, sweep, charge fees, change available
balances, or send callbacks. Do not enable processing on production.

## Design

- A deposit address retains its original order, including partial, excess and
  late receipts. A batch groups up to 500 eligible verified credit rows belonging
  to that address. Each receipt ID can occur in only one batch, enforced in SQL.
- An active wallet lock (unique non-null active_wallet_id) prevents overlapping
  reservations on the same deposit address. Later receipts retry, without
  changing the existing batch. 03A deliberately does not release that lock.
- Resolve MAIN (3) on the same merchant and network as DEPOSIT (1), never
  WITHDRAW (2), and reject ambiguous/colliding addresses or mismatched evidence.
- Require the merchant to be active (2), the original persisted request/order,
  verified ledger and scan boundary. Require an explicit receipt ID floor.
  Unreserved credits below the floor on the same address require review rather
  than assuming they are already collected.
- Independent plan and quote jobs reuse the durable database queue journal,
  lease recovery and retries from stages 01 and 02.
- Exact integer calculations, no float rounding. Quotes preserve all customer
  principal. For TRX/ETH deposits, required native balance = principal + sweep
  fee. For tokens, required native balance = sweep fee. Missing network funds
  are quoted from the merchant's MAIN, including a separate funding fee.
- If the principal is absent, mark review. If MAIN cannot cover funding and its
  network fee, retry waiting_main_funds. Unavailable/malformed provider estimates
  retry without guessing. Ethereum estimation can fail on a zero-gas sender;
  robust fee estimation and conservative funding must be completed before
  execution is enabled.
- All quotes are advisory, valid for 60 seconds; ready states are *not*
  authorization to send or proof of collection. Concurrent batches may quote
  the same MAIN funds; 03B must reserve/check funds and serialize signing,
  revalidate fee and ownership, and reconcile final evidence.

## New tables

merchant_sweep_batches: immutable identities/principal and mutable quote
snapshot/state. merchant_sweep_receipts: unique credit assignment.
The migration is forward-only. Do not use migrate:fresh or rollback on a
database containing payment records.

## Configuration (leave disabled)

    MERCHANT_PROCESSING_ENABLED=false
    MERCHANT_DEPOSIT_CREDIT_ENABLED=false
    MERCHANT_SWEEP_PLANNING_ENABLED=false
    MERCHANT_CALLBACKS_ENABLED=false

MERCHANT_SWEEP_FIRST_CREDIT_ID is intentionally unset. The initial floor must be
chosen only after reconciling historical credits and balances. Do not use max+1
automatically: new receipts may arrive at an old address. No activation during
this patch; feature tests use isolated SQLite and mock quotes.

Queues (new): merchant-sweep-plan-tron, merchant-sweep-plan-ethereum,
merchant-sweep-quote-tron, merchant-sweep-quote-ethereum. They are discovered
only with the planning flag and valid explicit floor. No extra scheduled command
is needed. No worker deployment or config activation in 03A.

## Local verification (Windows Git Bash)

Run from repository root with the actual PHP binary (not the winpty alias):

    PHP=/c/xampp/php/php.exe
    sha256sum -c SHA256-MERCHANT-PROCESSING-03A.txt
    while IFS= read -r file; do
      case "$file" in *.php) "$PHP" -l "$file" || exit 1 ;; esac
    done < SHA256-MERCHANT-PROCESSING-03A.paths
    git diff --check
    "$PHP" artisan test --filter=MerchantSweepPlanningTest
    "$PHP" artisan test --filter=MerchantDepositProcessorTest
    "$PHP" artisan test --filter=MerchantProcessingTasksTest
    "$PHP" artisan test --filter=Security10FinalTest
    "$PHP" artisan test --filter=ColdPaymentReconciliationTest

After all tests pass, apply ONLY the new migration locally, clear config and
inspect without --apply:

    "$PHP" artisan migrate --path=database/migrations/2026_12_27_100000_create_merchant_sweep_plans.php
    "$PHP" artisan config:clear
    "$PHP" artisan merchant:sweep-plans
    "$PHP" artisan merchant:processing

Confirm all processing flags remain false. Do not set the floor or start workers.

## Next stages

03B: durable funding/sweep execution with pre-broadcast persisted signed
transaction identity, per-sender serialization, exact balance reservations,
reconciliation and safe crash recovery. No fallback broadcast if outcome
unknown. Release batch only after finalized matching evidence.
04: main-wallet incoming classification, 0.5% service fee ledger and grouped
deposit fee transfers, direct external top-up fee per transaction, exclude
internal funding and transfers, reserve liability and reconcile payment.
05: payout wallet funding and payout reservations, merchant UI/API settings,
H2H and hosted payment form. Benchmark realistic throughput with safe mocks
and a test network before enabling real transfers. 50 transactions/min is a
target, not demonstrated capacity.
