// Read-only historical comparison. No database, wallet file, webhook or cursor writes.
import dotenv from 'dotenv';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { createRpcClient } from './rpcPolicy.mjs';
import { buildReceiptIndex } from './blockReceipts.mjs';
import { scanCycle } from './scanCycle.mjs';
import { address, USDT, TOPIC } from './solidScan.mjs';

dotenv.config({ path: fileURLToPath(new URL('../../.env', import.meta.url)), quiet: true });
const client = createRpcClient(process.env.TRON_GRID_KEY);
const count = Number(process.argv[2] ?? 50);
assert.ok(Number.isSafeInteger(count) && count >= 1 && count <= 50, 'Use 1–50 blocks');
const budget = 100000;
const costs = {
    getnowblock: 80, getblockbynum: 80, gettransactioninfobyblocknum: 1000,
    gettransactioninfobyid: 80, eth_getLogs: 255,
};
let credits = 0;
async function live(method, data) {
    if (!costs[method] || credits + costs[method] > budget) throw new Error('Replay credit budget exhausted');
    credits += costs[method];
    return client.rpc(method, data);
}
const solid = await live('getnowblock');
const end = solid?.block_header?.raw_data?.number - 50;
assert.ok(Number.isSafeInteger(end) && end > count);
const start = end - count + 1;
const previous = await live('getblockbynum', { num: start - 1 });
const blocks = new Map([[start - 1, previous]]);
const receipts = new Map();
const wallets = new Set();

console.log('===== HISTORICAL SAMPLE =====');
console.log('start:', start, 'end:', end, 'budget:', budget);
for (let n = start; n <= end; n++) {
    const block = await live('getblockbynum', { num: n });
    const batch = await live('gettransactioninfobyblocknum', { num: n });
    const validated = buildReceiptIndex(block, n, batch);
    blocks.set(n, block);
    receipts.set(n, batch);
    for (const receipt of validated.values()) {
        for (const log of receipt.log ?? []) {
            if (typeof log.address !== 'string' || !/^[0-9a-f]{40}$/i.test(log.address)) continue;
            if (address('41' + log.address) !== USDT || log.topics?.[0]?.toLowerCase() !== TOPIC) continue;
            if (typeof log.topics[2] !== 'string' || !/^0{24}[0-9a-f]{40}$/i.test(log.topics[2])) continue;
            if (wallets.size < 116) wallets.add(address('41' + log.topics[2].slice(24)));
        }
    }
    if ((n - start + 1) % 10 === 0) console.log('cached blocks:', n - start + 1);
}
assert.equal(wallets.size, 116, 'Sample must contain 116 distinct USDT recipients; try a larger/different range');
const list = [...wallets];

async function run(mode) {
    const events = [];
    let cursor = { lastBlock: start - 1, blockHash: previous.blockID };
    let estimated = 0;
    const calls = {};
    const rpc = async (method, data) => {
        calls[method] = (calls[method] ?? 0) + 1;
        estimated += costs[method];
        if (method === 'getnowblock') return blocks.get(end);
        if (method === 'getblockbynum') return blocks.get(data.num);
        if (method === 'gettransactioninfobyblocknum') return receipts.get(data.num);
        return live(method, data);
    };
    const stats = await scanCycle({
        mode, batchSize: count, indexSafetyBlocks: 0,
        rpc,
        internal: async (method, route, payload) => {
            if (method === 'GET' && route === '/api/internal/tron-wallets') return list;
            if (method === 'POST' && route === '/api/crypto/tron-webhook') {
                events.push(payload);
                return { ok: true, event_id: events.length };
            }
            throw new Error('Unexpected mocked route');
        },
        readCursor: () => cursor,
        writeCursor: async next => { cursor = next; },
    });
    assert.equal(cursor.lastBlock, end);
    console.log(JSON.stringify({ mode, events: events.length, estimated_credits: estimated, calls, audited: stats.indexed_audited_blocks ?? 0 }));
    return events;
}
const baseline = await run('receipts');
assert.ok(baseline.some(e => e.type === 'USDT'), 'Replay must contain a positive USDT event');
const shadow = await run('shadow');
assert.deepEqual(shadow, baseline, 'Shadow events differ');
const indexed = await run('indexed');
assert.deepEqual(indexed, baseline, 'Indexed events differ (including event_index)');
console.log('ACTUAL REPLAY ESTIMATED CREDITS:', credits);
console.log('EXACT MATCH: true');
console.log('REPLAY PASSED');
