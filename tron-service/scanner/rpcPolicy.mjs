import { RPC_CREDIT_COSTS } from './dailyCreditBudget.mjs';

const base = 'https://api.trongrid.io/walletsolidity/';
const endpoints = new Set([
    'getnowblock',
    'getblockbynum',
    'gettransactioninfobyblocknum',
    'gettransactioninfobyid',
    'eth_getLogs',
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
    if (error?.creditBudget === true) {
        return Math.max(1000, error.retryAfterMs || 900000);
    }
    if (error?.dailyQuota === true) {
        return Math.max(900000, error.retryAfterMs || 0);
    }
    if (error?.status === 429) {
        return Math.max(60000, error.retryAfterMs || 0);
    }
    return Math.min(60000, 3000 * 2 ** Math.min(5, Math.max(0, failures - 1)));
}

export function createRpcClient(apiKey, fetcher = globalThis.fetch, { budget = null } = {}) {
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
                ...(budget || counts.eth_getLogs || counts.gettransactioninfobyid ? {
                    rpc_logs: counts.eth_getLogs || 0,
                    rpc_single_receipts: counts.gettransactioninfobyid || 0,
                    rpc_estimated_credits: Object.entries(counts).reduce(
                        (total, [method, count]) => total + count *
                            RPC_CREDIT_COSTS[method], 0),
                } : {}),
                ...(budget ? budget.stats() : {}),
            };
        },
        async rpc(endpoint, data = {}) {
            if (!endpoints.has(endpoint)) throw new Error('Unsupported scanner RPC operation');
            // No HTTP request may leave the scanner without a durable reservation.
            if (budget) budget.reserve(endpoint);
            counts[endpoint] = (counts[endpoint] || 0) + 1;
            const operation = `RPC ${endpoint}`;
            try {
                const jsonRpc = endpoint === 'eth_getLogs';
                let response;
                try {
                    response = await fetcher(jsonRpc ? 'https://api.trongrid.io/jsonrpc' : base + endpoint, {
                        method: 'POST',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            'TRON-PRO-API-KEY': apiKey,
                        },
                        body: JSON.stringify(jsonRpc ? { jsonrpc: '2.0', id: 1, method: endpoint, params: [data] } : data),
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
                    const message = typeof detail === 'string' ? detail : detail?.message;
                    if (typeof message === 'string' && /exceed the user daily usage|daily (?:usage|quota|limit)/i.test(message)) {
                        throw new RpcError(operation, 200, true, retry);
                    }
                    throw new Error(`${operation}: provider_error`);
                }
                if (jsonRpc) {
                    if (result?.jsonrpc !== '2.0' || result.id !== 1 || !Array.isArray(result.result)) {
                        throw new Error(`${operation}: invalid_jsonrpc_result`);
                    }
                    return result.result;
                }
                return result;
            } catch (error) {
                failed++;
                if (budget && error?.dailyQuota === true) throw budget.providerQuota();
                throw error;
            }
        },
    };
}
