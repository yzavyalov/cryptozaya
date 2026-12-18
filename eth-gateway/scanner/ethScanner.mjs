import dotenv from 'dotenv';
import { JsonRpcProvider } from 'ethers';
import path from 'node:path';
import fs from 'node:fs';
import { signedHeaders } from '../shared/internalHmac.mjs';
import { loadCursor,saveCursor,scanBlock } from './finalizedScan.mjs';
dotenv.config();
const {ETH_RPC_URL,APP_URL,ETH_WEBHOOK_SECRET,ETH_SCAN_START_BLOCK}=process.env;
if(!ETH_RPC_URL||!APP_URL||!ETH_WEBHOOK_SECRET||ETH_WEBHOOK_SECRET.length<64) throw Error('Missing scanner configuration');
const base=new URL(APP_URL);
if(base.protocol!=='https:'&&!(base.protocol==='http:'&&['localhost','127.0.0.1'].includes(base.hostname))) throw Error('HTTPS required');
const tokens=new Map();
for(const asset of ['USDT','USDC']) {const a=process.env[`ETH_${asset}_CONTRACT`];if(!/^0x[0-9a-f]{40}$/i.test(a||'')||tokens.has(a.toLowerCase()))throw Error('Invalid token configuration');tokens.set(a.toLowerCase(),asset);}
const provider=new JsonRpcProvider(ETH_RPC_URL);
const file=path.resolve('scanner_state_v2.json');
const lock=file+'.lock';
const fd=fs.openSync(lock,'wx',0o600);fs.writeFileSync(fd,String(process.pid));fs.closeSync(fd);
process.on('exit',()=>fs.unlinkSync(lock));
for(const signal of ['SIGINT','SIGTERM'])process.on(signal,()=>process.exit(0));
async function request(method,route,payload){const url=new URL(route,base);const body=payload?JSON.stringify(payload):'';const response=await fetch(url,{method,headers:{...signedHeaders(ETH_WEBHOOK_SECRET,method,url,body),Accept:'application/json','Content-Type':'application/json'},...(payload?{body}:{}),redirect:'error',signal:AbortSignal.timeout(20000)});if(!response.ok)throw Error('Internal HTTP '+response.status);return response.json();}
async function tick(){
 if(await provider.send('eth_chainId',[])!=='0x1')throw Error('Wrong chain');
 const list=await request('GET','/api/internal/eth-wallets');
 if(!Array.isArray(list)||list.some(a=>typeof a!=='string'||!/^0x[0-9a-f]{40}$/i.test(a)))throw Error('Invalid wallet list');
 const wallets=new Set(list.map(a=>a.toLowerCase()));
 let cursor=loadCursor(file,Number(ETH_SCAN_START_BLOCK));
 const head=await provider.getBlock('finalized');
 if(!head||head.number<cursor.lastBlock)throw Error('Finalized head unavailable');
 if(cursor.blockHash&&(await provider.getBlock(cursor.lastBlock))?.hash!==cursor.blockHash)throw Error('Cursor block mismatch');
 const end=Math.min(head.number,cursor.lastBlock+50);
 for(let n=cursor.lastBlock+1;n<=end;n++){
 await scanBlock({provider,number:n,previousHash:cursor.blockHash,wallets,tokens,deliver:async event=>{const r=await request('POST','/api/crypto/eth-webhook',event);if(r?.ok!==true||!r.event_id)throw Error('Observation not acknowledged');},commit:async block=>{saveCursor(file,block);cursor={lastBlock:block.number,blockHash:block.hash};}});
 }
 console.info(`ETH cursor=${cursor.lastBlock} head=${head.number} lag=${head.number-cursor.lastBlock}`);return head.number-cursor.lastBlock;
}
while(true){let delay=30000;try{if(await tick()>0)delay=250;}catch(e){console.error('Scanner paused; cursor retained',e?.code||e?.name||'Error');}await new Promise(r=>setTimeout(r,delay));}
