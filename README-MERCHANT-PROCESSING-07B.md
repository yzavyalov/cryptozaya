# Merchant processing 07B — finance cabinet

Base: feature/merchant-processing, commit 55d47e6 (07A). Requires all previous migrations through 07A.
This package contains complete replacement files and introduces no migration or environment changes.

## Cabinet

Open My merchants → Finance. Each view is restricted to the authenticated merchant's
membership, using the existing cabinet security middleware. Finance has six tabs:

- Balances: asset-by-network observations, deposit/main/payout separation, pending
  reservations, expected service fees and estimated payout availability. Missing or
  stale observations are unknown, not available money. Native network fees are
  separately reserved. No currency conversion and no live RPC polling on GET.
- Wallets: main (status 3), payout (status 2), unique deposit addresses (status 1).
  Provision absent roles via the existing authenticated Node wallet-creation endpoint,
  never a transfer endpoint. Keys are encrypted with the existing EncodeService.
  No keys are returned to the browser. Do not send funds to newly created roles until
  the operator has approved the required ledger openings and accounting boundaries.
  Provisioning creates a key/address, not an on-chain transfer or activation.
- Funding: manual durable request from the main wallet to the same merchant's payout
  wallet; automatic rules per network and asset (minimum, target, on/off).
  Requests are processed by the existing queue, not sent from a web request. Request
  replay, policy revisions, and existing wallet locks protect against duplication.
  Stopping automatic funding cancels only unclaimed automatic work. An already claimed
  or ambiguous transfer must be reconciled, not cancelled or sent again.
- Deposits: order amount, verified credited amount, count of receipts, status and
  address. Historical orders without the new receipt journal are explicitly unverified.
- Payouts: request statuses and claimed transaction hashes from the existing payout
  journal. Historical orders are marked legacy.
- Service fees: 0.5% ledger accruals and settlement batch status; no new fee logic.
- Ledger: finalized, merchant-scoped journal, including actual network fees where
  recorded by the prior reconciliation implementation.

The old merchants-main-wallets page now redirects to My merchants. Its obsolete
Livewire component is read-only and no longer polls RPC or performs direct sends.
Existing personal-wallet routes and the underlying legacy direct-send service are not
changed by this package; audit those separately before production activation.

## Safety

No feature flag is changed. All processing, refresh, payout, funding and broadcast
flags should remain disabled during installation. Provisioning only creates an
encrypted wallet record and requires a current password, membership, supported
network/role, and rate limit. Financial configuration and transfer requests require
a current password, and recheck merchant membership in the transaction. Balance
refresh only registers durable work and also checks membership in the transaction.
The cabinet never lets a browser-supplied recipient or wallet ID select a funding
destination. Ledger opening approval remains operator-only.

## Verification (Windows / Git Bash)

Use the actual PHP binary rather than the winpty alias. Verify the SHA256 manifest
before replacing or committing files. Run the new MerchantFinanceCabinetTest plus the
existing MerchantCabinetIntegrationTest, MerchantPayoutExecutionTest,
MerchantPayoutFundingTest, MerchantFinancialLedgerTest, MerchantBalanceAccountingTest,
MerchantFeeLedgerTest, MerchantSweepExecutionTest, MerchantSweepPlanningTest,
MerchantDepositProcessorTest, MerchantProcessingTasksTest, Security10FinalTest,
ColdPaymentReconciliationTest, ColdPaymentJournalTest.

The new suite defines ten feature cases using a SQLite in-memory fixture, fake HTTP
and a mocked wallet gateway. PHP and Composer dependencies were unavailable in the
archive assembly environment, so PHP lint, feature tests and browser rendering must
be verified locally; no passing results or 50 tx/min throughput are claimed.

After tests, use artisan config:clear and route:list --path=my-merchants. Inspect
merchant:balances, merchant:payouts, merchant:fees, merchant:processing. Do not enable
broadcast or callbacks. No migration is introduced.
