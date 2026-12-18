import { verifier } from '../../shared/internalHmac.mjs';
const verify = verifier();
export default function verifyHmac(req,res,next) {
    if (req.method === 'POST' && !Buffer.isBuffer(req.rawBody)) return res.status(400).json({error:'JSON body required'});
    const status = verify(process.env.TRON_SERVICE_SECRET,req.method,req.originalUrl,req.headers,req.rawBody ?? '');
    if (status !== 200) return res.status(status).json({error:'Internal authentication rejected'});
    next();
}
