import test from 'node:test';
import assert from 'node:assert/strict';
import { finalizedEthereumBalances } from '../../eth-gateway/src/services/merchant-ledger.mjs';

const address='0x'+'1'.repeat(40);
const hash='0x'+'a'.repeat(64);
const tokens={USDT:'0xdac17f958d2ee523a2206206994597c13d831ec7',USDC:'0xa0b86991c6218b36c1d19d4a2e9eb0ce3606eb48'};
const token=a=>tokens[a];
const mock=(overrides={})=>{
    const calls=[];
    return {calls,send:async(method,args)=>{
        calls.push([method,args]);
        if (Object.hasOwn(overrides,method)) {
            const v=overrides[method]; if(v instanceof Error) throw v; return v;
        }
        if(method==='eth_chainId')return '0x1';
        if(method==='eth_getBlockByNumber')return {hash,number:'0x64'};
        if(method==='eth_getBalance')return '0x20000000000001';
        if(method==='eth_call')return '0x'+(123456789012345678901n).toString(16).padStart(64,'0');
        throw new Error('unexpected RPC');
    }};
};

test('all native/token evidence pinned to the same finalized canonical block hash',async()=>{
    const p=mock();
    const result=await finalizedEthereumBalances({address},p,token);
    assert.deepEqual(result,{network:'ethereum',address,block_number:100,block_hash:hash.slice(2),
        method:'ethereum_finalized_hash',balances:{ETH:'9007199254740993',USDT:'123456789012345678901',USDC:'123456789012345678901'}});
    assert.deepEqual(p.calls[1],['eth_getBlockByNumber',['finalized',false]]);
    for(const [,args] of p.calls.slice(2))assert.deepEqual(args[1],{blockHash:hash,requireCanonical:true});
    assert.equal(p.calls[3][1][0].data,'0x70a08231'+address.slice(2).padStart(64,'0'));
});

test('wrong chain, missing finality and unsupported pinned RPC reject rather than fall back',async()=>{
    for(const overrides of [{eth_chainId:'0x5'},{eth_getBlockByNumber:null},{eth_getBalance:new Error('unsupported EIP-1898')},{eth_call:'0x'}]){
        const p=mock(overrides);
        await assert.rejects(finalizedEthereumBalances({address},p,token));
        assert.equal(p.calls.some(([,args])=>args.includes('latest')||args.includes('pending')),false);
    }
});
test('incorrect token contract and malformed input rejected',async()=>{
    await assert.rejects(finalizedEthereumBalances({address},mock(),()=>address));
    await assert.rejects(finalizedEthereumBalances({address,extra:true},mock(),token));
    await assert.rejects(finalizedEthereumBalances({address:'0x'+'0'.repeat(40)},mock(),token));
});
