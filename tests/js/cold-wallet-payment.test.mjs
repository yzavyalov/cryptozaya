import test from 'node:test';
import assert from 'node:assert/strict';
import {Wallet,Transaction,parseUnits,Interface,sha256,encodeBase58,concat,getBytes} from 'ethers';
import {inspectPayment,signPayment,verifyPayment} from '../../resources/js/cold-wallet/payment.mjs';
import {fixture,NOW,integer} from './cold-wallet-payment-fixtures.mjs';

// Ephemeral test keys, generated only in the running test. No network calls.
const alice=Wallet.createRandom(), bob=Wallet.createRandom(), other=Wallet.createRandom();
const cap='10000000000000000';
const abi=new Interface(['function transfer(address,uint256)']);
const tokens={USDT:'0xdac17f958d2ee523a2206206994597c13d831ec7',USDC:'0xa0b86991c6218b36c1d19d4a2e9eb0ce3606eb48'};
function eth(asset='ETH', changes={}) {
    const intent={network:'ethereum',asset,sender:alice.address,recipient:bob.address,amount:'1.234567',maxFeeUnits:cap};
    const native=asset==='ETH';
    const tx=Transaction.from({type:2,chainId:1,nonce:0,gasLimit:65000n,maxFeePerGas:20000000000n,
        maxPriorityFeePerGas:1000000000n,accessList:[],to:native?bob.address:tokens[asset],
        value:native?parseUnits(intent.amount,18):0n,
        data:native?'0x':abi.encodeFunctionData('transfer',[bob.address,parseUnits(intent.amount,6)]),...changes});
    return {intent, unsigned:tx.unsignedSerialized};
}
function addr(wallet) {
    const hex='41'+wallet.address.slice(2).toLowerCase();
    const sum=getBytes(sha256(sha256('0x'+hex))).slice(0,4);
    return {hex,base58:encodeBase58(concat(['0x'+hex,sum]))};
}
function tron(asset='TRX',changes={}) {
    const a=addr(alice),b=addr(bob);
    return {intent:{network:'tron',asset,sender:a.base58,recipient:b.base58,amount:'1.234567',
        maxFeeUnits:'100000000'},unsigned:fixture({asset,sender:a.hex,recipient:b.hex,...changes})};
}
for(const asset of ['ETH','USDT','USDC']) test('Ethereum '+asset+' sign and verify',()=>{
    const {intent,unsigned}=eth(asset);
    const signature=signPayment(intent,unsigned,alice.privateKey);
    const result=verifyPayment(intent,unsigned,signature);
    assert.equal(Transaction.from(result.serialized).from,alice.address);
    assert.equal(result.hash,Transaction.from(result.serialized).hash);
    assert.equal(inspectPayment(intent,unsigned).feeUnits,'1300000000000000');
    assert.throws(()=>signPayment(intent,unsigned,other.privateKey));
    assert.throws(()=>verifyPayment({...intent,sender:other.address},unsigned,signature));
    assert.throws(()=>verifyPayment({...intent,amount:'2'},unsigned,signature));
});
for(const asset of ['TRX','USDT']) test('TRON '+asset+' sign and verify',()=>{
    const {intent,unsigned}=tron(asset);
    const signature=signPayment(intent,unsigned,alice.privateKey,NOW);
    const result=verifyPayment(intent,unsigned,signature,NOW);
    assert.equal(result.hash,sha256('0x'+unsigned).slice(2));
    assert.ok(result.serialized.includes(unsigned));
    assert.throws(()=>signPayment(intent,unsigned,other.privateKey,NOW));
    assert.throws(()=>verifyPayment({...intent,recipient:addr(other).base58},unsigned,signature,NOW));
    assert.throws(()=>verifyPayment(intent,unsigned,signature,NOW+60000));
});
test('Ethereum rejects chain change, extra data, excess fee, other token',()=>{
    for(const tx of [eth('ETH',{chainId:5}),eth('ETH',{data:'0x1234'}),
        eth('ETH',{maxFeePerGas:1000000000000n}),eth('USDT',{to:tokens.USDC}),
        eth('USDC',{value:1n}),eth('ETH',{to:other.address})])
        assert.throws(()=>inspectPayment(tx.intent,tx.unsigned));
});
test('signature cannot be replayed over a modified nonce or expiration',()=>{
    const a=eth(), sig=signPayment(a.intent,a.unsigned,alice.privateKey);
    assert.throws(()=>verifyPayment(a.intent,eth('ETH',{nonce:1}).unsigned,sig));
    const b=tron(), tsig=signPayment(b.intent,b.unsigned,alice.privateKey,NOW);
    assert.throws(()=>verifyPayment(b.intent,tron('TRX',{now:NOW+1000}).unsigned,tsig,NOW));
});
test('TRON rejects changed amounts, extra attached funds and expired tx',()=>{
    for(const tx of [tron('TRX',{units:1234568n}),tron('USDT',{fee:100000001n}),
        tron('USDT',{extraCall:integer(3,1)}),tron('TRX',{now:NOW-70000})])
        assert.throws(()=>inspectPayment(tx.intent,tx.unsigned,NOW));
});
