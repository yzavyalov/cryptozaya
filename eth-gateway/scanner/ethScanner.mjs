import dotenv from 'dotenv';
import { fetchBatchLogs } from './batchLogs.mjs';
import { JsonRpcProvider } from 'ethers';
import path from 'node:path';
import fs from 'node:fs';
import { performance } from 'node:perf_hooks';

import {
    signedHeaders
} from '../shared/internalHmac.mjs';

import {
    loadCursor,
    saveCursor,
    scanBlock,
    scannerOperation
} from './finalizedScan.mjs';

dotenv.config({ quiet: true });

const {
    ETH_RPC_URL,
    APP_URL,
    ETH_WEBHOOK_SECRET,
    ETH_SCAN_START_BLOCK
} = process.env;

const BATCH_SIZE = 50;
const IDLE_DELAY = 60000;
const CATCHUP_DELAY = 250;
const ERROR_DELAY = 30000;
const RATE_LIMIT_DELAY = 60000;

if (
    !ETH_RPC_URL ||
    !APP_URL ||
    !ETH_WEBHOOK_SECRET ||
    ETH_WEBHOOK_SECRET.length < 64
) {
    throw Error('Missing scanner configuration');
}

const base = new URL(APP_URL);

if (
    base.protocol !== 'https:' &&
    !(
        base.protocol === 'http:' &&
        ['localhost', '127.0.0.1'].includes(base.hostname)
    )
) {
    throw Error('HTTPS required');
}

const tokens = new Map();

for (const asset of ['USDT', 'USDC']) {
    const contract = process.env[`ETH_${asset}_CONTRACT`];

    if (
        !/^0x[0-9a-f]{40}$/i.test(contract || '') ||
        tokens.has(contract.toLowerCase())
    ) {
        throw Error('Invalid token configuration');
    }

    tokens.set(contract.toLowerCase(), asset);
}

// Explicit network verification remains mandatory before scanning.
let wireRequests = 0;
class CountingProvider extends JsonRpcProvider {
    async _send(payload) {
        wireRequests += Array.isArray(payload) ? payload.length : 1;
        return super._send(payload);
    }
}
const provider = new CountingProvider(ETH_RPC_URL, 1, { staticNetwork: true });
let lastChainCheck = 0;
let lastCursorCheck = 0;

const file = path.resolve('scanner_state_v2.json');
const lock = file + '.lock';

const fd = fs.openSync(lock, 'wx', 0o600);

fs.writeFileSync(fd, String(process.pid));
fs.closeSync(fd);

process.on('exit', () => {
    fs.unlinkSync(lock);
});

for (const signal of ['SIGINT', 'SIGTERM']) {
    process.on(signal, () => process.exit(0));
}

class InternalHttpError extends Error {
    constructor(status) {
        super('Internal HTTP request failed');

        this.name = 'InternalHttpError';
        this.status = status;
    }
}

async function request(method, route, payload) {
    const url = new URL(route, base);

    const body = payload === undefined
        ? ''
        : JSON.stringify(payload);

    const response = await fetch(url, {
        method,
        headers: {
            ...signedHeaders(
                ETH_WEBHOOK_SECRET,
                method,
                url,
                body
            ),
            Accept: 'application/json',
            'Content-Type': 'application/json'
        },
        ...(payload === undefined ? {} : { body }),
        redirect: 'error',
        signal: AbortSignal.timeout(20000)
    });

    if (!response.ok) {
        throw new InternalHttpError(response.status);
    }

    return response.json();
}

function safeCode(value) {
    if (Number.isSafeInteger(value)) {
        return String(value);
    }

    if (
        typeof value === 'string' &&
        /^[A-Za-z0-9_-]{1,50}$/.test(value)
    ) {
        return value;
    }

    return 'UNKNOWN';
}

