# Merchant processing 05A – observational balances and payout holds

Base: commit 79419b0 (04B), feature/merchant-processing. Local installation
only. No Node edits, API endpoints, private keys, live broadcast or .env
changes are included. Keep all existing processing flags disabled.

## Why split 05 into two parts?

This block establishes durable balance observations and atomic payout holds.
RPC balances currently come from existing gateways and are not anchored to
a finalized block. A full accounting/settlement ledger, finalized opening
balances, event-driven refresh / reconciliation and the actual payout
executor still need review and implementation before live processing.
The display estimate is never a spend authorization. Do not initialize a
ledger by silently treating legacy historical balances as new deposits.

## Tables

- merchant_balance_refreshes: immutable request identity, one pending
  request per wallet/asset (unique active key). Terminal request retained.
- merchant_wallet_balance_snapshots: most recent exact balance observation
  per wallet/asset, source refresh UUID, canonical identity, timestamp.
- merchant_payout_reservations: exact principal, native network fee cap
  estimate, merchant request identity/fingerprint, wallet/recipient,
  state held/cancelled. No auto expiry or payout consumption in this block.
  Rollback cannot remove financial/audit records.

All amounts are decimal strings in minimal units. No floats. TRON USDT
and Ethereum USDT are unrelated balances. ETH uses 18 decimals, supported
TRON and Ethereum stablecoins use 6. Main, deposit and payout roles remain
the existing merchant_wallets statuses 3, 1, 2.

## Observations

Read-only diagnostic command:

    php artisan merchant:balances
    php artisan merchant:balances 1

Use merchant ID as argument. Reports role totals and coverage, fee
obligations, payout holds, native gas holds, sweep reservations, unresolved
outgoing count/known principal, indicative payout availability/deficit.
Amounts in minimal units; unknown/stale data is not zero. Total is null
if any wallet observation for that asset is missing or stale. Ambiguous
addresses are not double counted. An outgoing journal updated at/after
an observation invalidates the display snapshot. The displayed unresolved
send amounts may overlap with reserved sweep/fee entries and must not be
added to blockchain totals; an amount already debited in chain balance
is not counted again. Non-string/float legacy amount evidence is unknown.
The indicative payout available figure excludes recorded holds, not the
cost of a hypothetical new send; a new quote is required. Multiple payout
wallets on a network or an unresolved outgoing disable this estimate.

Read-only refresh work can be explicitly registered in a future controlled
environment (do not enable flags now):

    php artisan merchant:balances 1 --refresh --limit=100 --after-wallet=0

The command registers requests; it does not call blockchain providers or
dispatch a signing operation. Use last wallet ID for the next page.
Each request reads one asset using the existing authenticated gateway.
The existing merchant processing scheduler discovers and dispatches
merchant-balance-tron / merchant-balance-ethereum jobs, independently
gated. Repeated request returns pending UUID rather than creating duplicate.
Failed provider reads retry via the journal and preserve prior observation
with its original timestamp. Progress survives queue/process restarts.
Periodic whole-wallet refresh is intentionally not enabled: future
event-triggered refresh and RPC budget need load testing.

## Reservation contract (internal service only)

    MerchantPayoutReservations::reserve($merchantId,$walletId,$requestId,$asset,$amount,$recipient)
    MerchantPayoutReservations::cancel($merchantId,$reservationId)

Only the unique active merchant role-2 wallet can reserve. Caller must be
trusted/authenticated; this is NOT a public API, and is not connected to
legacy payout submission. It cannot sign, send, debit a chain balance or
settle a hold. The next controlled executor must atomically attach the
reservation to an outgoing journal and verify current finalized funds,
fee cap, identity and evidence before broadcast, and release only after
proven terminal outcome. In this block cancellation is limited to an
unconsumed hold with correct ownership and no unresolved sender operation;
the same request identity always returns the same record, even cancelled.
Unknown outcomes must not be cancelled in a future executor.

Reservation obtains an uncached quote outside SQL locks. In a second
transaction, lock merchant then wallet, verify unchanged sender identity
and outgoing journal count, reject pending/unknown sends, recompute all
held principal and native gas. Concurrent holds serialize on the wallet
row, and cannot reuse the same observed balance. Reject quote after 30s,
provider errors, ambiguous wallet, request mismatch or insufficient funds.
This is conservative, not a finalized chain ledger. External spending
outside the service, RPC lag and chain reorganizations are not solved
by this reservation alone.

Existing manual/legacy payout, sweep and fee claim paths check for held
payout reservations under the wallet lock, even when the new feature is
disabled. Existing behavior without reservations remains unchanged.
The new hold API does not reserve the main wallet; the next block must
coordinate main-to-payout funding with the 04B fee liabilities and sender
journal. There is no sender currently allowed to consume a new hold.

## Flags (all defaults disabled)

    MERCHANT_BALANCE_REFRESH_ENABLED=false
    MERCHANT_PAYOUT_RESERVATIONS_ENABLED=false
    MERCHANT_BALANCE_SNAPSHOT_SECONDS=120

Both feature flags also require MERCHANT_PROCESSING_ENABLED=true.
Do not enable on live or local real balances yet.

## Installation and verification

1. Extract at repo root, verify SHA256-MERCHANT-PROCESSING-05A.txt.
2. Run PHP lint and MerchantBalanceAccountingTest plus all existing
   merchant processing/fee/sweep/deposit/security/cold-wallet tests.
   SQLite isolated fixtures, read-only quote/provider mocks; unexpected
   HTTP prohibited. No live RPC or real transfers.
3. After successful tests only, migrate
   2026_12_27_140000_create_merchant_balance_accounting.php.
4. Clear config, inspect merchant:balances, merchant:processing and flags.
5. Commit only manifest-listed files and manifests.

The archive integrity has been checked. PHP executable and vendor
dependencies are not present in the assistant workspace: local PHP
syntax/runtime tests remain required. Concurrency is enforced by SQL
wallet locking but the fixture checks sequential contention and journal
changes, not a multi-worker MariaDB load test. Throughput 50/min has not
yet been benchmarked.
