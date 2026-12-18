import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

import {
    amount,
    loadCursor,
    saveCursor,
    scanBlock,
    ScannerError
} from './finalizedScan.mjs';

const NUMBER = 26658210;

const BLOCK_HASH = '0x' + 'a'.repeat(64);
const PARENT_HASH = '0x' + 'b'.repeat(64);
const TX_HASH = '0x' + 'c'.repeat(64);

const FROM = '0x' + '1'.repeat(40);
const TO = '0x' + '2'.repeat(40);
const OTHER = '0x' + '3'.repeat(40);

const USDT = '0xdac17f958d2ee523a2206206994597c13d831ec7';
const USDC = '0xa0b86991c6218b36c1d19d4a2e9eb0ce3606eb48';

const TOPIC =
    '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

function addressTopic(address) {
    return '0x' +
        address.slice(2).padStart(64, '0');
}

function valueHex(value) {
    return '0x' +
        value.toString(16).padStart(64, '0');
}

function transferLog({
                         token = USDT,
                         index = 1,
                         to = TO,
                         value = 2500000n
                     } = {}) {
    return {
        removed: false,
        blockHash: BLOCK_HASH,
        blockNumber: NUMBER,
        transactionHash: TX_HASH,
        index,
        address: token,
        topics: [
            TOPIC,
            addressTopic(FROM),
            addressTopic(to)
        ],
        data: valueHex(value)
    };
}

function fixture() {
    const tx = {
        hash: TX_HASH,
        from: FROM,
        to: TO,
        value: 1000000000000000000n
    };

    const block = {
        number: NUMBER,
        hash: BLOCK_HASH,
        parentHash: PARENT_HASH,
        transactions: [TX_HASH],
        prefetchedTransactions: [tx]
    };

    const receipt = {
        hash: TX_HASH,
        blockHash: BLOCK_HASH,
        blockNumber: NUMBER,
        status: 1,
        logs: []
    };

    const calls = {
        block: 0,
        logs: 0,
        receipts: 0,
        commits: 0
    };

    const delivered = [];
    const logs = [];

    const provider = {
        async getBlock(number, prefetch) {
            calls.block++;

            assert.equal(number, NUMBER);
            assert.equal(prefetch, true);

            return block;
        },

        async getLogs(filter) {
            calls.logs++;

            assert.equal(filter.blockHash, BLOCK_HASH);

            return logs;
        },

        async getTransactionReceipt(txid) {
            calls.receipts++;

            assert.equal(txid, TX_HASH);

            return receipt;
        }
    };

    const options = {
        provider,
        number: NUMBER,
        previousHash: PARENT_HASH,
        wallets: new Set([TO]),
        tokens: new Map([
            [USDT, 'USDT'],
            [USDC, 'USDC']
        ]),

        deliver: async event => {
            delivered.push(event);
        },

        commit: async value => {
            assert.equal(value.hash, BLOCK_HASH);
            calls.commits++;
        }
    };

    return {
        tx,
        block,
        receipt,
        calls,
        delivered,
        logs,
        provider,
        options
    };
}

function hasCause(message) {
    return error =>
        error instanceof ScannerError &&
        error.cause?.message === message;
}

test('Exact ETH amount', () => {
    assert.equal(
        amount(1000000000000000001n, 18),
        '1.000000000000000001'
    );
});

test('Exact token amount', () => {
    assert.equal(
        amount(2500001n, 6),
        '2.500001'
    );
});

test('Invalid amount rejected', () => {
    assert.throws(
        () => amount(-1n, 18),
        /Invalid amount/
    );
});

test('Native ETH deposit', async () => {
    const f = fixture();

    const stats = await scanBlock(f.options);

    assert.equal(f.delivered.length, 1);
    assert.equal(f.delivered[0].type, 'ETH');

    assert.equal(
        f.delivered[0].amount,
        '1.000000000000000000'
    );

    assert.equal(f.calls.receipts, 1);
    assert.equal(f.calls.commits, 1);
    assert.equal(stats.blocks, 1);
    assert.equal(stats.transactions, 1);
    assert.equal(stats.events, 1);
    assert.equal(stats.rpcRequests, 3);
});

test('Unrelated ETH transfer ignored', async () => {
    const f = fixture();

    f.tx.to = OTHER;

    const stats = await scanBlock(f.options);

    assert.equal(f.delivered.length, 0);
    assert.equal(f.calls.receipts, 0);
    assert.equal(f.calls.commits, 1);
    assert.equal(stats.rpcRequests, 2);
});

