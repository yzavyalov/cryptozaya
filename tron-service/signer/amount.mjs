// TronWeb native transfer takes a JS number. Reject amounts beyond exact integer range.
export function exactSun(amount) {
    if (typeof amount !== 'string' || !/^[0-9]{1,18}(?:\.[0-9]{1,6})?$/.test(amount)) {
        throw new Error('Invalid decimal amount');
    }
    const [whole, fraction = ''] = amount.split('.');
    const units = BigInt(whole) * 1000000n + BigInt(fraction.padEnd(6, '0'));
    if (units <= 0n || units > BigInt(Number.MAX_SAFE_INTEGER)) throw new Error('Amount outside exact range');
    return Number(units);
}
