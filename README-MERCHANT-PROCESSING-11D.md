# Merchant processing 11D — gateway evidence and preflight

Base: feature/merchant-processing at d149bbe (11C). Existing target files
are pinned by SHA256-MERCHANT-PROCESSING-11D.base.txt. The incoming scanner
merge changed scanner modules only; this patch does not touch them.

## Ethereum

- Shared read-only transaction status endpoint uses an injectable evidence
  reader. Require requested transaction hash, receipt hash, block identity,
  sender/recipient, transaction index, canonical block inclusion and an
  explicit status (0 or 1). Inconsistent evidence is an error, never a
  fabricated failed or confirmed transaction.
- Require each log to belong to the same receipt and block, not be removed
  or duplicated. Preserve existing status response keys and formats.
- Read finalized head before canonical inclusion. Missing/unsupported
  finality returns finalized=false (legacy non-final status still visible).
  Trust is still placed in the configured mainnet RPC; this is consistency
  checking, not independent cryptographic finality verification.
- Network fee is exact bigint, including blob fees when present. Missing,
  negative or inconsistent gas/fee evidence returns null, never zero.
- For merchant signing and broadcast, legacy empty transfer return is
  accepted only for USDT; USDC must return true. Before submission,
  re-estimate gas and reject if the signed gas limit is insufficient.
  Existing signature/hash/nonce checks and no-retry journal remain intact.

## TRON

- Exact token balances reject unsafe JS numbers, malformed values and
  ambiguous required chain parameters. Applies to preflight and the
  exact-balance endpoint used by Laravel.
- Merchant USDT must use the existing 100 TRX energy ceiling. Simulate
  the exact decoded transaction's token call with read-only
  wallet/triggerconstantcontract before signing and again before submission.
  Rejection, false return, malformed reply or provider outage aborts.
  An explicitly successful empty USDT return remains supported.
- Native TRX behavior is unchanged apart from stricter preflight parsing.
  No changes to cold wallet signing, scanner cursor, daily scanner budget,
  queue policy, environment variables, or database migrations.

## Test and deployment boundaries

The new dependency-free Node tests were run in a clean source overlay:
12 tests passed. All package JS files pass node --check. The signer
integration tests use the project's ethers and TronWeb dependencies;
those dependencies and PHP are not installed in the preparation
environment. Run the existing gateway and Laravel regression tests
locally before committing. No real RPC or live broadcast was used here.

A simulation is not an execution guarantee: state can change before
mining. A later real-chain test must confirm the configured providers'
receipt/log formats, TRC20 constant-result support and resource limits.

TRON merchant sign/broadcast each add a read-only constant-contract
RPC for USDT. The scanner's persistent daily credit budget governs the
scanner, not total traffic from every process sharing the same API key.
No scanner settings are changed. Keep real payment/broadcast flags off.
