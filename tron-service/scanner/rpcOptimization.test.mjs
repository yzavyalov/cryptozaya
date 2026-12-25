import test from 'node:test';
import assert from 'node:assert/strict';
import { createRpcClient, retryDelay, retryAfterMs } from './rpcPolicy.mjs';
import { scanCycle } from './scanCycle.mjs';
import { address } from './solidScan.mjs';

const hash = n => n.toString(16).padStart(64, '0');
const senderHex = '41' + '11'.repeat(20);
const recipientHex = '41' + '22'.repeat(20);
const recipient = address(recipientHex);
const block = (n, transactions = []) => ({
    blockID: hash(n), block_header: { raw_data: { number: n, parentHash: hash(n - 1) } }, transactions,
});
const nativeTx = {
    txID: hash(500), ret: [{ contractRet: 'SUCCESS' }],
    raw_data: { contract: [{ type: 'TransferContract', parameter: { value: {
        owner_address: senderHex, to_address: recipientHex, amount: 1234567,
    } } }] },
};
const receipt = { id: nativeTx.txID, blockNumber: 11 };

function fixture({ head = 11, first = 10, blocks = {}, receipts = {}, walletList = [recipient],
    ack = { ok: true, event_id: 1 }, startHash = hash(first), failWrite = false } = {}) {
    let cursor = { lastBlock: first, blockHash: startHash };
    const calls = [], delivered = [], committed = [], order = [];
    const options = {
        rpc: async (method, args) => {
            calls.push([method, args?.num]);
            if (method === 'getnowblock') return blocks[head] ?? block(head);
            if (method === 'getblockbynum') return blocks[args.num] ?? block(args.num);
            if (method === 'gettransactioninfobyblocknum') return receipts[args.num] ?? [];
            throw new Error('Unexpected RPC');
        },
        internal: async (method, route, payload) => {
            if (method === 'GET') return walletList;
            assert.equal(route, '/api/crypto/tron-webhook');
            delivered.push(payload); order.push('deliver'); return ack;
        },
        readCursor: () => cursor,
        writeCursor: next => {
            if (failWrite) throw new Error('Disk unavailable');
            order.push('commit'); committed.push(next); cursor = next;
        },
    };
    return { options, calls, delivered, committed, order, cursor: () => cursor };
}

