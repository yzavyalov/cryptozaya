import test from 'node:test';
import assert from 'node:assert/strict';
import { scanCycle } from './scanCycle.mjs';
import { address, USDT, TOPIC } from './solidScan.mjs';
import { addressHex, loadIndexedLogs } from './indexedLogs.mjs';
import { createRpcClient, retryDelay } from './rpcPolicy.mjs';

const H = n => n.toString(16).padStart(64, '0');
const A = n => n.toString(16).padStart(40, '0');
const target = address('41' + A(1));
const other = address('41' + A(2));
const source = address('41' + A(3));
const token = addressHex(USDT);
const logs = [
    { address: token, topics: [TOPIC, H(3), H(1)], data: H(1234567) },
    { address: token, topics: [TOPIC, H(3), H(2)], data: H(7) },
    { address: token, topics: [TOPIC, H(3), H(1)], data: H(1234567) },
    { address: token, topics: [TOPIC, H(3), H(1)], data: H(0) },
];
function fixture(number = 101) {
    const id = n => H(n + 1000);
    const mk = (n, type, value, status = 'SUCCESS') => ({
        txID: id(n), ret: [{ contractRet: status }],
        raw_data: { contract: [{ type, parameter: { value } }] },
    });
    const txs = [
        mk(1, 'TransferContract', { to_address: '41' + A(1), owner_address: '41' + A(3), amount: 25 }),
        mk(2, 'TransferContract', { to_address: '41' + A(2), owner_address: '41' + A(3), amount: 50 }),
        mk(3, 'TriggerSmartContract', { contract_address: '41' + A(9) }),
        mk(4, 'TriggerSmartContract', { contract_address: '41' + A(8) }),
        mk(5, 'CreateSmartContract', {}),
        mk(6, 'TriggerSmartContract', {}, 'REVERT'),
    ];
    const rec = txs.map((tx, i) => ({
        id: tx.txID, blockNumber: number, receipt: { result: 'SUCCESS' },
        log: i === 2 ? logs : i === 4 ? [logs[0]] : [],
    }));
    const previous = { blockID: H(number - 1), block_header: { raw_data: { number: number - 1 } }, transactions: [] };
    const block = { blockID: H(number), block_header: { raw_data: { number, parentHash: previous.blockID } }, transactions: txs };
    const makeLog = (receipt, idx, log, index) => ({
        address: '0x' + log.address, topics: log.topics.map(x => '0x' + x), data: '0x' + log.data,
        transactionHash: '0x' + receipt.id, blockHash: '0x' + block.blockID,
        blockNumber: '0x' + number.toString(16), logIndex: '0x' + index.toString(16), removed: false,
    });
    const indexed = [0,2,3].map(i => makeLog(rec[2], i, logs[i], i + 10));
    indexed.push(makeLog(rec[4], 0, logs[0], 20));
    return { previous, block, rec, indexed };
}
function harness({ f = fixture(), mode = 'indexed', mutate, ack = true, safety = 0, rpcFailure } = {}) {
    const calls = [], delivered = [], commits = [];
    let cursor = { lastBlock: f.previous.block_header.raw_data.number, blockHash: f.previous.blockID };
    const options = {
        mode, indexSafetyBlocks: safety, batchSize: 50,
        readCursor: () => cursor,
        writeCursor: async c => { commits.push(c); cursor = c; },
        internal: async (method, path, body) => {
            if (method === 'GET') return [target];
            delivered.push(body);
            return ack ? { ok: true, event_id: 1 } : { ok: false };
        },
        rpc: async (method, data) => {
            calls.push([method, data]);
            if (rpcFailure === method) throw new Error('RPC unavailable');
            if (method === 'getnowblock') return f.block;
            if (method === 'getblockbynum') return data.num === f.previous.block_header.raw_data.number ? f.previous : f.block;
            if (method === 'gettransactioninfobyblocknum') return f.rec;
            if (method === 'gettransactioninfobyid') return f.rec.find(r => r.id === data.value);
            if (method === 'eth_getLogs') {
                const copy = structuredClone(f.indexed);
                return mutate ? mutate(copy) : copy;
            }
            throw new Error('Unexpected method');
        }
    };
    return { run: () => scanCycle(options), calls, delivered, commits, cursor: () => cursor };
}

