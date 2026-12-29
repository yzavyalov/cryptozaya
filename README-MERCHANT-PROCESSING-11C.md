# Merchant processing 11C — API authorization and callback identity

Base: feature/merchant-processing at 15659a2 (11B). Existing target files
are pinned by SHA256-MERCHANT-PROCESSING-11C.base.txt. This package has
no database migration, environment change, gateway call, or deployment.

## Changes

- Bearer authentication rejects empty/oversized/non-printable credentials,
  ambiguous Authorization headers and ambiguous stored token digests.
  Digest comparison is exact regardless of database collation.
  Existing printable legacy tokens and endpoint response contracts remain
  supported. Authenticated API responses receive private, no-store.
- Live deposit and withdrawal status reads recheck the merchant's current
  token digest and active state under the merchant row lock. Sandbox
  create, status and transitions do the same, preserving the existing
  eligibility of status 1 and 2 for sandbox only.
- Cabinet sandbox actions recheck merchant status and user membership
  inside the transaction. This uses a server-populated request attribute,
  not a request-body field or bearer token. Sandbox callback settings
  likewise recheck membership under lock.
- Live callback delivery checks the stored event ID/type, transaction
  identity, tenant, network and merchant reference/user against the
  original operation. Sandbox delivery checks operation identity,
  terminal state, event, environment, network, currency and references.
  A mismatch in a due, claimable row becomes dead without a new delivery
  attempt; payload is retained for review. Existing valid payloads,
  signatures, destination authorization and retry policy are unchanged.
- Public checkout capabilities remain governed by their own expiry and
  merchant eligibility; token rotation does not revoke a previously
  issued checkout link or undo a committed operation.

## Verification

Run the following local feature tests without enabling live flags:
MerchantCabinetIntegrationTest, MerchantSandboxCheckoutTest,
Security10FinalTest, MerchantDepositProcessorTest, MerchantCheckoutTest,
MerchantH2HPaymentTest, MerchantFinanceCabinetTest,
MerchantPayoutExecutionTest, MerchantProcessingTasksTest.

New test cases cover duplicate/empty tokens, token rotation during an
authenticated request, revoked cabinet membership, tokenless cabinet
operation, live outbox tenant mismatch/malformed identity, and sandbox
outbox tenant/environment mismatch. Existing receipt and security tests
are retained. HTTP is faked in the new callback tests.

Archive integrity and source diffs checked during preparation. PHP and
Composer are unavailable in the preparation environment: syntax and
feature test execution are required in the target XAMPP installation.
This is a focused hardening patch, not a complete security audit or
production readiness certification. No live processing switches should
be enabled at this stage.
