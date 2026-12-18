const validHash = value =>
    typeof value === 'string' &&
    /^[a-f0-9]{64}$/i.test(value);

export function buildReceiptIndex(block, number, receipts) {
    if (!Number.isSafeInteger(number) || number < 1) {
        throw new Error('Invalid block number');
    }

    if (block?.block_header?.raw_data?.number !== number) {
        throw new Error('Unexpected block number');
    }

    const transactions = block.transactions ?? [];

    if (!Array.isArray(transactions)) {
        throw new Error('Invalid block transactions');
    }

    if (!Array.isArray(receipts)) {
        throw new Error('Invalid batch receipts response');
    }

    const transactionIds = new Set();

    for (const transaction of transactions) {
        const id = transaction?.txID;

        if (!validHash(id)) {
            throw new Error('Invalid transaction ID');
        }

        if (transactionIds.has(id)) {
            throw new Error('Duplicate block transaction');
        }

        transactionIds.add(id);
    }

    const index = new Map();

    for (const receipt of receipts) {
        const id = receipt?.id;

        if (!validHash(id)) {
            throw new Error('Invalid receipt ID');
        }

        if (receipt.blockNumber !== number) {
            throw new Error('Receipt block mismatch');
        }

        if (!transactionIds.has(id)) {
            throw new Error('Unexpected receipt');
        }

        if (index.has(id)) {
            throw new Error('Duplicate receipt');
        }

        index.set(id, receipt);
    }

    if (index.size !== transactionIds.size) {
        throw new Error(
            `Incomplete batch receipts: expected=${transactionIds.size} received=${index.size}`
        );
    }

    return index;
}

export async function loadBlockReceipts({
                                            block,
                                            number,
                                            rpc
                                        }) {
    const receipts = await rpc(
        'gettransactioninfobyblocknum',
        { num: number }
    );

    return buildReceiptIndex(block, number, receipts);
}
