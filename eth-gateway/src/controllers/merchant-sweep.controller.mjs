import { prepareMerchantEthereum, broadcastMerchantEthereum } from '../services/merchant-sweep.mjs';
import { getProvider } from '../lib/provider.mjs';
import { getTokenConfig } from '../../shared/tokens.mjs';
import { decryptPrivateKeySafe } from '../lib/crypto.mjs';
import { verifyRequest } from '../../../scripts/cold-wallet/gateway-intent.mjs';

export async function merchantSweepRoutes(app) {
    const token = asset => getTokenConfig(asset).address;
    const route = (handler, broadcast=false) => async (request,reply) => {
        reply.header('Cache-Control','no-store');
        if (process.env.MERCHANT_SWEEP_GATEWAY_SIGN_ENABLED !== '1' ||
            (broadcast && process.env.MERCHANT_SWEEP_GATEWAY_BROADCAST_ENABLED !== '1'))
            return reply.code(404).send({ok:false,error:'Merchant sweep disabled.'});
        try {
            return {ok:true,data:await handler(request.body)};
        } catch {
            return reply.code(422).send({ok:false,error:'Merchant sweep request rejected.'});
        }
    };
    app.post('/merchant-sweep/sign',{bodyLimit:32768},route(body=>prepareMerchantEthereum(body,getProvider(),token,decryptPrivateKeySafe)));
    app.post('/merchant-sweep/verify',{bodyLimit:32768},route(body=>verifyRequest(body,'ethereum')));
    app.post('/merchant-sweep/broadcast',{bodyLimit:32768},route(body=>broadcastMerchantEthereum(body,getProvider(),token),true));
}
