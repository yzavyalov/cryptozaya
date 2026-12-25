import { Transaction } from 'ethers';
import { checkedIntent,exactFields } from '../../../scripts/cold-wallet/gateway-intent.mjs';
import { verifyPayment } from '../../../resources/js/cold-wallet/payment.mjs';

// No automatic retry. Called only after Laravel has committed a journal claim.
export async function broadcastEthereum(body,provider) {
    exactFields(body,['intent','unsigned','signature','expectedHash']);
    const {intent}=checkedIntent(body.intent,'ethereum');
    const verified=verifyPayment(intent,body.unsigned,body.signature);
    if(verified.hash!==body.expectedHash) throw new Error('Hash mismatch.');
    const tx=Transaction.from(verified.serialized);
    if((await provider.getNetwork()).chainId!==1n ||
        await provider.getTransactionCount(intent.sender,'pending')!==tx.nonce)
        throw new Error('Network or nonce changed.');
    // Direct RPC, no local retry or replacement transaction.
    const hash=await provider.send('eth_sendRawTransaction',[verified.serialized]);
    if(typeof hash!=='string'||hash.toLowerCase()!==verified.hash) throw new Error('Uncertain broadcast.');
    return {hash:verified.hash,status:'submitted'};
}
