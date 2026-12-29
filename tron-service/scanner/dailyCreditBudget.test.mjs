import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import {
    createDailyCreditBudget, initializeCreditBudget, parseDailyCreditLimit,
    RPC_CREDIT_COSTS, DEFAULT_DAILY_CREDIT_LIMIT,
} from './dailyCreditBudget.mjs';
import { createRpcClient, retryDelay } from './rpcPolicy.mjs';

const day = Date.parse('2026-12-29T12:00:00Z');
const next = Date.parse('2026-12-30T00:00:05Z');
function fixture(t, { limit = 10000000, holdToday = false, init = true } = {}) {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'tron-credit-'));
    const file = path.join(dir, 'budget.json');
    t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
    let time = day;
    const clock = () => time;
    if (init) initializeCreditBudget(file, { now: time, holdToday });
    return {
        file, dir, clock,
        advance(value) { time = value; },
        budget: () => createDailyCreditBudget(file, { limit, clock }),
        state: () => JSON.parse(fs.readFileSync(file, 'utf8')),
    };
}
const denied = reason => error => error.creditBudget === true && error.message.endsWith(reason);
const ok = () => new Response('{}', { status: 200 });

test('strict configuration and complete fixed RPC credit costs', () => {
    assert.equal(parseDailyCreditLimit(), DEFAULT_DAILY_CREDIT_LIMIT);
    assert.equal(parseDailyCreditLimit('30000000'), 30000000);
    for (const bad of ['', '0', '-1', '1e6', '1.5', ' 100', '100 ', '30000001', null, 100])
        assert.throws(() => parseDailyCreditLimit(bad));
    assert.deepEqual(RPC_CREDIT_COSTS, {
        getnowblock: 80, getblockbynum: 80, gettransactioninfobyblocknum: 1000,
        gettransactioninfobyid: 80, eth_getLogs: 255,
    });
});

test('each RPC cost is charged before fetch starts; per-cycle reset cannot reset day', async t => {
    const f = fixture(t);
    const budget = f.budget();
    let expected = 0;
    let calls = 0;
    const rpc = createRpcClient('test', async (url, opts) => {
        calls++;
        assert.equal(f.state().spent, expected);
        return new Response(url.endsWith('/jsonrpc') ? '{"jsonrpc":"2.0","id":1,"result":[]}' : '{}');
    }, { budget });
    for (const [method, cost] of Object.entries(RPC_CREDIT_COSTS)) {
        expected += cost;
        await rpc.rpc(method);
    }
    assert.equal(calls, 5);
    assert.equal(rpc.stats().rpc_estimated_credits, expected);
    rpc.reset();
    assert.equal(rpc.stats().rpc_requests, 0);
    assert.equal(rpc.stats().scanner_credit_spent, expected);
});

test('exact cap and restart persisted; denied calls never invoke fetch', async t => {
    const f = fixture(t, { limit: 160 });
    let calls = 0;
    const make = () => createRpcClient('test', async () => { calls++; return ok(); }, { budget: f.budget() });
    let rpc = make();
    await rpc.rpc('getnowblock');
    rpc = make();
    await rpc.rpc('getblockbynum');
    await assert.rejects(rpc.rpc('getnowblock'), denied('local_credit_budget_exhausted'));
    rpc = make();
    await assert.rejects(rpc.rpc('getnowblock'), denied('local_credit_budget_exhausted'));
    assert.equal(calls, 2);
    assert.equal(f.state().spent, 160);
    assert.equal(rpc.stats().rpc_requests, 0);
    assert.equal(rpc.stats().scanner_credit_remaining, 0);
    f.advance(next);
    await rpc.rpc('getnowblock');
    assert.equal(f.state().spent, 80);
    assert.equal(f.state().pause, null);
    assert.equal(f.state().utc_day, '2026-12-30');
});

test('hold on exhausted installation day survives restart and exclusive init refuses overwrite', async t => {
    const f = fixture(t, { holdToday: true });
    const old = fs.readFileSync(f.file, 'utf8');
    assert.throws(() => initializeCreditBudget(f.file, { now: day, holdToday: false }), { code: 'EEXIST' });
    let budget = f.budget();
    assert.throws(() => budget.reserve('getnowblock'), denied('initial_hold'));
    assert.equal(fs.readFileSync(f.file, 'utf8'), old);
    assert.equal(budget.stats().scanner_credit_remaining, 0);
    f.advance(next);
    budget = f.budget();
    budget.reserve('getnowblock');
    assert.equal(f.state().spent, 80);
});

