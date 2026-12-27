// Shared strict intent validator. Only signs; never has access to a broadcaster.
import { checkedIntent, exactFields } from '../cold-wallet/gateway-intent.mjs';
import { signPayment, verifyPayment } from '../../resources/js/cold-wallet/payment.mjs';

export async function signSweep(body, network, prepare, decrypt, checkFunds) {
    exactFields(body, ['intent', 'encrypted_private_key']);
    const { intent } = checkedIntent(body.intent, network);
    if (intent.sender === intent.recipient) throw new Error('Invalid sweep.');
    const prepared = await prepare(intent);
    await checkFunds(intent, prepared);
    const key = decrypt(body.encrypted_private_key);
    if (typeof key !== 'string') throw new Error('Invalid key.');
    const unsigned = prepared.unsigned;
    const signature = signPayment(intent, unsigned, key.startsWith('0x') ? key : '0x'+key);
    const { hash } = verifyPayment(intent, unsigned, signature);
    return { unsigned, signature, hash };
}
