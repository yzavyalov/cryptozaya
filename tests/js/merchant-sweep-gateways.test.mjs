import test from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { Wallet, Transaction } from 'ethers';
import { verifyPayment } from '../../resources/js/cold-wallet/payment.mjs';
import { ETH_CONTRACTS } from '../../scripts/cold-wallet/gateway-intent.mjs';
import { prepareMerchantEthereum, broadcastMerchantEthereum } from '../../eth-gateway/src/services/merchant-sweep.mjs';
import { prepareMerchantTron, broadcastMerchantTron } from '../../tron-service/signer/merchant-sweep.mjs';

const alice=Wallet.createRandom(),bob=Wallet.createRandom();
const ethIntent={network:'ethereum',asset:'ETH',sender:alice.address,recipient:bob.address,
    amount:'1',maxFeeUnits:'10000000000000000'};
const token=a=>ETH_CONTRACTS[a];
const decrypt=()=>alice.privateKey;
const provider={
    getNetwork:async()=>({chainId:1n}),
    getTransactionCount:async()=>5,
    estimateGas:async()=>21000n,
    getFeeData:async()=>({maxFeePerGas:20000000000n,maxPriorityFeePerGas:1000000000n}),
    getBalance:async()=>2000000000000000000n,
    send:async()=>{throw new Error('RPC broadcast forbidden in preparation');},
};
const body=intent=>({intent,encrypted_private_key:'offline-fixture'});

test('ETH sign-only prepares valid exact signed identity without broadcast',async()=>{
    const result=await prepareMerchantEthereum(body(ethIntent),provider,token,decrypt);
    assert.deepEqual(Object.keys(result).sort(),['hash','signature','unsigned']);
    assert.equal(result.hash,verifyPayment(ethIntent,result.unsigned,result.signature).hash);
    assert.equal(Transaction.from(result.unsigned).value,1000000000000000000n);
});
test('ETH rejects sender mismatch, insufficient gas, pending nonce, and fee cap',async()=>{
    await assert.rejects(prepareMerchantEthereum(body(ethIntent),provider,token,()=>bob.privateKey));
    await assert.rejects(prepareMerchantEthereum(body(ethIntent),{...provider,getBalance:async()=>1000000000000000000n},token,decrypt));
    await assert.rejects(prepareMerchantEthereum(body(ethIntent),{...provider,getTransactionCount:async(a,tag)=>tag==='pending'?6:5},token,decrypt));
    await assert.rejects(prepareMerchantEthereum(body({...ethIntent,maxFeeUnits:'1'}),provider,token,decrypt));
});
test('ETH broadcast checks exact intent and sends only the signed bytes',async()=>{
    const result=await prepareMerchantEthereum(body(ethIntent),provider,token,decrypt);
    let sends=0;
    const rpc={...provider,send:async(method,args)=>{
        sends++; assert.equal(method,'eth_sendRawTransaction');
        assert.equal(Transaction.from(args[0]).hash,result.hash);
        return result.hash;
    }};
    const request={intent:ethIntent,unsigned:result.unsigned,signature:result.signature,expectedHash:result.hash};
    await assert.rejects(broadcastMerchantEthereum({...request,expectedHash:'0x'+'0'.repeat(64)},rpc,token));
    await assert.rejects(broadcastMerchantEthereum({...request,intent:{...ethIntent,recipient:Wallet.createRandom().address}},rpc,token));
    assert.equal(sends,0);
    assert.deepEqual(await broadcastMerchantEthereum(request,rpc,token),{hash:result.hash,status:'submitted'});
    assert.equal(sends,1);
});

const requireTron=createRequire(new URL('../../tron-service/package.json',import.meta.url));
const {TronWeb}=requireTron('tronweb');
const tron=new TronWeb({fullHost:'http://127.0.0.1:1'});
const height=89173333;
const blockID=height.toString(16).padStart(16,'0')+'abcdef0123456789'+'0'.repeat(32);
tron.trx.getCurrentBlock=async()=>({blockID,block_header:{raw_data:{number:height,timestamp:Date.now()}}});
tron.trx.getBalance=async()=>200000000;
tron.trx.getChainParameters=async()=>[
    {key:'getTransactionFee',value:1000},
    {key:'getCreateNewAccountFeeInSystemContract',value:1000000},
    {key:'getCreateAccountFee',value:100000},
];
tron.fullNode.request=async()=>{throw new Error('RPC forbidden in test');};
tron.solidityNode.request=async()=>{throw new Error('RPC forbidden in test');};
const tronIntent={network:'tron',asset:'TRX',sender:tron.address.fromPrivateKey(alice.privateKey.slice(2)),
    recipient:tron.address.fromPrivateKey(bob.privateKey.slice(2)),amount:'1',maxFeeUnits:'3000000'};

