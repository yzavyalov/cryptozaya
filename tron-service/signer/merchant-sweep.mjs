import { checkedIntent, exactFields } from '../../scripts/cold-wallet/gateway-intent.mjs';
import { verifyPayment } from '../../resources/js/cold-wallet/payment.mjs';
import { signSweep } from '../../scripts/merchant-sweep/sign.mjs';
import { prepareTron } from './cold-wallet.mjs';
import { broadcastTron } from './cold-wallet-broadcast.mjs';
import { tronPreflight } from './preflight.mjs';
import { checkMerchantTokenCall } from "./merchant-token-preflight.mjs";

export async function checkTronFunds(intent, tron, unsigned) {
    const {units,cap} = checkedIntent(intent,'tron');
    const quote = await tronPreflight(tron,{asset:intent.asset,from:intent.sender,to:intent.recipient,amount:intent.amount});
    const fee = BigInt(quote.fee_units), native = BigInt(quote.native_units);
    if (fee <= 0n || fee > cap || BigInt(quote.asset_units) < units ||
        native < fee + (intent.asset === 'TRX' ? units : 0n)) throw new Error('Sweep funds unavailable.');
    if (intent.asset==='USDT') await checkMerchantTokenCall(tron,unsigned);
}

export function prepareMerchantTron(body, tron, decrypt) {
    return signSweep(body,'tron',intent=>prepareTron(intent,tron),decrypt,
        (intent,prepared)=>checkTronFunds(intent,tron,prepared.unsigned));
}

export async function broadcastMerchantTron(body, tron) {
    exactFields(body,['intent','unsigned','signature','expectedHash']);
    const {intent}=checkedIntent(body.intent,'tron');
    if (verifyPayment(intent,body.unsigned,body.signature).hash !== body.expectedHash) throw new Error('Hash mismatch.');
    await checkTronFunds(intent,tron,body.unsigned);
    return broadcastTron(body,tron);
}
