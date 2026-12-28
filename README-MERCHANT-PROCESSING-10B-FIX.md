# Merchant processing 10B-FIX — MariaDB contention correction

Baseline: ae0fd37 plus installed 10B (including the local transport-accounting
correction). Do not enable live merchant processing for this installation.

## Observed failure

MariaDB 10.4.32 / Laravel 12.40.2: 50 and 100 verified receipts/min drained
successfully. At 100/min the corrected benchmark counted 122 attempts for
100 receipts. At 200/min two workers exited with error 1213 during the jobs
DELETE acknowledgement. The last InnoDB deadlock showed a different cycle:
a deposit worker waited for the exclusive network boundary row while the
holder of that row attempted an insert into the credit event unique index,
waiting on an insertion gap. 273 receipts had credits; 11 verified receipts
remained. This is not a completed 200/min or crash-recovery result.

## Changes

- Dedicated merchant-database connector extends Laravel's database queue.
  Existing job payloads, database connection, table, queue names, claim/lease
  rules and transaction atomicity are retained. The generic database queue
  is unchanged. Laravel's connector registration is in AppServiceProvider.
- Only `pop` and `deleteReserved` are retried on MariaDB/MySQL 1205/1213
  QueryException, outside unrelated transactions. At most six total attempts
  with short bounded jitter. No financial handler is retried by this wrapper;
  the acknowledgement repeats the same job ID after the failed transaction
  rolls back. Unexpected or exhausted errors propagate. `deleteAndRelease`,
  push and application transaction semantics are not changed.
- Credit boundary is locked before checking the credit unique index, avoiding
  the observed same-network gap/boundary order. Event and ownership locks,
  unique storage and replay behavior remain. Other possible gap conflicts may
  remain (including across networks); this is not a guarantee of zero retries.
- 10B now uses the production connector, separately counts task retries and
  transport lock retries. The normal scenario still requires every durable
  task attempt to have one acknowledged job, exact credits/outbox and zero
  backlog. No weakening of the deliberate stale-job crash test.
- No migration, global isolation change, external queue, production flag or
  dependency change. Vendor is untouched. Restart only local workers after
  installation if needed; do not start production workers to run 10B.

## Verification

Run MerchantDatabaseQueueTest (mocked transport lock failures, retry bounds,
non-retryable errors, nested transaction and connector resolution),
MerchantDepositProcessorTest (including boundary-before-credit query order
and replay without boundary), MerchantProcessingTasksTest, MerchantProcessingLoadTest,
MerchantPayoutExecutionTest, MerchantFeeLedgerTest, Security10FinalTest,
ColdPaymentReconciliationTest. Then repeat the isolated 10B load test on
3307 after backing up its old synthetic database and explicitly recreating
it. Read metrics and verify crash recovery; do not claim throughput from
mocked transport tests. The authoring environment does not provide PHP or
MariaDB; all executable validation remains pending on XAMPP.
