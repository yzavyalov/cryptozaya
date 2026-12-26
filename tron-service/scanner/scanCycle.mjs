import { scanBlock, validAddress } from './solidScan.mjs';
import { loadBlockReceipts } from './blockReceipts.mjs';
import { loadIndexedLogs, indexedCandidates, assertIndexedParity } from './indexedLogs.mjs';

const validHash = value => typeof value === 'string' && /^[a-f0-9]{64}$/i.test(value);

export async function scanCycle({ rpc, internal, readCursor, writeCursor, batchSize = 50, mode = 'receipts', indexSafetyBlocks = 20, auditEvery = 100 }) {
    if (!['receipts', 'shadow', 'indexed'].includes(mode)) throw new Error('Invalid scan mode');
    if (!Number.isSafeInteger(batchSize) || batchSize < 1 || (mode !== 'receipts' && batchSize > 50)) throw new Error('Invalid batch size');
    if (!Number.isSafeInteger(indexSafetyBlocks) || indexSafetyBlocks < 0 ||
        !Number.isSafeInteger(auditEvery) || auditEvery < 1) throw new Error('Invalid indexed safety policy');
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

    // Give the hosted index time to catch up with the solid node.
    // The delay is not a completeness guarantee; sample full-receipt audits remain enabled.
    const eligibleHead = mode === 'receipts' ? n : Math.max(0, n - indexSafetyBlocks);
    const end = Math.min(eligibleHead, cursor.lastBlock + batchSize);
    const indexed = mode !== 'receipts' && end > cursor.lastBlock
        ? await loadIndexedLogs({ rpc, start: cursor.lastBlock + 1, end, wallets })
        : new Map();
    let processedBlocks = 0;
    let processedTransactions = 0;
    let observedEvents = 0;
    let auditedBlocks = 0;

    for (let number = cursor.lastBlock + 1; number <= end; number++) {
        const block = await rpc('getblockbynum', { num: number });
        // Check consistency with the previously returned solid head.
        if (number === n && block?.blockID !== head.blockID) throw new Error('Solid head mismatch');
        const entries = indexed.get(number) ?? [];
        const candidates = mode !== 'receipts' ? indexedCandidates(block, entries) : null;
        const audit = mode === 'shadow' || (mode === 'indexed' && number % auditEvery === 0);
        const useSingleReceipts = mode === 'indexed' && !audit;
        const receipts = useSingleReceipts ? new Map() : await loadBlockReceipts({ block, number, rpc });
        const events = [];
        let stagedCursor;
        const sendEvent = async event => {
            const response = await internal('POST', '/api/crypto/tron-webhook', event);
            if (response?.ok !== true || !response.event_id) throw new Error('Observation not acknowledged');
            observedEvents++;
        };
        await scanBlock({
            block,
            number,
            previousHash: cursor.blockHash,
            wallets,
            candidateTxIds: useSingleReceipts ? candidates : null,
            getInfo: async id => {
                if (useSingleReceipts && !receipts.has(id)) {
                    receipts.set(id, await rpc('gettransactioninfobyid', { value: id }));
                }
                const receipt = receipts.get(id);
                if (!receipt) throw new Error('Required receipt unavailable');
                return receipt;
            },
            deliver: async event => {
                if (mode === 'receipts') await sendEvent(event);
                else events.push(event);
            },
            commit: async nextCursor => {
                if (mode === 'receipts') {
                    await writeCursor(nextCursor);
                    cursor = nextCursor;
                } else stagedCursor = nextCursor;
            },
        });
        if (mode !== 'receipts') {
            assertIndexedParity(entries, events);
            if (audit) auditedBlocks++;
            if (!stagedCursor) throw new Error('Missing staged cursor');
            for (const event of events) await sendEvent(event);
            await writeCursor(stagedCursor);
            cursor = stagedCursor;
        }
        processedBlocks++;
        processedTransactions += (block.transactions ?? []).length;
    }

    return {
        cursor: cursor.lastBlock,
        head: n,
        lag: Math.max(0, eligibleHead - cursor.lastBlock),
        ...(mode !== 'receipts' ? { indexed_eligible_head: eligibleHead, indexed_audited_blocks: auditedBlocks } : {}),
        blocks: processedBlocks,
        transactions: processedTransactions,
        events: observedEvents,
        wallets: wallets.size,
    };
}
