import fs from 'node:fs';
import { randomBytes } from 'node:crypto';
const hash = v => typeof v === 'string' && /^0x[0-9a-f]{64}$/i.test(v);
const address = v => typeof v === 'string' && /^0x[0-9a-f]{40}$/i.test(v);
const topic = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';
export function amount(v,d) {
    if(typeof v !== 'bigint' || v<0n) throw Error('Invalid amount');
    const s=v.toString().padStart(d+1,'0');
    return s.slice(0,-d)+'.'+s.slice(-d);
}
export function loadCursor(file,start) {
    if(!fs.existsSync(file)) {
        if(!Number.isSafeInteger(start)||start<1) throw Error('Explicit start block required');
        return {lastBlock:start-1,blockHash:null};
    }
    const s=JSON.parse(fs.readFileSync(file,'utf8'));
    if(s.version!==1||s.chainId!==1||!Number.isSafeInteger(s.lastBlock)||s.lastBlock<1||!hash(s.blockHash)) throw Error('Invalid cursor');
    return s;
}
export function saveCursor(file,block) {
    const tmp=file+'.'+randomBytes(8).toString('hex')+'.tmp';
    try {const fd=fs.openSync(tmp,'wx',0o600);try {fs.writeFileSync(fd,JSON.stringify({version:1,chainId:1,lastBlock:block.number,blockHash:block.hash}));fs.fsyncSync(fd);}finally{fs.closeSync(fd);}fs.renameSync(tmp,file);}finally{if(fs.existsSync(tmp))fs.unlinkSync(tmp);}
}
export async function scanBlock({provider,number,previousHash,wallets,tokens,deliver,commit}) {
    const block=await provider.getBlock(number,true);
    if(!block||block.number!==number||!hash(block.hash)||(previousHash&&block.parentHash!==previousHash)) throw Error('Block continuity failure');
    const events=[];
    for(const tx of block.prefetchedTransactions) {
        if(!tx.to||!wallets.has(tx.to.toLowerCase())||tx.value===0n) continue;
        const r=await provider.getTransactionReceipt(tx.hash);
        if(!r||r.blockHash!==block.hash||r.hash!==tx.hash||![0,1].includes(r.status)) throw Error('Receipt unavailable');
        if(r.status===1) events.push({txid:tx.hash,type:'ETH',from:tx.from,to:tx.to,amount:amount(tx.value,18),event_index:0,token_address:null,block:number,block_hash:block.hash});
    }
    const logs=await provider.getLogs({blockHash:block.hash,address:[...tokens.keys()],topics:[topic]});
    for(const l of logs) {
        if(l.removed||l.blockHash!==block.hash||l.blockNumber!==number||!hash(l.transactionHash)||!Number.isSafeInteger(l.index)||l.index<0||l.index>2147483647||!address(l.address)||!tokens.has(l.address.toLowerCase())||l.topics.length!==3||l.topics[0]!==topic||!/^0x0{24}[0-9a-f]{40}$/i.test(l.topics[1])||!/^0x0{24}[0-9a-f]{40}$/i.test(l.topics[2])||!hash(l.data)) throw Error('Invalid transfer log');
        const to='0x'+l.topics[2].slice(-40).toLowerCase();
        if(!wallets.has(to)||BigInt(l.data)===0n) continue;
        const r=await provider.getTransactionReceipt(l.transactionHash);
        if(!r||r.hash!==l.transactionHash||r.blockHash!==block.hash||r.status!==1||!r.logs.some(x=>x.index===l.index&&x.address===l.address&&x.data===l.data&&JSON.stringify(x.topics)===JSON.stringify(l.topics))) throw Error('Log receipt mismatch');
        events.push({txid:l.transactionHash,type:tokens.get(l.address.toLowerCase()),from:'0x'+l.topics[1].slice(-40),to,amount:amount(BigInt(l.data),6),event_index:l.index,token_address:l.address,block:number,block_hash:block.hash});
    }
    for(const event of events) await deliver(event);
    await commit(block);
}
