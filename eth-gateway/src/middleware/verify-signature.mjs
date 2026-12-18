import { verifier } from '../../shared/internalHmac.mjs';
const verify = verifier();
export async function verifySignature(request,reply) {
    if (request.method === 'POST' && !Buffer.isBuffer(request.rawBody)) return reply.code(400).send({ok:false,error:'JSON body required'});
    const status = verify(process.env.ETH_SERVICE_SECRET,request.method,request.raw.url,request.headers,request.rawBody ?? '');
    if (status !== 200) return reply.code(status).send({ok:false,error:'Internal authentication rejected'});
}
