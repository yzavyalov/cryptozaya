@extends('cabinet.layout.template')
@section('page-title','API documentation')
@section('content')
<div class="container py-3" style="max-width:1000px;min-width:0">
    <h2 class="h4">Merchant API documentation</h2>
    <p><a href="{{ route('sandbox.index') }}">Open Sandbox</a> · <a href="{{ route('my-merchants') }}">Merchant integration settings</a></p>
    <p>Base URL: <code class="text-break">{{ url('/api') }}</code></p>
    <div class="card p-3 mb-3">
        <h3 class="h5">Authentication</h3>
        <pre class="bg-light border rounded p-3 overflow-auto mb-2"><code>Authorization: Bearer YOUR_MERCHANT_TOKEN
Accept: application/json
Content-Type: application/json</code></pre>
        <p class="mb-0">Use your merchant token only on your backend. The same merchant token authenticates the isolated Sandbox and live APIs; use a separate test merchant if separate credentials are required. Unpaid and paid merchants can use the integration checks and Sandbox; live endpoints require paid status. Blocked merchants cannot use the API.</p>
    </div>
    <div class="card p-3 mb-3">
        <h3 class="h5">Integration checks</h3>
        <div class="text-break"><code>GET /api/check</code> — validates your merchant token (not a blockchain signature).</div>
        <div class="text-break"><code>GET /api/check/internal/tron-wallets</code> — returns your merchant's TRON addresses only.</div>
        <div class="text-break"><code>POST /api/check/crypto/webhook</code> — validates a sample JSON observation (txid, type, from, to, amount, block). No credit, transaction or callback is created.</div>
    </div>
    <div class="card p-3 mb-3">
        <h3 class="h5">Sandbox (no real funds)</h3>
        <p>Start here. Create a test deposit or withdrawal, then explicitly confirm or cancel it.</p>
        <div class="table-responsive"><table class="table table-sm">
            <thead><tr><th>Method and path</th><th>Action</th></tr></thead>
            <tbody>
            <tr><td><code>POST /api/sandbox/deposit</code></td><td>Create test deposit</td></tr>
            <tr><td><code>POST /api/sandbox/withdraw</code></td><td>Create test withdrawal</td></tr>
            <tr><td><code>GET /api/sandbox/transactions/{id}</code></td><td>Query by returned operation ID (UUID)</td></tr>
            <tr><td><code>POST /api/sandbox/transactions/{id}/confirm</code></td><td>Mark successful</td></tr>
            <tr><td><code>POST /api/sandbox/transactions/{id}/cancel</code></td><td>Mark cancelled</td></tr>
            </tbody>
        </table></div>
        <p>Example request to the Sandbox deposit endpoint:</p>
        <pre class="bg-light border rounded p-3 overflow-auto"><code>{
  "transaction_id": "test-deposit-001",
  "user_id": 123,
  "currency": "USDT (trc20)",
  "amount": "12.50"
}</code></pre>
        <p>Withdrawals additionally require the recipient <code>address</code> on the selected network. Amounts must be JSON strings. A deposit returns a test payment reference, not a real wallet; <code>txHash</code> is always null.</p>
        <p>The optional Sandbox-only field <code>integration_mode: "redirect"</code> creates a test checkout when enabled by the operator. Open the returned <code>checkout_url</code> in a browser. It contains test amounts only, not a payment address, QR or wallet link.</p>
        <p>Use <code>POST /api/sandbox/transactions/{id}/simulate</code> with <code>{"received_amount":"5.00"}</code> to set the cumulative simulated amount. A smaller positive total than requested is partial; equal is paid; greater is overpaid. Retry the same total safely; decreasing a total or modifying completed payments is rejected. Confirm sets the exact requested total; cancel closes the test. A partial test remains created and is visible in status polling; only terminal success/cancel emits Sandbox callbacks. To test multiple terminal outcomes, create separate orders.</p>
        <p class="mb-0">The response has <code>sandbox: true</code>, <code>operation_id</code>, <code>transaction_id</code>, <code>status</code> and the request details. The first request returns 201; a matching retry returns 200. Conflicting reuse of the same transaction ID or changing a terminal status returns 409. Test transition callbacks are queued separately.</p>
    </div>
    <div class="card p-3 mb-3">
        <h3 class="h5">Live deposits</h3>
        <div class="alert alert-warning">Live operations are not tests. Real transfers must not be used until integration, reconciliation and deployment checks are complete.</div>
        <p><code>POST /api/deposit</code> accepts the same four fields shown above using a real, unique transaction ID. An optional <code>currency_to</code> must equal <code>currency</code>. Response: <code>operation_id</code> (numeric), <code>transaction_id</code>, <code>user_id</code>, <code>network</code>, <code>currency</code>, <code>amount</code>, <code>address</code>, <code>status</code>.</p>
        <p>Send the specified asset only on the returned network. The deposit is created with status 1; status 2 means credited after verified chain evidence. This response does not itself constitute payment proof. Historical blocks are not automatically credited.</p>
        <p><code>GET /api/deposits/{id}</code> reads a new operation by the returned numeric ID. No payment is initiated.</p>
        <p>Progress: <code>requested_amount</code>, <code>received_amount</code>, <code>payment_status</code>, <code>receipt_count</code>, <code>late_observed_count</code>, <code>expires_at</code>. States: pending, partially_paid, paid, overpaid, expired, review_required. Late receipts may still be credited to the original order; never infer success from the presence of a wallet address or checkout URL.</p>
        <h4 class="h6 mt-3">H2H</h4>
        <p>Choose H2H and wallets in merchant settings. When payment instructions are enabled, response <code>payment</code> contains <code>payable</code>, <code>address</code>, <code>network</code>, <code>asset</code>, <code>chain_id</code>, <code>contract</code>, <code>remaining_amount</code>, <code>remaining_units</code>, <code>qr_code</code>, <code>payment_uri</code>, <code>wallet_links</code>, <code>unavailable_wallets</code>. Display <code>qr_code.data_uri</code> only while payable. QR encodes the address only; show network, currency and remaining amount separately. Wallet links carry a kind (payment or open_wallet); open_wallet requires manual entry. Do not invent missing wallet adapters.</p>
        <h4 class="h6 mt-3">Redirect</h4>
        <p>Choose Redirect in merchant settings before creating the order. The same deposit API returns <code>integration_mode: "redirect"</code>, <code>checkout_url</code>, <code>checkout_access_until</code>. Use the hosted URL, not the legacy top-level address. Redirect requires operator enablement; a null URL or payment error is unavailable, not success. Do not log or expose checkout URLs beyond the intended customer. Payment mode and selected wallets are saved per order; retries preserve them. Return navigation is not payment evidence.</p>
        <p class="mb-0">Disabling payment presentation does not itself disable the existing live deposit wallet creation API.</p>
    </div>
    <div class="card p-3 mb-3">
        <h3 class="h5">Live withdrawals</h3>
        <p><code>POST /api/withdraw</code> requires <code>transaction_id</code>, <code>user_id</code>, <code>currency</code>, <code>amount</code> and <code>address</code>. Cross-currency conversion is disabled. The amount and fee must be available on the merchant withdrawal wallet for that network.</p>
        <p>New payout intake is queued when enabled; HTTP 202 is acceptance, not payment or confirmation of a balance hold. Poll <code>GET /api/withdrawals/{id}</code> by UUID. Response: <code>operation_id</code>, <code>status</code>, <code>txHash</code>, and for queued requests <code>reserved</code>, <code>failure_code</code>. The live executor reserves funds under lock before signing; insufficient funds may leave a request waiting. Never retry under a new transaction ID to replace an unknown payment.</p>
        <ul class="mb-0">
            <li><code>queued</code>, <code>processing</code>, <code>submitted</code>: wait for evidence.</li>
            <li><code>unknown</code>, <code>review_required</code>: do not submit a replacement; contact the operator for reconciliation.</li>
            <li><code>confirmed</code>, <code>failed</code>: terminal journal states.</li>
        </ul>
    </div>
    <div class="card p-3 mb-3">
        <h3 class="h5">Currencies and precision</h3>
        <ul>
            <li>TRON: <code>TRX</code>, <code>USDT (trc20)</code>; up to 6 fractional digits.</li>
            <li>Ethereum: <code>ETH</code>, <code>USDT (erc20)</code>, <code>USDC (erc20)</code>. Tokens: up to 6 fractional digits; ETH deposits: up to 18; current merchant withdrawal and Sandbox contracts: up to 8.</li>
        </ul>
        <p>Merchant amounts: up to 8 integer digits. Use ordinary decimal strings, never exponent notation or JSON floats. Sandbox IDs and new deposit transaction IDs allow ASCII letters, digits, dot, underscore, colon and hyphen (1–128 characters). User IDs are numeric.</p>
        <p class="mb-0"><code>POST /api/exchange-rate</code> with <code>from</code> and <code>to</code> returns an indicative rate, not an executable conversion quote.</p>
    </div>
    <div class="card p-3 mb-3">
        <h3 class="h5">Callback verification</h3>
        <p>Configure Sandbox callbacks in the <a href="{{ route('sandbox.index') }}">Sandbox tab</a>. Test and live callback destinations and secrets are separate; delivery is disabled until explicitly enabled by the operator. Sandbox events include <code>sandbox: true</code> and an event such as <code>sandbox.deposit.successful</code>. Live events include <code>deposit.received</code> (each verified receipt), <code>deposit.confirmed</code> (first total reaching requested amount), <code>withdraw.confirmed</code>, <code>withdraw.failed</code>.</p>
        <p>Headers: <code>X-Callback-Id</code>, <code>X-Callback-Timestamp</code>, <code>X-Callback-Signature</code>. Signature is lowercase hexadecimal HMAC-SHA256 with the provisioned 64-character secret used as text. Sign the ID, newline, Unix timestamp, newline, raw HTTP body (not re-encoded JSON).</p>
        <p>Validate the timestamp within a limited clock-skew window, compare the signature in constant time, then durably deduplicate by event ID before responding with 2xx. Delivery can be repeated; retries can carry a new timestamp and stop after ten attempts. Acknowledge only after committing the deduplicated event. Deposit received and confirmed may describe the same funds; do not credit both independently. Poll status to reconcile missing or out-of-order events. Do not mix sandbox events with real accounting.</p>
        <pre class="bg-light border rounded p-3 overflow-auto mb-0"><code>hash_hmac('sha256', $id . "\n" . $timestamp . "\n" . $rawBody, $secret)</code></pre>
    </div>
    <div class="card p-3 mb-3">
        <h3 class="h5">Backend integration examples (Sandbox)</h3>
        <p>Use environment variables for the merchant token and the base URL including <code>/api</code>. Never put the bearer token in browser JavaScript.</p>
        <h4 class="h6">cURL</h4>
        <pre class="bg-light border rounded p-3 overflow-auto"><code>@verbatim
