import { createHmac, createHash, randomBytes, timingSafeEqual } from 'node:crypto';

export function signature(secret, method, target, timestamp, nonce, body = '') {
    return createHmac('sha256', secret).update([method.toUpperCase(), target, timestamp, nonce, createHash('sha256').update(body).digest('hex')].join('\n')).digest('hex');
}
export function signedHeaders(secret, method, url, body = '') {
    if (!secret || secret.length < 64) throw new Error('Internal authentication unavailable');
    const target = new URL(url);
    const timestamp = String(Math.floor(Date.now()/1000));
    const nonce = randomBytes(16).toString('hex');
    return {'X-Timestamp': timestamp, 'X-Nonce': nonce, 'X-Signature': signature(secret, method, target.pathname + target.search, timestamp, nonce, body)};
}
export function verifier() {
    const seen = new Map();
    return (secret, method, target, headers, body) => {
        if (!secret || secret.length < 64) return 503;
        const sig = headers['x-signature'], ts = headers['x-timestamp'], nonce = headers['x-nonce'];
        const now = Math.floor(Date.now()/1000);
        if (typeof sig !== 'string' || typeof ts !== 'string' || typeof nonce !== 'string' || !/^[a-f0-9]{64}$/.test(sig) || !/^\d{10}$/.test(ts) || !/^[a-f0-9]{32}$/.test(nonce) || Math.abs(now-Number(ts)) > 60) return 401;
        if (!timingSafeEqual(Buffer.from(sig,'hex'), Buffer.from(signature(secret,method,target,ts,nonce,body),'hex'))) return 401;
        for (const [key, expiry] of seen) { if (expiry <= now) seen.delete(key); else break; }
        if (seen.has(nonce)) return 409;
        if (seen.size >= 100000) return 503;
        seen.set(nonce,now+121);
        return 200;
    };
}
