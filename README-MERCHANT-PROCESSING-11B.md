# Merchant processing 11B — financial accounting hardening

Baseline: feature/merchant-processing at f07e3f1 (11A).
Only the listed PHP files are changed/added. Their existing contents come from
the source archive at a7deaaf, before the scanner-only merge and 11A dispatcher
changes. The base SHA-256 manifest must match before installation.

## Findings and changes

1. MerchantLedgerMovements::commitProof previously appended principal/gas and
   inserted the finality proof, then returned the result of payout hold settlement.
   A non-done return commits a Laravel transaction. While the payout executor
   already throws on non-done within its outer transaction, the stand-alone
   outgoing ledger task did not have that outer rollback. A rejected hold could
   thus leave a proof and debits committed and prevent clean reconciliation.
   A dedicated exception now rolls back the ledger transaction/savepoint and
   returns review only after rollback. Other exceptions propagate unchanged.
   No transfer or retry of broadcast is initiated. The existing hold remains
   reserved. A review task requires investigation; no automatic release or
   mutation of old financial history is introduced.
2. Commission sweep accrual and commission pre-send revalidation used different
   receipt checks. The latter omitted credit/event decimals, user attribution,
   credit ID floor and scan boundary. Both now share the same exact receipt
   eligibility and sum helper. External fee revalidation also checks its event
   floor and valid uint256-sized amount. A source below the currently configured
   floor or boundary is refused before new signing/broadcast; an already booked
   fee is not erased, its reserve is not released, and existing claimed transfers
   continue through their existing finality reconciliation path.
   Do not change processing boundaries with unsettled fee obligations without
   operator reconciliation.

## Tests

MerchantFinancialLedgerTest: 10 tests (one new).
- Stand-alone rejected payout settlement rolls back ledger legs and proof;
  attached hold is preserved. After simulated fixture identity reconciliation,
  a successful retry commits exactly one proof and two legs; replay is harmless.

MerchantFeeLedgerTest: 18 tests (two new).
- Existing sweep fee source is revalidated against credit/event decimals,
  block boundary and credit floor; under a changed source executor refuses
  to create an outgoing transfer and keeps the fee reservation.
- External fee event below current floor is refused with its reserve intact.

Run the new/extended tests and the existing payout execution, payout funding,
balance accounting, sweep execution/planning, deposit processing, dispatch and
dedicated database queue regressions. Use the existing isolated PHPUnit fixtures.
Do not enable live settings or run workers against live data.

No dependencies, migrations, .env, scanner or gateway changes.
No live transfers, provider calls, maintenance or deployment are requested.
This package was statically inspected and its archive/manifests verified.
PHP and Composer are not installed in the authoring workspace; PHPUnit and
PHP syntax validation must be run locally before committing. This is a focused
hardening step, not a proof of all real-network accounting or concurrency.
Full MariaDB load and live test transfers remain later acceptance gates.
