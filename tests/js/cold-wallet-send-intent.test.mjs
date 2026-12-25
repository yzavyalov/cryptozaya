import test from 'node:test';
import assert from 'node:assert/strict';
import {Wallet,Transaction,parseUnits} from 'ethers';
import {makeIntent,reviewQuote,withFeeCap,reviewPrepared} from '../../resources/js/cold-wallet/send-intent.mjs';
const a=Wallet.createRandom(),b=Wallet.createRandom(),other=Wallet.createRandom();
const intent=makeIntent('ethereum',a.address,'ETH',b.address,'1');
const quoteData={intent:{...intent,sender:a.address.toLowerCase(),recipient:b.address.toLowerCase()},
    quote:{asset:'ETH',native:'ETH',amount_units:'1000000000000000000',asset_units:'5000000000000000000',
        native_units:'5000000000000000000',fee_units:'420000000000000',sufficient:true}};
const quote=reviewQuote(intent,quoteData);
const confirmed=withFeeCap(intent,quote,'0.00042');
const unsigned=Transaction.from({type:2,chainId:1,nonce:5,to:b.address,value:parseUnits('1',18),
    data:'0x',gasLimit:21000n,maxFeePerGas:20000000000n,maxPriorityFeePerGas:1000000000n,accessList:[]}).unsignedSerialized;
const now=Date.now();
const prepared={intent:{...confirmed},unsigned,operation_id:'b64dee7d-490d-4c54-9f31-05c3ecc9e301',
    expires_at:Math.floor(now/1000)+80,feeUnits:'420000000000000'};
test('review independent intent and exact prepared ETH bytes',()=>{
    assert.equal(reviewPrepared(confirmed,prepared,now).inspected.feeUnits,'420000000000000');
    assert.equal(confirmed.recipient,b.address);
});
test('reject modified server quote intent',()=>{
    assert.throws(()=>reviewQuote(intent,{...quoteData,intent:{...intent,recipient:other.address}}));
    assert.throws(()=>reviewQuote(intent,{...quoteData,intent:{...intent,amount:'2'}}));
});
test('reject inconsistent quote sufficiency and amount',()=>{
    assert.throws(()=>reviewQuote(intent,{...quoteData,quote:{...quoteData.quote,sufficient:false}}));
    assert.throws(()=>reviewQuote(intent,{...quoteData,quote:{...quoteData.quote,amount_units:'2'}}));
});
test('reject fee cap below quote or beyond balance',()=>{
    assert.throws(()=>withFeeCap(intent,quote,'0.00001'));
    assert.throws(()=>withFeeCap(intent,quote,'5'));
});
test('reject server changes to confirmed intent or fee',()=>{
    for(const altered of [
        {...prepared,intent:{...confirmed,recipient:other.address}},
        {...prepared,intent:{...confirmed,maxFeeUnits:'500000000000000'}},
        {...prepared,feeUnits:'1'},
    ])assert.throws(()=>reviewPrepared(confirmed,altered,now));
});
test('reject transaction bytes with different recipient',()=>{
    const tx=Transaction.from(unsigned);
    tx.to=other.address;
    assert.throws(()=>reviewPrepared(confirmed,{...prepared,unsigned:tx.unsignedSerialized},now));
});
test('reject expired or implausibly long ticket',()=>{
    assert.throws(()=>reviewPrepared(confirmed,{...prepared,expires_at:Math.floor(now/1000)-1},now));
    assert.throws(()=>reviewPrepared(confirmed,{...prepared,expires_at:Math.floor(now/1000)+1000},now));
});
