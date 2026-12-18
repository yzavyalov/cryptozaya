import test from 'node:test';
import assert from 'node:assert/strict';

import {
    buildReceiptIndex,
    loadBlockReceipts
} from './blockReceipts.mjs';

import {
    scanBlock,
    address
} from './solidScan.mjs';

const NUMBER = 88977949;

const ID_A = 'a'.repeat(64);
const ID_B = 'b'.repeat(64);
const ID_C = 'c'.repeat(64);

function makeBlock(ids = [ID_A, ID_B]) {
    return {
        block_header: {
            raw_data: {
                number: NUMBER
            }
        },

        transactions: ids.map(txID => ({
            txID
        }))
    };
}

function makeReceipt(id, number = NUMBER) {
    return {
        id,
        blockNumber: number
    };
}

test('Complete batch receipts', () => {
    const index = buildReceiptIndex(
        makeBlock(),
        NUMBER,
        [
            makeReceipt(ID_A),
            makeReceipt(ID_B)
        ]
    );

    assert.equal(index.size, 2);
    assert.equal(index.get(ID_A).id, ID_A);
    assert.equal(index.get(ID_B).id, ID_B);
});

test('Receipt order does not matter', () => {
    const index = buildReceiptIndex(
        makeBlock(),
        NUMBER,
        [
            makeReceipt(ID_B),
            makeReceipt(ID_A)
        ]
    );

    assert.equal(index.size, 2);
    assert.equal(index.get(ID_A).id, ID_A);
});

test('Empty block', () => {
    const index = buildReceiptIndex(
        makeBlock([]),
        NUMBER,
        []
    );

    assert.equal(index.size, 0);
});

test('Missing receipts rejected', () => {
    assert.throws(() => {
        buildReceiptIndex(
            makeBlock(),
            NUMBER,
            [makeReceipt(ID_A)]
        );
    }, /Incomplete batch receipts/);
});

test('Duplicate receipts rejected', () => {
    assert.throws(() => {
        buildReceiptIndex(
            makeBlock(),
            NUMBER,
            [
                makeReceipt(ID_A),
                makeReceipt(ID_A)
            ]
        );
    }, /Duplicate receipt/);
});

test('Unexpected receipt rejected', () => {
    assert.throws(() => {
        buildReceiptIndex(
            makeBlock(),
            NUMBER,
            [
                makeReceipt(ID_A),
                makeReceipt(ID_C)
            ]
        );
    }, /Unexpected receipt/);
});

test('Wrong block receipt rejected', () => {
    assert.throws(() => {
        buildReceiptIndex(
            makeBlock(),
            NUMBER,
            [
                makeReceipt(ID_A),
                makeReceipt(ID_B, NUMBER + 1)
            ]
        );
    }, /Receipt block mismatch/);
});

test('Invalid RPC response rejected', () => {
    assert.throws(() => {
        buildReceiptIndex(
            makeBlock(),
            NUMBER,
            { Error: 'RPC failure' }
        );
    }, /Invalid batch receipts response/);
});

test('Duplicate block transaction rejected', () => {
    assert.throws(() => {
        buildReceiptIndex(
            makeBlock([ID_A, ID_A]),
            NUMBER,
            [makeReceipt(ID_A)]
        );
    }, /Duplicate block transaction/);
});

test('Invalid receipt ID rejected', () => {
    assert.throws(() => {
        buildReceiptIndex(
            makeBlock(),
            NUMBER,
            [makeReceipt('invalid')]
        );
    }, /Invalid receipt ID/);
});

test('Unexpected block number rejected', () => {
    assert.throws(() => {
        buildReceiptIndex(
            makeBlock(),
            NUMBER + 1,
            []
        );
    }, /Unexpected block number/);
});

test('Exactly one batch RPC request', async () => {
    let calls = 0;

    const index = await loadBlockReceipts({
        block: makeBlock(),
        number: NUMBER,

        rpc: async (endpoint, payload) => {
            calls++;

            assert.equal(
                endpoint,
                'gettransactioninfobyblocknum'
            );

            assert.deepEqual(payload, {
                num: NUMBER
            });

            return [
                makeReceipt(ID_A),
                makeReceipt(ID_B)
            ];
        }
    });

    assert.equal(calls, 1);
    assert.equal(index.size, 2);
});

test('RPC failure propagated', async () => {
    await assert.rejects(
        loadBlockReceipts({
            block: makeBlock(),
            number: NUMBER,

            rpc: async () => {
                throw new Error('HTTP 429');
            }
        }),

        /HTTP 429/
    );
});

test('Batch receipts integrate with existing scanner', async () => {
    const parentHash = 'd'.repeat(64);
    const blockHash = 'e'.repeat(64);

    const fromHex = '41' + '1'.repeat(40);
    const toHex = '41' + '2'.repeat(40);

    const block = {
        blockID: blockHash,

        block_header: {
            raw_data: {
                number: NUMBER,
                parentHash
            }
        },

        transactions: [
            {
                txID: ID_A,

                ret: [
                    { contractRet: 'SUCCESS' }
                ],

                raw_data: {
                    contract: [
                        {
                            type: 'TransferContract',

                            parameter: {
                                value: {
                                    owner_address: fromHex,
                                    to_address: toHex,
                                    amount: 1500000
                                }
                            }
                        }
                    ]
                }
            }
        ]
    };

    const receipts = buildReceiptIndex(
        block,
        NUMBER,
        [makeReceipt(ID_A)]
    );

    const events = [];
    const commits = [];

    await scanBlock({
        block,
        number: NUMBER,
        previousHash: parentHash,

        wallets: new Set([
            address(toHex)
        ]),

        getInfo: async id => receipts.get(id),

        deliver: async event => {
            events.push(event);
        },

        commit: async cursor => {
            commits.push(cursor);
        }
    });

    assert.equal(events.length, 1);
    assert.equal(events[0].type, 'TRX');
    assert.equal(events[0].amount, '1.500000');
    assert.equal(events[0].txid, ID_A);

    assert.deepEqual(commits, [
        {
            lastBlock: NUMBER,
            blockHash
        }
    ]);
});
