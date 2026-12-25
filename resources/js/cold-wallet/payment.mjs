// Shared browser / Node signing and verification. No I/O, no logging,
// no password handling, no provider and no broadcasting.
import { Transaction, SigningKey, Signature, computeAddress, recoverAddress,
    getAddress, sha256, decodeBase58, toBeHex, parseUnits,
    Interface, formatUnits } from 'ethers';
import { decodeTronRaw, tronEnvelope } from './tron-raw.mjs';

const ETH_TOKENS = Object.freeze({
    USDT:'0xdac17f958d2ee523a2206206994597c13d831ec7',
    USDC:'0xa0b86991c6218b36c1d19d4a2e9eb0ce3606eb48',
});
const TRON_USDT = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
const transfer = new Interface(['function transfer(address to,uint256 amount)']);
const reject = () => { throw new Error('Transaction does not match the confirmed payment.'); };
const same = (a,b) => a.toLowerCase() === b.toLowerCase();

function ethAddress(value) {
    if (typeof value !== 'string' || !/^0x[0-9a-f]{40}$/i.test(value) ||
        /^0x0{40}$/i.test(value)) reject();
    return getAddress(value.toLowerCase());
}

function tronAddress(value) {
    if (typeof value !== 'string' || !/^T[1-9A-HJ-NP-Za-km-z]{33}$/.test(value)) reject();
    const decoded = toBeHex(decodeBase58(value), 25).slice(2);
    const payload = decoded.slice(0,42);
    if (!payload.startsWith('41') || /^410{40}$/.test(payload) ||
        sha256(sha256('0x'+payload)).slice(2,10) !== decoded.slice(42)) reject();
    return payload;
}

function exact(value, decimals) {
    if (typeof value !== 'string' ||
        !new RegExp('^[0-9]{1,18}(?:\\.[0-9]{1,'+decimals+'})?$').test(value)) reject();
    const units = parseUnits(value,decimals);
    if (units <= 0n) reject();
    return units;
}

function limit(value) {
    if (typeof value !== 'string' || !/^[0-9]{1,78}$/.test(value)) reject();
    const n = BigInt(value);
    if (n <= 0n) reject();
    return n;
}

function intentFields(intent) {
    if (!intent || typeof intent !== 'object') reject();
    const {network, asset, sender, recipient, amount, maxFeeUnits} = intent;
    const allowed = network === 'ethereum' ? ['ETH','USDT','USDC'] :
        network === 'tron' ? ['TRX','USDT'] : [];
    if (!allowed.includes(asset)) reject();
    const canonical = network === 'ethereum' ? ethAddress : tronAddress;
    const units = exact(amount, asset === 'ETH' ? 18 : 6);
    if (network === 'tron' && units > BigInt(Number.MAX_SAFE_INTEGER)) reject();
    return {network, asset, sender:canonical(sender), recipient:canonical(recipient), units,
        cap:limit(maxFeeUnits)};
}

function checkEth(unsigned, expected) {
    if (typeof unsigned !== 'string' || !/^0x[0-9a-f]+$/i.test(unsigned) ||
        unsigned.length > 4096) reject();
    const tx = Transaction.from(unsigned);
    if (tx.signature !== null || tx.unsignedSerialized.toLowerCase() !== unsigned.toLowerCase() ||
        tx.type !== 2 || tx.chainId !== 1n || !tx.to ||
        !Number.isSafeInteger(tx.nonce) || tx.nonce < 0 ||
        tx.gasLimit <= 0n || tx.maxFeePerGas === null || tx.maxFeePerGas <= 0n ||
        tx.maxPriorityFeePerGas === null || tx.maxPriorityFeePerGas < 0n ||
        tx.maxPriorityFeePerGas > tx.maxFeePerGas || tx.accessList?.length !== 0) reject();
    const fee = tx.gasLimit * tx.maxFeePerGas;
    if (fee > expected.cap) reject();
    if (expected.asset === 'ETH') {
        if (!same(tx.to,expected.recipient) || tx.value !== expected.units || tx.data !== '0x') reject();
    } else {
        const data = transfer.encodeFunctionData('transfer',[expected.recipient,expected.units]);
        if (!same(tx.to,ETH_TOKENS[expected.asset]) || tx.value !== 0n || !same(tx.data,data)) reject();
    }
    return {tx, fee, actualSender:expected.sender};
}

