@php
    $p=$state['payment'];
    $labels=['pending'=>'Awaiting payment','partially_paid'=>'Partial payment received','paid'=>'Payment confirmed','overpaid'=>'Payment confirmed · overpayment received','expired'=>'Payment expired','review_required'=>'Payment under review'];
    $success=in_array($state['payment_status'],['paid','overpaid'],true);
    $expired=!$success && !$state['payable'] && $state['expires_at'] && now()->gte(\Illuminate\Support\Carbon::parse($state['expires_at']));
    $statusLabel=$expired?'Payment expired':($labels[$state['payment_status']]??'Payment unavailable');
    $network=$p['network']==='tron'?'TRON':'Ethereum';
@endphp
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>CryptoZaYa Checkout</title>
<style nonce="{{ $nonce }}">
:root{color-scheme:light;--text:#14243a;--muted:#60748b;--blue:#2267d9;--line:#e1e9f4;--bg:#f4f7fc}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);font:15px/1.5 system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}
main{width:min(100% - 32px,780px);margin:38px auto 28px}.brand{display:flex;align-items:center;gap:12px;margin:0 0 22px}.brand img{width:128px;height:auto;object-fit:contain}.brand span{margin-left:auto;color:var(--muted);font-size:13px}
.card{background:#fff;border:1px solid var(--line);border-radius:22px;padding:24px;box-shadow:0 12px 40px #163c6f0a}.head{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
h1,h2,p{margin:0}h1{font-size:20px;letter-spacing:-.3px}h2{font-size:16px;margin:0 0 12px}.pill{border-radius:999px;padding:6px 12px;font-size:12px;font-weight:650;background:#e8f1ff;color:#185bbc}.pill.ok{background:#e5f7ea;color:#157441}.pill.off{background:#fff0df;color:#8b4a00}
.total{background:#f3f7ff;border:1px solid #e3edff;border-radius:16px;padding:18px;margin:18px 0}.meta{color:var(--muted);font-size:13px}.amount{font-size:clamp(24px,5vw,36px);font-weight:750;line-height:1.2;overflow-wrap:anywhere;margin:4px 0}.network{display:inline-block;background:#e1edff;color:#1753a9;font-size:13px;font-weight:650;padding:4px 10px;border-radius:8px}.break{overflow-wrap:anywhere}
.summary{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin-top:12px}.summary div{border-top:1px solid var(--line);padding-top:10px}.summary strong{display:block;overflow-wrap:anywhere}
.paymentgrid{display:grid;grid-template-columns:220px minmax(0,1fr);align-items:start;gap:22px;margin-top:22px}.qr{display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;border:1px solid var(--line);border-radius:16px;padding:12px}.qr img{width:100%;max-width:220px;height:auto}.qr small{color:var(--muted)}
.field{display:block;margin-bottom:12px}.field span{font-size:13px;color:var(--muted);display:block;margin-bottom:5px}.copy{display:flex;gap:6px;align-items:stretch}.copy input{min-width:0;width:100%;padding:11px 10px;border:1px solid var(--line);border-radius:9px;color:var(--text);font:13px ui-monospace,SFMono-Regular,Consolas,monospace;background:#f9fbfe}
button,a.button{font:600 14px/1.4 system-ui,sans-serif;cursor:pointer;border:1px solid #c9dcff;border-radius:9px;color:#1758bc;background:#eaf2ff;padding:10px 13px;text-decoration:none;white-space:nowrap}button:hover,a.button:hover{background:#dceaff}button:focus-visible,a:focus-visible,input:focus-visible{outline:3px solid #9dbcf9;outline-offset:2px}.warning{font-size:13px;color:#865115;background:#fff8e9;border:1px solid #f3e5c7;border-radius:10px;padding:12px;margin:14px 0 0}.wallet-title{margin-top:22px}.wallets{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin-top:18px}
.wallet{display:flex;align-items:center;gap:10px;padding:12px;border:1px solid var(--line);border-radius:12px;text-decoration:none;color:var(--text);min-width:0}.wallet:hover{border-color:var(--blue)}.mark{display:grid;place-items:center;flex:none;width:36px;height:36px;border-radius:11px;background:#e8f0ff;color:#145ac4;font-weight:750;font-size:12px}.metaMark{background:#fff0e2;color:#995321}.tronMark{background:#ffe9eb;color:#ad2934}.wallet strong,.wallet small{display:block;overflow-wrap:anywhere}.wallet small{color:var(--muted);font-size:12px}.arrow{margin-left:auto;color:var(--blue);font-size:17px}
.status{margin-top:20px;border-top:1px solid var(--line);padding-top:16px;display:flex;align-items:center;gap:10px;color:var(--muted);font-size:13px}.dot{width:9px;height:9px;border-radius:50%;background:#3273dc;flex:none}.notice{margin:14px 0;padding:14px;background:#fff8e9;border:1px solid #f3e5c7;border-radius:12px;color:#865115}.done{margin:18px 0;border-radius:14px;background:#eaf8ef;padding:18px;color:#176c3d}.done strong{display:block;font-size:18px}.return{margin-top:14px;display:flex;flex-wrap:wrap;gap:10px;align-items:center}.foot{text-align:center;color:var(--muted);font-size:12px;margin:20px 0}[hidden]{display:none!important}
@media(max-width:580px){main{margin:18px auto;width:calc(100% - 24px)}.card{padding:16px;border-radius:16px}.paymentgrid{grid-template-columns:1fr;gap:16px}.qr{max-width:235px;justify-self:center;width:100%}.wallets{grid-template-columns:1fr}.brand img{width:112px}.summary{gap:8px}}
</style>
</head>
<body>
<main data-revision="{{ $state['revision'] }}">
<header class="brand"><img src="/images/zaya_logo2.png" alt="CryptoZaYa"><span>Secure checkout</span></header>
<section class="card">
<div class="head"><h1>Crypto payment</h1><span class="pill {{ $success?'ok':(!$state['payable']?'off':'') }}">{{ $statusLabel }}</span></div>
<div class="total">
<p class="meta">{{ $success?'Confirmed received':'Amount remaining' }}</p>
<p class="amount">{{ $success?$state['received_amount']:$state['remaining_amount'] }} {{ $p['asset'] }}</p>
<span class="network">{{ $network }} Mainnet{{ $p['contract']?($p['network']==='tron'?' · TRC-20':' · ERC-20'):'' }}</span>
<div class="summary">
<div><span class="meta">Requested</span><strong>{{ $state['requested_amount'] }} {{ $p['asset'] }}</strong></div>
<div><span class="meta">Received</span><strong>{{ $state['received_amount'] }} {{ $p['asset'] }}</strong></div>
</div>
@if($state['expires_at'] && !$success)<p class="meta">Payment deadline: {{ $state['expires_at'] }} (UTC)</p>@endif
</div>
<noscript><div class="notice">Enable JavaScript to check the current status before using payment instructions.</div></noscript>
<div id="unavailable" class="notice" role="status" hidden>Live status unavailable. Payment details are hidden until the page reconnects. <button id="reload" type="button">Reload</button></div>
@if($state['payable'])
<div id="payment-details" hidden>
<div class="paymentgrid">
    <div class="qr"><img width="220" height="220" src="{{ $p['qr_code']['data_uri'] }}" alt="Deposit address QR code"><small>Scan the address in your wallet</small></div>
    <div>
        <h2>Send {{ $p['asset'] }} on {{ $network }}</h2>
        <label class="field"><span>Recipient address</span><span class="copy"><input id="address" readonly value="{{ $p['address'] }}" aria-label="Recipient address"><button type="button" data-copy="address">Copy</button></span></label>
        <label class="field"><span>Remaining amount</span><span class="copy"><input id="amount" readonly value="{{ $state['remaining_amount'] }}" aria-label="Remaining amount"><button type="button" data-copy="amount">Copy</button></span></label>
        @if($p['contract'])<p class="meta break">Token contract: {{ $p['contract'] }}</p>@endif
        <p class="warning">Send only {{ $p['asset'] }} on {{ $network }} Mainnet. The QR contains only the address. Check the network, asset and amount before confirming. Network fees are paid by your wallet.</p>
    </div>
</div>
@if(count($p['wallet_links']))
<h2 class="wallet-title">Open your wallet</h2>
<div class="wallets">
@foreach($p['wallet_links'] as $wallet)
<a class="wallet" href="{{ $wallet['url'] }}" rel="noreferrer noopener">
<span class="mark {{ $wallet['id']==='metamask'?'metaMark':($wallet['id']==='tronlink'?'tronMark':'') }}" aria-hidden="true">{{ match($wallet['id']){'trust'=>'TW','metamask'=>'MM','tronlink'=>'TL',default=>'W'} }}</span>
<span><strong>{{ $wallet['name'] }}</strong><small>{{ $wallet['kind']==='payment'?'Open payment in wallet':'Open wallet · enter details manually' }}</small></span><span class="arrow" aria-hidden="true">›</span>
</a>
@endforeach
</div>
@endif
</div>
@elseif($success)
<div class="done"><strong>Payment confirmed</strong>The confirmed deposit has been recorded. No further payment is needed.</div>
@else
<div class="notice">Payment instructions are no longer available. Contact the merchant if you already sent funds or need help.</div>
@endif
@if($success && $state['return_url'])
<div class="return" id="return-link" hidden><a class="button" href="{{ $state['return_url'] }}" rel="noreferrer noopener">Return to merchant</a><span class="meta break">{{ parse_url($state['return_url'],PHP_URL_HOST) }}</span></div>
@endif
<div class="status" aria-live="polite"><span class="dot"></span><span id="poll-text">Checking confirmed payment status automatically.</span><span id="copy-result" role="status"></span></div>
</section>
<p class="foot">Powered by CryptoZaYa · Never share your wallet recovery phrase or private key.</p>
</main>
<script nonce="{{ $nonce }}">
(() => {
    const main=document.querySelector('main');
    const details=document.getElementById('payment-details');
    const notice=document.getElementById('unavailable');
    const returnLink=document.getElementById('return-link');
    const status=document.getElementById('poll-text');
    const base=location.pathname.replace(/\/$/,'');
    let busy=false, failed=false;
    const hide=()=>{if(details)details.hidden=true;if(returnLink)returnLink.hidden=true;notice.hidden=false;status.textContent='Awaiting live status.';};
    const check=async()=>{
        if(busy||document.hidden)return;
        busy=true;
        const controller=new AbortController();
        const timer=setTimeout(()=>controller.abort(),8000);
        try{
            const r=await fetch(base+'/status',{cache:'no-store',credentials:'omit',redirect:'error',headers:{Accept:'application/json'},signal:controller.signal});
            if(!r.ok)throw Error('Unavailable');
            const data=await r.json();
            if(typeof data.revision!=='string')throw Error('Unavailable');
            if(failed||data.revision!==main.dataset.revision){hide();location.reload();return;}
            if(details)details.hidden=false;
            if(returnLink)returnLink.hidden=false;
            notice.hidden=true;
            status.textContent='Payment status checked.';
        }catch(e){failed=true;hide();}
        finally{clearTimeout(timer);busy=false;}
    };
    document.querySelectorAll('[data-copy]').forEach(button=>button.addEventListener('click',async()=>{
        const field=document.getElementById(button.dataset.copy);
        if(!field||details?.hidden)return;
        try{await navigator.clipboard.writeText(field.value);document.getElementById('copy-result').textContent='Copied.';}
        catch(e){field.focus();field.select();document.getElementById('copy-result').textContent='Select and copy the value.';}
    }));
    document.getElementById('reload').addEventListener('click',()=>location.reload());
    document.addEventListener('visibilitychange',()=>{if(!document.hidden){hide();check();}});
    window.addEventListener('pageshow',e=>{if(e.persisted){hide();location.reload();}});
    setInterval(check,10000);
    check();
})();
</script>
</body>
</html>
