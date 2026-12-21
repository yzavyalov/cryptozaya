import fs from 'node:fs';
import { randomBytes } from 'node:crypto';

const hash = value =>
    typeof value === 'string' &&
    /^0x[0-9a-f]{64}$/i.test(value);

const address = value =>
    typeof value === 'string' &&
    /^0x[0-9a-f]{40}$/i.test(value);

const TRANSFER_TOPIC =
    '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

function sameHex(a, b) {
    return typeof a === 'string' &&
        typeof b === 'string' &&
        a.toLowerCase() === b.toLowerCase();
}

export class ScannerError extends Error {
    constructor(operation, block, cause) {
        super('Scanner operation failed', { cause });

        this.name = 'ScannerError';
        this.operation = operation;
        this.block = block;
    }
}

export async function scannerOperation(operation, block, action) {
    try {
        return await action();
    } catch (error) {
        if (error instanceof ScannerError) {
            throw error;
        }

        throw new ScannerError(operation, block, error);
    }
}

export function amount(value, decimals) {
    if (
        typeof value !== 'bigint' ||
        value < 0n ||
        !Number.isSafeInteger(decimals) ||
        decimals < 1 ||
        decimals > 255
    ) {
        throw Error('Invalid amount');
    }

    const s = value.toString().padStart(decimals + 1, '0');

    return s.slice(0, -decimals) +
        '.' +
        s.slice(-decimals);
}

export function loadCursor(file, start) {
    if (!fs.existsSync(file)) {
        if (!Number.isSafeInteger(start) || start < 1) {
            throw Error('Explicit start block required');
        }

        return {
            lastBlock: start - 1,
            blockHash: null
        };
    }

    const state = JSON.parse(
        fs.readFileSync(file, 'utf8')
    );

    if (
        state.version !== 1 ||
        state.chainId !== 1 ||
        !Number.isSafeInteger(state.lastBlock) ||
        state.lastBlock < 1 ||
        !hash(state.blockHash)
    ) {
        throw Error('Invalid cursor');
    }

    return state;
}

export function saveCursor(file, block) {
    if (
        !Number.isSafeInteger(block.number) ||
        block.number < 1 ||
        !hash(block.hash)
    ) {
        throw Error('Invalid cursor block');
    }

    const tmp = file +
        '.' +
        randomBytes(8).toString('hex') +
        '.tmp';

    try {
        const fd = fs.openSync(tmp, 'wx', 0o600);

        try {
            fs.writeFileSync(
                fd,
                JSON.stringify({
                    version: 1,
                    chainId: 1,
                    lastBlock: block.number,
                    blockHash: block.hash
                })
            );

            fs.fsyncSync(fd);
        } finally {
            fs.closeSync(fd);
        }

        fs.renameSync(tmp, file);
    } finally {
        if (fs.existsSync(tmp)) {
            fs.unlinkSync(tmp);
        }
    }
}