test('TRX sign-only exact hash/ownership and reserve',async()=>{
    const result=await prepareMerchantTron(body(tronIntent),tron,()=>alice.privateKey.slice(2));
    assert.equal(result.hash,verifyPayment(tronIntent,result.unsigned,result.signature).hash);
    await assert.rejects(prepareMerchantTron(body({...tronIntent,maxFeeUnits:'1'}),tron,decrypt));
    await assert.rejects(prepareMerchantTron(body(tronIntent),tron,()=>bob.privateKey));
});
test('TRX broadcast verifies hash and sends exact signed protobuf envelope',async()=>{
    const result=await prepareMerchantTron(body(tronIntent),tron,decrypt);
    let sends=0;
    const verified=verifyPayment(tronIntent,result.unsigned,result.signature);
    const original=tron.fullNode.request;
    tron.fullNode.request=async(path,payload)=>{
        sends++;
        assert.equal(path,'wallet/broadcasthex');
        assert.equal(payload.transaction,verified.serialized);
        return {result:true,txid:result.hash};
    };
    try {
        const request={intent:tronIntent,unsigned:result.unsigned,signature:result.signature,expectedHash:result.hash};
        await assert.rejects(broadcastMerchantTron({...request,expectedHash:'0'.repeat(64)},tron));
        assert.equal(sends,0);
        assert.deepEqual(await broadcastMerchantTron(request,tron),{hash:result.hash,status:'submitted'});
        assert.equal(sends,1);
    } finally { tron.fullNode.request=original; }
});

test('ETH refuses changed gas estimate or failed preflight without broadcasting',async()=>{
    const result=await prepareMerchantEthereum(body(ethIntent),provider,token,decrypt);
    const request={intent:ethIntent,unsigned:result.unsigned,signature:result.signature,expectedHash:result.hash};
    let sent=0;
    for(const estimateGas of [async()=>21001n,async()=>0n,async()=>{throw Error('RPC unavailable');}]) {
        await assert.rejects(broadcastMerchantEthereum(request,{...provider,estimateGas,send:async()=>{sent++;}},token));
    }
    assert.equal(sent,0);
});

test('TRC20 sign and broadcast both simulate and refuse reverted transfer before send',async()=>{
    const intent={...tronIntent,asset:'USDT',maxFeeUnits:'102000000'};
    const originalContract=tron.contract;
    const originalRequest=tron.fullNode.request;
    let simulate=0,sent=0,decrypted=0,allowed=true;
    tron.contract=async()=>({balanceOf:()=>({call:async()=>100000000n})});
    tron.fullNode.request=async(path,payload)=>{
        if(path==='wallet/triggerconstantcontract') {
            simulate++;
            assert.equal(payload.function_selector,'transfer(address,uint256)');
            return {result:{result:allowed},constant_result:[allowed?'0'.repeat(63)+'1':'0'.repeat(64)]};
        }
        if(path==='wallet/broadcasthex') {sent++;throw Error('unexpected broadcast');}
        throw Error('unexpected RPC '+path);
    };
    try {
        allowed=false;
        await assert.rejects(prepareMerchantTron(body(intent),tron,()=>{decrypted++;return alice.privateKey;}));
        assert.equal(decrypted,0);
        allowed=true;
        const result=await prepareMerchantTron(body(intent),tron,()=>{decrypted++;return alice.privateKey;});
        assert.equal(decrypted,1);
        allowed=false;
        await assert.rejects(broadcastMerchantTron({intent,unsigned:result.unsigned,
            signature:result.signature,expectedHash:result.hash},tron));
        assert.equal(simulate,3);assert.equal(sent,0);
    } finally {tron.contract=originalContract;tron.fullNode.request=originalRequest;}
});

test('ERC20 USDC requires true simulation; only USDT permits legacy empty result',async()=>{
    for(const asset of ['USDT','USDC']) {
        const intent={...ethIntent,asset};
        const mock={...provider,call:async tx=>tx.data.startsWith('0x70a08231')?
            '0x'+(2000000n).toString(16).padStart(64,'0'):'0x'};
        if(asset==='USDT') {
            assert.equal(typeof (await prepareMerchantEthereum(body(intent),mock,token,decrypt)).hash,'string');
        } else {
            await assert.rejects(prepareMerchantEthereum(body(intent),mock,token,decrypt));
            const yes={...mock,call:async tx=>tx.data.startsWith('0x70a08231')?
                '0x'+(2000000n).toString(16).padStart(64,'0'):'0x'+'0'.repeat(63)+'1'};
            assert.equal(typeof (await prepareMerchantEthereum(body(intent),yes,token,decrypt)).hash,'string');
        }
    }
});
