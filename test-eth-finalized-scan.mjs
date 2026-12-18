import assert from 'node:assert/strict';
import {scanBlock,amount,loadCursor,saveCursor} from './eth-gateway/scanner/finalizedScan.mjs';
import fs from 'node:fs';import os from 'node:os';import path from 'node:path';
const h='0x'+'1'.repeat(64), p='0x'+'2'.repeat(64), a='0x'+'3'.repeat(40), b='0x'+'4'.repeat(40);
const block={number:5,hash:h,parentHash:p,prefetchedTransactions:[{hash:p,from:a,to:b,value:1n}]};
let committed=0, delivered=0;
const args={provider:{getBlock:async()=>block,getTransactionReceipt:async()=>({hash:p,blockHash:h,status:1}),getLogs:async()=>[]},number:5,previousHash:p,wallets:new Set([b]),tokens:new Map([[a,'USDT']]),deliver:async e=>{assert.equal(e.amount,'0.000000000000000001');delivered++;},commit:async()=>{committed++;}};
await scanBlock(args);assert.equal(committed,1);assert.equal(delivered,1);
await assert.rejects(scanBlock({...args,deliver:async()=>{throw Error('HTTP failure')}}));assert.equal(committed,1);
await assert.rejects(scanBlock({...args,previousHash:h}));assert.equal(committed,1);
await assert.rejects(scanBlock({...args,provider:{...args.provider,getTransactionReceipt:async()=>null}}));assert.equal(committed,1);
const dir=fs.mkdtempSync(path.join(os.tmpdir(),'cz-'));try{const file=path.join(dir,'state');assert.throws(()=>loadCursor(file,0));assert.equal(loadCursor(file,5).lastBlock,4);saveCursor(file,block);assert.equal(loadCursor(file).blockHash,h);fs.writeFileSync(file,'broken');assert.throws(()=>loadCursor(file));}finally{fs.rmSync(dir,{recursive:true,force:true});}
assert.equal(amount(1234567n,6),'1.234567');console.log('PASS: native precision, acknowledgement, continuity, missing receipt, explicit start, cursor persistence, corrupt cursor');