function describeError(error) {
    const chain = [];
    const seen = new Set();

    let current = error;

    while (
        current &&
        typeof current === 'object' &&
        !seen.has(current) &&
        chain.length < 8
        ) {
        seen.add(current);
        chain.push(current);

        current = current.cause;
    }

    const codes = [];

    let status = null;
    let rateLimited = false;

    for (const item of chain) {
        for (const candidate of [
            item.code,
            item.error?.code,
            item.info?.error?.code
        ]) {
            if (candidate !== undefined) {
                codes.push(safeCode(candidate));

                if (String(candidate) === '429') {
                    rateLimited = true;
                }
            }
        }

        for (const candidate of [
            item.status,
            item.statusCode,
            item.response?.status,
            item.response?.statusCode,
            item.info?.responseStatus
        ]) {
            if (candidate === undefined || candidate === null) {
                continue;
            }

            const match = String(candidate).match(
                /^(?:HTTP\/[\d.]+\s+)?([1-5]\d{2})(?:\s|$)/
            );

            if (match) {
                status = Number(match[1]);

                if (status === 429) {
                    rateLimited = true;
                }
            }
        }
    }

    const leaf = chain.at(-1);

    // Do not log arbitrary error messages or RPC responses.
    // Only explicitly known validation messages are allowed.

    const knownReasons = new Set([
        'Wrong chain',
        'Invalid wallet list',
        'Invalid cursor',
        'Explicit start block required',
        'Finalized head unavailable',
        'Cursor block mismatch',
        'Block continuity failure',
        'Incomplete block transactions',
        'Invalid block transaction',
        'Receipt transaction outside block',
        'Receipt unavailable or invalid',
        'Duplicate deposit event',
        'Invalid logs response',
        'Invalid transfer log',
        'Duplicate block log index',
        'Log receipt execution mismatch',
        'Log receipt mismatch',
        'Observation not acknowledged',
        'Invalid cursor block',
        'Invalid amount'
    ]);

    const reason = knownReasons.has(leaf?.message)
        ? leaf.message.replaceAll(' ', '_')
        : 'operation_failed';

    return {
        operation: safeCode(error?.operation || 'tick'),
        block: Number.isSafeInteger(error?.block)
            ? error.block
            : 'unknown',
        code: codes[0] || safeCode(leaf?.name || 'Error'),
        rpcCode: codes.length > 1
            ? codes.at(-1)
            : 'none',
        status: status ?? 'unknown',
        reason,
        rateLimited
    };
}