test('idle verifies existing cursor using only the solid head', async () => {
    const f = fixture({ head: 10 });
    const result = await scanCycle(f.options);
    assert.deepEqual(f.calls, [['getnowblock', undefined]]);
    assert.equal(result.blocks, 0); assert.equal(result.lag, 0);
    assert.equal(f.committed.length, 0);
});
test('idle mismatch fails closed', async () => {
    const f = fixture({ head: 10, startHash: hash(100) });
    await assert.rejects(scanCycle(f.options), /Cursor mismatch/);
    assert.equal(f.committed.length, 0);
});
test('catch-up checks cursor and processes exact range, including all receipts', async () => {
    const f = fixture({ head: 13 });
    const result = await scanCycle({ ...f.options, batchSize: 2 });
    assert.deepEqual(f.calls, [ ['getnowblock', undefined], ['getblockbynum', 10],
        ['getblockbynum', 11], ['gettransactioninfobyblocknum', 11],
        ['getblockbynum', 12], ['gettransactioninfobyblocknum', 12] ]);
    assert.equal(result.blocks, 2); assert.equal(result.lag, 1);
    assert.equal(f.cursor().lastBlock, 12);
});
test('invalid wallet list makes no RPC calls', async () => {
    const f = fixture({ walletList: ['invalid'] });
    await assert.rejects(scanCycle(f.options), /Invalid wallet list/);
    assert.equal(f.calls.length, 0);
});
test('native event delivered before persistence', async () => {
    const f = fixture({ blocks: { 11: block(11, [nativeTx]) }, receipts: { 11: [receipt] } });
    const result = await scanCycle(f.options);
    assert.equal(result.events, 1); assert.equal(result.transactions, 1);
    assert.deepEqual(f.order, ['deliver', 'commit']);
    assert.equal(f.delivered[0].amount, '1.234567');
    assert.equal(f.delivered[0].to, recipient);
});
test('incomplete receipts prevent advancement', async () => {
    const f = fixture({ blocks: { 11: block(11, [nativeTx]) } });
    await assert.rejects(scanCycle(f.options), /Incomplete batch receipts/);
    assert.equal(f.committed.length, 0);
});
test('wrong parent prevents advancement', async () => {
    const b = block(11); b.block_header.raw_data.parentHash = hash(99);
    const f = fixture({ blocks: { 11: b } });
    await assert.rejects(scanCycle(f.options), /Block continuity failure/);
    assert.equal(f.committed.length, 0);
});
test('failed webhook prevents advancement', async () => {
    const f = fixture({ blocks: { 11: block(11, [nativeTx]) }, receipts: { 11: [receipt] }, ack: { ok: false } });
    await assert.rejects(scanCycle(f.options), /Observation not acknowledged/);
    assert.equal(f.cursor().lastBlock, 10);
});
test('save failure propagates without cursor advancement', async () => {
    const f = fixture({ failWrite: true });
    await assert.rejects(scanCycle(f.options), /Disk unavailable/);
    assert.equal(f.cursor().lastBlock, 10);
});
test('failure in later block preserves last committed block', async () => {
    const b = block(12); b.block_header.raw_data.parentHash = hash(99);
    const f = fixture({ head: 12, blocks: { 12: b } });
    await assert.rejects(scanCycle(f.options), /Block continuity failure/);
    assert.equal(f.cursor().lastBlock, 11);
});
test('daily quota backs off by 15 minutes or longer', async () => {
    const rpc = createRpcClient('TEST', async () => new Response('{"Error":"Exceed the user daily usage (30000000)"}', { status: 429 }));
    await assert.rejects(rpc.rpc('getnowblock'), err => err.dailyQuota === true && retryDelay(err) === 900000);
    assert.equal(rpc.stats().rpc_requests, 1); assert.equal(rpc.stats().rpc_failed, 1);
});
test('ordinary 429 respects Retry-After', async () => {
    const rpc = createRpcClient('TEST', async () => new Response('Too many requests', { status: 429, headers: { 'Retry-After': '180' } }));
    await assert.rejects(rpc.rpc('getnowblock'), err => !err.dailyQuota && retryDelay(err) === 180000);
});
test('daily quota in HTTP 200 is detected', async () => {
    const rpc = createRpcClient('TEST', async () => new Response('{"Error":"Exceed the user daily usage"}'));
    await assert.rejects(rpc.rpc('getnowblock'), err => err.dailyQuota === true);
});
test('malformed response and network failures are counted without exposing details', async () => {
    const rpc = createRpcClient('TEST', async () => new Response('not json'));
    await assert.rejects(rpc.rpc('getnowblock'), /invalid_json/);
    assert.equal(rpc.stats().rpc_failed, 1);
    const network = createRpcClient('TEST', async () => { throw new Error('SECRET'); });
    await assert.rejects(network.rpc('getblockbynum'), err => !err.message.includes('SECRET') && /network_error/.test(err.message));
    assert.equal(network.stats().rpc_blocks, 1);
});
test('counters reset and unknown RPC endpoints rejected', async () => {
    const rpc = createRpcClient('TEST', async () => new Response('[]'));
    await rpc.rpc('gettransactioninfobyblocknum', { num: 11 });
    assert.equal(rpc.stats().rpc_receipts, 1);
    rpc.reset(); assert.equal(rpc.stats().rpc_requests, 0);
    await assert.rejects(rpc.rpc('broadcasttransaction'), /Unsupported/);
    assert.equal(rpc.stats().rpc_requests, 0);
});
test('safe delay for repeated failures and date Retry-After', () => {
    assert.equal(retryDelay(new Error(), 1), 3000);
    assert.equal(retryDelay(new Error(), 10), 60000);
    assert.equal(retryAfterMs('invalid'), 0);
    assert.equal(retryAfterMs('Thu, 01 Jan 1970 00:02:00 GMT', 0), 120000);
});

test('USDT event from successful smart contract remains intact', async () => {
    const tokenHex = 'a614f803b6fd780986a42c78ec9c7f77e6ded13c';
    assert.equal(address('41' + tokenHex), 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t');
    const tx = { txID: hash(501), ret: [{ contractRet: 'SUCCESS' }], raw_data: {
        contract: [{ type: 'TriggerSmartContract' }],
    } };
    const info = { id: tx.txID, blockNumber: 11, receipt: { result: 'SUCCESS' }, log: [{
        address: tokenHex,
        topics: ['ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
            '0'.repeat(24) + senderHex.slice(2), '0'.repeat(24) + recipientHex.slice(2)],
        data: hash(2000001),
    }] };
    const f = fixture({ blocks: { 11: block(11, [tx]) }, receipts: { 11: [info] } });
    const result = await scanCycle(f.options);
    assert.equal(result.events, 1);
    assert.equal(f.delivered[0].type, 'USDT');
    assert.equal(f.delivered[0].amount, '2.000001');
    assert.deepEqual(f.order, ['deliver', 'commit']);
});
test('different hash from solid head and block endpoint prevents commit', async () => {
    const f = fixture();
    const original = f.options.rpc;
    f.options.rpc = async (method, args) => {
        const result = await original(method, args);
        if (method === 'getblockbynum' && args.num === 11) return { ...result, blockID: hash(999) };
        return result;
    };
    await assert.rejects(scanCycle(f.options), /Solid head mismatch/);
    assert.equal(f.committed.length, 0);
});
test('initial explicit start does not skip first block', async () => {
    const f = fixture({ startHash: null });
    const result = await scanCycle(f.options);
    assert.equal(result.blocks, 1);
    assert.equal(f.committed[0].lastBlock, 11);
    assert.equal(f.calls[1][1], 11);
});
