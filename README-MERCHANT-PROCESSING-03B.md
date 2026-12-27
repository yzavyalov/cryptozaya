# Merchant processing 03B — durable signed funding and collection

Prerequisite: 03A, commit a6cd179. This is a local-test candidate, NOT a
production activation. Keep all existing processing flags disabled.

## Design

- 03A reserves verified customer receipt units. Only those units are collected.
- Recheck merchant ownership, wallet role, network, unique addresses, registered
  deposit request, currency, original receipt evidence, boundary and exact sum.
- Refresh expired quotes, including after confirmed funding. If a deposit needs
  gas, fund it from its own merchant MAIN, never from another merchant.
- Claim outgoing_transfer_attempts with the existing UNIQUE active_sender
  before signing. Manual payments and API withdrawals already use that same
  lock. Manual spending from a deposit with an active reservation is also
  blocked independently of flags (when the table exists).
- One merchant_sweep_transfers row per batch/purpose: funding and sweep.
  Immutable exact amount and fee bound, fingerprint, encrypted signed payload,
  expected hash, broadcast-claim timestamp, finality timestamp.
- Reuse the existing audited cold-payment transaction format checks and
  signature verification. Separate HMAC-only gateway routes are enabled
  independently of cold-payment routes. Signers never submit anything.
  Gateways validate current native/token balances, reserve amount + fee for
  native transfers, configured contracts, sender/key, and current fees. ETH
  requires latest and pending nonce to agree; signed nonce is checked again
  before RPC. TRON preflight uses the existing conservative fee calculation.
- TLS/local authenticated gateway configuration stays as before. No new public
  endpoints or secrets. No signed payloads, private keys or provider exception
  bodies in application logs or inspection output.
- Verify returned signature/hash in a separate request. Persist expected hash
  and encrypted unsigned bytes + signature atomically in SQL before any
  broadcast-capable request. A failed sign request is safe to retry because
  the signing route cannot send.
- A one-time DB transaction changes sweep_signed -> sweep_unknown and commits
  broadcast_claimed_at BEFORE the RPC. Only the worker that wins this claim
  may call broadcast. Even if it crashes before the request, or the gateway
  returns a timeout, no automatic replacement or second broadcast is allowed.
- Read-only reconciliation matches the persisted expected hash, source,
  destination, asset, units, calldata/logs and chain evidence. Ethereum
  requires finalized and at least 64 confirmations; TRON uses solidity
  endpoints. Uncertain/missing evidence retains both locks. Finalized failure
  releases sender lock but retains the deposit reservation for review; a
  finalized sweep marks the batch collected and releases the deposit lock.
  A confirmed funding never counts as a customer receipt or collection.
- Transfer states use sweep_* prefix while in progress so the generic legacy
  outgoing reconciliation cannot finalize these rows separately from the
  batch. On finalized disposition both records change atomically.

## Deliberate limitations

- No automatic second funding per batch (if gas rises after funding, review
  rather than another transfer). No auto replacement, expiry-based unlocking,
  or resend even when RPC reports not_found. Operator review required for
  signed expiry, finalized failure or unknown outcome that never resolves.
  A signing failure retries the same immutable intent, not a new reservation.
  A stale cap or insufficient funds can require operator review.
- Signed payload is eligible for broadcast for at most 60 seconds after
  persistence; TRON gateway also verifies the real expiration and TAPOS.
  Slow backlog may lead to review/unknown; do not unlock based on wall time.
- TRON network fee estimate is a conservative reserve (includes bandwidth
  and activation allowance); the TRX transaction does NOT have an on-chain
  maximum fee field. Token feeLimit caps energy, not all fees. Resource
  optimization and exact fee-cost accounting remain future work.
- If Ethereum estimateGas rejects a sender with no native balance, wait for
  a valid estimate or operator funding; do not guess an unsafe amount.
- One active outgoing transfer per sender until finality. Funding from a
  shared merchant MAIN therefore cannot yet sustain 50 funded payments/minute
  per merchant. Parallel funded deposit addresses can use different senders.
  The requested throughput must be measured and improved before live usage.
- 0.5% service fee accounting, direct main deposits, available merchant balance,
  main-to-payout funding, payout API and merchant UI are NOT added in 03B.
  This package does not enable any real payments; no mainnet test was run.

## Config — DO NOT ENABLE during installation

Laravel root .env (all existing flags remain off):

    MERCHANT_PROCESSING_ENABLED=false
    MERCHANT_DEPOSIT_CREDIT_ENABLED=false
    MERCHANT_SWEEP_PLANNING_ENABLED=false
    MERCHANT_SWEEP_EXECUTION_ENABLED=false
    MERCHANT_SWEEP_BROADCAST_ENABLED=false
    MERCHANT_CALLBACKS_ENABLED=false

MERCHANT_SWEEP_FIRST_CREDIT_ID stays unset.

Gateway flags (both disabled/unset; separate names so TRON can share root .env
with Laravel, while Ethereum gateway uses its own .env):

    MERCHANT_SWEEP_GATEWAY_SIGN_ENABLED=0
    MERCHANT_SWEEP_GATEWAY_BROADCAST_ENABLED=0

Never set real mainnet keys for tests. Do not start workers or restart
production gateways during this stage. Existing cold-wallet flags are unchanged.
If later pausing live broadcasts, leave reconciliation enabled and turn
broadcast off separately; an already running call cannot be canceled by
changing a setting. Do not enable execution with old or unreconciled balances.

Queue names: merchant-sweep-execute-tron and merchant-sweep-execute-ethereum.
The existing dispatcher discovers tasks when execution is explicitly enabled.
Read-only merchant:sweep-plans shows pending operation IDs and expected hashes,
without signatures or keys.

## Local verification

From repo root in Windows Git Bash:

    PHP=/c/xampp/php/php.exe
    sha256sum -c SHA256-MERCHANT-PROCESSING-03B.txt
    while IFS= read -r file; do
      case "$file" in *.php) "$PHP" -l "$file" || exit 1 ;; *.mjs) node --check "$file" || exit 1 ;; esac
    done < SHA256-MERCHANT-PROCESSING-03B.paths
    git diff --check
    node --test tests/js/merchant-sweep-gateways.test.mjs tests/js/cold-wallet-gateways.test.mjs tests/js/cold-wallet-payment.test.mjs
    "$PHP" artisan test --filter=MerchantSweepExecutionTest
    "$PHP" artisan test --filter=MerchantSweepPlanningTest
    "$PHP" artisan test --filter=MerchantDepositProcessorTest
    "$PHP" artisan test --filter=MerchantProcessingTasksTest
    "$PHP" artisan test --filter=Security10FinalTest
    "$PHP" artisan test --filter=ColdPaymentReconciliationTest
    "$PHP" artisan test --filter=ColdPaymentJournalTest

Node tests use fabricated providers and random offline keys; PHP tests use
isolated in-memory SQLite, fake gateway responses and exact finality fixtures.
Existing dependencies are required in project root, eth-gateway and
tron-service. No npm dependency changes. Do not run any real transfers.

Only after tests pass, apply the new migration locally, clear config and
inspect flags without --apply:

    "$PHP" artisan migrate --path=database/migrations/2026_12_27_110000_create_merchant_sweep_transfers.php
    "$PHP" artisan config:clear
    "$PHP" artisan merchant:sweep-plans
    "$PHP" artisan merchant:processing

Forward-only migration. Never migrate:fresh / rollback this financial journal.
Commit only the paths in this package and its two checksum manifests.
