import { scanBlock, validAddress } from './solidScan.mjs';
import { loadBlockReceipts } from './blockReceipts.mjs';

const validHash = value => typeof value === 'string' && /^[a-f0-9]{64}$/i.test(value);

export async function scanCycle({ rpc, internal, readCursor, writeCursor, batchSize = 50 }) {
    // Refresh the watched addresses before every batch. Do not retain stale lists.
    const list = await internal('GET', '/api/internal/tron-wallets');
    if (!Array.isArray(list) || !list.every(validAddress)) throw new Error('Invalid wallet list');
    const wallets = new Set(list);
    let cursor = readCursor();
    const head = await rpc('getnowblock');
    const n = head?.block_header?.raw_data?.number;
    if (!Number.isSafeInteger(n) || n < cursor.lastBlock || !validHash(head?.blockID)) {
        throw new Error('Solid head unavailable');
    }

    if (cursor.blockHash) {
        // If caught up, the finalized head itself proves the cursor hash.
        // If moving forward, preserve the existing explicit cursor verification.
        const previous = n === cursor.lastBlock
            ? head
            : await rpc('getblockbynum', { num: cursor.lastBlock });
        if (previous?.block_header?.raw_data?.number !== cursor.lastBlock ||
            previous?.blockID !== cursor.blockHash) {
            throw new Error('Cursor mismatch');
        }
    }

    const end = Math.min(n, cursor.lastBlock + batchSize);
    let processedBlocks = 0;
    let processedTransactions = 0;
    let observedEvents = 0;

    for (let number = cursor.lastBlock + 1; number <= end; number++) {
        const block = await rpc('getblockbynum', { num: number });
        // Check consistency with the previously returned solid head.
        if (number === n && block?.blockID !== head.blockID) throw new Error('Solid head mismatch');
        const receipts = await loadBlockReceipts({ block, number, rpc });
        await scanBlock({
            block,
            number,
            previousHash: cursor.blockHash,
            wallets,
            getInfo: async id => {
                const receipt = receipts.get(id);
                if (!receipt) throw new Error('Required receipt unavailable');
                return receipt;
            },
            deliver: async event => {
                const response = await internal('POST', '/api/crypto/tron-webhook', event);
                if (response?.ok !== true || !response.event_id) throw new Error('Observation not acknowledged');
                observedEvents++;
            },
            commit: async nextCursor => {
                await writeCursor(nextCursor);
                cursor = nextCursor;
            },
        });
        processedBlocks++;
        processedTransactions += receipts.size;
    }

    return {
        cursor: cursor.lastBlock,
        head: n,
        lag: n - cursor.lastBlock,
        blocks: processedBlocks,
        transactions: processedTransactions,
        events: observedEvents,
        wallets: wallets.size,
    };
}
