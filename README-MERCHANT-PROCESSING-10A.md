# Merchant processing 10A — Isolated queue benchmark and recovery verification

Baseline: feature/merchant-processing, ba6c9e4 (09).
This package only adds a test class and this README. No production service,
configuration, migration, worker setup or payment flag changes.

## Purpose

Target: 50 transactions per minute. This first benchmark measures the narrower
**preverified incoming receipt** pathway, not completed live transactions.
The test uses the same durable discovery, dispatch, serialized database job,
credit processor, credit ledger, and callback outbox used by the application.

Three burst tests seed 50, 100 and 200 preverified receipts (two per order).
They use ten synthetic merchants, two networks (TRON and Ethereum), and
USDT denominations, with partial payment, exact payment, and overpayment.
All fixtures are synthetic test data; addresses have no associated generated
private keys or available funds. No actual provider requests or transfers.

The fixture uses the same initial table shapes and actual migrations as the
existing MerchantDepositProcessorTest, on a fresh isolated SQLite :memory:
database per test, asserted before table creation. Existing .env, MySQL data,
actual queue jobs, and all production workers remain untouched.
All HTTP requests are intercepted by Laravel Http::fake (503); callback
delivery and payout, fee, sweep and funding execution are disabled. The outage
test is the only one expected to invoke the HTTP client, and both requests are
intercepted. No outbound traffic is intentional.

## What is measured

The timer begins after the fixture is seeded. The test discovers the receipts
using the normal 200 discovery limit, dispatches jobs using the normal 300
dispatch limit, then alternates the actual network credit queues. Each real
Laravel database job is popped and fired through its serialized payload and
normal CallQueuedHandler acknowledgement. Discovery and dispatch repeat until
the preverified events are drained.

Metrics printed per run:
- burst: number of incoming receipts, rather than orders or blockchain sends;
- orders: number of merchant deposit orders (two receipts each);
- merchants: ten;
- rounds: number of discovery/dispatch rounds;
- elapsed: total seconds spent discovering, enqueueing and processing;
- rate: extrapolated receipts/min from the measured burst;
- job_p95: 95th percentile of job execution time (excludes queue waiting);
- credits, confirmed: exact verified totals;
- backlog: zero is asserted before reporting success.

The 50-receipt baseline has a 60-second guard. 100 and 200 are exploratory
burst throughput measurements, not mandatory production SLAs. Fixture setup,
assertion-only reconciliation, real chain finality, RPC and external callback
latency are not included. No artificial sleeps or scheduler interval are
included; this is a burst capacity benchmark, not a paced one-minute test.

Every receipt must be credited once, with exact amount, original order and
merchant. A partially paid order must stay open; exact and overpaid orders
must be marked paid. Each incoming receipt creates one deposit.received event;
only the first threshold crossing creates a deposit.confirmed event.
No outgoing transaction attempts may exist.

## Recovery scenarios

1. Credit and outbox commit successfully, then task completion is lost.
   Model a stale running lease and redispatch with a fresh token. Both old and
   new database queue payloads are consumed. Verify exactly one credit and
   the two expected outbox events; explicitly replay the completed payload.
2. Mock TRON and Ethereum provider failures (HTTP 503). Both observations
   remain observed; both processing tasks are deferred, no credit/callback is
   recorded. Model a later independently verified observation, advance the
   retry deadline and rediscover credit work; verify all four tasks finish
   without losing or duplicating funds.

The lease test simulates the persisted state of an interrupted worker; it is
not an actual OS process termination. The provider recovery step models
verified evidence directly, not a live provider success or blockchain proof.
The existing provider/finality tests remain separate.

## Run locally

Requires PHP 8.2+, existing Composer dependencies and pdo_sqlite.

    /c/xampp/php/php.exe artisan test --filter=MerchantProcessingLoadTest

Expected: five passing tests and three LOAD metric lines. PHP runtime is not
available in the packaging environment, so run this on XAMPP before commit.
If the test fails, preserve the complete output and investigate instead of
marking the load target as achieved. Do not use database:migrate, seeders or
queue workers on the normal application database to run this package.

Regression test recommendations:
    /c/xampp/php/php.exe artisan test --filter=MerchantProcessingTasksTest
    /c/xampp/php/php.exe artisan test --filter=MerchantDepositProcessorTest
    /c/xampp/php/php.exe artisan test --filter=MerchantPayoutExecutionTest
    /c/xampp/php/php.exe artisan test --filter=MerchantSandboxCheckoutTest

## Boundaries and next step (10B)

10A is deliberately single-process (alternating queues); it does not prove
concurrent worker locking behavior, transport latency, or sustained throughput
on the production MariaDB/InnoDB backend. The preverified count is not total
blockchain transaction throughput. Callback outbox insertion is measured,
not external callback delivery. No claim is made about payout/signing/
broadcast throughput. Next: isolated MariaDB database, parallel workers,
paced arrival rates, actual worker interruption, mocked callback receiver,
payout reservations and provider backpressure, then production-like
deployment rehearsal with all live transfer flags disabled.
