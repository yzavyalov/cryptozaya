# Crypto.ZaYa — Merchant Processing 01 (local/staging only)

## Scope and safeguards

This first additive block prepares durable merchant orchestration on Laravel 12.
It does not change `/api/deposit`, `/api/withdraw`, scanner ingestion, crediting,
wallet keys, balances, invoices, settlement, fee calculations, or the existing
gateway signing paths. No new blockchain transfer is created by these jobs.

The phase-one jobs only discover existing durable merchant inputs, verify
observations, reconcile already submitted merchant API transfers, and deliver
existing authorized callback outbox entries. Existing verification never credits
a deposit. Callback delivery retains the existing callback allowlist and enable
flag, and remains disabled by default. Existing operator commands are unchanged.

The future merchant workflow will introduce queued payouts, fee funding,
sweeping, deposit crediting, commission settlement and payout replenishment,
each with its own audited operation journal and signed transaction lifecycle.
Do not enable the legacy collection services.

## Queue guarantees

- `merchant_processing_tasks` has a unique (kind, subject_id) identity; source
  tables remain authoritative and are discoverable after a dispatcher outage.
- Claims and job inserts share the same default MariaDB connection and committed
  transaction via a dedicated Laravel database queue named `merchant-processing`.
  Do not point that connection at a different database, Redis or sync.
- A new lease token is issued for each dispatch. Duplicate/stale transport jobs
  cannot claim a task with a different lease or re-run a completed task.
- Queue leases expire after 15 min and running leases after 4 min. Crashed
  workers are recoverable by the next dispatcher. Verification/reconciliation
  remain protected by their own existing conditional updates; callback
  delivery retains its own lease. Callback delivery is at-least-once, and
  merchants must deduplicate event IDs. No exactly-once network delivery claim.
- Retries use capped backoff (15–900 seconds). Missing/ambiguous source states
  and dead callbacks are visible as `review`; they are not silently deleted.
- A task tagged `done` means its verification/reconciliation/delivery workflow
  ended, not necessarily that a payment was successful. The underlying financial
  row retains the actual result.
- Unknown merchant broadcasts are deliberately not automatically retried or
  unlocked; resolving those safely requires the later signed-transfer journal.
- No secrets or RPC payloads are added to the queue payload; only task ID and lease token.

## Installation: local first

Copy the supplied files into the root of your current project. This archive
includes complete versions of the changed files, not a database or .env.

From Git Bash:

```bash
cd /c/xampp/htdocs/crypto.zaya
while IFS= read -r file; do
    case "$file" in *.php) php -l "$file" || exit 1 ;; esac
done < SHA256-MERCHANT-PROCESSING-01.paths
sha256sum -c SHA256-MERCHANT-PROCESSING-01.txt
git diff --check
php artisan test --filter=MerchantProcessingTasksTest
php artisan test --filter=Security10FinalTest
php artisan test --filter=ColdPaymentReconciliationTest
```

All new feature tests explicitly select an isolated SQLite :memory: database
and fake HTTP requests. A skipped test because pdo_sqlite is unavailable is
not a pass. Existing test results must be reviewed separately. **Stop if a
syntax check or test fails**. Do not use RefreshDatabase on a live database.

After successful checks and a local DB backup, confirm migration status and
apply only the new migration (prerequisite migrations must already be applied):

```bash
php artisan migrate:status
php artisan migrate --path=database/migrations/2026_12_26_160000_create_merchant_processing_tasks_table.php
php artisan config:clear
php artisan merchant:processing
php artisan schedule:list
```

The migration is forward-only because operational history is financial audit
data. It adds 2 non-unique lookup indexes to existing tables. Evaluate table
sizes and DDL lock duration before any production migration. Keep
`MERCHANT_PROCESSING_ENABLED=false` (default when absent). Existing queue
configuration is unchanged except for the new named connection.

## Activation (isolated staging only, after reviewing tests)

Do not activate on production yet. On isolated staging, set
`MERCHANT_PROCESSING_ENABLED=true`, clear cached configuration,
and keep merchant callback delivery disabled unless a dedicated test callback
destination has been explicitly approved.

Run one discovery/dispatch cycle:

```bash
php artisan merchant:processing --apply
php artisan merchant:processing
```

For continuous staging operation, run independently (each in a separate
terminal, starting with one worker per named queue):

```bash
php artisan schedule:work
php artisan queue:work merchant-processing --queue=merchant-verify-tron --timeout=120 --tries=1 --sleep=1
php artisan queue:work merchant-processing --queue=merchant-verify-ethereum --timeout=120 --tries=1 --sleep=1
php artisan queue:work merchant-processing --queue=merchant-reconcile-tron --timeout=120 --tries=1 --sleep=1
php artisan queue:work merchant-processing --queue=merchant-reconcile-ethereum --timeout=120 --tries=1 --sleep=1
php artisan queue:work merchant-processing --queue=merchant-webhooks --timeout=120 --tries=1 --sleep=1
```

On Linux the queue worker timeout must be supported by PCNTL. The dedicated
queue's retry_after is 180 sec, above the 120 sec job timeout. Do not lower it
below the timeout. A Windows local test is not a worker timeout/restart test.

The dispatcher runs every 10 seconds when enabled, defaults to discovery of
200 per group and total dispatch of 300 per tick, divided between the five
queues. The source backlog is not expired or deleted. Use
`php artisan merchant:processing` to see per-queue states, count, attempts
and oldest task. Also monitor `failed_jobs`, source rows stuck in observed or
submitted, unknown broadcasts, queue time, RPC quota and callback dead rows.
Do not run the old synchronous apply commands concurrently during staging
queue tests if avoidable (existing compare-and-set protections remain).

Stop staging: stop schedule and dedicated workers, set the flag false and
clear config cache. Do not delete the task or jobs tables. Workers that have
already started an external request may finish; disabling prevents new
claims, not cancellation of in-flight RPC or HTTP.

## Capacity / acceptance

The included test registers and dispatches 150 fake observations, verifies
deduplication and recovery, but is not a throughput benchmark. Actual speed
depends on workers, latency, MariaDB and RPC quota. TRON verification currently
may require three provider requests for one observation. At 50 incoming
transactions/min this alone can mean ~150 RPC calls/min, before scanner and
outgoing traffic. Benchmark with isolated fixtures and controlled provider
latency/rate limits (50/min sustained and 150/min bursts); inspect backlog,
p95 delay, restart recovery, duplicate rate and no financial side effects.
Only after local tests and staging measurement size Systemd worker pools.
Redis/Horizon remains an optional later optimization, not part of this block.

## Verification status

This package was generated from the uploaded 26 Dec source snapshot. PHP,
Composer and vendor are unavailable in the build environment. PHP lint,
PHPUnit, live migration, worker execution, concurrent crash tests and real RPC
calls were not run here. The included tests are to be executed on your
local installation before activation.
