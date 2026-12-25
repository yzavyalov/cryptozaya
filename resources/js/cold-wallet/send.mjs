import { formatUnits } from 'ethers';
import { decryptWallet } from './crypto.mjs';
import { signPayment,verifyPayment } from './payment.mjs';
import { makeIntent,reviewQuote,withFeeCap,reviewPrepared,sameAddress,nativeAmount,nativeDecimals } from './send-intent.mjs';

const $=id=>document.getElementById(id);
const app=$('cold-payment-app');
const network=app.dataset.network,sender=app.dataset.sender;
const enabled=app.dataset.enabled==='1',broadcast=app.dataset.broadcast==='1';
let stage='details',busy=false,quote=null,details=null,prepared=null,pendingSignature=null,pendingHash=null,generation=0;

function status(message,kind='') {
    $('status').textContent=message;
    $('status').className=kind;
}
function clearUnlock() {
    $('wallet-password').value='';
    $('wallet-password').type='password';
    $('password-toggle').textContent='Show';
    $('password-toggle').setAttribute('aria-pressed','false');
    $('wallet-file').value='';
    $('security-answer').value='';
}
function forgetSignature() {pendingSignature=null;pendingHash=null;clearUnlock();}
function render(){
    const locked=stage!=='details'||busy;
    for(const id of ['recipient','asset','amount'])$(id).disabled=locked;
    $('quote-button').hidden=stage!=='details';
    $('quote-button').disabled=!enabled||busy;
    $('edit-button').hidden=!['quote','prepared'].includes(stage);
    $('edit-button').disabled=busy;
    $('quote-section').hidden=!['quote','prepared'].includes(stage);
    $('fee-cap').disabled=busy||stage!=='quote';
    $('prepare-button').hidden=stage!=='quote';
    $('prepare-button').disabled=busy||!quote?.sufficient;
    $('sign-section').hidden=stage!=='prepared';
    for(const id of ['wallet-file','wallet-password','password-toggle','sign-button'])$(id).disabled=busy||stage!=='prepared';
    $('challenge-section').hidden=stage!=='challenge';
    $('security-answer').disabled=busy||stage!=='challenge';
    $('confirm-button').disabled=busy||stage!=='challenge';
    $('result-section').hidden=stage!=='done';
}
function setBusy(value){busy=value;render();}
function assertActive(token){if(token!==generation)throw new Error('Cancelled.');}
function fresh(){
    if(!prepared||prepared.expires<=Date.now()+5000)throw new Error('Payment expired. Prepare a new transaction.');
}
function finish(title,message,hash='',id=''){
    generation++;
    forgetSignature();
    prepared=null;quote=null;details=null;
    stage='done';
    $('result-title').textContent=title;
    $('result-message').textContent=message;
    $('result-hash').textContent=hash?'Transaction hash: '+hash:'';
    $('result-id').textContent=id?'Operation ID: '+id:'';
    status('');
    render();
}
function reset(){
    generation++;
    forgetSignature();prepared=null;details=null;quote=null;
    stage='details';status('');render();
}
async function post(url,payload){
    if(new URL(url,location.href).origin!==location.origin)throw new Error('Invalid origin.');
    const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
        headers:{'Accept':'application/json','Content-Type':'application/json',
            'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},
        body:JSON.stringify(payload)});
    const result=await response.json();
    return {code:response.status,result};
}
function ok(response){
    if(response.code<200||response.code>299||response.result?.ok!==true||!response.result.data)
        throw new Error('Request rejected.');
    return response.result.data;
}

$('password-toggle').addEventListener('click',()=>{
    const input=$('wallet-password'),show=input.type==='password';
    input.type=show?'text':'password';
    $('password-toggle').textContent=show?'Hide':'Show';
    $('password-toggle').setAttribute('aria-pressed',String(show));
});
$('edit-button').addEventListener('click',()=>{if(!busy&&['quote','prepared'].includes(stage))reset();});
$('quote-button').addEventListener('click',async()=>{
    if(busy||stage!=='details'||!enabled)return;
    const token=generation;
    setBusy(true);
    try {
        details=makeIntent(network,sender,$('asset').value,$('recipient').value.trim(),$('amount').value.trim());
        status('Checking live balance and network fee...');
        const response=ok(await post(app.dataset.quoteUrl,{asset:details.asset,recipient:details.recipient,amount:details.amount}));
        assertActive(token);
        quote=reviewQuote(details,response);
        $('asset-balance').textContent=formatUnits(quote.asset,details.asset==='ETH'?18:6)+' '+details.asset;
        $('native-balance').textContent=nativeAmount(network,quote.native);
        $('quote-fee').textContent=nativeAmount(network,quote.fee);
        $('fee-cap').value=formatUnits(quote.fee,nativeDecimals(network));
        $('fee-note').textContent=network==='ethereum'?'Your maximum gas fee is checked against this budget.':
            'TRON: this is a conservative reserve, not a guaranteed on-chain total fee limit.';
        stage='quote';
        status(quote.sufficient?'Review the fee budget, then prepare the transaction.':'Insufficient funds for the amount and network fee.',quote.sufficient?'':'error');
    }catch{if(token===generation){details=null;quote=null;status('Quote unavailable. Check the address, amount and network.','error');}}
    finally{if(token===generation)setBusy(false);}
});
$('prepare-button').addEventListener('click',async()=>{
    if(busy||stage!=='quote'||!quote?.sufficient)return;
    const token=generation;
    setBusy(true);
    try {
        const intent=withFeeCap(details,quote,$('fee-cap').value.trim());
        status('Preparing an unsigned transaction...');
        const data=ok(await post(app.dataset.prepareUrl,{asset:intent.asset,recipient:intent.recipient,
            amount:intent.amount,maxFeeUnits:intent.maxFeeUnits}));
        assertActive(token);
        prepared=reviewPrepared(intent,data);
        $('confirmed-sender').textContent=intent.sender;
        $('confirmed-recipient').textContent=intent.recipient;
        $('confirmed-amount').textContent=intent.amount+' '+intent.asset;
        $('confirmed-cap').textContent=nativeAmount(network,BigInt(intent.maxFeeUnits));
        $('confirmed-fee').textContent=prepared.inspected.feeKind==='no-on-chain-fee-limit'?'No native TRX on-chain cap':
            nativeAmount(network,BigInt(prepared.inspected.feeUnits))+(network==='tron'?' (energy limit)':' (maximum gas)');
        stage='prepared';
        updateClock();
        status('Confirm the prepared payment and unlock your matching wallet file.');
    }catch{if(token===generation){prepared=null;status('Preparation rejected. Check the fee budget or refresh the quote.','error');}}
    finally{if(token===generation)setBusy(false);}
});

