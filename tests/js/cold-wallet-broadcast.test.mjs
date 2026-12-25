import test from 'node:test';
import assert from 'node:assert/strict';
import { Wallet,Transaction,parseUnits,sha256,encodeBase58,concat,getBytes } from 'ethers';
import { signPayment,verifyPayment } from '../../resources/js/cold-wallet/payment.mjs';
import { broadcastEthereum } from '../../eth-gateway/src/services/cold-wallet-broadcast.mjs';
import { broadcastTron } from '../../tron-service/signer/cold-wallet-broadcast.mjs';
import { fixture,NOW } from './cold-wallet-payment-fixtures.mjs';

const alice=Wallet.createRandom(),bob=Wallet.createRandom();
const ethIntent={network:'ethereum',asset:'ETH',sender:alice.address,recipient:bob.address,
    amount:'1',maxFeeUnits:'10000000000000000'};
const unsigned=Transaction.from({type:2,chainId:1,nonce:5,to:bob.address,value:parseUnits('1',18),
    data:'0x',gasLimit:21000n,maxFeePerGas:20000000000n,maxPriorityFeePerGas:1000000000n,accessList:[]}).unsignedSerialized;
const sig=signPayment(ethIntent,unsigned,alice.privateKey);
const expected=verifyPayment(ethIntent,unsigned,sig);
const body={intent:ethIntent,unsigned,signature:sig,expectedHash:expected.hash};
test('Ethereum submits exact serialized bytes once',async()=>{
    let calls=0;
    const provider={getNetwork:async()=>({chainId:1n}),getTransactionCount:async()=>5,
        send:async(method,params)=>{calls++;assert.equal(method,'eth_sendRawTransaction');
            assert.deepEqual(params,[expected.serialized]);return expected.hash;}};
    assert.deepEqual(await broadcastEthereum(body,provider),{hash:expected.hash,status:'submitted'});
    assert.equal(calls,1);
});
test('Ethereum rejects changed nonce or hash without sending',async()=>{
    let calls=0;
    const provider={getNetwork:async()=>({chainId:1n}),getTransactionCount:async()=>6,
        send:async()=>{calls++;throw new Error('unexpected');}};
    await assert.rejects(broadcastEthereum(body,provider));
    await assert.rejects(broadcastEthereum({...body,expectedHash:'0x'+'0'.repeat(64)},provider));
    assert.equal(calls,0);
});
test('Ethereum uncertain acknowledgement propagates and never retries',async()=>{
    let calls=0;
    const provider={getNetwork:async()=>({chainId:1n}),getTransactionCount:async()=>5,
        send:async()=>{calls++;throw new Error('simulated timeout');}};
    await assert.rejects(broadcastEthereum(body,provider));
    assert.equal(calls,1);
});
function addr(wallet){
    const hex='41'+wallet.address.slice(2).toLowerCase();
    const sum=getBytes(sha256(sha256('0x'+hex))).slice(0,4);
    return {hex,base58:encodeBase58(concat(['0x'+hex,sum]))};
}
for(const asset of ['TRX','USDT']) test('TRON broadcasts exact protobuf '+asset+' once',async()=>{
    // Fixture reference is abcd / 0123456789abcdef; fabricate the block locally.
    const now=Date.now(),a=addr(alice),b=addr(bob);
    const intent={network:'tron',asset,sender:a.base58,recipient:b.base58,amount:'1.234567',maxFeeUnits:'100000000'};
    const raw=fixture({asset,sender:a.hex,recipient:b.hex,now});
    const signature=signPayment(intent,raw,alice.privateKey,now);
    const expected=verifyPayment(intent,raw,signature,now);
    const height=0xabcd;
    const block={blockID:height.toString(16).padStart(16,'0')+'0123456789abcdef'+'0'.repeat(32),
        block_header:{raw_data:{number:height,timestamp:now}}};
    let calls=0;
    const node={trx:{getCurrentBlock:async()=>block},fullNode:{request:async(path,payload,method)=>{
        calls++;assert.equal(path,'wallet/broadcasthex');assert.equal(method,'post');
        assert.deepEqual(payload,{transaction:expected.serialized});
        return {result:true,txid:expected.hash};
    }}};
    const request={intent,unsigned:raw,signature,expectedHash:expected.hash};
    assert.deepEqual(await broadcastTron(request,node,now),{hash:expected.hash,status:'submitted'});
    assert.equal(calls,1);
    const other={...node,trx:{getCurrentBlock:async()=>({...block,blockID:block.blockID.slice(0,16)+'f'.repeat(48)})}};
    await assert.rejects(broadcastTron(request,other,now));
    assert.equal(calls,1);
});
