const TRANSFER_TOPIC = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';
const address = v => typeof v === 'string' && /^0x[0-9a-f]{40}$/i.test(v);

// Split only explicit query-size errors, never authentication or quota errors.
function sizeError(error) {
    const code = error?.info?.error?.code ?? error?.error?.code ?? error?.code;
    const message = String(error?.info?.error?.message ?? error?.error?.message ?? error?.message ?? '');
    return [-32005, -32602, -32000].includes(Number(code)) &&
        /block range|too many results|response size|query returned more|too many addresses|too many topics/i.test(message);
}

export async function fetchBatchLogs({provider, start, end, wallets, tokens, onRequest = () => {}}) {
    if (!Number.isSafeInteger(start) || !Number.isSafeInteger(end) || start < 1 || end < start || end - start >= 50) {
        throw Error('Invalid batch range');
    }
    const result = new Map();
    for (let n = start; n <= end; n++) result.set(n, []);
    const recipients = [...new Set([...wallets].map(v => {
        if (!address(v)) throw Error('Invalid wallet list');
        return '0x' + v.slice(2).toLowerCase().padStart(64, '0');
    }))];
    const contracts = [...tokens.keys()].map(v => {
        if (!address(v)) throw Error('Invalid token configuration');
        return v.toLowerCase();
    });
    if (!recipients.length || !contracts.length) return result;
    const seen = new Set();
    async function query(from, to, topics) {
        let logs;
        try {
            onRequest();
            logs = await provider.getLogs({fromBlock: from, toBlock: to,
                address: contracts, topics: [TRANSFER_TOPIC, null, topics]});
        } catch (error) {
            if (!sizeError(error)) throw error;
            if (from < to) {
                const mid = Math.floor((from + to) / 2);
                await query(from, mid, topics);
                await query(mid + 1, to, topics);
                return;
            }
            if (topics.length > 1) {
                const mid = Math.floor(topics.length / 2);
                await query(from, to, topics.slice(0, mid));
                await query(from, to, topics.slice(mid));
                return;
            }
            throw error;
        }
        if (!Array.isArray(logs)) throw Error('Invalid logs response');
        const allowed = new Set(topics);
        for (const log of logs) {
            if (!log || !Number.isSafeInteger(log.blockNumber) || log.blockNumber < from || log.blockNumber > to ||
                !Number.isSafeInteger(log.index) || log.index < 0 || log.removed !== false ||
                !address(log.address) || !contracts.includes(log.address.toLowerCase()) ||
                !Array.isArray(log.topics) || log.topics.length !== 3 ||
                log.topics[0]?.toLowerCase() !== TRANSFER_TOPIC ||
                typeof log.topics[2] !== 'string' || !allowed.has(log.topics[2].toLowerCase())) {
                throw Error('Invalid transfer log');
            }
            const key = `${log.blockNumber}:${log.index}`;
            if (seen.has(key)) throw Error('Duplicate block log index');
            seen.add(key);
            result.get(log.blockNumber).push(log);
        }
    }
    for (let i = 0; i < recipients.length; i += 100) await query(start, end, recipients.slice(i, i + 100));
    for (const logs of result.values()) logs.sort((a,b) => a.index - b.index);
    return result;
}
