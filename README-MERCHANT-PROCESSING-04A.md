# Merchant processing 04A — commission accrual and settlement planning

Prerequisite: 03B, commit c26dcce. Package for local verification only.
No signing, private keys, transfer, broadcast, fee debit, or available balance
mutation is introduced. Do not enable the merchant processing flags yet.

## Commission policy

Exactly 0.5%, i.e. 50 basis points or 1/200.

| Source | Treatment |
|---|---|
| Finalized collected deposit sweep | Accrue once against the collected principal |
| Verified scanner echo of a sweep | Excluded, even if it arrives before the accrual job |
| Verified direct external transfer to main | Charge once for that event, separate batch |
| Same merchant payout/main return | Excluded as internal |
| Network fee funding | No commission (not a main receipt or collected sweep) |
| Outgoing main-to-payout or customer payout | No commission |
| Unknown deposit sender or cross-merchant internal sender | Review, no automatic charge |

A collected sweep is the source of truth independently of the scanner.
The fee job validates the 03B finalized transfer journal, persisted expected
hash, original immutable request fingerprint, unique main wallet ownership,
exact reserved receipt units, and credit boundaries. It does not recompute
a fee from expected order amount. An incoming main event is charged only
after independent scanner evidence verification. A sweep echo is tied to
the persisted outgoing transaction hash, sender, recipient and exact amount.
Unconfirmed sweeps retry; mismatches and ambiguous addresses are reviewed.

Ordinary personal wallets are considered external to the merchant, including
a merchant owner topping up from a personal wallet. Same-merchant internal
wallet returns are exempt. Cross-merchant wallet transfers, unrecognized
deposit transfers, zero/invalid sender, inactive or changed ownership get
manual review rather than assuming a fee. Old activity below the opt-in
boundaries is not imported automatically.

## Exact amounts and grouping

Do not convert tokens to USD or use floats. Each network/asset is isolated.
USDT/USDC/TRX use 6 decimal places, ETH uses 18. A deposit sweep's fractional
fee remainder is stored in units of 1/200 of the smallest asset unit and
carried to the next finalized sweep in the same main-wallet/asset account.
Example: 199 minimal units then 1 minimal unit -> 1 fee unit in total.
Direct topups round down separately to the smallest token unit; a direct fee
below one minimal unit is recorded as zero and cannot be sent.

For collected sweeps accrual is continuous. By default plan one grouped
transaction when at least 10 positive fee entries accumulate, or when the
oldest pending positive entry is 15 minutes old; these are configurable
planning thresholds, not a guarantee of actual send time. Limit 500 entries
per plan and split if transfer format would exceed supported amount.
Direct external fees are never grouped; each positive external fee gets
its own plan immediately, independent of sweep thresholds.
Only group by the same merchant, main wallet, asset and network.

No wallet is selected implicitly. Fee destination is a configured public
address per network. Reject a destination that matches any merchant wallet
or the merchant's main address. An ordinary personal wallet may be the
service's public collection wallet. The commission destination and planned
amount are retained with each batch.

## Durable database records

- merchant_fee_accounts: per main wallet and asset, sweep fractional remainder
- merchant_fee_entries: unique (source_type, source_id), immutable base/fee
  amount and classification; pending, zero, excluded, review or reserved
- merchant_fee_batches: one planned fee payment with exact amount, destination,
  entry count; membership assigned transactionally through fee_batch_id.

The three queue types use the existing merchant_processing_tasks durable
journal: merchant-fee-main-{network}, merchant-fee-sweep-{network},
merchant-fee-plan-{network}. SQL uniqueness and wallet/account locks
prevent overlapping accrual and double reservation. No RPC is used in 04A.
Read-only merchant:fees displays fee units grouped by merchant/network/asset
and class/state, plus batch counts. Rows with ambiguous evidence before a
valid account can be resolved remain in review in the processing task journal.
No reset/replay command is included; review must be handled explicitly.

## Leave disabled (local and production)

New Laravel flags and optional public address/threshold config:

    MERCHANT_FEE_ACCRUAL_ENABLED=false
    MERCHANT_FEE_PLANNING_ENABLED=false

MERCHANT_FEE_FIRST_EVENT_ID and MERCHANT_FEE_FIRST_CREDIT_ID must both be
explicitly reviewed and remain unset for installation. The former bounds
verified main events; the latter bounds original receipt credits in collected
sweeps. Mixed-boundary sweeps require manual review, never partial automatic
charging. Do not move floors automatically or retroactively. Previously
accrued entries persist if config changes.

MERCHANT_FEE_TRON_WALLET and MERCHANT_FEE_ETHEREUM_WALLET are public addresses,
not private keys; leave unset until operator verifies them. Optional
MERCHANT_FEE_BATCH_MIN_ENTRIES=10 and MERCHANT_FEE_BATCH_MAX_WAIT_MINUTES=15.
Existing master, credit, sweep execution, broadcast and callback flags
stay false. No gateway changes or worker deployment required for 04A.

## Verification

    PHP=/c/xampp/php/php.exe
    sha256sum -c SHA256-MERCHANT-PROCESSING-04A.txt
    while IFS= read -r file; do
      case "$file" in *.php) "$PHP" -l "$file" || exit 1 ;; esac
    done < SHA256-MERCHANT-PROCESSING-04A.paths
    git diff --check
    "$PHP" artisan test --filter=MerchantFeeLedgerTest
    "$PHP" artisan test --filter=MerchantSweepExecutionTest
    "$PHP" artisan test --filter=MerchantSweepPlanningTest
    "$PHP" artisan test --filter=MerchantDepositProcessorTest
    "$PHP" artisan test --filter=MerchantProcessingTasksTest
    "$PHP" artisan test --filter=Security10FinalTest
    "$PHP" artisan test --filter=ColdPaymentReconciliationTest
    "$PHP" artisan test --filter=ColdPaymentJournalTest

Tests use isolated SQLite/mocked rows; no real chain operations. After
all tests pass, apply only the new local migration:

    "$PHP" artisan migrate --path=database/migrations/2026_12_27_120000_create_merchant_fee_ledger.php
    "$PHP" artisan config:clear
    "$PHP" artisan merchant:fees
    "$PHP" artisan merchant:processing

Forward-only migration. Preserve all audit rows. Commit only the package
path manifest and its SHA256 checksums plus the listed files.

## Next: 04B

An accounting reservation is NOT a blockchain balance reservation or proof
of payment. 04B must enforce fee liabilities against other outgoing flows,
revalidate the immutable entries and configured service destination, use
the same active-sender lock as existing operations, quote network fees,
persist signed hash before broadcast, reconcile exact finalized proof, and
mark fee entries paid atomically. Network fees are separate from the 0.5%.
No live transfers or throughput benchmark have been run. Merchant payout
liability/available balances and real-world 50 transactions/min remain to
be completed and tested before production.
