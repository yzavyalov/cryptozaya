// Strict decoder for the small subset of TRON transactions supported here.
// Unknown fields, duplicate fields and non-canonical varints are rejected.
const fail = () => { throw new Error('Unsupported or malformed TRON transaction.'); };
const hex = bytes => Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');

export function fromHex(value) {
    if (typeof value !== 'string' || value.length === 0 || value.length > 8192 ||
        value.length % 2 !== 0 || !/^[0-9a-f]+$/i.test(value)) fail();
    return Uint8Array.from(value.match(/../g), byte => parseInt(byte, 16));
}

function varint(bytes, cursor) {
    let value = 0n;
    for (let i = 0; i < 10; i++) {
        if (cursor.i >= bytes.length) fail();
        const byte = bytes[cursor.i++];
        if (i === 9 && byte > 1) fail();
        value |= BigInt(byte & 127) << BigInt(7 * i);
        if (!(byte & 128)) {
            if (i && byte === 0) fail();
            return value;
        }
    }
    fail();
}

function fields(bytes, schema) {
    const result = new Map(), cursor = { i: 0 };
    while (cursor.i < bytes.length) {
        const tag = varint(bytes, cursor);
        const field = Number(tag >> 3n), wire = Number(tag & 7n);
        if (!Object.hasOwn(schema, field) || schema[field] !== wire || result.has(field)) fail();
        if (wire === 0) {
            const v = varint(bytes, cursor);
            if (v > 0x7fffffffffffffffn) fail();
            result.set(field, v);
        } else {
            const length = varint(bytes, cursor);
            if (length > BigInt(bytes.length - cursor.i)) fail();
            result.set(field, bytes.slice(cursor.i, cursor.i + Number(length)));
            cursor.i += Number(length);
        }
    }
    return result;
}

function must(map, field) {
    if (!map.has(field)) fail();
    return map.get(field);
}

function address(bytes) {
    if (bytes.length !== 21 || bytes[0] !== 0x41) fail();
    return hex(bytes);
}

export function decodeTronRaw(rawHex) {
    const raw = fields(fromHex(rawHex), {1:2, 4:2, 8:0, 11:2, 14:0, 18:0});
    if (must(raw, 1).length !== 2 || must(raw, 4).length !== 8) fail();
    const timestamp = must(raw, 14), expires = must(raw, 8);
    if (timestamp <= 0n || expires <= timestamp ||
        timestamp > BigInt(Number.MAX_SAFE_INTEGER) || expires > BigInt(Number.MAX_SAFE_INTEGER)) fail();
    const contract = fields(must(raw, 11), {1:0, 2:2});
    const type = must(contract, 1);
    const any = fields(must(contract, 2), {1:2, 2:2});
    const url = new TextDecoder('utf-8', { fatal: true }).decode(must(any, 1));
    const content = must(any, 2);
    const feeLimit = raw.get(18) ?? 0n;
    const common = { timestamp: Number(timestamp), expires: Number(expires), feeLimit };
    if (type === 1n && url === 'type.googleapis.com/protocol.TransferContract') {
        const transfer = fields(content, {1:2, 2:2, 3:0});
        if (feeLimit !== 0n || must(transfer, 3) <= 0n) fail();
        return {...common, asset:'TRX', sender:address(must(transfer,1)),
            recipient:address(must(transfer,2)), units:must(transfer,3)};
    }
    if (type === 31n && url === 'type.googleapis.com/protocol.TriggerSmartContract') {
        const call = fields(content, {1:2, 2:2, 3:0, 4:2, 5:0, 6:0});
        if (feeLimit <= 0n || [3,5,6].some(field => (call.get(field) ?? 0n) !== 0n)) fail();
        const data = hex(must(call,4));
        if (!/^a9059cbb0{24}[0-9a-f]{40}[0-9a-f]{64}$/.test(data)) fail();
        const units = BigInt('0x' + data.slice(72));
        if (units <= 0n) fail();
        return {...common, asset:'USDT', sender:address(must(call,1)),
            contract:address(must(call,2)), recipient:'41'+data.slice(32,72), units};
    }
    fail();
}

function encodeVarint(number) {
    const bytes = [];
    let n = BigInt(number);
    while (n >= 128n) {
        bytes.push(Number(n & 127n) | 128);
        n >>= 7n;
    }
    bytes.push(Number(n));
    return bytes;
}

// Construct the exact signed protobuf envelope without trusting any JSON
// representation of raw_data. The node broadcast adapter must use these bytes.
export function tronEnvelope(rawHex, signatureHex) {
    const raw = fromHex(rawHex), signature = fromHex(signatureHex);
    if (signature.length !== 65 || signature[64] > 1) fail();
    decodeTronRaw(rawHex);
    return hex([10, ...encodeVarint(raw.length), ...raw, 18, 65, ...signature]);
}
