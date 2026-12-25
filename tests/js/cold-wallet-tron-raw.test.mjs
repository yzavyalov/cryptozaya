import test from 'node:test';
import assert from 'node:assert/strict';
import {decodeTronRaw, tronEnvelope} from '../../resources/js/cold-wallet/tron-raw.mjs';

import {fixture, senderHex, recipientHex, contractHex, NOW, bytes, integer} from './cold-wallet-payment-fixtures.mjs';
test('TRX raw bytes decode exact fields',()=>{
    assert.deepEqual(decodeTronRaw(fixture()),{asset:'TRX',sender:senderHex,recipient:recipientHex,
        units:1234567n,timestamp:NOW,expires:NOW+60000,feeLimit:0n});
});
test('TRC20 raw bytes decode exact fields',()=>{
    assert.deepEqual(decodeTronRaw(fixture({asset:'USDT'})),{asset:'USDT',sender:senderHex,
        recipient:recipientHex,contract:contractHex,units:1234567n,timestamp:NOW,expires:NOW+60000,feeLimit:100000000n});
});
test('reject second contract, memo, permission and nonzero call value',()=>{
    for(const raw of [
        fixture({extraRaw:bytes(11,Buffer.from([1]))}),
        fixture({extraRaw:bytes(10,Buffer.from('memo'))}),
        fixture({extraContract:integer(5,2)}),
        fixture({asset:'USDT',extraCall:integer(3,1)}),
        fixture({asset:'USDT',extraCall:integer(5,1)}),
    ]) assert.throws(()=>decodeTronRaw(raw));
});
test('reject duplicate amount, malformed bytes and truncated data',()=>{
    for(const raw of [fixture({extraCall:integer(3,1)}),'80','xyz',fixture().slice(0,-2)])
        assert.throws(()=>decodeTronRaw(raw));
});
test('reject noncanonical varint, unknown field and overlong length',()=>{
    for(const raw of ['8a0002abcd'+fixture().slice(8),'0affffffffffffffffffffff02',fixture()+'980101'])
        assert.throws(()=>decodeTronRaw(raw));
});
test('envelope embeds exact original bytes and signature',()=>{
    const raw=fixture(), sig='ab'.repeat(64)+'01';
    const expected=Buffer.concat([bytes(1,Buffer.from(raw,'hex')),bytes(2,Buffer.from(sig,'hex'))]).toString('hex');
    assert.equal(tronEnvelope(raw,sig),expected);
    assert.throws(()=>tronEnvelope(raw,'ab'.repeat(64)+'02'));
});
