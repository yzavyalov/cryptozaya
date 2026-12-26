# TRON indexed scanner

Three modes, selected by `TRON_SCAN_MODE`:
- `receipts` (default): existing full-block receipt scanner, unchanged deposit detection.
- `shadow`: fetch indexed USDT logs and full receipts; compare before sending each block's events or advancing its cursor. This costs more than receipts mode; use bounded historical replay first.
- `indexed`: solid block scanning for direct TRX, indexed USDT Transfer candidates, individual solid receipts, exact per-receipt event_index preservation. Audit each block divisible by 100 against all receipts. The eligible head is 20 blocks behind the solid head in both indexed modes. No automatic expensive fallback.

One query for up to 200 recipient topics, split larger lists. Validate range, token, recipient, hash, transaction membership, duplicate log index, receipt event parity. Candidate receipt verification and sampling cannot prove completeness if the provider silently omits every log of a transaction in a non-audited block. Live release requires comparison against real indexed data. No guarantee of index completeness; monitor parity, credit consumption and delays. On mismatch, preserve the affected cursor, investigate, and replay from the last verified boundary using existing deduplication semantics. Do not edit the cursor manually or switch to an earlier unsafe scanner.

Offline:
```sh
node --test tron-service/scanner/*.test.mjs
```
Read-only live replay (after quota reset):
```sh
cd tron-service
node scanner/indexedReplay.mjs 50
```
The replay uses 50 historical solid blocks, caches full block receipts, derives 116 real recipient topics from those receipts, compares full/ shadow/ indexed events including event_index, and caps estimated credits at 100,000. Does not read or write the live cursor, database, wallet list or webhook. An API error or mismatch is a failed test, not permission to enable indexed mode.

Rollout: keep `TRON_SCAN_MODE` unset or set to receipts until live replay and regression tests pass. Review deployment and PM2 environment before enabling indexed mode. Check logs and actual credits after rollout. Existing coverage is direct TransferContract TRX and supported USDT Transfer logs; this change does not add internal TRX coverage or new token contracts.
