import { finalizedEthereumBalances } from '../services/merchant-ledger.mjs';
import { getProvider } from '../lib/provider.mjs';
import { getTokenConfig } from '../../shared/tokens.mjs';

export async function merchantLedgerRoutes(app) {
    app.post('/merchant-ledger/finalized-balances',{bodyLimit:1024},async (request,reply)=>{
        reply.header('Cache-Control','no-store');
        if (process.env.MERCHANT_LEDGER_GATEWAY_ENABLED!=='1') return reply.code(404).send({ok:false,error:'Ledger gateway disabled.'});
        try {
            return {ok:true,data:await finalizedEthereumBalances(request.body,getProvider(),asset=>getTokenConfig(asset).address)};
        } catch {
            return reply.code(503).send({ok:false,error:'Finalized balance unavailable.'});
        }
    });
}
