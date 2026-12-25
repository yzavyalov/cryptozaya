import test from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { Wallet, Transaction } from 'ethers';
import { signPayment, verifyPayment } from '../../resources/js/cold-wallet/payment.mjs';
import { verifyRequest, ETH_CONTRACTS } from '../../scripts/cold-wallet/gateway-intent.mjs';
import { prepareEthereum } from '../../eth-gateway/src/services/cold-wallet.service.mjs';
import { buildTronPayment, blockHeader } from '../../tron-service/signer/cold-wallet.mjs';

const requireTron=createRequire(new URL('../../tron-service/package.json',import.meta.url));
const {TronWeb,utils}=requireTron('tronweb');
const alice=Wallet.createRandom(),bob=Wallet.createRandom();
const cap='10000000000000000';
const intentFor=asset=>({network:'ethereum',asset,sender:alice.address,recipient:bob.address,
    amount:'1.234567',maxFeeUnits:cap});
const provider={
    getNetwork:async()=>({chainId:1n}),
    getTransactionCount:async(_addr,tag)=>{assert.equal(tag,'pending');return 5;},
    estimateGas:async()=>65000n,
    getFeeData:async()=>({maxFeePerGas:20000000000n,maxPriorityFeePerGas:1000000000n}),
};
for(const asset of ['ETH','USDT','USDC']) test('Prepare Ethereum '+asset+' and verify signature',async()=>{
    const intent=intentFor(asset);
    const prepared=await prepareEthereum(intent,provider,a=>ETH_CONTRACTS[a]);
    assert.equal(Transaction.from(prepared.unsigned).nonce,5);
    assert.equal(prepared.feeUnits,'1300000000000000');
    const signature=signPayment(intent,prepared.unsigned,alice.privateKey);
    const result=verifyRequest({intent,unsigned:prepared.unsigned,signature},'ethereum');
    assert.equal(result.verified,true);
    assert.match(result.hash,/^0x[0-9a-f]{64}$/);
    assert.equal(Object.keys(result).length,2);
});
test('Reject wrong chain, wrong token configuration, invalid fields and excessive fee',async()=>{
    await assert.rejects(prepareEthereum(intentFor('ETH'),{...provider,getNetwork:async()=>({chainId:11155111n})},()=>null));
    await assert.rejects(prepareEthereum(intentFor('USDT'),provider,()=>ETH_CONTRACTS.USDC));
    await assert.rejects(prepareEthereum({...intentFor('ETH'),privateKey:'not accepted'},provider,()=>null));
    await assert.rejects(prepareEthereum({...intentFor('ETH'),maxFeeUnits:'1'},provider,()=>null));
});
test('Reject invalid signature and modified intent at verification boundary',async()=>{
    const intent=intentFor('ETH');
    const prepared=await prepareEthereum(intent,provider,()=>null);
    const sig=signPayment(intent,prepared.unsigned,alice.privateKey);
    assert.throws(()=>verifyRequest({intent:{...intent,amount:'2'},unsigned:prepared.unsigned,signature:sig},'ethereum'));
    assert.throws(()=>verifyRequest({intent,unsigned:prepared.unsigned,signature:sig,extra:true},'ethereum'));
});
const tronWeb=new TronWeb({fullHost:'http://127.0.0.1:1'});
// All fixture operations must be offline.
tronWeb.fullNode.request=async()=>{throw new Error('RPC forbidden in test');};
tronWeb.solidityNode.request=async()=>{throw new Error('RPC forbidden in test');};
const time=Date.now();
const height=89173333;
const id=height.toString(16).padStart(16,'0')+'abcdef0123456789'+'0'.repeat(32);
const header=blockHeader({blockID:id,block_header:{raw_data:{number:height,timestamp:time}}},time);

for(const asset of ['TRX','USDT']) test('TronWeb 6.x builds '+asset+' and independently recovers cold signature',async()=>{
    const sender=tronWeb.address.fromPrivateKey(alice.privateKey.slice(2));
    const recipient=tronWeb.address.fromPrivateKey(bob.privateKey.slice(2));
    const intent={network:'tron',asset,sender,recipient,amount:'1.234567',maxFeeUnits:'100000000'};
    // Capture actual TronWeb output, not handcrafted fixture bytes.
    let original;
    const builder=tronWeb.transactionBuilder;
    const method=asset==='TRX'?'sendTrx':'triggerSmartContract';
    const build=builder[method].bind(builder);
    builder[method]=async(...args)=>{
        const value=await build(...args);
        original=structuredClone(asset==='TRX'?value:value.transaction);
        return value;
    };
    let prepared;
    try{prepared=await buildTronPayment(intent,tronWeb,header,time);}
    finally{builder[method]=build;}
    assert.equal(prepared.unsigned,original.raw_data_hex);
    const signature=signPayment(intent,prepared.unsigned,alice.privateKey,time);
    const signed={...structuredClone(original),signature:[signature]};
    const recovered=await tronWeb.trx.ecRecover(signed);
    assert.deepEqual(Array.isArray(recovered)?recovered:[recovered],[sender]);
    const tronSigned=await tronWeb.trx.sign(structuredClone(original),alice.privateKey.slice(2));
    const sdkSignature = tronSigned.signature[0];

    assert.match(
        sdkSignature,
        /^[0-9a-f]{128}(00|01|1b|1c)$/i
    );

    const recovery = parseInt(
        sdkSignature.slice(128),
        16
    );

    const canonicalSignature =
        sdkSignature.slice(0, 128) +
        (recovery >= 27 ? recovery - 27 : recovery)
            .toString(16)
            .padStart(2, '0');

    assert.equal(
        verifyRequest({
            intent,
            unsigned: prepared.unsigned,
            signature: canonicalSignature
        }, 'tron', time).hash,
        original.txID
    );
    const verified=verifyPayment(intent,prepared.unsigned,signature,time);
    assert.equal(verified.hash,original.txID);
    // Compare the entire serialized protobuf envelope, not only the hash.
    const pb=utils.transaction.txJsonToPb(original);
    pb.setSignatureList([Uint8Array.from(Buffer.from(signature,'hex'))]);
    assert.equal(Buffer.from(pb.serializeBinary()).toString('hex'),verified.serialized);
});
test('Reject stale or inconsistent TRON reference block',()=>{
    assert.throws(()=>blockHeader({blockID:id,block_header:{raw_data:{number:height+1,timestamp:time}}},time));
    assert.throws(()=>blockHeader({blockID:id,block_header:{raw_data:{number:height,timestamp:time-120000}}},time));
});