test('Failed ETH transfer ignored', async () => {
    const f = fixture();

    f.receipt.status = 0;

    await scanBlock(f.options);

    assert.equal(f.delivered.length, 0);
    assert.equal(f.calls.commits, 1);
});

test('USDT deposit', async () => {
    const f = fixture();

    f.tx.to = OTHER;
    f.tx.value = 0n;

    const log = transferLog();

    f.logs.push(log);
    f.receipt.logs.push(log);

    await scanBlock(f.options);

    assert.equal(f.delivered.length, 1);
    assert.equal(f.delivered[0].type, 'USDT');
    assert.equal(f.delivered[0].amount, '2.500000');
    assert.equal(f.delivered[0].event_index, 1);
    assert.equal(f.calls.commits, 1);
});

test('USDC deposit', async () => {
    const f = fixture();

    f.tx.to = OTHER;
    f.tx.value = 0n;

    const log = transferLog({
        token: USDC,
        value: 1234567n
    });

    f.logs.push(log);
    f.receipt.logs.push(log);

    await scanBlock(f.options);

    assert.equal(f.delivered.length, 1);
    assert.equal(f.delivered[0].type, 'USDC');
    assert.equal(f.delivered[0].amount, '1.234567');
});

test('Receipt reused for multiple token transfers', async () => {
    const f = fixture();

    f.tx.to = OTHER;
    f.tx.value = 0n;

    const first = transferLog({ index: 1 });

    const second = transferLog({
        token: USDC,
        index: 2
    });

    f.logs.push(first, second);
    f.receipt.logs.push(first, second);

    const stats = await scanBlock(f.options);

    assert.equal(f.delivered.length, 2);
    assert.equal(f.calls.receipts, 1);
    assert.equal(stats.receipts, 1);
    assert.equal(stats.receiptCacheHits, 1);
});

test('Receipt reused across ETH and token transfers', async () => {
    const f = fixture();

    const log = transferLog();

    f.logs.push(log);
    f.receipt.logs.push(log);

    const stats = await scanBlock(f.options);

    assert.equal(f.delivered.length, 2);
    assert.equal(f.calls.receipts, 1);
    assert.equal(stats.receiptCacheHits, 1);
});

test('Unrelated token transfer ignored', async () => {
    const f = fixture();

    f.tx.to = OTHER;
    f.tx.value = 0n;

    f.logs.push(transferLog({ to: OTHER }));

    await scanBlock(f.options);

    assert.equal(f.delivered.length, 0);
    assert.equal(f.calls.receipts, 0);
    assert.equal(f.calls.commits, 1);
});

test('Zero token amount ignored', async () => {
    const f = fixture();

    f.tx.to = OTHER;
    f.tx.value = 0n;

    f.logs.push(transferLog({ value: 0n }));

    await scanBlock(f.options);

    assert.equal(f.delivered.length, 0);
    assert.equal(f.calls.receipts, 0);
});

test('Empty block', async () => {
    const f = fixture();

    f.block.transactions = [];
    f.block.prefetchedTransactions = [];

    const stats = await scanBlock(f.options);

    assert.equal(stats.transactions, 0);
    assert.equal(stats.events, 0);
    assert.equal(f.calls.commits, 1);
});

test('Wrong parent hash rejected', async () => {
    const f = fixture();

    f.block.parentHash = '0x' + 'd'.repeat(64);

    await assert.rejects(
        scanBlock(f.options),
        hasCause('Block continuity failure')
    );

    assert.equal(f.calls.commits, 0);
    assert.equal(f.delivered.length, 0);
});

test('Incomplete transactions rejected', async () => {
    const f = fixture();

    f.block.prefetchedTransactions = [];

    await assert.rejects(
        scanBlock(f.options),
        hasCause('Incomplete block transactions')
    );

    assert.equal(f.calls.commits, 0);
});

test('Duplicate transaction rejected', async () => {
    const f = fixture();

    f.block.transactions.push(TX_HASH);
    f.block.prefetchedTransactions.push(f.tx);

    await assert.rejects(
        scanBlock(f.options),
        hasCause('Invalid block transaction')
    );

    assert.equal(f.calls.commits, 0);
});

test('Wrong receipt block number rejected', async () => {
    const f = fixture();

    f.receipt.blockNumber = NUMBER + 1;

    await assert.rejects(
        scanBlock(f.options),
        hasCause('Receipt unavailable or invalid')
    );

    assert.equal(f.calls.commits, 0);
});

