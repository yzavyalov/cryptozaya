# Merchant processing 08A: H2H payment instructions

Base: feature/merchant-processing, commit 13595fc (07B). Requires previous migrations.
Adds a single nullable JSON payment_context column to merchant_deposit_requests.
No original order/credit/status is changed or backfilled. No new composer dependency:
uses the project's existing Simple QrCode SVG generation.

## API

Existing POST /api/deposit and GET /api/deposits/{operation_id} remain authenticated
with the merchant Bearer token. Existing response keys and idempotency hash are unchanged.
Amounts must be strings. Example request (illustrative, do not send real funds):

    {"transaction_id":"purchase-123","user_id":17,"currency":"USDT (erc20)","amount":"100.123456"}

Supported currencies: ETH, TRX, USDT (erc20), USDT (trc20), USDC (erc20).
On an enabled new H2H order, the existing response also contains payment:
- mode: h2h
- payable: boolean (false after payment, expiry or review)
- network, chain_id (string; Ethereum 1, TRON 728126428), asset, contract (null for native)
- address: existing per-order deposit address
- remaining_amount: exact decimal string; remaining_units: exact atomic-unit string
- qr_code: object with format, content_type, payload_type, payload, data_uri
- payment_uri: ERC-681 for Ethereum, null for TRON
- wallet_links: array of {id,name,kind,url}
- unavailable_wallets: array of {id,reason}

QR contains the address only for broad scanner compatibility. Display the required
network, currency, contract where applicable and remaining amount beside the QR.
Do not present it as an automatically configured token transfer. Use the SVG data URI
as an image source (not innerHTML), and validate the H2H response and wallet-link
scheme on the merchant frontend. Do not fetch a third-party QR service.
For network-sensitive QR use the separately returned Ethereum payment_uri if the
payer's scanner supports ERC-681. No fabricated TRON generic payment URI.

Wallet links reflect the preferences saved at creation:
- MetaMask: native ETH and ERC-20 with exact atomic units and mainnet chain ID.
- Trust: ETH, ERC-20, TRX, TRC-20 using explicit UAI and decimal amount.
- TronLink: open wallet only; manual payment using the displayed data. Do not label
  this as a prefilled send. Direct TronLink transfer requires sender context,
  DApp/callback parameters, and a fresh action ID not supplied by this API.
- OKX, TokenPocket, Bitget, Coinbase, imToken, WalletConnect: preferences are retained,
  but adapters not yet available. No invented wallet URL or fake WalletConnect session.
- Unsupported network: explicit unsupported_network, not an incorrect link.

References (formats checked 2026-12-27; actual mobile application behavior requires testing):
- https://docs.metamask.com/metamask-connect/evm/guides/metamask-exclusive/use-deeplinks/
- https://eips.ethereum.org/EIPS/eip-681
- https://github.com/trustwallet/tw-agent-skills/blob/main/skills/sdk/references/trust-developer.md
- https://developer.trustwallet.com/developer/new-asset/universal_asset_id
- https://docs.tronlink.org/mobile/deeplink/

## Safety and compatibility

MERCHANT_PAYMENT_LINKS_ENABLED defaults to false. It controls presentation only,
not legacy deposit intake and not accounting/sending/broadcast. Do not enable on
production before testing the actual gateways, mainnet configuration, QR decoding
and mobile wallets. The flag must stay false on installation.
This module is mainnet-only; Ethereum configured token addresses must match the
canonical addresses already used by the finalized ledger. Operator must verify
all connected scanner and gateway environments before enabling.

The QR/link responses do not sign, broadcast, contact any remote QR provider or
invoke callbacks. Create still uses the existing authenticated wallet-generation
gateway (key/address provisioning only), and returns after the database transaction
commits. A malformed gateway response or address collision fails closed. Address
comparison uses existing Ethereum case-insensitive / TRON case-sensitive helpers.
The payment context contains no keys or credentials. Active payment instructions
recheck merchant-wallet identity. GET still returns deposit status with payment=null
and payment_error=PAYMENT_INSTRUCTIONS_UNAVAILABLE when optional presentation fails.
The create/replay path returns 503 on presentation failure, never allocates a
second wallet for an existing idempotency key. A QR error rolls back a new order.

Previously created legacy orders with no context keep the original response.
With presentation enabled, redirect preference rejects NEW orders with 409
REDIRECT_NOT_AVAILABLE until 08B. Existing H2H orders retain their context if the
merchant changes preferences. With the flag disabled the legacy API behaves as
before, including existing deposit intake. No new transmission switches are enabled.
Paid/overpaid/expired/review orders do not return new payment links. Partial payment
uses the exact unpaid amount, including late receipts that remain attributed to
the original address; expired partial orders are not payable. A previously copied
link/QR cannot be revoked on-chain; scanner and ledger continue tracking receipts.

## Installation and testing

Apply database/migrations/2026_12_27_190000_add_merchant_deposit_payment_context.php
after checksum, lint and feature tests. Clear config cache. Check the new config
flag and all previous processing/callback flags remain disabled.
Test MerchantH2HPaymentTest (13 cases) and prior merchant/security/cold suites.
PHP/Composer unavailable in assembly environment: lint and test execution are
pending on the local Windows project. No mobile compatibility or throughput
claim is made. The fixture uses SQLite in memory and mocked gateways; no real
wallet creation or transfer is expected from tests.
