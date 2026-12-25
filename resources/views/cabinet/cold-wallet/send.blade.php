<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="referrer" content="no-referrer">
    <title>Send from cold wallet - CryptoZaYa</title>
    <style>
        *{box-sizing:border-box}
        body{margin:0;background:#f3f6fb;color:#17243b;font:15px/1.5 system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}
        header{background:#fff;border-bottom:1px solid #dce5f2}
        .header-inner{max-width:1080px;padding:17px 24px;margin:auto;display:flex;justify-content:space-between;align-items:center;gap:12px}
        .brand{color:#2563eb;font-size:23px;font-weight:800;text-decoration:none;letter-spacing:-.7px}
        a{color:#2563eb}
        main{max-width:760px;margin:26px auto 48px;padding:0 18px}
        h1{font-size:28px;line-height:1.2;margin:0 0 6px}
        h2{font-size:19px;margin:0 0 14px}
        p{margin:8px 0}
        .subtitle{color:#56667c;margin-bottom:20px}
        .panel{background:#fff;border:1px solid #dce5f2;border-radius:14px;padding:22px;margin-top:16px}
        .wallet{display:flex;align-items:flex-start;gap:14px}
        .snow{display:grid;place-items:center;flex:0 0 44px;height:44px;background:#e8f0ff;color:#2563eb;border-radius:12px;font-size:27px}
        .wallet-info{min-width:0;flex:1}
        .wallet-info strong{display:block;font-size:17px;overflow-wrap:anywhere}
        .tag{font-size:13px;font-weight:600;color:#2563eb}
        .address{font-family:ui-monospace,Consolas,monospace;font-size:13px;overflow-wrap:anywhere;color:#536176}
        .notice{background:#eaf2ff;border:1px solid #d8e6ff;border-radius:10px;padding:12px 15px;color:#234c87;margin:12px 0}
        .notice.warning{background:#fff5e3;border-color:#f5ddb0;color:#835414}
        .fields{display:grid;grid-template-columns:1fr 1fr;gap:16px}
        .full{grid-column:1/-1}
        label{display:block;font-weight:650;margin-bottom:6px}
        input,select{width:100%;min-height:44px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;color:#17243b;padding:10px 12px;font:inherit}
        input:focus,select:focus,button:focus-visible,a:focus-visible{outline:2px solid #2563eb;outline-offset:2px}
        input:disabled,select:disabled{background:#f1f5f9;color:#526174;opacity:1}
        .password-wrap{position:relative}
        .password-wrap input{padding-right:70px}
        .toggle{position:absolute;right:5px;top:5px;min-height:34px;padding:5px 12px;background:transparent;color:#2563eb}
        button{min-height:44px;border:0;border-radius:9px;padding:10px 18px;background:#2563eb;color:#fff;font:inherit;font-weight:650;cursor:pointer}
        button:disabled{opacity:.5;cursor:not-allowed}
        .secondary{background:#e8efff;color:#2563eb}
        .actions{display:flex;gap:10px;justify-content:flex-end;margin-top:18px;flex-wrap:wrap}
        .summary{display:grid;gap:0;margin:6px 0 16px}
        .summary>div{display:grid;grid-template-columns:minmax(105px,1fr) minmax(0,2fr);gap:10px;border-bottom:1px solid #e8edf5;padding:10px 0}
        .summary dt{color:#5d6980}
        .summary dd{margin:0;text-align:right;font-weight:600;overflow-wrap:anywhere}
        small{display:block;color:#546782;margin-top:6px}
        #status{min-height:24px;margin:14px 0;color:#1d4ed8;overflow-wrap:anywhere}
        #status.error{color:#b91c1c}
        #status.success{color:#157044}
        [hidden]{display:none!important}
        @media(max-width:550px){.fields{grid-template-columns:1fr}.panel{padding:18px}.actions>button{flex:1}.header-inner{padding:14px 16px}main{margin-top:20px}.summary>div{grid-template-columns:minmax(0,1fr)}.summary dd{text-align:left}}
    </style>
    @vite('resources/js/cold-wallet/send.mjs')
</head>
<body>
<header>
    <div class="header-inner">
        <a class="brand" href="{{ route('my-wallets') }}">CryptoZaYa</a>
        <a href="{{ route('my-wallets') }}">&larr; My Wallets</a>
    </div>
</header>
<main id="cold-payment-app"
      data-network="{{ $wallet->network }}"
      data-sender="{{ $wallet->number }}"
      data-quote-url="{{ route('cold-payment.quote',['walletId'=>$wallet->id]) }}"
      data-prepare-url="{{ route('cold-payment.prepare',['walletId'=>$wallet->id]) }}"
      data-submit-url="{{ route('cold-payment.submit') }}"
      data-enabled="{{ $paymentEnabled ? '1' : '0' }}"
      data-broadcast="{{ $broadcastEnabled ? '1' : '0' }}">
    <h1>Send from cold wallet</h1>
    <p class="subtitle">Unlock your wallet file on this device to sign a payment.</p>

    <section class="panel wallet" aria-label="Source wallet">
        <span class="snow" aria-hidden="true">&#10052;</span>
        <div class="wallet-info">
            <strong>{{ $wallet->label ?: ($wallet->network==='tron'?'TRON wallet':'Ethereum wallet') }}</strong>
            <span class="tag">Cold wallet &middot; {{ $wallet->network==='tron'?'TRON':'Ethereum' }}</span>
            <p class="address">{{ $wallet->number }}</p>
        </div>
    </section>
    @if(!$broadcastEnabled)
        <p class="notice warning">Preview mode. No funds will be transferred. A signature, if generated, will be checked locally and never submitted.</p>
    @endif
    @if(!$paymentEnabled)
        <p class="notice">Payment preparation is disabled. You can review this form but cannot request a transaction.</p>
    @endif

    <section class="panel" id="details-section">
        <h2>Payment details</h2>
        <div class="fields">
            <div class="full">
                <label for="recipient">Recipient address</label>
                <input id="recipient" type="text" maxlength="128" autocomplete="off" spellcheck="false" placeholder="{{ $wallet->network==='tron'?'TRON address':'0x...' }}">
            </div>
            <div>
                <label for="asset">Currency</label>
                <select id="asset">
                    @foreach($wallet->network==='tron'?['TRX','USDT']:['ETH','USDT','USDC'] as $asset)
                        <option value="{{ $asset }}">{{ $asset }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="amount">Amount</label>
                <input id="amount" type="text" inputmode="decimal" maxlength="37" autocomplete="off" placeholder="0.00">
            </div>
        </div>
        <div class="actions">
            <button type="button" class="secondary" id="edit-button" hidden>Edit details</button>
            <button type="button" id="quote-button" @disabled(!$paymentEnabled)>Check balance &amp; fee</button>
        </div>
    </section>

    <section class="panel" id="quote-section" hidden>
        <h2>Fee and balance</h2>
        <dl class="summary">
            <div><dt>Available balance</dt><dd id="asset-balance"></dd></div>
            <div><dt>Native balance</dt><dd id="native-balance"></dd></div>
            <div><dt>Estimated fee / reserve</dt><dd id="quote-fee"></dd></div>
        </dl>
        <label for="fee-cap">Maximum fee budget ({{ $wallet->network==='tron'?'TRX':'ETH' }})</label>
        <input id="fee-cap" type="text" inputmode="decimal" maxlength="78" autocomplete="off">
        <small id="fee-note"></small>
        <div class="actions"><button type="button" id="prepare-button">Prepare transaction</button></div>
    </section>

    <section class="panel" id="sign-section" hidden>
        <h2>Review and unlock</h2>
        <dl class="summary">
            <div><dt>From</dt><dd id="confirmed-sender" class="address"></dd></div>
            <div><dt>To</dt><dd id="confirmed-recipient" class="address"></dd></div>
            <div><dt>Amount</dt><dd id="confirmed-amount"></dd></div>
            <div><dt>Fee budget</dt><dd id="confirmed-cap"></dd></div>
            <div><dt>Signed fee parameter</dt><dd id="confirmed-fee"></dd></div>
            <div><dt>Time remaining</dt><dd id="expires-state"></dd></div>
        </dl>
        <div class="notice">The encrypted file and its password stay on your device. Check the recipient and amount before signing.</div>
        <label for="wallet-file">Encrypted wallet file (.zwallet)</label>
        <input id="wallet-file" type="file" accept=".zwallet">
        <label for="wallet-password" style="margin-top:14px">Wallet password</label>
        <div class="password-wrap">
            <input id="wallet-password" type="password" autocomplete="off" spellcheck="false">
            <button id="password-toggle" class="toggle" type="button" aria-controls="wallet-password" aria-pressed="false">Show</button>
        </div>
        <div class="actions">
            <button type="button" id="sign-button">{{ $broadcastEnabled?'Sign & send':'Verify signature locally' }}</button>
        </div>
    </section>

    <section class="panel" id="challenge-section" hidden>
        <h2>Security confirmation</h2>
        <label id="challenge-question" for="security-answer"></label>
        <input id="security-answer" type="password" autocomplete="off">
        <div class="actions"><button id="confirm-button" type="button">Confirm payment</button></div>
    </section>
    <div id="status" role="status" aria-live="polite"></div>
    <section class="panel" id="result-section" hidden>
        <h2 id="result-title"></h2>
        <p id="result-message"></p>
        <p id="result-hash" class="address"></p>
        <p id="result-id" class="address"></p>
        <div class="actions"><a href="{{ route('transactions.index') }}">Transaction history</a><a href="{{ route('my-wallets') }}">Back to wallets</a></div>
    </section>
</main>
</body>
</html>