async function submit(answer,token){
    fresh();
    const id=prepared.id,hash=pendingHash;
    try {
        const {code,result}=await post(app.dataset.submitUrl,{operation_id:id,signature:pendingSignature,security_answer:answer});
        assertActive(token);
        if(code===409&&result?.challenge_required===true&&typeof result.question==='string'&&prepared.expires>Date.now()+5000){
            $('challenge-question').textContent=result.question;
            $('security-answer').value='';
            stage='challenge';
            status(typeof result.message==='string'?result.message:'Answer the security question to confirm this payment.','');
            return;
        }
        if(result?.data?.operation_id===id&&result.data.hash===hash&&result.data.status==='submitted'&&result.ok===true&&code===200){
            finish('Transaction submitted','The network accepted the submission. Check transaction history for confirmation.',hash,id);
            return;
        }
        if(result?.data?.operation_id===id&&result.data.status==='failed'&&result.data.hash===null){
            finish('Payment rejected','The payment did not pass final checks. Check transaction history before starting another operation.','',id);
            return;
        }
        finish('Submission not confirmed','Do not retry automatically. Check transaction history and reconcile this operation.',hash,id);
    }catch{
        if(token===generation)finish('Submission not confirmed','The response was lost or rejected. Do not retry automatically; check transaction history.',hash,id);
    }
}
$('sign-button').addEventListener('click',async()=>{
    if(busy||stage!=='prepared')return;
    if(!globalThis.isSecureContext||!globalThis.crypto?.subtle){
        status('A secure browser context (HTTPS or localhost) is required.','error');return;
    }
    const token=generation;
    let wallet=null,password=$('wallet-password').value;
    const file=$('wallet-file').files?.[0];
    setBusy(true);
    try {
        fresh();
        if(!file||file.size>32768||!file.name.toLowerCase().endsWith('.zwallet'))throw new Error('Choose a valid .zwallet file.');
        clearUnlock();
        status('Decrypting and validating the wallet locally...');
        wallet=await decryptWallet(await file.text(),password);
        password='';
        assertActive(token);fresh();
        if(wallet.network!==network||!sameAddress(network,wallet.address,sender))throw new Error('Wallet does not match sender.');
        const signature=signPayment(prepared.intent,prepared.unsigned,wallet.privateKey);
        wallet.privateKey='';
        const verified=verifyPayment(prepared.intent,prepared.unsigned,signature);
        if(!broadcast){
            finish('Local signature verified','Preview completed. No signature was submitted to the server and no transaction was broadcast.');
            return;
        }
        pendingSignature=signature;pendingHash=verified.hash;
        status('Submitting the signed transaction...');
        await submit('',token);
    }catch{
        if(token===generation){
            forgetSignature();
            if(prepared&&prepared.expires<=Date.now()+5000)
                finish('Payment expired','No new submission was made. Return to your wallet to prepare another payment.');
            else status('Could not sign. Check the wallet file, password and sender address.','error');
        }
    }finally{
        password='';
        if(wallet)wallet.privateKey='';
        clearUnlock();
        // finish/reset change generation; if this callback still owns the
        // visible flow after a terminal result, clear its busy state.
        if(token===generation||stage==='done')setBusy(false);
    }
});
$('confirm-button').addEventListener('click',async()=>{
    if(busy||stage!=='challenge'||!pendingSignature)return;
    const token=generation;
    let answer=$('security-answer').value;
    $('security-answer').value='';
    if(!answer){status('Enter the security answer.','error');return;}
    setBusy(true);
    try{fresh();await submit(answer,token);}
    catch{if(token===generation)finish('Payment expired','No further request was sent. Check transaction history before starting another payment.',pendingHash,prepared?.id);}
    finally{answer='';$('security-answer').value='';if(token===generation||stage==='done')setBusy(false);}
});
function updateClock(){
    if(!prepared||!['prepared','challenge'].includes(stage))return;
    const left=Math.max(0,Math.ceil((prepared.expires-Date.now())/1000));
    $('expires-state').textContent=left+' s';
    if(left<=5&&!busy){
        if(stage==='challenge')finish('Payment expired','Check transaction history before creating a new payment.',pendingHash,prepared.id);
        else{stage='quote';prepared=null;clearUnlock();status('Payment expired. Prepare a new transaction.','error');render();}
    }
}
const timer=setInterval(updateClock,1000);
window.addEventListener('pagehide',()=>{
    generation++;clearInterval(timer);forgetSignature();prepared=null;details=null;quote=null;
});
window.addEventListener('pageshow',event=>{if(event.persisted)location.reload();});
render();
