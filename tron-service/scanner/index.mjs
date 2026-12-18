import dotenv from 'dotenv';
import fs from 'node:fs';
import {fileURLToPath} from 'node:url';
import {signedHeaders} from '../shared/internalHmac.mjs';
import {loadCursor,saveCursor,scanBlock,validAddress} from './solidScan.mjs';
dotenv.config({path:fileURLToPath(new URL('../../.env',import.meta.url))});
const {APP_URL,TRON_WEBHOOK_SECRET,TRON_GRID_KEY,TRON_SCAN_START_BLOCK}=process.env;
if(!APP_URL||!TRON_WEBHOOK_SECRET||TRON_WEBHOOK_SECRET.length<64||!TRON_GRID_KEY)throw Error('Missing scanner configuration');
const base=new URL(APP_URL);if(base.protocol!=='https:'&&!(base.protocol==='http:'&&['localhost','127.0.0.1'].includes(base.hostname)))throw Error('HTTPS required');
const file=fileURLToPath(new URL('../scanner_state_v2.json',import.meta.url));
const lock=file+'.lock';const fd=fs.openSync(lock,'wx',0o600);fs.writeFileSync(fd,String(process.pid));fs.closeSync(fd);process.on('exit',()=>fs.unlinkSync(lock));for(const s of ['SIGINT','SIGTERM'])process.on(s,()=>process.exit(0));
async function request(url,method,headers,payload){const r=await fetch(url,{method,headers:{Accept:'application/json','Content-Type':'application/json',...headers},...(payload!==undefined?{body:payload}:{}),redirect:'error',signal:AbortSignal.timeout(20000)});if(!r.ok)throw Error('HTTP '+r.status);return r.json();}
async function rpc(endpoint,data={}){return request('https://api.trongrid.io/walletsolidity/'+endpoint,'POST',{'TRON-PRO-API-KEY':TRON_GRID_KEY},JSON.stringify(data));}
async function internal(method,route,data){const url=new URL(route,base);const body=data===undefined?'':JSON.stringify(data);return request(url,method,signedHeaders(TRON_WEBHOOK_SECRET,method,url,body),data===undefined?undefined:body);}
async function tick(){const list=await internal('GET','/api/internal/tron-wallets');if(!Array.isArray(list)||!list.every(validAddress))throw Error('Invalid wallet list');const wallets=new Set(list);let cursor=loadCursor(file,Number(TRON_SCAN_START_BLOCK));const head=await rpc('getnowblock');const n=head?.block_header?.raw_data?.number;if(!Number.isSafeInteger(n)||n<cursor.lastBlock)throw Error('Solid head unavailable');if(cursor.blockHash&&(await rpc('getblockbynum',{num:cursor.lastBlock})).blockID!==cursor.blockHash)throw Error('Cursor mismatch');const end=Math.min(n,cursor.lastBlock+20);for(let i=cursor.lastBlock+1;i<=end;i++){const block=await rpc('getblockbynum',{num:i});await scanBlock({block,number:i,previousHash:cursor.blockHash,wallets,getInfo:id=>rpc('gettransactioninfobyid',{value:id}),deliver:async e=>{const r=await internal('POST','/api/crypto/tron-webhook',e);if(r?.ok!==true||!r.event_id)throw Error('Observation not acknowledged');},commit:async c=>{saveCursor(file,c);cursor=c;}});}console.info(`TRON cursor=${cursor.lastBlock} head=${n} lag=${n-cursor.lastBlock}`);return n-cursor.lastBlock;}
while(true){let delay=3000;try{if(await tick()>0)delay=250;}catch(e){console.error('TRON scanner paused; cursor retained',e?.name||'Error');}await new Promise(r=>setTimeout(r,delay));}
