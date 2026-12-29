# Merchant processing 11A: fair dispatch and scheduler budget audit

Base: a7deaaf, feature/merchant-processing. No schema migration, new dependencies,
production configuration changes, real RPC, changes to journal status or
financial accounting. Existing dedicated database transport remains unchanged.

## Finding
routes/console.php schedules merchant:processing --apply every ten seconds.
Default dispatch_limit is 300. With every processing feature enabled,
MerchantProcessingSources::queues() returns 33 queues. Previously every queue
was limited to max(1, floor(300/33)) = 9 jobs per dispatch, even if all other
queues were empty. Thus the callback queue could schedule at most 54 tasks per
minute. 25 fully paid deposits (two notifications per deposit) plus 25
terminal payouts generate 75 logical notifications per minute; retries would
increase work further. A dispatch limit smaller than the number of enabled
queues could also be exceeded, e.g. limit=1 with three populated queues.

10B/10C remain valid evidence of their isolated test scenarios, but their
frequent explicit dispatch calls and accelerated retry deadlines do not
establish this production scheduler's sustainable throughput.

## Change
- Read the configured eligible queue list once per dispatch. Skip disabled
  callbacks and deposits as before. Empty queues consume zero budget.
- Snapshot up to limit eligible rows per queue, sorted by actual due time
  (next_attempt_at for ready/retry, lease_until for queued/running), then ID.
- First visit queues in order of oldest eligible head (ID tie-break);
  then round-robin: one candidate per active queue per round. Remove exhausted
  queues; remaining queues can take their unused share. Stop at limit successful
  enqueues. For tiny budgets use oldest heads first; no persistent cursor or
  guarantee of strict fairness across concurrent dispatcher processes.
- Recheck each candidate under the existing row lock inside the same DB
  transaction as the job insert. Stale candidates are skipped, not counted.
  A database failure still rolls back the particular task claim and transport
  insertion; no automatic replay of financial job handlers.
- Nonpositive direct dispatch/discovery limits are no-ops.
- No changes to the task handler, lease timeouts, retry/backoff, idempotency
  keys, ledger, or independent execution/broadcast switches.

The command still caps each dispatch at 1000 jobs, so at most 33,000 candidate
rows can be prefetched in the all-enabled configuration. Actual scheduling
time and DB query cost depend on deployment data sizes and contention. The
global cap is per dispatch invocation, not a distributed rate limit.
Production scheduling still uses withoutOverlapping(2), which requires a
working shared cache lock if multiple schedulers exist; deploy with one
scheduler and verify queue workers cover all enabled queues. No live settings
are changed by this patch.

## Verification
Four additional feature scenarios in MerchantProcessingTasksTest:
1. Full 33-queue configuration, 676 due rows, limit 300. First dispatch gives
   75 callback jobs, 1 payout and 112 per each of two busy verification queues.
   Remaining rows dispatch as 300 + 76, then zero. No duplicate transport jobs.
2. Budget of 1 prioritizes oldest due heads; zero/negative limits enqueue
   and discover nothing.
3. Three busy queues with budget 6 each get two; disabled/unknown queues,
   future retry and unexpired running lease remain untouched.
4. Six ten-second virtual-time dispatch windows, 75 callback + 150 other
   jobs, no deadline acceleration or queue backlog. This tests scheduling
   capacity, NOT worker completion, external HTTP/chain speed or real SLA.

Existing tests also cover expired claim and stale job, enqueue failure rollback,
discovery idempotency and provider failure. Run:
    php artisan test --filter=MerchantProcessingTasksTest
    php artisan test --filter=MerchantDatabaseQueueTest
    php artisan test --filter=MerchantProcessingLoadTest
    php artisan test --filter=MerchantDepositProcessorTest
    php artisan test --filter=MerchantPayoutExecutionTest
    php artisan test --filter=MerchantPayoutFundingTest
    php artisan test --filter=MerchantFeeLedgerTest
    php artisan test --filter=MerchantSweepExecutionTest
    php artisan test --filter=MerchantSweepPlanningTest
    php artisan test --filter=MerchantBalanceAccountingTest
    php artisan test --filter=MerchantFinancialLedgerTest

Run in the existing isolated test workflow; do not enable live merchant
processing or broadcast switches. The authoring environment lacked PHP and
Composer dependencies, so runtime tests must be run on XAMPP before commit.
Preserve existing load-test DBs 10B and 10C; a follow-up actual production
cadence benchmark with all processing stages is still needed before claiming
a production SLA.