async function tick() {
    const started = performance.now();
    const wireStart = wireRequests;

    const totals = {
        blocks: 0,
        transactions: 0,
        logs: 0,
        events: 0,
        receipts: 0,
        receiptCacheHits: 0,
        rpcRequests: 0
    };

    let cursor = await scannerOperation(
        'loadCursor',
        null,
        () => loadCursor(
            file,
            Number(ETH_SCAN_START_BLOCK)
        )
    );

    async function rpc(operation, block, action) {
        totals.rpcRequests++;

        return scannerOperation(
            operation,
            block,
            action
        );
    }

    if (!lastChainCheck || Date.now() - lastChainCheck >= 3600000) {
        const chainId = await rpc('eth_chainId', cursor.lastBlock,
            () => provider.send('eth_chainId', []));
        if (chainId !== '0x1') throw Error('Wrong chain');
        lastChainCheck = Date.now();
    }

    const list = await scannerOperation(
        'loadWallets',
        cursor.lastBlock,
        () => request('GET', '/api/internal/eth-wallets')
    );

    if (
        !Array.isArray(list) ||
        list.some(
            value =>
                typeof value !== 'string' ||
                !/^0x[0-9a-f]{40}$/i.test(value)
        )
    ) {
        throw Error('Invalid wallet list');
    }

    const wallets = new Set(
        list.map(value => value.toLowerCase())
    );

    const head = await rpc(
        'getFinalizedHead',
        cursor.lastBlock,
        () => provider.getBlock('finalized')
    );

    if (
        !head ||
        !Number.isSafeInteger(head.number) ||
        head.number < cursor.lastBlock
    ) {
        throw Error('Finalized head unavailable');
    }

    if (cursor.blockHash && (head.number > cursor.lastBlock ||
        !lastCursorCheck || Date.now() - lastCursorCheck >= 3600000)) {
        const previous = await rpc(
            'verifyCursorBlock',
            cursor.lastBlock,
            () => provider.getBlock(cursor.lastBlock)
        );

        if (
            !previous ||
            previous.number !== cursor.lastBlock ||
            typeof previous.hash !== 'string' ||
            previous.hash.toLowerCase() !==
            cursor.blockHash.toLowerCase()
        ) {
            throw Error('Cursor block mismatch');
        }
        lastCursorCheck = Date.now();
    }

    const end = Math.min(
        head.number,
        cursor.lastBlock + BATCH_SIZE
    );

    const batchLogs = end > cursor.lastBlock
        ? await scannerOperation('eth_getLogs_batch', cursor.lastBlock + 1,
            () => fetchBatchLogs({
                provider, start: cursor.lastBlock + 1, end, wallets, tokens,
                onRequest: () => totals.rpcRequests++
            }))
        : new Map();

    for (
        let number = cursor.lastBlock + 1;
        number <= end;
        number++
    ) {
        const stats = await scanBlock({
            provider,
            number,
            previousHash: cursor.blockHash,
            wallets,
            tokens,
            prefetchedLogs: batchLogs.get(number),

            deliver: async event => {
                const response = await request(
                    'POST',
                    '/api/crypto/eth-webhook',
                    event
                );

                if (
                    response?.ok !== true ||
                    !response.event_id
                ) {
                    throw Error('Observation not acknowledged');
                }
            },

            commit: async block => {
                saveCursor(file, block);

                cursor = {
                    lastBlock: block.number,
                    blockHash: block.hash
                };
            }
        });

        for (const key of Object.keys(totals)) {
            totals[key] += stats[key];
        }
    }

    const elapsed = Math.max(
        performance.now() - started,
        1
    );

    const lag = head.number - cursor.lastBlock;

    const speed = totals.blocks > 0
        ? (totals.blocks * 60000 / elapsed).toFixed(1)
        : '0.0';

    console.info(
        `ETH cursor=${cursor.lastBlock}` +
        ` head=${head.number}` +
        ` lag=${lag}` +
        ` blocks=${totals.blocks}` +
        ` transactions=${totals.transactions}` +
        ` logs=${totals.logs}` +
        ` events=${totals.events}` +
        ` wallets=${wallets.size}` +
        ` receipts=${totals.receipts}` +
        ` receipt_cache_hits=${totals.receiptCacheHits}` +
        ` rpc_requests=${totals.rpcRequests}` +
        ` wire_requests=${wireRequests - wireStart}` +
        ` elapsed_ms=${Math.round(elapsed)}` +
        ` blocks_per_min=${speed}`
    );

    return lag;
}

console.info(
    `${new Date().toISOString()}` +
    ' ETH scanner started' +
    ' chain_id=1' +
    ` batch_size=${BATCH_SIZE}` +
    ` idle_delay_ms=${IDLE_DELAY}`
);

while (true) {
    let delay = IDLE_DELAY;

    const cycleWireStart = wireRequests;
    try {
        if (await tick() > 0) {
            delay = CATCHUP_DELAY;
        }
    } catch (error) {
        lastChainCheck = 0;
        lastCursorCheck = 0;
        const details = describeError(error);

        delay = details.rateLimited
            ? RATE_LIMIT_DELAY
            : ERROR_DELAY;

        console.error(
            `${new Date().toISOString()}` +
            ' ETH scanner paused; cursor retained;' +
            ` operation=${details.operation}` +
            ` block=${details.block}` +
            ` code=${details.code}` +
            ` rpc_code=${details.rpcCode}` +
            ` http_status=${details.status}` +
            ` reason=${details.reason}` +
            ` wire_requests=${wireRequests - cycleWireStart}` +
            ` retry_ms=${delay}`
        );
    }

    await new Promise(
        resolve => setTimeout(resolve, delay)
    );
}
