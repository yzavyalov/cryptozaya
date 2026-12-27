# Merchant processing 05B — finalized evidence, financial movement journal

Base: feature/merchant-processing, commit 6822d11 (05A). This is a local
test patch. No keys, .env, real transactions, scanner cursor changes or
production deployment. Keep ALL existing flags disabled.

## Design

1. A wallet is explicitly onboarded to this ledger at an observed block.
   A queued opening request obtains a candidate, no accounting entry.
   Operator reviews exact wallet/network, block/hash and native/token
   amounts and explicitly approves the candidate within 10 minutes.
   A wallet with pending outgoing or payout holds cannot open.
   The opening is immutable, one per wallet; it is not a deposit, not
   subject to an extra 0.5% service charge, and not an adjustment.
   Historical receipts at/before its block are not credited twice.
2. After opening, one credit per verified/credited incoming scanner
   event, one principal debit per exact finalized confirmed journaled
   outgoing, and a distinct actual native gas fee debit per finalized
   charged outgoing. A finalized failure debits the actual fee only.
   Incoming and outgoing legs of merchant-internal transfers are linked
   by the same transaction hash; they are separately wallet-scoped and
   the recipient is credited only via the verified scanner event.
   No artificial duplicate credit by the outgoing processor.
3. Amounts are exact decimal strings of minimal units. The entry source
   identity/component is unique globally; replay is idempotent.
   Recorded outbound proof includes hash, block, fee, status and
   immutable outgoing fingerprint. Known historical outbound evidence
   at/before opening is marked included, not posted a second time.
4. Comparison sums the opening plus known credits minus known debits up
   to the observed block, separately per network/asset. Negative or
   divergent amounts are shown as mismatch, not silently corrected.
   Known movements can be complete only once scanner coverage is
   established; a matching observation is NOT authority to spend.
   As late scanner/ledger work arrives, request a new comparison rather
   than editing an old checkpoint. Same block/hash with conflicting
   observed balances, regressed block, changed ownership, invalid
   evidence are refused. No self-balancing adjustment is written.

### Finalized state evidence

Ethereum mainnet: new authenticated POST /merchant-ledger/finalized-balances,
read-only, independently disabled by default. It requires exact
configured mainnet contracts and EIP-1898 canonical block-hash state
queries for the finalized block. No fallback to latest, pending or
block-number queries if provider does not support EIP-1898. The existing
transaction endpoint now includes actual fee_wei (gasUsed * effective
gasPrice, plus explicit blob gas fee if present). The new PHP accounting
proof requires actual fees and canonical finality; legacy verification
behavior is unchanged.

TRON: existing authenticated-to-provider Solidity endpoints, using
getnowblock before and after the balance and token call; identical solid
head is required, and exact hex token balance converted without floats.
The response is labeled tron_solid_bracket: load-balanced provider calls
are not cryptographically pinned to the same historical state. Treat as
diagnostic; do not authorize payout from this method. If provider does not
support solid triggerconstantcontract or solid head changes, retry rather
than fallback. An absent account response is not silently treated as
zero. Actual outgoing fee requires explicit fee field (including explicit
zero) and solid block inclusion. Some free TRON transactions omit the
fee field; these will remain unresolved rather than invent a zero.
This limitation must be addressed with provider validation before live.

## Reserve settlement contract

05A states held/cancelled remain. 05B adds nullable outgoing UUID link,
settled_at and states attached/confirmed/failed/review. The future
payout executor must create its merchant_payout outgoing journal
(payout_signing, exact identity and request fingerprint, unique sender
lock) and attach the hold in the same SQL transaction. Attachment here
never creates a journal, signs, consumes or sends a transaction.
It does not prove availability of finalized funds.

A terminal outgoing must have exact finalized evidence, recorded
principal/gas as appropriate, and matching reservation identity. Only
then mark attached hold confirmed or failed in the same transaction.
Unknown/unconfirmed stays attached; fee above held cap or identity
mismatch enters review, retains hold, preserves actual observed ledger
movement. Existing sender paths also block attached/review reservations,
including if flags are disabled. Repeated finalized evidence cannot
release another hold. No automatic release on elapsed time. The future
main-to-payout and payout executors must add their own finalized-funds
authorization, re-quote/cap, signed journal and broadcast safeguards.

## New tables

merchant_ledger_checkpoints: durable request, candidate/approval and
comparison observations including block hash and expected/observed data.
merchant_ledger_openings: immutable reviewed opening per wallet.
merchant_ledger_entries: append-only business movements, principal and
network fee as separate components.
merchant_ledger_outgoing_proofs: terminal source proof, idempotency
including finalized failed/zero-fee cases and opening inclusion.
Existing merchant_payout_reservations adds outgoing link and settled_at.

## Flags (all default off; do not enable now)

Laravel: MERCHANT_FINANCIAL_LEDGER_ENABLED=false
Also requires existing MERCHANT_PROCESSING_ENABLED=true.
Ethereum gateway: MERCHANT_LEDGER_GATEWAY_ENABLED=0
No Node TRON changes. Do not edit environment or restart live services
as part of local verification. This patch changes an Ethereum route
and response shape; test before any deployment.

## Queue and diagnostics

    php artisan merchant:ledger
    php artisan merchant:ledger 1

Future controlled diagnostic use only, after flags are approved:
    php artisan merchant:ledger 1 --opening-wallet=3
    php artisan merchant:ledger 1
    php artisan merchant:ledger 1 --approve-opening=<reviewed candidate UUID>
    php artisan merchant:ledger 1 --compare-wallet=3

Requests do not immediately call provider. Existing merchant:processing
journal discovers merchant-ledger-checkpoint-{network},
merchant-ledger-incoming-{network}, merchant-ledger-outgoing-{network}.
Incoming uses only already verified/credited observations after opening.
Historical outgoing journal discovery can require a proof RPC to decide if
its block was already in the opening, so run bounded workers and monitor
backlog. No scanner completeness watermark is added here.

## Local verification

1. Check SHA256-MERCHANT-PROCESSING-05B.txt, PHP lint and Node syntax
   (use explicit executables in Windows Git Bash). Run Node test
   tests/js/merchant-ledger-gateway.test.mjs and existing sweep gateway
   test (requires project's Node deps).
2. Run MerchantFinancialLedgerTest plus all existing merchant balance,
   fee, sweep, deposit, processing, security and cold-wallet tests.
   SQLite isolated fixtures, mocks and blocked stray HTTP.
3. After successful tests only, migrate
   2026_12_27_150000_create_merchant_financial_ledger.php
   and clear config. Inspect merchant:ledger/merchant:balances and flags.
4. Commit only manifest-listed files and manifests.

The three pure Node tests have passed in assistant workspace. No PHP
executable or Laravel vendor dependencies available here, so PHP lint and
test execution must happen in local XAMPP environment. No live RPC tests,
MariaDB contention or load benchmark performed; target 50/min unproven.