test('Wrong receipt block hash rejected', async () => {
    const f = fixture();

    f.receipt.blockHash = PARENT_HASH;

    await assert.rejects(
        scanBlock(f.options),
        hasCause('Receipt unavailable or invalid')
    );

    assert.equal(f.calls.commits, 0);
});

test('Missing receipt rejected', async () => {
    const f = fixture();

    f.provider.getTransactionReceipt = async () => null;

    await assert.rejects(
        scanBlock(f.options),
        hasCause('Receipt unavailable or invalid')
    );

    assert.equal(f.calls.commits, 0);
});

test('Duplicate transfer log rejected', async () => {
    const f = fixture();

    const log = transferLog();

    f.logs.push(log, log);
    f.receipt.logs.push(log);

    await assert.rejects(
        scanBlock(f.options),
        hasCause('Duplicate block log index')
    );

    assert.equal(f.delivered.length, 0);
    assert.equal(f.calls.commits, 0);
});

test('Removed log rejected', async () => {
    const f = fixture();

    const log = transferLog();

    log.removed = true;

    f.logs.push(log);

    await assert.rejects(
        scanBlock(f.options),
        hasCause('Invalid transfer log')
    );

    assert.equal(f.calls.commits, 0);
});

test('Missing log in receipt rejected', async () => {
    const f = fixture();

    f.logs.push(transferLog());

    await assert.rejects(
        scanBlock(f.options),
        hasCause('Log receipt mismatch')
    );

    assert.equal(f.delivered.length, 0);
    assert.equal(f.calls.commits, 0);
});

test('Failed token receipt rejected', async () => {
    const f = fixture();

    f.tx.value = 0n;
    f.receipt.status = 0;

    const log = transferLog();

    f.logs.push(log);
    f.receipt.logs.push(log);

    await assert.rejects(
        scanBlock(f.options),
        hasCause('Log receipt execution mismatch')
    );

    assert.equal(f.calls.commits, 0);
});

test('RPC error includes operation and block', async () => {
    const f = fixture();

    f.provider.getLogs = async () => {
        const error = Error('Invalid RPC response');

        error.code = 'BAD_DATA';

        throw error;
    };

    await assert.rejects(
        scanBlock(f.options),
        error =>
            error instanceof ScannerError &&
            error.operation === 'eth_getLogs' &&
            error.block === NUMBER &&
            error.cause.code === 'BAD_DATA'
    );

    assert.equal(f.delivered.length, 0);
    assert.equal(f.calls.commits, 0);
});

test('Webhook failure prevents cursor commit', async () => {
    const f = fixture();

    f.options.deliver = async () => {
        throw Error('Webhook failed');
    };

    await assert.rejects(
        scanBlock(f.options),
        error =>
            error instanceof ScannerError &&
            error.operation === 'deliverWebhook'
    );

    assert.equal(f.calls.commits, 0);
});

test('Commit happens after event delivery', async () => {
    const f = fixture();

    const sequence = [];

    f.options.deliver = async () => {
        sequence.push('deliver');
    };

    f.options.commit = async () => {
        sequence.push('commit');
    };

    await scanBlock(f.options);

    assert.deepEqual(sequence, [
        'deliver',
        'commit'
    ]);
});

test('Cursor save and load', () => {
    const dir = fs.mkdtempSync(
        path.join(os.tmpdir(), 'eth-scanner-test-')
    );

    try {
        const file = path.join(dir, 'cursor.json');

        assert.deepEqual(
            loadCursor(file, NUMBER),
            {
                lastBlock: NUMBER - 1,
                blockHash: null
            }
        );

        saveCursor(file, {
            number: NUMBER,
            hash: BLOCK_HASH
        });

        assert.deepEqual(
            loadCursor(file, NUMBER),
            {
                version: 1,
                chainId: 1,
                lastBlock: NUMBER,
                blockHash: BLOCK_HASH
            }
        );

        assert.equal(fs.readdirSync(dir).length, 1);
    } finally {
        fs.rmSync(dir, {
            recursive: true,
            force: true
        });
    }
});

test('Invalid cursor rejected', () => {
    const dir = fs.mkdtempSync(
        path.join(os.tmpdir(), 'eth-scanner-test-')
    );

    try {
        const file = path.join(dir, 'cursor.json');

        fs.writeFileSync(
            file,
            JSON.stringify({
                version: 1,
                chainId: 56,
                lastBlock: NUMBER,
                blockHash: BLOCK_HASH
            })
        );

        assert.throws(
            () => loadCursor(file, NUMBER),
            /Invalid cursor/
        );
    } finally {
        fs.rmSync(dir, {
            recursive: true,
            force: true
        });
    }
});
