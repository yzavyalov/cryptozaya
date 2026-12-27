# Merchant processing 04B — journaled service fee settlement

Base: feature/merchant-processing, commit 3a47e0f (04A). This archive
contains full replacement/new files, not a deployment. Install and test
locally before migration. There are no Node source changes in this block.

## What changes

- 04A fee entries remain the accounting source: 0.5% of each finalized
  deposit sweep, aggregated by merchant/network/asset; each external
  main top-up gets its own batch. Internal transfers and scanner sweep
  echoes are excluded. Fees do not accrue on payouts.
- One UUID operation per fee batch, with a unique source address lock
  shared with manual transfers and sweep funding. Exact minimal units,
  not floating point. The batch amount and member source identities,
  evidence hashes and fee math are bound in a request fingerprint.
- Read-only live quotes check principal, network fee and the full accrued
  outstanding fee reserve for the relevant asset and native gas currency.
  Known but not yet classified eligible deposits block spending of those
  assets; categorized review items block until reviewed.
- Manual main transfers use the legacy gateway (no signed maximum fee
  guarantee); therefore they are conservatively blocked while there are
  any unpaid fee entries on that wallet, and not only up to the fee amount.
  Signed sweep funding checks the relevant reserve before claiming a
  sender, signing and broadcasting. Payout API uses role 2 only.
- Future main-to-payout automation must use the same fee reserve and
  sender lock; not implemented here. Wallet balances are not yet a full
  reconciled double-entry / spendable ledger; quote + observed DB checks
  cannot account for an incoming transfer not yet discovered by a scanner.
  Do not enable live operations before the balance/automation stage,
  integration testing and scanner reconciliation.
- Independent fee execution and broadcast; existing HMAC gateway
  sign/verify/broadcast endpoints from 03B are reused. The gateway must
  independently permit signing/broadcast on its side. No new network
  route or signing key storage.
- Signed bytes encrypted with Laravel APP_KEY, expected transaction hash
  committed before network I/O. One-time broadcast claim committed before
  calling the gateway. Unknown or crash after claim never rebroadcasts,
  never rebuilds, and retains active_sender until exact finalized evidence.
- Proven confirmed: atomically mark all entries and batch paid, finalize
  transfer, erase encrypted signed bytes, release sender. Proven failed:
  batch review, entries remain reserved, release sender; no automatic
  replacement. Stale signatures, changed identities or malformed journal
  require operator review; a held sender lock must not be deleted blindly.
- Fee processing jobs use merchant-fee-execute-tron and
  merchant-fee-execute-ethereum, plus the 04A main/sweep/plan queues.
  No capacity or network throughput benchmark in this patch.

## New flags (defaults false; leave off)

MERCHANT_FEE_EXECUTION_ENABLED=false
MERCHANT_FEE_BROADCAST_ENABLED=false

Execution additionally requires master, fee accrual, planning and both
explicit 04A floors. Broadcast requires execution plus its own opt-in.
Turning accounting off does not release recorded unpaid fee reserves.
Unknown reconciliation requires workers and processing enabled; do not
disable a live worker without preserving and inspecting its journal.

No changes to .env, real fee destination addresses or blockchain providers
are requested. Do not copy production keys or enable signing/broadcast.

## Tests and local installation

1. Extract at repo root, verify SHA256-MERCHANT-PROCESSING-04B.txt.
2. Run PHP lint on the listed PHP files. Tests use isolated SQLite,
   mocked gateway/quote/finalization, and prevent unexpected HTTP.
   Run MerchantFeeLedgerTest, MerchantSweepExecutionTest,
   MerchantSweepPlanningTest, MerchantDepositProcessorTest,
   MerchantProcessingTasksTest, Security10FinalTest,
   ColdPaymentReconciliationTest and ColdPaymentJournalTest.
3. Only after tests: apply migration
   2026_12_27_130000_create_merchant_fee_transfers.php.
4. Clear config cache; inspect merchant:fees, merchant:processing and
   explicitly verify all flags are false. Commit only manifest-listed files
   plus the manifest and checksum files.
5. The supplied archive has been checked for file integrity. The
   assistant environment has no PHP executable or project vendor
   dependencies, so PHP syntax/runtime and automated tests must be run
   on the user's local environment before this patch is accepted.

## State model

planned -> paying (fee_signing) -> fee_signed -> fee_unknown
-> fee_submitted (optional) -> paid upon finalized exact proof.
Unknown may also go directly to paid after exact proof. Finalized failure
-> review, with entries still reserved. A bad identity or stale signature
also goes to review without releasing the lock automatically. No rollback
that deletes the settlement journal is provided.

Inspection: php artisan merchant:fees displays flags, ledger totals,
batch state and transfer status/expected hash/claim, never signed payload
or private key.
