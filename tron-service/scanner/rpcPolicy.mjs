const base = 'https://api.trongrid.io/walletsolidity/';
const endpoints = new Set([
    'getnowblock',
    'getblockbynum',
    'gettransactioninfobyblocknum',
]);

export class RpcError extends Error {
    constructor(operation, status, dailyQuota = false, retryAfterMs = 0) {
        super(`${operation}: ${dailyQuota ? 'daily_quota_exceeded' : `HTTP_${status}`}`);
        this.name = 'RpcError';
        this.status = status;
        this.dailyQuota = dailyQuota;
        this.retryAfterMs = retryAfterMs;
    }
}

export function retryAfterMs(value, now = Date.now()) {
    if (!value) return 0;
    let delay;
    if (/^\d+$/.test(value)) delay = Number(value) * 1000;
    else delay = Date.parse(value) - now;
    return Number.isFinite(delay) ? Math.min(86400000, Math.max(0, delay)) : 0;
}

export function retryDelay(error, failures = 1) {
    if (error?.dailyQuota === true) {
        return Math.max(900000, error.retryAfterMs || 0);
    }
    if (error?.status === 429) {
        return Math.max(60000, error.retryAfterMs || 0);
    }
    return Math.min(60000, 3000 * 2 ** Math.min(5, Math.max(0, failures - 1)));
}

export function createRpcClient(apiKey, fetcher = globalThis.fetch) {
    if (typeof apiKey !== 'string' || !apiKey.trim()) throw new Error('Missing TRON RPC key');
    let counts = {};
    let failed = 0;

    return {
        reset() { counts = {}; failed = 0; },
        stats() {
            return {
                rpc_requests: Object.values(counts).reduce((a, b) => a + b, 0),
                rpc_failed: failed,
                rpc_head: counts.getnowblock || 0,
                rpc_blocks: counts.getblockbynum || 0,
                rpc_receipts: counts.gettransactioninfobyblocknum || 0,
            };
        },
        async rpc(endpoint, data = {}) {
            if (!endpoints.has(endpoint)) throw new Error('Unsupported scanner RPC operation');
            counts[endpoint] = (counts[endpoint] || 0) + 1;
            const operation = `RPC ${endpoint}`;
            try {
                let response;
                try {
                    response = await fetcher(base + endpoint, {
                        method: 'POST',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            'TRON-PRO-API-KEY': apiKey,
                        },
                        body: JSON.stringify(data),
                        redirect: 'error',
                        signal: AbortSignal.timeout(20000),
                    });
                } catch {
                    throw new Error(`${operation}: network_error`);
                }
                const retry = retryAfterMs(response.headers.get('retry-after'));
                if (!response.ok) {
                    // Only classify known quota errors; never print provider payloads.
                    let daily = false;
                    if (response.status === 429 || response.status === 403) {
                        const body = await response.text().catch(() => '');
                        daily = /exceed the user daily usage|daily (?:usage|quota|limit)/i.test(body);
                    }
                    throw new RpcError(operation, response.status, daily, retry);
                }
                let result;
                try { result = await response.json(); }
                catch { throw new Error(`${operation}: invalid_json`); }
                // Some upstream errors are returned with HTTP 200.
                if (result && !Array.isArray(result) && typeof result === 'object' &&
                    (result.Error || result.error)) {
                    const detail = result.Error ?? result.error;
                    if (typeof detail === 'string' && /exceed the user daily usage|daily (?:usage|quota|limit)/i.test(detail)) {
                        throw new RpcError(operation, 200, true, retry);
                    }
                    throw new Error(`${operation}: provider_error`);
                }
                return result;
            } catch (error) {
                failed++;
                throw error;
            }
        },
    };
}