curl --fail-with-body -X POST "$API_BASE/sandbox/deposit" \
  -H "Authorization: Bearer $MERCHANT_TOKEN" \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"transaction_id":"demo-001","user_id":123,"currency":"USDT (trc20)","amount":"12.50","integration_mode":"redirect"}'
@endverbatim</code></pre>
        <h4 class="h6">PHP (Laravel backend)</h4>
        <pre class="bg-light border rounded p-3 overflow-auto"><code>@verbatim
$response = Illuminate\Support\Facades\Http::withToken($merchantToken)
    ->acceptJson()->timeout(15)
    ->post($apiBase . '/sandbox/deposit', [
        'transaction_id' => 'demo-002',
        'user_id' => 123, 'currency' => 'USDT (trc20)',
        'amount' => '12.50', 'integration_mode' => 'redirect',
    ]);
$result = $response->throw()->json();
// Store operation_id; present checkout_url only to the intended tester.
@endverbatim</code></pre>
        <h4 class="h6">Node.js backend</h4>
        <pre class="bg-light border rounded p-3 overflow-auto"><code>@verbatim
const response = await fetch(process.env.API_BASE + '/sandbox/deposit', {
  method: 'POST',
  headers: {
    Authorization: 'Bearer ' + process.env.MERCHANT_TOKEN,
    Accept: 'application/json', 'Content-Type': 'application/json'
  },
  body: JSON.stringify({
    transaction_id: 'demo-003', user_id: 123,
    currency: 'USDT (trc20)', amount: '12.50',
    integration_mode: 'redirect'
  }),
  signal: AbortSignal.timeout(15000)
});
if (!response.ok) throw new Error('API HTTP ' + response.status);
const result = await response.json();
@endverbatim</code></pre>
        <p class="mb-0">For a standard H2H Sandbox test omit integration_mode. For live deposits use the live path and configured merchant mode only after production approval. For Sandbox withdrawals use the same authentication and fields plus a network-valid recipient address; no funds are sent.</p>
    </div>
    <div class="card p-3">
        <h3 class="h5">Error handling</h3>
        <ul class="mb-0"><li>401: invalid or missing token.</li><li>403: inactive merchant.</li><li>404: operation missing or not yours.</li><li>409: identity/status conflict or claim unavailable; investigate before retrying.</li><li>415/422: invalid payload.</li><li>429: rate limit.</li><li>503: service unavailable; preserve your original transaction ID.</li></ul>
    </div>
</div>
@endsection