function checkTron(unsigned, expected, now) {
    const tx = decodeTronRaw(unsigned);
    if (!Number.isSafeInteger(now) || tx.timestamp > now + 30_000 ||
        tx.expires <= now + 5_000 || tx.expires - tx.timestamp > 180_000 ||
        tx.expires > now + 180_000) reject();
    if (tx.asset !== expected.asset || tx.sender !== expected.sender ||
        tx.recipient !== expected.recipient || tx.units !== expected.units) reject();
    if (expected.asset === 'USDT' &&
        (tx.contract !== tronAddress(TRON_USDT) || tx.feeLimit > expected.cap ||
         tx.feeLimit > 100_000_000n)) reject();
    return {tx, fee:tx.feeLimit, actualSender:expected.sender};
}

// The intent must come from the user's confirmed inputs, not the gateway
// response. maxFeeUnits is a user-confirmed bound in wei/SUN (TRON note below).
export function inspectPayment(intent, unsigned, now=Date.now()) {
    const expected = intentFields(intent);
    const {tx,fee} = expected.network === 'ethereum'
        ? checkEth(unsigned,expected) : checkTron(unsigned,expected,now);
    return {
        network:expected.network, asset:expected.asset,
        amount:formatUnits(expected.units,expected.asset === 'ETH' ? 18 : 6),
        feeUnits:fee.toString(),
        // Native TRON has no raw fee ceiling. For TRC20 fee_limit is
        // an energy execution cap, not a guarantee of total resource fees.
        feeKind:expected.network === 'ethereum' ? 'maximum-gas-fee' :
            expected.asset === 'USDT' ? 'energy-fee-limit' : 'no-on-chain-fee-limit',
        expires:expected.network === 'tron' ? tx.expires : null,
    };
}

// Return ONLY a signature for the exact prepared bytes. Never return the key.
// This function does not broadcast or sign anything other than vetted payments.
export function signPayment(intent, unsigned, privateKey, now=Date.now()) {
    const expected = intentFields(intent);
    if (typeof privateKey !== 'string' || !/^0x[0-9a-f]{64}$/i.test(privateKey)) reject();
    const key = new SigningKey(privateKey);
    const address = computeAddress(key.publicKey);
    if (expected.network === 'ethereum') {
        const {tx} = checkEth(unsigned,expected);
        if (!same(address,expected.sender)) reject();
        return key.sign(tx.unsignedHash).serialized;
    }
    checkTron(unsigned,expected,now);
    if ('41'+address.slice(2).toLowerCase() !== expected.sender) reject();
    const sig = key.sign(sha256('0x'+unsigned));
    return sig.r.slice(2)+sig.s.slice(2)+sig.yParity.toString(16).padStart(2,'0');
}

// Server side: verify a signature against the retained, immutable unsigned
// transaction and independently validated intent. No broadcast here.
export function verifyPayment(intent, unsigned, signature, now=Date.now()) {
    const expected = intentFields(intent);
    if (expected.network === 'ethereum') {
        const {tx} = checkEth(unsigned,expected);
        if (typeof signature !== 'string' || !/^0x[0-9a-f]{130}$/i.test(signature) ||
            !/1[bc]$/i.test(signature)) reject();
        const sig = Signature.from(signature);
        if (!same(recoverAddress(tx.unsignedHash,sig),expected.sender)) reject();
        tx.signature = sig;
        if (!same(tx.from,expected.sender)) reject();
        return {hash:tx.hash, serialized:tx.serialized};
    }
    checkTron(unsigned,expected,now);
    if (typeof signature !== 'string' || !/^[0-9a-f]{128}0[01]$/i.test(signature)) reject();
    const sig = Signature.from({
        r:'0x'+signature.slice(0,64), s:'0x'+signature.slice(64,128),
        yParity:Number(signature.slice(128)),
    });
    const hash = sha256('0x'+unsigned);
    if ('41'+recoverAddress(hash,sig).slice(2).toLowerCase() !== expected.sender) reject();
    return {hash:hash.slice(2), serialized:tronEnvelope(unsigned,signature)};
}
