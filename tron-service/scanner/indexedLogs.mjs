import { address, amount, validAddress, USDT, TOPIC } from './solidScan.mjs';

const alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
const RECIPIENT_LIMIT = 200; // Conservative chunk size; provider may impose a lower limit.

export function addressHex(value) {
    if (!validAddress(value)) throw new Error('Invalid indexed wallet address');
    let n = 0n;
    for (const c of value) n = n * 58n + BigInt(alphabet.indexOf(c));
    return n.toString(16).slice(2, 42).toLowerCase();
}

function hex(value, length) {
    if (typeof value !== 'string' || !new RegExp('^0x[0-9a-f]{' + length + '}$', 'i').test(value)) {
        throw new Error('Invalid indexed log hex');
    }
    return value.slice(2).toLowerCase();
}

function quantity(value) {
    if (typeof value !== 'string' || !/^0x(?:0|[1-9a-f][0-9a-f]*)$/i.test(value)) {
        throw new Error('Invalid indexed log quantity');
    }
    const n = Number(BigInt(value));
    if (!Number.isSafeInteger(n)) throw new Error('Unsafe indexed log quantity');
    return n;
}

const blockTag = number => '0x' + number.toString(16);
const token = addressHex(USDT);

export async function loadIndexedLogs({ rpc, start, end, wallets }) {
    if (!Number.isSafeInteger(start) || !Number.isSafeInteger(end) || start < 1 || end < start || end - start >= 50) {
        throw new Error('Invalid indexed block range');
    }
    const topics = [...wallets].map(wallet => '0'.repeat(24) + addressHex(wallet));
    const byBlock = new Map();
    const seen = new Set();

    for (let offset = 0; offset < topics.length; offset += RECIPIENT_LIMIT) {
        const chunk = topics.slice(offset, offset + RECIPIENT_LIMIT);
        const recipients = new Set(chunk);
        const logs = await rpc('eth_getLogs', {
            fromBlock: blockTag(start),
            toBlock: blockTag(end),
            address: '0x' + token,
            topics: ['0x' + TOPIC, null, chunk.map(item => '0x' + item)],
        });
        if (!Array.isArray(logs)) throw new Error('Invalid indexed log list');

        for (const log of logs) {
            if (log?.removed === true || (log?.removed !== undefined && log.removed !== false)) {
                throw new Error('Removed indexed log');
            }
            const block = quantity(log?.blockNumber);
            if (block < start || block > end || hex(log.address, 40) !== token) {
                throw new Error('Indexed log outside filter');
            }
            if (!Array.isArray(log.topics) || log.topics.length !== 3 || hex(log.topics[0], 64) !== TOPIC) {
                throw new Error('Invalid indexed transfer topics');
            }
            const from = hex(log.topics[1], 64);
            const to = hex(log.topics[2], 64);
            if (!/^0{24}[0-9a-f]{40}$/.test(from) || !recipients.has(to)) {
                throw new Error('Indexed recipient outside filter');
            }
            const txid = hex(log.transactionHash, 64);
            const block_hash = hex(log.blockHash, 64);
            const logIndex = quantity(log.logIndex);
            const key = [block_hash, txid, logIndex].join(':');
            if (seen.has(key)) throw new Error('Duplicate indexed log');
            seen.add(key);
            const units = BigInt('0x' + hex(log.data, 64));
            const event = {
                type: 'USDT', txid, block, block_hash,
                from: address('41' + from.slice(24)),
                to: address('41' + to.slice(24)),
                amount: amount(units),
            };
            // Keep zero transfers for block/hash/transaction validation, but not crediting.
            const entries = byBlock.get(block) ?? [];
            entries.push({ event, positive: units > 0n });
            byBlock.set(block, entries);
        }
    }

    return byBlock;
}

export function indexedCandidates(block, entries) {
    const hashes = new Set((block.transactions ?? []).map(tx => String(tx.txID).toLowerCase()));
    const candidates = new Set();
    for (const { event, positive } of entries) {
        if (event.block_hash !== block.blockID?.toLowerCase() || !hashes.has(event.txid)) {
            throw new Error('Indexed log block/transaction mismatch');
        }
        // Zero transfers do not generate deposit events.
        if (positive) candidates.add(event.txid);
    }
    return candidates;
}

function eventKey(event) {
    return JSON.stringify([
        event.txid.toLowerCase(), event.block, event.block_hash.toLowerCase(),
        event.from, event.to, event.amount,
    ]);
}

export function assertIndexedParity(entries, events) {
    const expected = entries.filter(item => item.positive).map(item => eventKey(item.event)).sort();
    const actual = events.filter(event => event.type === 'USDT').map(eventKey).sort();
    if (expected.length !== actual.length || expected.some((key, index) => key !== actual[index])) {
        throw new Error('Indexed USDT receipt parity mismatch');
    }
}
