# Merchant processing 10B — MariaDB multi-process paced benchmark and real worker termination

Baseline: ae0fd37 (10A), feature/merchant-processing. Additive tools only.
No service, route, application configuration, migration, .env, or existing
worker modifications. The standalone script is CLI-only.

## Scope

Three 60-second input windows:
- 50 preverified incoming receipts/min, 2 separate PHP processes;
- 100 receipts/min, 4 separate PHP processes;
- 200 receipts/min, 8 separate PHP processes.

Both networks, ten merchants, two receipts/order; partial, exact and overpaid.
Production discovery/dispatch methods run at a ten-second cadence during the
input window, and once per second during final drain. Workers pop real Laravel
database jobs and execute/acknowledge their serialized payloads. Parent and
workers have separate MariaDB connections. The benchmark is intentionally
single-dispatcher, concurrent-consumer. This checks InnoDB concurrency and
measures preverified receipt throughput; it does not exercise official chain
providers, signing, actual transfers, callback HTTP delivery, or the native
artisan queue:work supervisor. Those must be verified separately.

The benchmark also starts an independent crash worker, waits until its actual
credit/outbox transaction has committed while its task and transport job
remain unacknowledged, terminates that specific process, and verifies recovery
using two replacement workers. It advances lease and transport deadlines
after actual termination rather than waiting the normal four/three minutes.
The old and replacement jobs must both be consumed with only one credit and
two outbox entries. A final audit checks all 351 incoming receipts.

## Strict isolation

A new EMPTY local MariaDB schema named **cryptozayaload10b** and dedicated
account **cz_load_10b** are required. No DB credentials or schema from the
application .env are used. The script connects only to 127.0.0.1 with the
dedicated account/password and explicit port, refuses other DB/account/server
identity, checks restricted grants, refuses an existing nonempty schema, and
requires all tables to use InnoDB. The schema name deliberately has no wildcard
characters. Never grant the benchmark user global privileges or role grants.
The CLI checks the run token for child workers. All HTTP calls are intercepted
with a 503 stub, and any HTTP call in this credit benchmark is a failure.
Only the credit/discovery flags are enabled in each isolated CLI process.

A new database must not contain application data. The test scripts do not
drop or truncate any database. They retain the test DB for inspection after a
pass or fail. For a repeat, archive/remove ONLY the dedicated test database
after separately confirming its identity and recreating an empty one.
Do not reset, migrate, seed, or start production workers to run this test.

## Windows XAMPP: create and run once

PHP 8.2, pdo_mysql, proc_open, existing Composer dependencies, MariaDB running
locally. Use native executables (not Git Bash aliases). Open Git Bash in the
local repo. Before creating the test schema, validate the archive checksums.
The following example assumes the local XAMPP root DB account has no password
and MariaDB port 3306. If it requires a password, use the mysql client's -p
prompt (do not put root credentials in the command or chat).

    PHP="/c/xampp/php/php.exe"
    MYSQL="/c/xampp/mysql/bin/mysql.exe"
    export CZ_LOAD10B_PORT=3306
    export CZ_LOAD10B_PASSWORD="$("$PHP" -r 'echo bin2hex(random_bytes(24));')"

    (
        set -e
        test "${#CZ_LOAD10B_PASSWORD}" -eq 48
        printf '%s\n' \
          "CREATE DATABASE cryptozayaload10b CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" \
          "CREATE USER 'cz_load_10b'@'localhost' IDENTIFIED BY '${CZ_LOAD10B_PASSWORD}';" \
          "CREATE USER 'cz_load_10b'@'127.0.0.1' IDENTIFIED BY '${CZ_LOAD10B_PASSWORD}';" \
          "GRANT ALL PRIVILEGES ON cryptozayaload10b.* TO 'cz_load_10b'@'localhost';" \
          "GRANT ALL PRIVILEGES ON cryptozayaload10b.* TO 'cz_load_10b'@'127.0.0.1';" \
          | "$MYSQL" --protocol=TCP -h 127.0.0.1 -P "$CZ_LOAD10B_PORT" -u root
        "$PHP" tools/merchant-load/run.php run
    )

No IF NOT EXISTS, DROP, or automatic credential replacement: an existing
database/account is a reason to stop and inspect rather than overwrite.
Password is generated locally and inherited by the worker processes. Don't
echo it or share the environment in logs. Keep the same terminal until the
run is confirmed. After validation, unset CZ_LOAD10B_PASSWORD and port.
This script may take about 3–4 minutes (three actual 60-second windows plus
worker startup, drain, and crash recovery). Do not interrupt unless needed.

## Expected output

For each scenario there are PROGRESS lines and a final LOAD10B line:

- rate, workers: offered receipts/min and worker processes requested;
- active_workers: workers that actually completed at least one transport job
  (may be lower than requested for light load; not assumed concurrency);
- completed_at_60s: processed by the end of the input window;
- max_backlog: observed receipts not yet marked done;
- drain_seconds: time after the input window to drain all jobs;
- receipt_p95_seconds: approximate p95 time from receipt insertion to credit
  insertion, second resolution; includes scheduling wait;
- lock_retries: explicit pop lock/deadlock retries;
- credits: cumulative number of verified credits;
- transport: count of acknowledged jobs in that interval.

Pass requires exact per-order credits/status/merchant, all receipts accounted
for, distinct task identity, receipt and terminal callback counts, no outgoing
transfer attempts, zero final backlog, normal workers finishing, and actual
crash-recovery invariants. Test drains have a 45-second bound; inspect
completed_at_60s, end backlog and latency rather than claiming that a passing
test alone certifies steady-state production throughput. At the end expect:

    CRASH_RECOVERY PASS real_process_terminated=1 accelerated_deadlines=1 attempts=2 duplicate_credits=0 duplicate_callbacks=0 backlog=0
    PASS: 350 paced receipts + 1 worker crash receipt; all credits and outbox totals verified. Test database retained for inspection.

If a worker fails, retain the supplied diagnostic log path, redact any
credentials if present, and send the sanitized error output. Parent terminates
only processes it created. On terminal interruption check the dedicated DB
and wait for child deadlines (maximum 180 seconds) before retrying.

## Verification boundary

The tools were inspected and archived, but PHP/MariaDB are unavailable in the
authoring workspace. Native execution and Windows process termination must
be verified on XAMPP. Do not mark the benchmark passed until the real result.
The next block will focus on simultaneous payout reservations for the same
wallet and controlled callback retries; no actual chain broadcasts.

## Transport retry accounting (10B-FIX)

A successful paced scenario requires one finalized credit per receipt.
A transport job can be acknowledged for a retryable task attempt without
creating a credit. The acknowledged transport count must equal the sum of
claimed durable task attempts; unexpected stale deliveries in a normal paced
run are not silently accepted. Task retries and internal transport retries
(pop and acknowledgement) are reported separately. Financial invariants
remain unchanged. The deliberate crash case still requires two deliveries,
two claimed attempts, one credit and two callback records for its order.

This revision supersedes the original additive-only benchmark scope: the
10B-FIX archive also introduces a narrowly scoped production queue connector
and a credit locking-order correction. See the FIX README. No global session
isolation, schema, lease duration or other payment-processing flags change.
