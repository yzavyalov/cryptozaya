import dotenv from 'dotenv';
import fs from 'node:fs';
import { fileURLToPath } from 'node:url';
import { performance } from 'node:perf_hooks';

import { signedHeaders } from '../shared/internalHmac.mjs';

import {
    loadCursor,
    saveCursor,
    scanBlock,
    validAddress
} from './solidScan.mjs';

import {
    loadBlockReceipts
} from './blockReceipts.mjs';

dotenv.config({
    path: fileURLToPath(
        new URL('../../.env', import.meta.url)
    )
});

const {
    APP_URL,
    TRON_WEBHOOK_SECRET,
    TRON_GRID_KEY,
    TRON_SCAN_START_BLOCK
} = process.env;

if (
    !APP_URL ||
    !TRON_WEBHOOK_SECRET ||
    TRON_WEBHOOK_SECRET.length < 64 ||
    !TRON_GRID_KEY
) {
    throw new Error('Missing scanner configuration');
}

const base = new URL(APP_URL);

if (
    base.protocol !== 'https:' &&
    !(
        base.protocol === 'http:' &&
        ['localhost', '127.0.0.1'].includes(base.hostname)
    )
) {
    throw new Error('HTTPS required');
}

const RPC_BASE =
    'https://api.trongrid.io/walletsolidity/';

const BATCH_SIZE = 20;
const IDLE_DELAY = 3000;
const CATCHUP_DELAY = 250;
const ERROR_DELAY = 3000;
const RATE_LIMIT_DELAY = 60000;

const file = fileURLToPath(
    new URL('../scanner_state_v2.json', import.meta.url)
);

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

function sleep(ms) {
    return new Promise(resolve => setTimeout(resolve, ms));
}

class RequestError extends Error {
    constructor(operation, status) {
        super(`${operation}: HTTP ${status}`);

        this.name = 'RequestError';
        this.status = status;
    }
}

async function request(
    url,
    method,
    headers,
    payload,
    operation
) {
    let response;

    try {
        response = await fetch(url, {
            method,

            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                ...headers
            },

            ...(payload !== undefined
                ? { body: payload }
                : {}),

            redirect: 'error',

            signal: AbortSignal.timeout(20000)
        });
    } catch (error) {
        throw new Error(
            `${operation}: ${error?.name || 'NetworkError'}`
        );
    }

    if (!response.ok) {
        throw new RequestError(
            operation,
            response.status
        );
    }

    try {
        return await response.json();
    } catch {
        throw new Error(
            `${operation}: Invalid JSON response`
        );
    }
}

async function rpc(endpoint, data = {}) {
    return request(
        RPC_BASE + endpoint,
        'POST',
        {
            'TRON-PRO-API-KEY': TRON_GRID_KEY
        },
        JSON.stringify(data),
        `RPC ${endpoint}`
    );
}

async function internal(method, route, data) {
    const url = new URL(route, base);

    const body = data === undefined
        ? ''
        : JSON.stringify(data);

    return request(
        url,
        method,
        signedHeaders(
            TRON_WEBHOOK_SECRET,
            method,
            url,
            body
        ),
        data === undefined ? undefined : body,
        `Internal ${method} ${route}`
    );
}

async function tick() {
    const started = performance.now();

    const list = await internal(
        'GET',
        '/api/internal/tron-wallets'
    );

    if (
        !Array.isArray(list) ||
        !list.every(validAddress)
    ) {
        throw new Error('Invalid wallet list');
    }

    const wallets = new Set(list);

    let cursor = loadCursor(
        file,
        Number(TRON_SCAN_START_BLOCK)
    );

    const head = await rpc('getnowblock');

    const n = head?.block_header?.raw_data?.number;

    if (
        !Number.isSafeInteger(n) ||
        n < cursor.lastBlock
    ) {
        throw new Error('Solid head unavailable');
    }

    if (cursor.blockHash) {
        const previous = await rpc(
            'getblockbynum',
            { num: cursor.lastBlock }
        );

        if (previous.blockID !== cursor.blockHash) {
            throw new Error('Cursor mismatch');
        }
    }

    const end = Math.min(
        n,
        cursor.lastBlock + BATCH_SIZE
    );

    let processedBlocks = 0;
    let processedTransactions = 0;
    let observedEvents = 0;

    for (
        let number = cursor.lastBlock + 1;
        number <= end;
        number++
    ) {
        const block = await rpc(
            'getblockbynum',
            { num: number }
        );

        const receipts = await loadBlockReceipts({
            block,
            number,
            rpc
        });

        await scanBlock({
            block,
            number,

            previousHash: cursor.blockHash,

            wallets,

            getInfo: async id => {
                const receipt = receipts.get(id);

                if (!receipt) {
                    throw new Error(
                        'Required receipt unavailable'
                    );
                }

                return receipt;
            },

            deliver: async event => {
                const response = await internal(
                    'POST',
                    '/api/crypto/tron-webhook',
                    event
                );

                if (
                    response?.ok !== true ||
                    !response.event_id
                ) {
                    throw new Error(
                        'Observation not acknowledged'
                    );
                }

                observedEvents++;
            },

            commit: async nextCursor => {
                saveCursor(file, nextCursor);
                cursor = nextCursor;
            }
        });

        processedBlocks++;
        processedTransactions += receipts.size;
    }

    const elapsed = Math.max(
        performance.now() - started,
        1
    );

    const lag = n - cursor.lastBlock;

    const speed = (
        processedBlocks * 60000 / elapsed
    ).toFixed(1);

    console.info(
        `TRON cursor=${cursor.lastBlock}` +
        ` head=${n}` +
        ` lag=${lag}` +
        ` blocks=${processedBlocks}` +
        ` transactions=${processedTransactions}` +
        ` events=${observedEvents}` +
        ` wallets=${wallets.size}` +
        ` elapsed_ms=${Math.round(elapsed)}` +
        ` blocks_per_min=${speed}`
    );

    return lag;
}

while (true) {
    let delay = IDLE_DELAY;

    try {
        if (await tick() > 0) {
            delay = CATCHUP_DELAY;
        }
    } catch (error) {
        delay = error?.status === 429
            ? RATE_LIMIT_DELAY
            : ERROR_DELAY;

        const message = String(
            error?.message || 'Unknown error'
        )
            .replace(/[\r\n]/g, ' ')
            .slice(0, 250);

        console.error(
            `${new Date().toISOString()}` +
            ` TRON scanner paused; cursor retained;` +
            ` reason=${message}` +
            ` retry_ms=${delay}`
        );
    }

    await sleep(delay);
}
