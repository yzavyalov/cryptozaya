# Durable scanner daily credit budget

TRON scanner only. No changes to the wallet API, Ethereum services, transaction
journal, webhooks, fund movements, scan modes, credit boundaries or cursor.
Requires the indexed scanner source already installed on main (55fdec1).

- Default `TRON_SCAN_DAILY_CREDIT_LIMIT=10000000`. Positive integer, maximum
  30000000. This is a conservative **local estimate** using fixed RPC costs:
  getnowblock 80, getblockbynum 80, gettransactioninfobyblocknum 1000,
  gettransactioninfobyid 80, eth_getLogs 255.
- Reserve credits durably before every RPC call; charge failed calls too.
  Persisted day, amount, and pause survive PM2 restarts and per-cycle counter
  resets. Stop before exceeding the cap; explicit provider daily-quota
  rejection persists a pause until next UTC day. Ordinary rate-limit errors
  still use the existing retry policy.
- Single writer protected by the existing scanner cursor lock. The state file
  is `tron-service/scanner_state_v2.json.credit-budget.json`. Do not delete,
  truncate, edit, restore an older version or commit this file. It is not a
  cursor. Missing, invalid, future-dated or unwritable state blocks RPC calls.
  A write failure needs operator review and restart after the cause is fixed.
- The budget covers only this scanner process, not all requests on the API
  key/account. Other services, standalone replay and actual provider pricing
  are separate. A 10M scanner cap does not guarantee 20M remaining globally.
- Scan cursor is preserved at the last acknowledged, committed block. A
  stopped/paused scanner delays incoming observations until it catches up.
  Do not advance the start block or discard the live cursor to skip backlog.

## Offline validation

```sh
node --test tron-service/scanner/*.test.mjs
git diff --check
```

68 offline tests: 54 existing and 14 new. No real RPC or webhook in these tests.

## Production installation while scanner is stopped

Run as the application account, or via runuser, from the project root.
First verify ignored state path with:

```sh
git check-ignore tron-service/scanner_state_v2.json.credit-budget.json
```

Initialize **once**, on the already-exhausted UTC day, while the scanner is
stopped. This performs no RPC; it blocks that day:

```sh
node tron-service/scanner/initCreditBudget.mjs --hold-today
```

Check the state (no secrets) with:

```sh
cat tron-service/scanner_state_v2.json.credit-budget.json
```

If initializing on a later day, do not use --fresh-day unless no scanner
credits have been spent that UTC day and the provider has available quota.
The initializer refuses to overwrite an existing state. Keep it through
updates. Do not initialize while the scanner is running.

Keep TRON scanner stopped until the provider quota resets. Do not change
TRON_SCAN_START_BLOCK or enable indexed yet. After reset run the bounded,
read-only historical comparison:

```sh
cd tron-service
node scanner/indexedReplay.mjs 50
```

Only after a successful exact match, inspect actual credit use and decide on
indexed rollout. See README-indexed.md for caveats and limitations, including
potential provider log omissions. Replay has a separate 100,000-credit estimate
cap, and does not change the live cursor or send webhooks. Do not repeatedly
run it on a quota error. Monitor actual account use and lag after rollout.

Runtime startup log: daily_credit_limit. Cycle logs: scanner_credit_day_utc,
scanner_credit_limit, scanner_credit_spent, scanner_credit_remaining,
scanner_credit_pause, scanner_credit_state_ok, rpc_estimated_credits.
The scanner resumes automatically on the next UTC day if it remains running;
a PM2-stopped process does not start itself.
