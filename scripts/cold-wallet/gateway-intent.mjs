import { getAddress, parseUnits, sha256, decodeBase58, toBeHex } from 'ethers';
import { verifyPayment } from '../../resources/js/cold-wallet/payment.mjs';

export const ETH_CONTRACTS = Object.freeze({
    USDT:'0xdac17f958d2ee523a2206206994597c13d831ec7',
    USDC:'0xa0b86991c6218b36c1d19d4a2e9eb0ce3606eb48'
});
export const TRON_USDT = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
const reject = () => { throw new Error('Invalid cold payment request.'); };

export function exactFields(object, fields) {
    if (!object || typeof object !== 'object' || Array.isArray(object) ||
        Object.keys(object).length !== fields.length ||
        fields.some(key => !Object.hasOwn(object,key))) reject();
}

function address(network, value) {
    if (typeof value !== 'string') reject();
    if (network === 'ethereum') {
        if (!/^0x[0-9a-f]{40}$/i.test(value) || value.length !== 42 ||
            /^0x0{40}$/i.test(value)) reject();
        return getAddress(value.toLowerCase());
    }
    if (value.length !== 34 || !/^T[1-9A-HJ-NP-Za-km-z]{33}$/.test(value)) reject();
    const hex = toBeHex(decodeBase58(value),25).slice(2);
    const payload = hex.slice(0,42);
    if (!payload.startsWith('41') || /^410{40}$/.test(payload) ||
        sha256(sha256('0x'+payload)).slice(2,10) !== hex.slice(42)) reject();
    return value;
}

export function checkedIntent(body, network) {
    exactFields(body,['network','asset','sender','recipient','amount','maxFeeUnits']);
    if (body.network !== network) reject();
    const allowed = network === 'ethereum' ? ['ETH','USDT','USDC'] :
        network === 'tron' ? ['TRX','USDT'] : [];
    if (!allowed.includes(body.asset)) reject();
    const decimals=body.asset==='ETH'?18:6;
    if (typeof body.amount !== 'string' || body.amount !== body.amount.trim() ||
        !new RegExp('^[0-9]{1,18}(?:\\.[0-9]{1,'+decimals+'})?$').test(body.amount)) reject();
    const units=parseUnits(body.amount,decimals);
    if (units<=0n || (network==='tron' && units>BigInt(Number.MAX_SAFE_INTEGER))) reject();
    if (typeof body.maxFeeUnits!=='string' || body.maxFeeUnits !== body.maxFeeUnits.trim() ||
        !/^[0-9]{1,78}$/.test(body.maxFeeUnits) || BigInt(body.maxFeeUnits)<=0n) reject();
    const intent={...body,sender:address(network,body.sender),recipient:address(network,body.recipient)};
    return {intent,units,cap:BigInt(body.maxFeeUnits)};
}

export function verifyRequest(body,network,now=Date.now()) {
    exactFields(body,['intent','unsigned','signature']);
    const {intent}=checkedIntent(body.intent,network);
    if (typeof body.unsigned!=='string' || body.unsigned.length>8192 ||
        typeof body.signature!=='string' || body.signature.length>132) reject();
    const verified=verifyPayment(intent,body.unsigned,body.signature,now);
    // Never return the signed transaction over the verification endpoint.
    return {hash:verified.hash,verified:true};
}
