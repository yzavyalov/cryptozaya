import {
    SigningKey,
    computeAddress,
    encodeBase58,
    getBytes,
    hexlify,
    sha256,
    concat,
} from 'ethers';

import { argon2id } from 'hash-wasm';

const FORMAT = 'zaya-wallet';
const VERSION = 1;

const KDF = Object.freeze({
    name: 'argon2id',
    memorySize: 65536,
    iterations: 3,
    parallelism: 1,
    hashLength: 32,
});

const encoder = new TextEncoder();
const decoder = new TextDecoder('utf-8', { fatal: true });

function randomBytes(length) {
    return globalThis.crypto.getRandomValues(
        new Uint8Array(length)
    );
}

function validateNetwork(network) {
    if (!['ethereum', 'tron'].includes(network)) {
        throw new Error('Unsupported network');
    }
}

function validatePassword(password) {
    if (
        typeof password !== 'string' ||
        Array.from(password).length < 12 ||
        encoder.encode(password).length > 1024
    ) {
        throw new Error(
            'Password must contain at least 12 characters'
        );
    }
}

function validateLabel(label) {
    if (typeof label !== 'string' || label.length > 255) {
        throw new Error('Invalid wallet label');
    }
}

function toHex(bytes) {
    return hexlify(bytes).slice(2);
}

function fromHex(value, length) {
    if (
        typeof value !== 'string' ||
        value.length !== length * 2 ||
        !/^[0-9a-f]+$/i.test(value)
    ) {
        throw new Error('Invalid hexadecimal data');
    }

    return getBytes(`0x${value}`);
}

function deriveWallet(network, privateKey) {
    validateNetwork(network);

    if (
        typeof privateKey !== 'string' ||
        !/^0x[0-9a-f]{64}$/i.test(privateKey)
    ) {
        throw new Error('Invalid private key');
    }

    const signingKey = new SigningKey(privateKey);
    const publicKey = signingKey.publicKey;
    const ethereumAddress = computeAddress(publicKey);

    if (network === 'ethereum') {
        return {
            network,
            privateKey,
            publicKey,
            address: ethereumAddress,
            hex: ethereumAddress.slice(2).toLowerCase(),
        };
    }

    const tronHex =
        `41${ethereumAddress.slice(2).toLowerCase()}`;

    const addressBytes = getBytes(`0x${tronHex}`);

    const checksum = getBytes(
        sha256(sha256(addressBytes))
    ).slice(0, 4);

    const tronAddress = encodeBase58(
        concat([addressBytes, checksum])
    );

    return {
        network,
        privateKey,
        publicKey,
        address: tronAddress,
        hex: tronHex,
    };
}

export function generateWallet(network, label = '') {
    validateNetwork(network);
    validateLabel(label);

    // secp256k1 curve order.
    const curveOrder = BigInt(
        '0xfffffffffffffffffffffffffffffffebaaedce6af48a03bbfd25e8cd0364141'
    );

    let privateKey;

    while (true) {
        const bytes = randomBytes(32);

        try {
            const candidate = hexlify(bytes);
            const scalar = BigInt(candidate);

            if (scalar > 0n && scalar < curveOrder) {
                privateKey = candidate;
                break;
            }
        } finally {
            bytes.fill(0);
        }
    }

    return {
        ...deriveWallet(network, privateKey),
        label,
        createdAt: new Date().toISOString(),
    };
}

async function deriveEncryptionKey(password, salt) {
    const passwordBytes = encoder.encode(password);

    let rawKey;

    try {
        rawKey = await argon2id({
            password: passwordBytes,
            salt,
            parallelism: KDF.parallelism,
            iterations: KDF.iterations,
            memorySize: KDF.memorySize,
            hashLength: KDF.hashLength,
            outputType: 'binary',
        });

        return await globalThis.crypto.subtle.importKey(
            'raw',
            rawKey,
            { name: 'AES-GCM' },
            false,
            ['encrypt', 'decrypt']
        );
    } finally {
        passwordBytes.fill(0);
        rawKey?.fill(0);
    }
}

function authenticatedHeader(salt, nonce) {
    return {
        format: FORMAT,
        version: VERSION,
        kdf: {
            ...KDF,
            salt,
        },
        cipher: {
            name: 'AES-256-GCM',
            nonce,
            tagLength: 128,
        },
    };
}

