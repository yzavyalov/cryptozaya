import express from 'express';
import { getTronWeb } from '../../shared/tronWebClient.mjs';
import { prepareTron } from '../../signer/cold-wallet.mjs';
import { broadcastTron } from '../../signer/cold-wallet-broadcast.mjs';
import { ownershipResponse } from '../../../scripts/cold-wallet/ownership-request.mjs';
import { verifyRequest } from '../../../scripts/cold-wallet/gateway-intent.mjs';

const router=express.Router();
router.post('/ownership', (req, res) => {
    res.set('Cache-Control', 'no-store');
    if (!Buffer.isBuffer(req.rawBody) || req.rawBody.length > 16384) {
        return res.status(400).json({ ok: false, error: 'Invalid ownership request.' });
    }
    const result = ownershipResponse(req.body, 'tron', process.env.COLD_WALLET_OWNERSHIP_ENABLED);
    return res.status(result.status).json(result.body);
});
const route=handler=>async(req,res)=>{
    res.set('Cache-Control','no-store');
    if(process.env.COLD_WALLET_PREPARE_ENABLED!=='1') {
        return res.status(404).json({ok:false,error:'Cold payment preparation disabled.'});
    }
    try {
        return res.json({ok:true,data:await handler(req.body)});
    } catch {
        return res.status(422).json({ok:false,error:'Cold payment request rejected.'});
    }
};
router.post('/prepare',route(body=>prepareTron(body,getTronWeb())));
router.post('/verify',route(body=>verifyRequest(body,'tron')));
router.post('/broadcast',route(body=>{
    if(process.env.COLD_WALLET_BROADCAST_ENABLED!=='1') throw new Error('Broadcast disabled.');
    return broadcastTron(body,getTronWeb());
}));
export default router;