test('TRON USDT contract canonical hex', () => assert.equal(token, 'a614f803b6fd780986a42c78ec9c7f77e6ded13c'));
test('indexed events match receipts including nested USDT, creation, TRX and duplicate-value logs', async () => {
    const base = harness({ mode: 'receipts' });
    const next = harness();
    await base.run(); await next.run();
    assert.deepEqual(next.delivered, base.delivered);
    assert.deepEqual(next.delivered.map(e => e.event_index), [0,0,2,0]);
    assert.deepEqual(next.commits, base.commits);
    assert.equal(next.calls.filter(c => c[0] === 'eth_getLogs').length, 1);
    assert.equal(next.calls.filter(c => c[0] === 'gettransactioninfobyblocknum').length, 0);
    assert.equal(next.calls.filter(c => c[0] === 'gettransactioninfobyid').length, 3);
    const filter = next.calls.find(c => c[0] === 'eth_getLogs')[1];
    assert.deepEqual(filter.topics, ['0x'+TOPIC, null, ['0x'+H(1)]]);
});
test('shadow uses full receipts and preserves event indices', async () => {
    const base = harness({ mode: 'receipts' }), shadow = harness({ mode: 'shadow' });
    await base.run(); await shadow.run();
    assert.deepEqual(shadow.delivered, base.delivered);
    assert.equal(shadow.calls.filter(c => c[0] === 'gettransactioninfobyblocknum').length, 1);
});
test('shadow stops on a wholly omitted transaction', async () => {
    const h = harness({ mode: 'shadow', mutate: l => l.slice(0,3) });
    await assert.rejects(h.run(), /parity/);
    assert.equal(h.delivered.length, 0); assert.equal(h.commits.length, 0);
});
test('periodic indexed audit stops on wholly omitted transaction', async () => {
    const h = harness({ f: fixture(100), mutate: l => l.slice(0,3) });
    await assert.rejects(h.run(), /parity/);
    assert.equal(h.delivered.length, 0); assert.equal(h.commits.length, 0);
});
test('indexed stops on omitted log within discovered transaction', async () => {
    const h = harness({ mutate: l => l.filter((_, i) => i !== 1) });
    await assert.rejects(h.run(), /parity/);
    assert.equal(h.delivered.length, 0); assert.equal(h.commits.length, 0);
});
for (const [label, mutate] of [
    ['wrong block hash', l => { l[0].blockHash = '0x'+H(44); return l; }],
    ['wrong transaction hash', l => { l[0].transactionHash = '0x'+H(44); return l; }],
    ['wrong token', l => { l[0].address = '0x'+A(44); return l; }],
    ['wrong recipient', l => { l[0].topics[2] = '0x'+H(2); return l; }],
    ['wrong amount', l => { l[0].data = '0x'+H(1); return l; }],
    ['removed', l => { l[0].removed = true; return l; }],
    ['duplicate index', l => [...l, l[0]]],
    ['out-of-range block', l => { l[0].blockNumber = '0x1'; return l; }],
    ['malformed response', () => ({})],
]) test('reject '+label+' before delivery', async () => {
    const h = harness({ mutate });
    await assert.rejects(h.run());
    assert.equal(h.delivered.length, 0); assert.equal(h.commits.length, 0);
});
test('index lag holdback makes no log/receipt calls and no cursor commit', async () => {
    const h = harness({ safety: 20 });
    const r = await h.run();
    assert.equal(r.blocks, 0); assert.equal(r.lag, 0);
    assert.equal(h.calls.filter(c => c[0] === 'eth_getLogs').length, 0);
    assert.equal(h.commits.length, 0);
});
test('failed acknowledgement retains cursor', async () => {
    const h = harness({ ack: false });
    await assert.rejects(h.run(), /not acknowledged/);
    assert.equal(h.commits.length, 0);
});
test('RPC error does not trigger heavy fallback or advance cursor', async () => {
    const h = harness({ rpcFailure: 'eth_getLogs' });
    await assert.rejects(h.run(), /unavailable/);
    assert.equal(h.calls.filter(c => c[0] === 'gettransactioninfobyblocknum').length, 0);
    assert.equal(h.commits.length, 0);
});
test('116 wallets use one query and >200 split without modifying block range', async () => {
    const call = [];
    const rpc = async (method, filter) => { call.push(filter); return []; };
    await loadIndexedLogs({ rpc, start: 100, end: 149, wallets: new Set(Array.from({length:116}, (_,i)=>address('41'+A(i+1)))) });
    assert.equal(call.length, 1); assert.equal(call[0].topics[2].length,116);
    call.length=0;
    await loadIndexedLogs({ rpc, start: 100, end: 149, wallets: new Set(Array.from({length:201}, (_,i)=>address('41'+A(i+1)))) });
    assert.deepEqual(call.map(c=>c.topics[2].length),[200,1]);
    assert.ok(call.every(c=>c.fromBlock==='0x64' && c.toBlock==='0x95'));
});
test('JSON-RPC uses correct transport and reports actual request count', async () => {
    const rpc = createRpcClient('test-key', async (url, opts) => {
        assert.equal(url, 'https://api.trongrid.io/jsonrpc');
        assert.equal(opts.headers['TRON-PRO-API-KEY'], 'test-key');
        assert.deepEqual(JSON.parse(opts.body), { jsonrpc:'2.0', id:1, method:'eth_getLogs', params:[{fromBlock:'0x1'}] });
        return new Response(JSON.stringify({jsonrpc:'2.0',id:1,result:[]}));
    });
    assert.deepEqual(await rpc.rpc('eth_getLogs',{fromBlock:'0x1'}), []);
    assert.equal(rpc.stats().rpc_estimated_credits,255);
});
test('JSON-RPC quota errors and malformed envelope fail closed', async () => {
    for (const payload of [
        {jsonrpc:'2.0',id:1,error:{code:-32000,message:'daily quota exceeded'}},
        {jsonrpc:'2.0',id:2,result:[]},
    ]) {
        const rpc=createRpcClient('test-key',async()=>new Response(JSON.stringify(payload)));
        await assert.rejects(rpc.rpc('eth_getLogs',{}), e => payload.error ? e.dailyQuota && retryDelay(e)>=900000 : /invalid_jsonrpc/.test(e.message));
    }
});
