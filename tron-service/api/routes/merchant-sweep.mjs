import express from 'express';
import { getTronWeb } from '../../shared/tronWebClient.mjs';
import { decryptPrivateKeySafe } from '../../signer/crypto.mjs';
import { prepareMerchantTron,broadcastMerchantTron } from '../../signer/merchant-sweep.mjs';
import { verifyRequest } from '../../../scripts/cold-wallet/gateway-intent.mjs';

const router = express.Router();
const route = (handler,broadcast=false) => async (req,res) => {
    res.set('Cache-Control','no-store');
    if (process.env.MERCHANT_SWEEP_GATEWAY_SIGN_ENABLED!=='1' ||
        (broadcast && process.env.MERCHANT_SWEEP_GATEWAY_BROADCAST_ENABLED!=='1'))
        return res.status(404).json({ok:false,error:'Merchant sweep disabled.'});
    if (!Buffer.isBuffer(req.rawBody) || req.rawBody.length > 32768)
        return res.status(400).json({ok:false,error:'Invalid request.'});
    try {
        return res.json({ok:true,data:await handler(req.body)});
    } catch {
        return res.status(422).json({ok:false,error:'Merchant sweep request rejected.'});
    }
};
router.post('/sign',route(body=>prepareMerchantTron(body,getTronWeb(),decryptPrivateKeySafe)));
router.post('/verify',route(body=>verifyRequest(body,'tron')));
router.post('/broadcast',route(body=>broadcastMerchantTron(body,getTronWeb()),true));
export default router;
