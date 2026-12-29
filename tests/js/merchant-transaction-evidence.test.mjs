import test from 'node:test';
import assert from 'node:assert/strict';
import { readTransactionEvidence } from '../../eth-gateway/src/services/transaction-evidence.mjs';

const txid='0x'+'1'.repeat(64), blockHash='0x'+'2'.repeat(64), finalHash='0x'+'3'.repeat(64);
const from='0x'+'a'.repeat(40),to='0x'+'b'.repeat(40);
function fixture() {
    const tx={hash:txid,blockHash,blockNumber:100,index:0,from,to,value:1000000000000000001n,data:'0x',nonce:7,gasLimit:21000n,maxFeePerGas:2000000000n};
    const receipt={hash:txid,blockHash,blockNumber:100,index:0,from,to,status:1,gasUsed:21000n,gasPrice:1000000000n,logs:[]};
    const canonical={number:100,hash:blockHash,transactions:[txid]};
    const final={number:180,hash:finalHash};
    const calls=[];
    const provider={
        getNetwork:async()=>({chainId:1n}),
        getTransaction:async()=>tx,
        getTransactionReceipt:async()=>receipt,
        getBlockNumber:async()=>200,
        getBlock:async key=>{calls.push(key);return key==='finalized'?final:canonical;}
    };
    return {tx,receipt,canonical,final,calls,provider};
}

test('exact canonical receipt including actual network charge and finality',async()=>{
    const f=fixture();
    const result=await readTransactionEvidence(txid,f.provider);
    assert.deepEqual(result,{found:true,hash:txid,from,to,value_wei:'1000000000000000001',value_eth:'1.000000000000000001',
        chain_id:'1',input:'0x',logs:[],nonce:7,block_number:100,block_hash:blockHash,
        finalized:true,fee_wei:'21000000000000',confirmations:101,status:'confirmed'});
    assert.deepEqual(f.calls,['finalized',100]);
});

test('missing receipt remains pending; a missing transaction alone is not_found',async()=>{
    const f=fixture();f.provider.getTransactionReceipt=async()=>null;
    const pending=await readTransactionEvidence(txid,f.provider);
    assert.equal(pending.status,'pending');
    assert.equal(pending.finalized,false);
    assert.equal(pending.fee_wei,null);
    f.provider.getTransaction=async()=>null;
    assert.deepEqual(await readTransactionEvidence(txid,f.provider),{hash:txid,found:false,status:'not_found'});
    f.provider.getTransactionReceipt=async()=>f.receipt;
    await assert.rejects(readTransactionEvidence(txid,f.provider));
});

test('null and malformed receipt status cannot be interpreted as failure',async()=>{
    for(const status of [null,undefined,2,'0','1',false]) {
        const f=fixture();f.receipt.status=status;
        await assert.rejects(readTransactionEvidence(txid,f.provider));
    }
    const f=fixture();f.receipt.status=0;
    const failed=await readTransactionEvidence(txid,f.provider);
    assert.equal(failed.status,'failed');
    assert.equal(failed.finalized,true);
    assert.equal(failed.fee_wei,'21000000000000');
});

test('wrong receipt identity, chain, index, addresses and block inclusion reject',async()=>{
    const corruptions=[
        f=>{f.tx.hash=finalHash;},f=>{f.receipt.hash=finalHash;},f=>{f.receipt.blockHash=finalHash;},
        f=>{f.tx.blockNumber=101;},f=>{f.canonical.hash=finalHash;},f=>{f.canonical.number=99;},
        f=>{f.receipt.index=1;},f=>{f.canonical.transactions=[finalHash];},f=>{f.receipt.from=to;},
        f=>{f.receipt.to=from;},f=>{f.provider.getNetwork=async()=>({chainId:5n});},
        f=>{f.provider.getBlockNumber=async()=>99;}
    ];
    for(const corrupt of corruptions) {
        const f=fixture();corrupt(f);
        await assert.rejects(readTransactionEvidence(txid,f.provider));
    }
});

test('finality RPC unavailable, malformed or behind yields no finalized proof',async()=>{
    for(const final of [null,{number:99,hash:finalHash},{number:201,hash:finalHash},{number:180,hash:'bad'}]) {
        const f=fixture();f.provider.getBlock=async key=>key==='finalized'?final:f.canonical;
        const result=await readTransactionEvidence(txid,f.provider);
        assert.equal(result.status,'confirmed');assert.equal(result.finalized,false);
    }
    const f=fixture();
    f.provider.getBlock=async key=>{if(key==='finalized')throw Error('offline');return f.canonical;};
    assert.equal((await readTransactionEvidence(txid,f.provider)).finalized,false);
    f.provider.getBlock=async key=>key==='finalized'?{number:100,hash:finalHash}:f.canonical;
    await assert.rejects(readTransactionEvidence(txid,f.provider));
});

test('token logs must be attached to the exact receipt and not removed or duplicated',async()=>{
    const log={address:to,data:'0x'+'0'.repeat(64),topics:[txid],index:5,transactionHash:txid,
        blockHash,blockNumber:100,transactionIndex:0,removed:false};
    const f=fixture();f.receipt.logs=[log];
    assert.deepEqual((await readTransactionEvidence(txid,f.provider)).logs,
        [{address:to,data:log.data,topics:[txid],index:5}]);
    for(const bad of [{transactionHash:finalHash},{blockHash:finalHash},{blockNumber:101},{transactionIndex:1},{removed:true},{index:-1},{data:'0x1'}]) {
        f.receipt.logs=[{...log,...bad}];await assert.rejects(readTransactionEvidence(txid,f.provider));
    }
    f.receipt.logs=[log,log];await assert.rejects(readTransactionEvidence(txid,f.provider));
    f.receipt.logs=[log];f.receipt.status=0;await assert.rejects(readTransactionEvidence(txid,f.provider));
});

test('exact fee including blob charge; missing or unsafe fee never becomes zero',async()=>{
    const f=fixture();f.receipt.blobGasUsed=10n;f.receipt.blobGasPrice=3n;
    assert.equal((await readTransactionEvidence(txid,f.provider)).fee_wei,'21000000000030');
    f.receipt.blobGasPrice=null;
    assert.equal((await readTransactionEvidence(txid,f.provider)).fee_wei,null);
    f.receipt.blobGasUsed=null;f.receipt.gasPrice=-1n;
    assert.equal((await readTransactionEvidence(txid,f.provider)).fee_wei,null);
    f.receipt.gasPrice=3000000000n;
    assert.equal((await readTransactionEvidence(txid,f.provider)).fee_wei,null);
    f.receipt.gasPrice=1000000000n;f.receipt.gasUsed=21001n;
    assert.equal((await readTransactionEvidence(txid,f.provider)).fee_wei,null);
});
