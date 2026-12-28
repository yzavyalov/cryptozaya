<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>CryptoZaYa — Test checkout</title>
<style nonce="{{ $nonce }}">
*{box-sizing:border-box}body{margin:0;background:#f3f6fc;color:#142241;font:16px/1.5 system-ui,sans-serif;min-height:100vh;display:grid;place-items:center;padding:24px}
main{width:min(440px,100%);background:#fff;border:1px solid #dfe6f2;border-radius:20px;padding:26px;box-shadow:0 12px 40px #19396b14}
h1{font-size:24px;margin:12px 0}.brand{color:#2463d9;font-weight:700}.warning{background:#fff3d4;border-radius:10px;padding:12px;color:#754800}
.amount{font-size:32px;font-weight:700;overflow-wrap:anywhere}dl{margin:20px 0}dl div{display:flex;justify-content:space-between;gap:12px;padding:8px 0;border-bottom:1px solid #edf0f5}dd{margin:0;text-align:right;overflow-wrap:anywhere;min-width:0}dt{color:#52617c}
.status{background:#eef4ff;color:#1547a6;border-radius:10px;padding:12px;font-weight:600}small{display:block;color:#52617c;margin:14px 0}
</style>
</head>
<body>
<main>
<div class="brand">CryptoZaYa</div>
<h1>Sandbox checkout</h1>
<p class="warning"><strong>TEST ONLY.</strong> Do not send cryptocurrency. No payment address is issued.</p>
<div class="amount">{{ $state['requested_amount'] }} {{ $state['currency'] }}</div>
<small>{{ $state['network'] }}</small>
<div class="status" id="status" role="status">{{ $state['payment_status'] }}</div>
<dl><div><dt>Simulated received</dt><dd id="received">{{ $state['received_amount'] }}</dd></div><div><dt>Remaining</dt><dd id="remaining">{{ $state['remaining_amount'] }}</dd></div></dl>
<small>Use the authenticated Sandbox cabinet or API to simulate a payment. This page updates automatically.</small>
</main>
<script nonce="{{ $nonce }}">
const status=document.getElementById('status'), received=document.getElementById('received'), remaining=document.getElementById('remaining');
async function refresh(){
    try{
        const endpoint=location.pathname.replace(/\/$/,'')+'/status';
        const response=await fetch(endpoint,{cache:'no-store',credentials:'omit',referrerPolicy:'no-referrer'});
        if(!response.ok)throw Error();
        const data=await response.json();
        if(data.sandbox!==true)throw Error();
        status.textContent=data.payment_status;
        received.textContent=data.received_amount;
        remaining.textContent=data.remaining_amount;
    }catch{status.textContent='Test status unavailable';received.textContent='—';remaining.textContent='—';}
    setTimeout(refresh,10000);
}
setTimeout(refresh,10000);
</script>
</body>
</html>
