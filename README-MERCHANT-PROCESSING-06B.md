# Merchant processing 06B — durable API payouts

Base: feature/merchant-processing, c81e00e (06A). Install over that
version, not over main. No Node gateway route changes in this package.

## Contract and safety

POST /api/withdraw still accepts the existing request fields and authentication.
An authenticated, active merchant can accept a new request only with an eligible
unique payout wallet (status 2), approved opening ledger and explicit opt-ins.
The merchant row lock serializes the idempotency check and request insertion.
A successful new acceptance returns HTTP 202, operation_id, status queued,
reserved=false and txHash=null. No RPC, signature or broadcast occurs at intake.
Acceptance is NOT a guarantee that enough funds are available. The merchant must
poll GET /api/withdrawals/{operation_id} or consume the terminal callback.
Repeated same transaction_id and same semantic payload returns the same
operation; changing user, currency, recipient or amount returns 409. Historic
merchant_api journal keys remain readable/replayable. No amount conversion.
Existing API precision remains ETH 8 decimals, other supported assets 6.

**Intentional behavior change:** no fallback to synchronous legacy merchant
API withdrawal. With intake disabled, a new withdrawal returns 503
PAYOUT_INTAKE_DISABLED. Old operations remain readable. This does not convert
the separate user/manual-wallet withdrawal interfaces. Review before deployment
if any production merchants depend on the old direct API.

## Queue stages

Separate durable queues merchant-payout-tron and merchant-payout-ethereum.
The dispatcher discovers persisted requests and uses the existing lease and
recovery system. A worker first verifies the request and merchant ownership,
then obtains a read-only exact quote and reserves principal plus native gas.
The hold, sender lock, outgoing journal and attachment commit in the same
transaction. A verified insufficient funds decision before a hold may finalize
as failed with no broadcast. RPC unavailability is retryable, not insufficient
funds. Multiple payouts sharing one sender are serialized.

Signing uses the existing merchant sweep gateway and signed-intent verification.
The expected hash and encrypted payload persist before submission. A fresh quote
checks hold coverage; stale payload goes to review. The broadcast claim is
committed as unknown before the network call. No automatic rebroadcast after a
claim, even if a process crashes before sending. An unresolved hold and sender
lock remain in place. Review items require operator investigation; never manually
clear a lock merely because time elapsed.

Only matching finalized network evidence can terminate a claimed operation.
Successful finality debits principal and actual network fee; failed finality
debits only actual fee. The ledger proof, ledger entries, hold release, journal,
merchant transaction and callback outbox commit atomically. Service fee is not
charged a second time on payout. No terminal failure is inferred from timeout.
Callback dispatch remains a separate opt-in. The request returns failure_code
and reserved in status responses; the expected hash is exposed only after claim.

## Flags (all default false)

- MERCHANT_PROCESSING_ENABLED
- MERCHANT_FINANCIAL_LEDGER_ENABLED
- MERCHANT_PAYOUT_RESERVATIONS_ENABLED
- MERCHANT_PAYOUT_INTAKE_ENABLED
- MERCHANT_PAYOUT_EXECUTION_ENABLED
- MERCHANT_PAYOUT_BROADCAST_ENABLED

Execution requires intake plus the accounting opt-ins. Broadcast also requires
execution plus its independent switch and the existing authenticated gateway
broadcast configuration. Disabling intake/execution/broadcast pauses new work;
claimed operations can still reconcile while master processing and financial
ledger remain enabled. Do not disable reconciliation with outstanding claims.
Do not enable any flag for installation or verification. A disabled callback
dispatcher does not remove a persisted outbox event. Existing worker processes
must be restarted when deployment configuration changes.

## Install / inspect

After checksums, syntax checks and regression tests pass, apply only the new
migration:

    php artisan migrate --path=database/migrations/2026_12_27_170000_create_merchant_payout_requests.php
    php artisan config:clear
    php artisan merchant:payouts
    php artisan merchant:processing

merchant:payouts optionally accepts a merchant ID. It is read-only and lists at
most 100 recent requests; it never exposes private keys or signed payloads.
The migration deliberately refuses destructive rollback because payout audit
records and claims must be preserved. Backup before deployment.

Tests: MerchantPayoutExecutionTest covers disabled intake, API replay and
isolation, legacy replay, queue discovery, hold/journal atomicity, sender locks,
insufficient funds, uncertain RPC reply, finality, callback rollback, stale
signatures and provider failure. Run existing merchant, security, and cold-wallet
regression suites as well. This archive was assembled with static checks only;
PHP/Composer are not installed in the packaging environment. Real gateway
integration, testnet end-to-end, concurrency and throughput/load tests must still
be performed before production activation. The 50 transactions/minute target is
not established by the feature tests.
