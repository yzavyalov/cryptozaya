import { checkedIntent,exactFields } from '../../scripts/cold-wallet/gateway-intent.mjs';
import { verifyPayment } from '../../resources/js/cold-wallet/payment.mjs';

export async function broadcastTron(body,tronWeb,now=Date.now()) {
    exactFields(body,['intent','unsigned','signature','expectedHash']);
    const {intent}=checkedIntent(body.intent,'tron');
    const verified=verifyPayment(intent,body.unsigned,body.signature,now);
    if(verified.hash!==body.expectedHash) throw new Error('Hash mismatch.');
    // TronWeb's canonical raw-data serialization begins with the TAPOS reference.
    const ref=/^0a02([0-9a-f]{4})2208([0-9a-f]{16})/i.exec(body.unsigned);
    if(!ref) throw new Error('Reference block unavailable.');
    const tip=await tronWeb.trx.getCurrentBlock();
    const height=tip?.block_header?.raw_data?.number;
    const time=tip?.block_header?.raw_data?.timestamp;
    if(!Number.isSafeInteger(height)||height<1||!Number.isSafeInteger(time)||
        Math.abs(time-now)>60000) throw new Error('Stale full node.');
    const offset=(height%65536-parseInt(ref[1],16)+65536)%65536;
    if(offset>100||height-offset<1) throw new Error('Reference block expired.');
    const block=offset===0?tip:await tronWeb.trx.getBlockByNumber(height-offset);
    const id=block?.blockID;
    if(typeof id!=='string'||! /^[0-9a-f]{64}$/i.test(id)||
        BigInt('0x'+id.slice(0,16))!==BigInt(height-offset)||
        id.slice(16,32).toLowerCase()!==ref[2].toLowerCase())
        throw new Error('Reference block mismatch.');
    // Recheck expiration just before network submission.
    verifyPayment(intent,body.unsigned,body.signature,Date.now());
    const reply=await tronWeb.fullNode.request('wallet/broadcasthex',{transaction:verified.serialized},'post');
    if(reply?.result!==true||typeof reply.txid!=='string'||reply.txid.toLowerCase()!==verified.hash)
        throw new Error('Uncertain broadcast.');
    return {hash:verified.hash,status:'submitted'};
}
