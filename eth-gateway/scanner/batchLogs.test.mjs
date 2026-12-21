import test from 'node:test';
import assert from 'node:assert/strict';
import {fetchBatchLogs} from './batchLogs.mjs';
import {scanBlock} from './finalizedScan.mjs';
const wallet = '0x'+'1'.repeat(40), token = '0x'+'2'.repeat(40);
const opts = {start: 10,end: 12,wallets:new Set([wallet]),tokens:new Map([[token,'USDT']])};
function log(filter, n=10) { return {blockNumber:n,index:1,removed:false,address:token,topics:[filter.topics[0],'0x'+'0'.repeat(64),filter.topics[2][0]]}; }
test('range and recipient filter, empty blocks retained', async()=>{
 let calls=0; const result=await fetchBatchLogs({...opts,provider:{async getLogs(f){calls++;assert.equal(f.fromBlock,10);assert.equal(f.toBlock,12);assert.equal(f.topics[1],null);assert.equal(f.topics[2][0],'0x'+wallet.slice(2).padStart(64,'0'));return [log(f,11)];}}});
 assert.equal(calls,1);assert.equal(result.get(11).length,1);assert.deepEqual(result.get(10),[]);
});
test('empty wallets skip RPC',async()=>{const r=await fetchBatchLogs({...opts,wallets:new Set(),provider:{getLogs(){throw Error('unexpected');}}});assert.equal(r.size,3);});
test('explicit size error splits range',async()=>{let calls=0;const r=await fetchBatchLogs({...opts,provider:{async getLogs(f){calls++;if(f.fromBlock!==f.toBlock)throw Object.assign(Error('block range too large'),{code:-32005});return [log(f,f.fromBlock)];}}});assert.equal(calls,5);assert.equal(r.get(12).length,1);});
test('quota error does not split',async()=>{let calls=0;await assert.rejects(fetchBatchLogs({...opts,provider:{async getLogs(){calls++;throw Object.assign(Error('quota exceeded'),{code:-32005});}}}),/quota/);assert.equal(calls,1);});
test('outside range rejected',async()=>{await assert.rejects(fetchBatchLogs({...opts,provider:{async getLogs(f){return [log(f,13)];}}}),/Invalid transfer log/);});
test('duplicate rejected',async()=>{await assert.rejects(fetchBatchLogs({...opts,provider:{async getLogs(f){return [log(f),log(f)];}}}),/Duplicate/);});
test('recipient chunks',async()=>{let calls=0;const wallets=new Set(Array.from({length:101},(_,i)=>'0x'+i.toString(16).padStart(40,'0')));await fetchBatchLogs({...opts,wallets,provider:{async getLogs(f){calls++;assert.ok(f.topics[2].length<=100);return [];}}});assert.equal(calls,2);});
test('prefetched logs skip block getLogs; bad block hash prevents commit',async()=>{const h='0x'+'a'.repeat(64);let committed=false;const provider={async getBlock(){return {number:10,hash:h,parentHash:h,transactions:[],prefetchedTransactions:[]};},async getLogs(){throw Error('unexpected');}};const args={provider,number:10,previousHash:h,wallets:opts.wallets,tokens:opts.tokens,deliver:async()=>{},commit:async()=>{committed=true;}};await scanBlock({...args,prefetchedLogs:[]});assert.equal(committed,true);committed=false;await assert.rejects(scanBlock({...args,prefetchedLogs:[{blockHash:'0x'+'b'.repeat(64),removed:false}]}));assert.equal(committed,false);});