function validateWallet(wallet) {
    if (!wallet || typeof wallet !== 'object') {
        throw new Error('Invalid wallet');
    }

    validateLabel(wallet.label);

    const derived = deriveWallet(
        wallet.network,
        wallet.privateKey
    );

    for (const field of ['address', 'publicKey', 'hex']) {
        if (wallet[field] !== derived[field]) {
            throw new Error('Wallet integrity check failed');
        }
    }

    if (
        typeof wallet.createdAt !== 'string' ||
        !Number.isFinite(Date.parse(wallet.createdAt))
    ) {
        throw new Error('Invalid creation date');
    }

    return {
        ...derived,
        label: wallet.label,
        createdAt: wallet.createdAt,
    };
}

export async function encryptWallet(wallet, password) {
    validatePassword(password);

    const validated = validateWallet(wallet);

    const salt = randomBytes(32);
    const nonce = randomBytes(12);

    const header = authenticatedHeader(
        toHex(salt),
        toHex(nonce)
    );

    const key = await deriveEncryptionKey(password, salt);

    const plaintext = encoder.encode(
        JSON.stringify(validated)
    );

    try {
        const ciphertext =
            await globalThis.crypto.subtle.encrypt(
                {
                    name: 'AES-GCM',
                    iv: nonce,
                    additionalData: encoder.encode(
                        JSON.stringify(header)
                    ),
                    tagLength: 128,
                },
                key,
                plaintext
            );

        return JSON.stringify({
            ...header,
            ciphertext: toHex(
                new Uint8Array(ciphertext)
            ),
        }, null, 2);
    } finally {
        plaintext.fill(0);
    }
}

export async function decryptWallet(fileContent, password) {
    validatePassword(password);

    if (
        typeof fileContent !== 'string' ||
        fileContent.length > 32768
    ) {
        throw new Error('Invalid wallet file size');
    }

    let file;

    try {
        file = JSON.parse(fileContent);
    } catch {
        throw new Error('Invalid wallet file');
    }

    if (
        file?.format !== FORMAT ||
        file?.version !== VERSION
    ) {
        throw new Error('Unsupported wallet format');
    }

    for (const [name, value] of Object.entries(KDF)) {
        if (file.kdf?.[name] !== value) {
            throw new Error('Unsupported KDF parameters');
        }
    }

    if (
        file.cipher?.name !== 'AES-256-GCM' ||
        file.cipher?.tagLength !== 128
    ) {
        throw new Error('Unsupported cipher');
    }

    const salt = fromHex(file.kdf.salt, 32);
    const nonce = fromHex(file.cipher.nonce, 12);

    if (
        typeof file.ciphertext !== 'string' ||
        file.ciphertext.length < 32 ||
        file.ciphertext.length > 16384 ||
        file.ciphertext.length % 2 !== 0
    ) {
        throw new Error('Invalid encrypted payload');
    }

    const ciphertext = fromHex(
        file.ciphertext,
        file.ciphertext.length / 2
    );

    const header = authenticatedHeader(
        file.kdf.salt,
        file.cipher.nonce
    );

    const key = await deriveEncryptionKey(password, salt);

    let plaintext;

    try {
        plaintext = new Uint8Array(
            await globalThis.crypto.subtle.decrypt(
                {
                    name: 'AES-GCM',
                    iv: nonce,
                    additionalData: encoder.encode(
                        JSON.stringify(header)
                    ),
                    tagLength: 128,
                },
                key,
                ciphertext
            )
        );
    } catch {
        throw new Error(
            'Incorrect password or damaged wallet file'
        );
    }

    try {
        const wallet = JSON.parse(
            decoder.decode(plaintext)
        );

        return validateWallet(wallet);
    } finally {
        plaintext.fill(0);
    }
}

export function publicWalletData(wallet) {
    const validated = validateWallet(wallet);

    return {
        network: validated.network,
        number: validated.address,
        hex: validated.hex,
        publicKey: validated.publicKey,
        label: validated.label,
    };
}

export function downloadWallet(fileContent, address) {
    if (
        typeof address !== 'string' ||
        !/^(0x[0-9a-fA-F]{40}|T[1-9A-HJ-NP-Za-km-z]{33})$/.test(address)
    ) {
        throw new Error('Invalid wallet address');
    }

    const blob = new Blob(
        [fileContent],
        { type: 'application/json' }
    );

    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');

    link.href = url;
    link.download = `zaya-${address}.zwallet`;

    document.body.appendChild(link);
    link.click();
    link.remove();

    setTimeout(() => URL.revokeObjectURL(url), 30000);
}
