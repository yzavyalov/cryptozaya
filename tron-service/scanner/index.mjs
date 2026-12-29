import dotenv from 'dotenv';
import fs from 'node:fs';
import { fileURLToPath } from 'node:url';
import { performance } from 'node:perf_hooks';

import { signedHeaders } from '../shared/internalHmac.mjs';
import { loadCursor, saveCursor } from './solidScan.mjs';
import { createRpcClient, retryDelay, retryAfterMs } from './rpcPolicy.mjs';
import { scanCycle } from './scanCycle.mjs';
import { createDailyCreditBudget, parseDailyCreditLimit } from './dailyCreditBudget.mjs';

dotenv.config({ path: fileURLToPath(new URL('../../.env', import.meta.url)), quiet: true });

const { APP_URL, TRON_WEBHOOK_SECRET, TRON_GRID_KEY, TRON_SCAN_START_BLOCK } = process.env;
if (!APP_URL || !TRON_WEBHOOK_SECRET || TRON_WEBHOOK_SECRET.length < 64 || !TRON_GRID_KEY) {
    throw new Error('Missing scanner configuration');
}
const base = new URL(APP_URL);
if (base.protocol !== 'https:' && !(base.protocol === 'http:' && ['localhost', '127.0.0.1'].includes(base.hostname))) {
    throw new Error('HTTPS required');
}

const SCAN_MODE = process.env.TRON_SCAN_MODE ?? 'receipts';
if (!['receipts', 'shadow', 'indexed'].includes(SCAN_MODE)) throw new Error('Invalid TRON_SCAN_MODE');
const DAILY_CREDIT_LIMIT = parseDailyCreditLimit(process.env.TRON_SCAN_DAILY_CREDIT_LIMIT);
const BATCH_SIZE = 50;
const IDLE_DELAY = 60000;
const CATCHUP_DELAY = 250;
const file = fileURLToPath(new URL('../scanner_state_v2.json', import.meta.url));
const lock = file + '.lock';
const fd = fs.openSync(lock, 'wx', 0o600);
fs.writeFileSync(fd, String(process.pid));
fs.closeSync(fd);
process.on('exit', () => { fs.unlinkSync(lock); });
for (const signal of ['SIGINT', 'SIGTERM']) process.on(signal, () => process.exit(0));

const budget = createDailyCreditBudget(file + '.credit-budget.json', { limit: DAILY_CREDIT_LIMIT });
const rpcClient = createRpcClient(TRON_GRID_KEY, globalThis.fetch, { budget });
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));

let internalRequests = 0;
async function internal(method, route, data) {
    const url = new URL(route, base);
    const body = data === undefined ? '' : JSON.stringify(data);
    internalRequests++;
    let response;
    try {
        response = await fetch(url, {
            method,
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                ...signedHeaders(TRON_WEBHOOK_SECRET, method, url, body),
            },
            ...(data === undefined ? {} : { body }),
            redirect: 'error',
            signal: AbortSignal.timeout(20000),
        });
    } catch { throw new Error(`Internal ${method} ${route}: network_error`); }
    if (!response.ok) {
        const error = new Error(`Internal ${method} ${route}: HTTP_${response.status}`);
        error.status = response.status;
        error.retryAfterMs = retryAfterMs(response.headers.get('retry-after'));
        throw error;
    }
    try { return await response.json(); }
    catch { throw new Error(`Internal ${method} ${route}: invalid_json`); }
}

const metrics = values => Object.entries(values).map(([key, value]) => `${key}=${value}`).join(' ');
console.info(`${new Date().toISOString()} TRON scanner started mode=${SCAN_MODE} batch_size=${BATCH_SIZE} idle_delay_ms=${IDLE_DELAY} daily_credit_limit=${DAILY_CREDIT_LIMIT}`);
let failures = 0;
while (true) {
    const started = performance.now();
    rpcClient.reset();
    internalRequests = 0;
    let delay = IDLE_DELAY;
    try {
        const result = await scanCycle({
            rpc: rpcClient.rpc,
            internal,
            readCursor: () => loadCursor(file, Number(TRON_SCAN_START_BLOCK)),
            writeCursor: next => saveCursor(file, next),
            batchSize: BATCH_SIZE,
            mode: SCAN_MODE,
        });
        failures = 0;
        const elapsed = Math.max(performance.now() - started, 1);
        console.info(`TRON ${metrics(result)} ${metrics(rpcClient.stats())}` +
            ` internal_requests=${internalRequests} elapsed_ms=${Math.round(elapsed)}` +
            ` blocks_per_min=${(result.blocks * 60000 / elapsed).toFixed(1)}`);
        if (result.lag > 0) delay = CATCHUP_DELAY;
    } catch (error) {
        failures++;
        delay = retryDelay(error, failures);
        const reason = String(error?.message || 'Unknown error').replace(/[\r\n]/g, ' ').slice(0, 250);
        console.error(`${new Date().toISOString()} TRON scanner paused; cursor retained;` +
            ` reason=${reason} daily_quota=${error?.dailyQuota === true ? 1 : 0}` +
            ` retry_ms=${delay} ${metrics(rpcClient.stats())} internal_requests=${internalRequests}`);
    }
    await sleep(delay);
}
