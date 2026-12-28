# Merchant processing 10C — mixed MariaDB benchmark

Base commit: 175ddd6 (feature/merchant-processing). Requires installed Laravel
dependencies and 10B fixture. This archive adds only three CLI PHP source files
and documentation/manifests; no production file or migration is changed.

## Isolation

Run on Windows XAMPP, with the dedicated 10B MariaDB instance still running on
127.0.0.1:3307, datadir C:/xampp/mysql-load10b/data/. Create a NEW empty database
cryptozayaload10c and a NEW database-local user cz_load_10c with a random 48-hex
password. Never use 3306, the real application database, root credentials for the
runner, or a previously populated database. The runner checks database, account,
port, datadir, grants and InnoDB. It refuses to initialize nonempty schemas.
It does not delete any data. Preserve test DB on failure for diagnostics.

The runner does not load the project's .env or cached configuration. A separate
connection registry and explicit config switches are used inside each CLI
process. Payout intake, ledger, credit, payout execution/broadcast and callbacks
are enabled ONLY within those processes, after binding fake side effects.
All payment addresses and pseudo-signatures are synthetic. The gateway,
quote, finalized balance and payout evidence services are replaced with
deterministic test doubles. The fake chain is durable in separate test tables.
HTTP is faked for every URL; no real callback or DNS query is made. A
CLI-only namespaced DNS stub returns a public IP solely for the callback
validation branch; it does not connect to that IP.

## Scenarios and expected invariants

- 9 concurrent intake processes: 8 unique 60-USDT requests on one 100-USDT
  Ethereum payout wallet and one identical replay. Another request using the
  same ID but altered amount must fail 409. Exactly one successful payout,
  seven insufficient-funds results; one simulated transfer, one confirmed hold.
- Three 60-second offered-load phases at 50/100/200 total financial operations
  each, half verified deposits and half payouts, distributed between 10
  merchants and two networks. 2/4/8 database queue workers respectively.
  Each payout intake is repeated using the same transaction ID.
- Every deposit is for 100 USDT on a distinct order. Every paced payout is
  10 USDT. Actual simulated fee is 80 minimal native units, reserved 100.
- Every callback receives a simulated 503 first, then 200. Exact event ID, body,
  signature and attempt history are checked. This checks outbox retry behavior,
  not exactly-once delivery over a real network.
- A separate TRON payout worker is forcibly terminated after the fake chain
  has committed the broadcast and before the gateway returns acknowledgement.
  Only its specific task lease and its single reserved transport job are
  expired in test. New worker(s) recover from the committed hash, without a
  second broadcast, and settle the attached hold, ledger and callback.
- Final totals: 175 credits, 177 confirmed payouts, 7 insufficient payouts,
  534 logical callbacks (1068 simulated HTTP attempts); no open hold/sender lock,
  no duplicate transfers, credits, ledger legs or callbacks, empty job backlog.

## Execution

Use the install and test commands supplied with the archive. From project root,
after setting the dedicated environment credentials:

    /c/xampp/php/php.exe tools/merchant-load10c/run.php run

Expected success markers: CONTENTION PASS, three LOAD10C PASS scenario rows,
CRASH_RECOVERY PASS, LOAD10C PASS final row. Nonzero exit means failure.
On failure preserve database and worker diagnostic logs printed by the tool.

## Limits

This is a benchmark of actual Laravel business services and database queue
transport against a test MariaDB instance and test schema. It does NOT use
production blockchain nodes or actual network fees, confirmations or wallet
keys. No scanner, funding, sweep, service-fee, real HTTP or real blockchain
throughput is measured. Discovery is intentionally scheduled more frequently
than production; retry delays for payouts and callbacks are explicitly
accelerated by updating only retry-state deadlines. A crash lease is accelerated
only after a real process termination. The measured completion and drain
times are therefore not production SLA or real payment throughput.
The benchmark is offered-load paced, not a proof of indefinitely sustained
throughput. No actual PHP runtime was available in the archive authoring
environment: syntax checks and the real benchmark must be run on XAMPP before
committing 10C.