test('missing, corrupt, invalid-date, future or wrong-version state blocks requests', async t => {
    const f = fixture(t, { init: false });
    let calls = 0;
    const rpc = createRpcClient('test', async () => { calls++; return ok(); }, { budget: f.budget() });
    const reject = () => assert.rejects(rpc.rpc('getnowblock'), denied('budget_state_unavailable'));
    await reject();
    for (const bad of [
        '{', '{"version":2,"utc_day":"2026-12-29","spent":0,"pause":null}',
        '{"version":1,"utc_day":"2026-02-31","spent":0,"pause":null}',
        '{"version":1,"utc_day":"2026-12-30","spent":0,"pause":null}',
        '{"version":1,"utc_day":"2026-12-29","spent":-1,"pause":null}',
        '{"version":1,"utc_day":"2026-12-29","spent":30000001,"pause":null}',
        '{"version":1,"utc_day":"2026-12-29","spent":0,"pause":"bogus"}',
    ]) {
        fs.writeFileSync(f.file, bad);
        await reject();
        assert.equal(fs.readFileSync(f.file, 'utf8'), bad);
    }
    assert.equal(calls, 0);
    assert.equal(rpc.stats().scanner_credit_state_ok, 0);
});

test('missing and non-file state are never recreated automatically', t => {
    const f = fixture(t, { init: false });
    const budget = f.budget();
    assert.throws(() => budget.reserve('getnowblock'), denied('budget_state_unavailable'));
    assert.equal(fs.existsSync(f.file), false);
    fs.mkdirSync(f.file);
    assert.throws(() => budget.reserve('getnowblock'), denied('budget_state_unavailable'));
});

test('network failure and ordinary HTTP 429 are charged; rate limit does not reset or pause the day', async t => {
    const f = fixture(t);
    const budget = f.budget();
    let calls = 0;
    const rpc = createRpcClient('test', async () => {
        calls++;
        if (calls === 1) throw new Error('test network failure');
        if (calls === 2) return new Response('rate limited', { status: 429 });
        return ok();
    }, { budget });
    await assert.rejects(rpc.rpc('getnowblock'), /network_error/);
    await assert.rejects(rpc.rpc('getblockbynum'), e => e.status === 429 && !e.dailyQuota && retryDelay(e) >= 60000);
    assert.equal(f.state().spent, 160);
    assert.equal(f.state().pause, null);
    await rpc.rpc('getnowblock');
    assert.equal(f.state().spent, 240);
});

for (const status of [403, 429, 200]) {
    test('provider daily quota persists across restart (HTTP ' + status + ')', async t => {
        const f = fixture(t);
        const quota = status === 200
            ? new Response('{"Error":"exceed the user daily usage"}')
            : new Response('exceed the user daily usage', { status });
        let calls = 0;
        const make = () => createRpcClient('test', async () => {
            calls++;
            return calls === 1 ? quota : ok();
        }, { budget: f.budget() });
        let error;
        await assert.rejects(make().rpc('getnowblock'), e => {
            error = e;
            return denied('provider_daily_quota_exceeded')(e) && e.dailyQuota;
        });
        assert.equal(retryDelay(error), next - day);
        assert.equal(f.state().spent, 80);
        assert.equal(f.state().pause, 'provider_daily_quota_exceeded');
        await assert.rejects(make().rpc('getnowblock'), denied('provider_daily_quota_exceeded'));
        assert.equal(calls, 1);
        f.advance(next);
        await make().rpc('getnowblock');
        assert.equal(calls, 2);
        assert.equal(f.state().spent, 80);
    });
}

test('no RPC starts within 30 seconds before UTC rollover', t => {
    const f = fixture(t);
    const budget = f.budget();
    f.advance(Date.parse('2026-12-29T23:59:30Z'));
    assert.throws(() => budget.reserve('getnowblock'), e => denied('utc_rollover_hold')(e) && retryDelay(e) === 35000);
    assert.equal(f.state().spent, 0);
    f.advance(next);
    budget.reserve('getnowblock');
    assert.equal(f.state().spent, 80);
});

test('unknown methods cannot spend or fetch', async t => {
    const f = fixture(t);
    const budget = f.budget();
    assert.throws(() => budget.reserve('constructor'), /Unknown scanner RPC/);
    await assert.rejects(createRpcClient('test', () => assert.fail('unexpected fetch'), { budget }).rpc('constructor'), /Unsupported/);
    assert.equal(f.state().spent, 0);
});

test('atomic rename failure blocks HTTP and latches until restart', async t => {
    const f = fixture(t);
    const budget = f.budget();
    const original = fs.renameSync;
    let calls = 0;
    try {
        fs.renameSync = () => { throw new Error('simulated disk failure'); };
        const rpc = createRpcClient('test', async () => { calls++; return ok(); }, { budget });
        await assert.rejects(rpc.rpc('getnowblock'), denied('budget_state_write_failed'));
    } finally { fs.renameSync = original; }
    assert.equal(f.state().spent, 0);
    assert.deepEqual(fs.readdirSync(f.dir), ['budget.json']);
    assert.throws(() => budget.reserve('getnowblock'), denied('budget_state_unavailable'));
    assert.equal(calls, 0);
    f.budget().reserve('getnowblock');
    assert.equal(f.state().spent, 80);
});

test('bounded offline replay RPC client without budget retains old retry policy', async () => {
    const rpc = createRpcClient('test', async () => new Response('daily quota exceeded', { status: 429 }));
    await assert.rejects(rpc.rpc('getnowblock'), e => e.dailyQuota === true && !e.creditBudget && retryDelay(e) === 900000);
    assert.equal(Object.hasOwn(rpc.stats(), 'scanner_credit_day_utc'), false);
});