export async function scanBlock({
                                    provider,
                                    number,
                                    previousHash,
                                    wallets,
                                    tokens,
                                    deliver,
                                    commit,
                                    prefetchedLogs
                                }) {
    return scannerOperation(
        'scanBlock',
        number,
        async () => {
            const stats = {
                blocks: 0,
                transactions: 0,
                logs: 0,
                events: 0,
                receipts: 0,
                receiptCacheHits: 0,
                rpcRequests: 0
            };

            async function rpc(operation, action) {
                stats.rpcRequests++;

                return scannerOperation(
                    operation,
                    number,
                    action
                );
            }

            const block = await rpc(
                'eth_getBlockByNumber',
                () => provider.getBlock(number, true)
            );

            if (
                !block ||
                block.number !== number ||
                !hash(block.hash) ||
                !hash(block.parentHash) ||
                (
                    previousHash &&
                    !sameHex(block.parentHash, previousHash)
                )
            ) {
                throw Error('Block continuity failure');
            }

            const transactions = block.prefetchedTransactions;

            if (
                !Array.isArray(transactions) ||
                !Array.isArray(block.transactions) ||
                transactions.length !== block.transactions.length
            ) {
                throw Error('Incomplete block transactions');
            }

            stats.transactions = transactions.length;

            const transactionIds = new Set();

            for (const [index, tx] of transactions.entries()) {
                if (
                    !hash(tx.hash) ||
                    transactionIds.has(tx.hash.toLowerCase()) ||
                    !sameHex(tx.hash, block.transactions[index]) ||
                    !address(tx.from) ||
                    (tx.to !== null && !address(tx.to)) ||
                    typeof tx.value !== 'bigint' ||
                    tx.value < 0n
                ) {
                    throw Error('Invalid block transaction');
                }

                transactionIds.add(tx.hash.toLowerCase());
            }

            const receiptCache = new Map();
            const events = [];
            const eventKeys = new Set();

            async function getReceipt(txid) {
                const key = txid.toLowerCase();

                if (!transactionIds.has(key)) {
                    throw Error('Receipt transaction outside block');
                }

                if (receiptCache.has(key)) {
                    stats.receiptCacheHits++;

                    return receiptCache.get(key);
                }

                const receipt = await rpc(
                    'eth_getTransactionReceipt',
                    () => provider.getTransactionReceipt(txid)
                );

                if (
                    !receipt ||
                    !sameHex(receipt.hash, txid) ||
                    !sameHex(receipt.blockHash, block.hash) ||
                    receipt.blockNumber !== number ||
                    ![0, 1].includes(receipt.status) ||
                    !Array.isArray(receipt.logs)
                ) {
                    throw Error('Receipt unavailable or invalid');
                }

                receiptCache.set(key, receipt);

                stats.receipts++;

                return receipt;
            }

            function addEvent(event) {
                const key = [
                    event.txid.toLowerCase(),
                    event.type,
                    event.event_index
                ].join(':');

                if (eventKeys.has(key)) {
                    throw Error('Duplicate deposit event');
                }

                eventKeys.add(key);
                events.push(event);
            }

            // Native ETH transfers.

            for (const tx of transactions) {
                if (
                    !tx.to ||
                    !wallets.has(tx.to.toLowerCase()) ||
                    tx.value === 0n
                ) {
                    continue;
                }

                const receipt = await getReceipt(tx.hash);

                if (receipt.status !== 1) {
                    continue;
                }

                addEvent({
                    txid: tx.hash,
                    type: 'ETH',
                    from: tx.from,
                    to: tx.to,
                    amount: amount(tx.value, 18),
                    event_index: 0,
                    token_address: null,
                    block: number,
                    block_hash: block.hash
                });
            }

            // ERC20 transfers.

            const logs = prefetchedLogs !== undefined
                ? prefetchedLogs
                : tokens.size === 0
                ? []
                : await rpc(
                    'eth_getLogs',
                    () => provider.getLogs({
                        blockHash: block.hash,
                        address: [...tokens.keys()],
                        topics: [TRANSFER_TOPIC]
                    })
                );

            if (!Array.isArray(logs)) {
                throw Error('Invalid logs response');
            }

            stats.logs = logs.length;

            const logIndexes = new Set();

            for (const log of logs) {
                if (
                    log.removed !== false ||
                    !sameHex(log.blockHash, block.hash) ||
                    log.blockNumber !== number ||
                    !hash(log.transactionHash) ||
                    !transactionIds.has(
                        log.transactionHash.toLowerCase()
                    ) ||
                    !Number.isSafeInteger(log.index) ||
                    log.index < 0 ||
                    log.index > 2147483647 ||
                    !address(log.address) ||
                    !tokens.has(log.address.toLowerCase()) ||
                    !Array.isArray(log.topics) ||
                    log.topics.length !== 3 ||
                    !sameHex(log.topics[0], TRANSFER_TOPIC) ||
                    !/^0x0{24}[0-9a-f]{40}$/i.test(log.topics[1]) ||
                    !/^0x0{24}[0-9a-f]{40}$/i.test(log.topics[2]) ||
                    !hash(log.data)
                ) {
                    throw Error('Invalid transfer log');
                }

                if (logIndexes.has(log.index)) {
                    throw Error('Duplicate block log index');
                }

                logIndexes.add(log.index);

                const to = '0x' +
                    log.topics[2].slice(-40).toLowerCase();

                const value = BigInt(log.data);

                if (!wallets.has(to) || value === 0n) {
                    continue;
                }

                const receipt = await getReceipt(
                    log.transactionHash
                );

                if (receipt.status !== 1) {
                    throw Error('Log receipt execution mismatch');
                }

                const matchingLog = receipt.logs.some(item =>
                    item.index === log.index &&
                    sameHex(item.address, log.address) &&
                    sameHex(item.data, log.data) &&
                    Array.isArray(item.topics) &&
                    item.topics.length === log.topics.length &&
                    item.topics.every(
                        (value, index) =>
                            sameHex(value, log.topics[index])
                    )
                );

                if (!matchingLog) {
                    throw Error('Log receipt mismatch');
                }

                addEvent({
                    txid: log.transactionHash,
                    type: tokens.get(log.address.toLowerCase()),
                    from: '0x' + log.topics[1].slice(-40),
                    to,
                    amount: amount(value, 6),
                    event_index: log.index,
                    token_address: log.address,
                    block: number,
                    block_hash: block.hash
                });
            }

            // Deliver only after validating the entire block.

            for (const event of events) {
                await scannerOperation(
                    'deliverWebhook',
                    number,
                    () => deliver(event)
                );

                stats.events++;
            }

            // Never advance the cursor before delivery succeeds.

            await scannerOperation(
                'saveCursor',
                number,
                () => commit(block)
            );

            stats.blocks = 1;

            return stats;
        }
    );
}
