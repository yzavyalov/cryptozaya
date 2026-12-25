import { prepareEthereum } from '../services/cold-wallet.service.mjs';
import { broadcastEthereum } from '../services/cold-wallet-broadcast.mjs';
import { ownershipResponse } from '../../../scripts/cold-wallet/ownership-request.mjs';
import { verifyRequest } from '../../../scripts/cold-wallet/gateway-intent.mjs';
import { getProvider } from '../lib/provider.mjs';
import { getTokenConfig } from '../../shared/tokens.mjs';

export async function coldWalletRoutes(app) {
    app.post('/cold-wallet/ownership', { bodyLimit: 16384 }, async (request, reply) => {
        reply.header('Cache-Control', 'no-store');
        const result = ownershipResponse(request.body, 'ethereum', process.env.COLD_WALLET_OWNERSHIP_ENABLED);
        return reply.code(result.status).send(result.body);
    });
    const route = (handler) => async (request,reply) => {
        reply.header('Cache-Control','no-store');
        if (process.env.COLD_WALLET_PREPARE_ENABLED!=='1') {
            return reply.code(404).send({ok:false,error:'Cold payment preparation disabled.'});
        }
        try {
            return {ok:true,data:await handler(request.body)};
        } catch {
            // Do not log request, signatures, provider details or exception objects.
            return reply.code(422).send({ok:false,error:'Cold payment request rejected.'});
        }
    };
    app.post('/cold-wallet/prepare',route(body=>prepareEthereum(body,getProvider(),asset=>getTokenConfig(asset).address)));
    app.post('/cold-wallet/verify',route(body=>verifyRequest(body,'ethereum')));
    app.post('/cold-wallet/broadcast',route(body=>{
        if(process.env.COLD_WALLET_BROADCAST_ENABLED!=='1') throw new Error('Broadcast disabled.');
        return broadcastEthereum(body,getProvider());
    }));
}
