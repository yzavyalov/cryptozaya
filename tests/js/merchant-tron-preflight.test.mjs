import test from 'node:test';
import assert from 'node:assert/strict';
import { exactTokenBalance,tronPreflight } from '../../tron-service/signer/preflight.mjs';
import { checkMerchantTokenCall } from '../../tron-service/signer/merchant-token-preflight.mjs';
import { fixture,senderHex,recipientHex,contractHex } from './cold-wallet-payment-fixtures.mjs';

const args={asset:'USDT',from:'sender',to:'recipient',amount:'1.000001'};
const params=[{key:'getTransactionFee',value:1000},
    {key:'getCreateNewAccountFeeInSystemContract',value:1000000},
    {key:'getCreateAccountFee',value:100000}];
const tron=(value=123456789012345678901n,chain=params)=>({
    isAddress:()=>true,trx:{getBalance:async()=>200000000,getChainParameters:async()=>chain},
    contract:async()=>({balanceOf:()=>({call:async()=>value})})
});

test('TRON token and native balance quotes preserve exact minimal units',async()=>{
    assert.deepEqual(await tronPreflight(tron(),args),{
        asset_units:'123456789012345678901',native_units:'200000000',fee_units:'101024000'});
    assert.deepEqual(await tronPreflight(tron(),{...args,asset:'TRX'}),{
        asset_units:'200000000',native_units:'200000000',fee_units:'2124000'});
    assert.equal(exactTokenBalance('00012'),'12');
    assert.equal(exactTokenBalance(0n),'0');
});

test('unsafe floating point, malformed balances and conflicting chain parameters fail closed',async()=>{
    for(const value of [Number.MAX_SAFE_INTEGER+1,-1,1.1,NaN,null,[],true,'-1','1e9','0x1','9'.repeat(79)]) {
        await assert.rejects(tronPreflight(tron(value),args));
    }
    for(const chain of [[],[...params,{key:'getTransactionFee',value:1}],[{key:'getTransactionFee',value:'1000'}]]) {
        await assert.rejects(tronPreflight(tron(123n,chain),args));
    }
});

test('TRC20 simulation uses exact signed calldata and read-only endpoint',async()=>{
    const unsigned=fixture({asset:'USDT',units:1000001n});
    let calls=0;
    const rpc={fullNode:{request:async(path,payload,method)=>{
        calls++;
        assert.equal(path,'wallet/triggerconstantcontract');assert.equal(method,'post');
        assert.deepEqual(payload,{owner_address:senderHex,contract_address:contractHex,
            function_selector:'transfer(address,uint256)',parameter:recipientHex.slice(2).padStart(64,'0')+
            (1000001n).toString(16).padStart(64,'0'),visible:false});
        return {result:{result:true},constant_result:['0'.repeat(63)+'1']};
    }}};
    await checkMerchantTokenCall(rpc,unsigned);assert.equal(calls,1);
});

test('revert, false, malformed and unavailable token simulation all reject',async()=>{
    const unsigned=fixture({asset:'USDT'});
    for(const reply of [null,{}, {result:{result:false},constant_result:['']},
        {result:{result:true},constant_result:[]},{result:{result:true},constant_result:['0'.repeat(64)]},
        {result:{result:true},constant_result:['01']},{result:{result:true},constant_result:['','']}]) {
        await assert.rejects(checkMerchantTokenCall({fullNode:{request:async()=>reply}},unsigned));
    }
    await assert.rejects(checkMerchantTokenCall({fullNode:{request:async()=>{throw Error('offline');}}},unsigned));
    await checkMerchantTokenCall({fullNode:{request:async()=>({result:{result:true},constant_result:['']})}},unsigned);
});

test('merchant TRC20 fee limit must cover configured energy allowance; native input cannot be simulated as token',async()=>{
    const rpc={fullNode:{request:async()=>{assert.fail('unexpected RPC');}}};
    await assert.rejects(checkMerchantTokenCall(rpc,fixture({asset:'USDT',fee:1n})));
    await assert.rejects(checkMerchantTokenCall(rpc,fixture({asset:'TRX'})));
});
