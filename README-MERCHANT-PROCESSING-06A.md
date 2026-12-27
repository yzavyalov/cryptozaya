# Merchant processing 06A — payout-wallet replenishment

Base: 05B / 0ad0484. No environment changes, gateway restarts, live transactions
or automatic enabling. The new migration only creates policy, request and transfer
audit tables. Existing wallet role 3 is main/collection (and native network-cost
source), role 2 is payout. This step uses existing owned wallets; it does not
provision missing wallets or change roles. Exactly one of each role is required
for the merchant/network. The configured service fee wallet must not be either.

## Modes and ownership

- Manual request: merchant ID + network + asset + decimal amount + client
  request ID. Destination resolved on the server from that merchant's payout
  wallet. A repeated key returns its original request; conflicting reuse fails.
- Automatic: separate per merchant/network/asset policy, disabled until
  explicitly switched on. If observed payout balance is strictly below minimum,
  request target minus observed balance, using exact minimal units. Set a
  separate policy for native ETH/TRX if necessary to fund payout network costs.
  No implicit cross-chain conversion, no use of deposit wallets to pay out.
- Policy checks are durable queued tasks, registered about every two minutes.
  A main wallet has at most one active request, across all assets. Manual
  requests do not require an automatic policy. Turning automatic off cancels
  unclaimed checks/plans; an already claimed operation is not revoked and must
  complete safely or be reviewed. Changing a policy invalidates unclaimed plans.
- Automatic balance read uses the 05B finalized provider; ETH hash-pinned, TRON
  solid-head bracketing is only an observation. Missing evidence is never zero.
  Newly created non-activated TRON accounts can require initial manual funding.
  Pending payout reservations or unresolved payout operations defer auto checks.
  Prior finalized replenishment is fenced against an older/equal block read.
  Auto plans older than 120 seconds are rechecked before a claim. Target is a
  replenishment estimate, not a hard cap against independent incoming transfers.

## Sending

The queue is merchant-funding-ethereum or merchant-funding-tron on the existing
merchant-processing database connection. Processing uses separate planning,
execution and broadcast switches. The existing gateway sign/verify/broadcast
endpoints are reused (no Node source change), and their gateway opt-ins remain
required. Each claim locks the merchant/wallet and validates identity, fresh
exact quote, outstanding/unclassified fee liabilities, native gas and sender
journal fence. An active_sender lock excludes concurrent outgoing paths. It
creates one outgoing_transfer_attempts row and one funding transfer record.
Signed payload is encrypted at rest; hash is stored before claiming broadcast.
Unknown/submitted transfers only reconcile; no automatic rebroadcast.
Exact finalized accounting evidence (including actual gas) is required to finish.
Finalized failure or questionable signed data goes to review; no automatic repeat.
Review records retain the active funding slot; no general-purpose unlock command
is provided. An operator must investigate before any dedicated recovery action.

The financial ledger uses exact funding units from the journal extension for the
main debit and actual native fee; the verified recipient scanner event creates
the corresponding payout credit. No second 0.5% service charge on a main-to-payout
transfer. This step does not implement external customer withdrawals.

## Installation

- Verify SHA256-MERCHANT-PROCESSING-06A.txt, PHP lint and the tests listed below.
- Apply database/migrations/2026_12_27_160000_create_merchant_payout_funding.php.
- Clear config cache. Inspect with php artisan merchant:funding (no network calls).
- Keep all old and new processing flags disabled during installation.

New config switches (all false by default):
- MERCHANT_FUNDING_PLANNING_ENABLED
- MERCHANT_FUNDING_EXECUTION_ENABLED
- MERCHANT_FUNDING_BROADCAST_ENABLED

Planning also requires previously reviewed fee accrual boundaries and financial
ledger mode; a configured non-colliding service fee destination is required for
the network. To run real sending in a later approved deployment also requires
existing Node MERCHANT_SWEEP_GATEWAY_SIGN_ENABLED and
MERCHANT_SWEEP_GATEWAY_BROADCAST_ENABLED, explicit funding flag rollout and
network/ledger reconciliation checks. Do NOT enable in the installation step.

## Operator commands (examples only, do not run on real funds now)

    php artisan merchant:funding
    php artisan merchant:funding 1
    php artisan merchant:funding 1 --network=ethereum --asset=USDT --amount=50 --request-id=local-unique-001
    php artisan merchant:funding 1 --network=ethereum --asset=USDT --minimum=100 --target=500 --auto=on
    php artisan merchant:funding 1 --network=ethereum --asset=USDT --auto=off
    php artisan merchant:funding 1 --cancel=REQUEST_UUID

Amounts in commands use major units (e.g. 50 USDT); inspector displays minimal
units. The commands register/configure only, never directly broadcast.
No merchant-facing controller or UI yet. UI must derive merchant ID from
authenticated authorization, not accept an arbitrary merchant ID.

## Local validation

New feature: MerchantPayoutFundingTest, in-memory SQLite, mocked RPC and signing.
Regression: MerchantFinancialLedgerTest, MerchantBalanceAccountingTest,
MerchantFeeLedgerTest, MerchantSweepExecutionTest, MerchantSweepPlanningTest,
MerchantDepositProcessorTest, MerchantProcessingTasksTest, Security10FinalTest,
ColdPaymentReconciliationTest, ColdPaymentJournalTest.

No live or load testing. PHP and Composer are not available in the patch
preparation environment; local PHP lint and test execution are required before
migration or commit.
