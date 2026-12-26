import fs from 'node:fs';
import {createHash,randomBytes} from 'node:crypto';
const alphabet='123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
const sha=b=>createHash('sha256').update(b).digest();
export const USDT='TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
export const TOPIC='ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';
const hash=v=>typeof v==='string'&&/^[a-f0-9]{64}$/i.test(v);
export function address(hex){if(typeof hex!=='string'||!/^41[0-9a-f]{40}$/i.test(hex))throw Error('Invalid TRON address');const b=Buffer.from(hex,'hex');let n=BigInt('0x'+Buffer.concat([b,sha(sha(b)).subarray(0,4)]).toString('hex'));let s='';while(n){s=alphabet[Number(n%58n)]+s;n/=58n;}return s;}
export function validAddress(s){if(typeof s!=='string'||s.length!==34)return false;let n=0n;for(const c of s){const i=alphabet.indexOf(c);if(i<0)return false;n=n*58n+BigInt(i);}const h=n.toString(16);return h.length===50&&/^41/.test(h)&&address(h.slice(0,42))===s;}
export function amount(n){if(typeof n!=='bigint'||n<0n)throw Error('Invalid amount');const s=n.toString().padStart(7,'0');return s.slice(0,-6)+'.'+s.slice(-6);}
export function loadCursor(file,start){if(!fs.existsSync(file)){if(!Number.isSafeInteger(start)||start<1)throw Error('Explicit start required');return {lastBlock:start-1,blockHash:null};}const c=JSON.parse(fs.readFileSync(file,'utf8'));if(c.version!==1||c.network!=='tron-mainnet'||!Number.isSafeInteger(c.lastBlock)||c.lastBlock<1||!hash(c.blockHash))throw Error('Invalid cursor');return c;}
export function saveCursor(file,c){const tmp=file+'.'+randomBytes(8).toString('hex')+'.tmp';try{const fd=fs.openSync(tmp,'wx',0o600);try{fs.writeFileSync(fd,JSON.stringify({version:1,network:'tron-mainnet',...c}));fs.fsyncSync(fd);}finally{fs.closeSync(fd);}fs.renameSync(tmp,file);}finally{if(fs.existsSync(tmp))fs.unlinkSync(tmp);}}
export async function scanBlock({block,number,previousHash,wallets,getInfo,deliver,commit,candidateTxIds=null}){
 const header=block?.block_header?.raw_data;if(header?.number!==number||!hash(block.blockID)||!hash(header.parentHash)||(previousHash&&header.parentHash!==previousHash))throw Error('Block continuity failure');
 const txs=block.transactions??[];if(!Array.isArray(txs))throw Error('Invalid transactions');const seen=new Set();const events=[];
 for(const tx of txs){if(!hash(tx.txID)||seen.has(tx.txID)||!Array.isArray(tx.ret)||!Array.isArray(tx.raw_data?.contract))throw Error('Invalid transaction');seen.add(tx.txID);const contracts=tx.raw_data.contract;if(tx.ret.length!==1||contracts.length!==1)throw Error('Unsupported transaction shape');if(typeof tx.ret[0].contractRet!=='string')throw Error('Missing execution status');if(tx.ret[0].contractRet!=='SUCCESS')continue;
 const c=contracts[0],v=c.parameter?.value;const common={txid:tx.txID,block:number,block_hash:block.blockID};
 if(c.type==='TransferContract'){const to=address(v?.to_address);if(!wallets.has(to))continue;const from=address(v?.owner_address);if(!Number.isSafeInteger(v.amount)||v.amount<0)throw Error('Unsafe native amount');if(v.amount===0)continue;const info=await getInfo(tx.txID);checkInfo(info,tx.txID,number);if(info.result==='FAILED')throw Error('Receipt mismatch');events.push({...common,type:'TRX',from,to,amount:amount(BigInt(v.amount)),event_index:0,token_address:null});}
 else if(['TriggerSmartContract','CreateSmartContract'].includes(c.type)){if(candidateTxIds!==null&&!candidateTxIds.has(tx.txID.toLowerCase()))continue;const info=await getInfo(tx.txID);checkInfo(info,tx.txID,number);if(info.receipt?.result!=='SUCCESS'||info.result==='FAILED')throw Error('Receipt mismatch');const logs=info.log??[];if(!Array.isArray(logs))throw Error('Invalid logs');for(const [i,l] of logs.entries()){if(typeof l.address!=='string'||! /^[0-9a-f]{40}$/i.test(l.address))throw Error('Invalid log address');if(address('41'+l.address)!==USDT||l.topics?.[0]?.toLowerCase()!==TOPIC)continue;if(!Array.isArray(l.topics)||l.topics.length!==3||!/^0{24}[0-9a-f]{40}$/i.test(l.topics[1])||!/^0{24}[0-9a-f]{40}$/i.test(l.topics[2])||!hash(l.data))throw Error('Invalid transfer log');const to=address('41'+l.topics[2].slice(-40));if(!wallets.has(to)||BigInt('0x'+l.data)===0n)continue;events.push({...common,type:'USDT',from:address('41'+l.topics[1].slice(-40)),to,amount:amount(BigInt('0x'+l.data)),event_index:i,token_address:USDT});}}
 }
 for(const e of events)await deliver(e);await commit({lastBlock:number,blockHash:block.blockID});
}
function checkInfo(info,id,number){if(info?.id!==id||info.blockNumber!==number)throw Error('Receipt unavailable');}
