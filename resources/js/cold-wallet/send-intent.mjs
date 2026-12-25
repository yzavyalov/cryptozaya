import { parseUnits, formatUnits } from 'ethers';
import { inspectPayment } from './payment.mjs';

const reject=()=>{throw new Error('Payment details do not match.');};
export function sameAddress(network,a,b) {
    return typeof a==='string'&&typeof b==='string'&&
        (network==='ethereum'?a.toLowerCase()===b.toLowerCase():a===b);
}
export function nativeDecimals(network) {return network==='ethereum'?18:6;}
export function integer(value) {
    if(typeof value!=='string'||value.trim()!==value||!/^[0-9]{1,78}$/.test(value))reject();
    return BigInt(value);
}
export function amountUnits(value,decimals) {
    if(typeof value!=='string'||value.trim()!==value||
        !new RegExp('^[0-9]{1,18}(?:\\.[0-9]{1,'+decimals+'})?$').test(value))reject();
    const n=parseUnits(value,decimals);
    if(n<=0n)reject();
    return n;
}
export function makeIntent(network,sender,asset,recipient,amount) {
    const allowed=network==='ethereum'?['ETH','USDT','USDC']:network==='tron'?['TRX','USDT']:[];
    if(!allowed.includes(asset))reject();
    const pattern=network==='ethereum'?/^0x[0-9a-f]{40}$/i:/^T[1-9A-HJ-NP-Za-km-z]{33}$/;
    for(const address of [sender,recipient]) {
        if(typeof address!=='string'||address.trim()!==address||!pattern.test(address)||
            /^0x0{40}$/i.test(address))reject();
    }
    const units=amountUnits(amount,asset==='ETH'?18:6);
    if(network==='tron'&&units>BigInt(Number.MAX_SAFE_INTEGER))reject();
    return Object.freeze({network,asset,sender,recipient,amount});
}
export function matchIntent(expected,actual,withCap=false) {
    if(!actual||actual.network!==expected.network||actual.asset!==expected.asset||
        !sameAddress(expected.network,expected.sender,actual.sender)||
        !sameAddress(expected.network,expected.recipient,actual.recipient)||
        actual.amount!==expected.amount||
        (withCap&&actual.maxFeeUnits!==expected.maxFeeUnits))reject();
}
export function reviewQuote(intent,data) {
    matchIntent(intent,data?.intent);
    const q=data.quote;
    if(!q||q.asset!==intent.asset||q.native!==(intent.network==='ethereum'?'ETH':'TRX')||
        integer(q.amount_units)!==amountUnits(intent.amount,intent.asset==='ETH'?18:6))reject();
    const fee=integer(q.fee_units),asset=integer(q.asset_units),native=integer(q.native_units),units=integer(q.amount_units);
    if(fee<=0n)reject();
    const sufficient=asset>=units&&native>=(intent.asset===q.native?units+fee:fee);
    if(q.sufficient!==sufficient)reject();
    return Object.freeze({fee,asset,native,units,sufficient});
}
export function withFeeCap(intent,quote,value) {
    const cap=amountUnits(value,nativeDecimals(intent.network));
    const nativeAsset=intent.network==='ethereum'?'ETH':'TRX';
    if(cap<quote.fee||quote.asset<quote.units||
        quote.native<(intent.asset===nativeAsset?quote.units+cap:cap))reject();
    return Object.freeze({...intent,maxFeeUnits:cap.toString()});
}
export function reviewPrepared(intent,data,now=Date.now()) {
    matchIntent(intent,data?.intent,true);
    if(typeof data.operation_id!=='string'||
        !/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(data.operation_id)||
        !Number.isSafeInteger(data.expires_at)||data.expires_at*1000<=now+5000||
        data.expires_at*1000>now+100000||typeof data.unsigned!=='string')reject();
    const inspected=inspectPayment(intent,data.unsigned,now);
    if(inspected.feeUnits!==data.feeUnits)reject();
    const expires=Math.min(data.expires_at*1000,inspected.expires??Infinity);
    if(expires<=now+5000)reject();
    return Object.freeze({intent,unsigned:data.unsigned,id:data.operation_id,expires,inspected});
}
export function nativeAmount(network,units) {
    return formatUnits(units,nativeDecimals(network))+' '+(network==='ethereum'?'ETH':'TRX');
}
