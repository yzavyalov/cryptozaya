import { sha256 } from 'ethers';
import { checkedIntent, TRON_USDT } from '../../scripts/cold-wallet/gateway-intent.mjs';
import { inspectPayment } from '../../resources/js/cold-wallet/payment.mjs';

const fail=()=>{throw new Error('TRON cold payment preparation rejected.');};

export function blockHeader(block,now=Date.now()) {
    const id=block?.blockID;
    const height=block?.block_header?.raw_data?.number;
    const time=block?.block_header?.raw_data?.timestamp;
    if (typeof id!=='string'||!/^[0-9a-f]{64}$/i.test(id)||
        !Number.isSafeInteger(height)||height<1||
        !Number.isSafeInteger(time)||Math.abs(time-now)>60_000||
        BigInt('0x'+id.slice(0,16))!==BigInt(height)) fail();
    return {
        ref_block_bytes:id.slice(12,16).toLowerCase(),
        ref_block_hash:id.slice(16,32).toLowerCase(),
        timestamp:now,
        expiration:now+120_000
    };
}

// No network inside the builder; the injected header must be independently
// obtained from the configured TRON mainnet full node.
export async function buildTronPayment(body,tronWeb,header,now=Date.now()) {
    const {intent,units,cap}=checkedIntent(body,'tron');
    let tx;
    if (intent.asset==='TRX') {
        tx=await tronWeb.transactionBuilder.sendTrx(intent.recipient,Number(units),intent.sender,{blockHeader:header});
    } else {
        const feeLimit=Number(cap<100_000_000n?cap:100_000_000n);
        const result=await tronWeb.transactionBuilder.triggerSmartContract(
            TRON_USDT,'transfer(address,uint256)',
            {feeLimit,callValue:0,txLocal:true,blockHeader:header},
            [{type:'address',value:intent.recipient},{type:'uint256',value:units.toString()}],
            intent.sender
        );
        if (result?.result?.result!==true) fail();
        tx=result.transaction;
    }
    const raw=tx?.raw_data_hex;
    if(typeof raw!=='string'||!/^([0-9a-f]{2})+$/i.test(raw)||raw.length>8192||
        typeof tx.txID!=='string'||sha256('0x'+raw).slice(2).toLowerCase()!==tx.txID.toLowerCase()||
        tx.signature!==undefined||
        tx.raw_data?.ref_block_bytes!==header.ref_block_bytes||
        tx.raw_data?.ref_block_hash!==header.ref_block_hash||
        tx.raw_data?.timestamp!==header.timestamp||
        tx.raw_data?.expiration!==header.expiration) fail();
    return {unsigned:raw,...inspectPayment(intent,raw,now),hash:tx.txID.toLowerCase()};
}

export async function prepareTron(body,tronWeb) {
    checkedIntent(body,'tron');
    const block=await tronWeb.trx.getCurrentBlock();
    const now=Date.now();
    return buildTronPayment(body,tronWeb,blockHeader(block,now),now);
}
