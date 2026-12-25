import {
    Wallet,
    verifyMessage,
    getBytes,
    getAddress,
    encodeBase58,
    concat,
    sha256,
} from 'ethers';

function validateNetwork(network) {
    if (!['ethereum', 'tron'].includes(network)) {
        throw new Error('Unsupported network');
    }
}

function validateMessage(message) {
    if (
        typeof message !== 'string' ||
        message.length === 0 ||
        message.length > 4096
    ) {
        throw new Error('Invalid ownership message');
    }
}

function convertAddress(network, ethereumAddress) {
    validateNetwork(network);

    const normalized = getAddress(ethereumAddress);

    if (network === 'ethereum') {
        return normalized;
    }

    const bytes = getBytes(
        `0x41${normalized.slice(2).toLowerCase()}`
    );

    const checksum = getBytes(
        sha256(sha256(bytes))
    ).slice(0, 4);

    return encodeBase58(
        concat([bytes, checksum])
    );
}

export async function signOwnership(
    network,
    privateKey,
    message
) {
    validateNetwork(network);
    validateMessage(message);

    if (
        typeof privateKey !== 'string' ||
        !/^0x[0-9a-fA-F]{64}$/.test(privateKey)
    ) {
        throw new Error('Invalid private key');
    }

    const signer = new Wallet(privateKey);

    const signature = await signer.signMessage(message);

    return {
        network,
        address: convertAddress(
            network,
            signer.address
        ),
        signature,
    };
}

export function recoverOwnershipAddress(
    network,
    message,
    signature
) {
    validateNetwork(network);
    validateMessage(message);

    if (
        typeof signature !== 'string' ||
        !/^0x[0-9a-fA-F]{130}$/.test(signature)
    ) {
        throw new Error('Invalid ownership signature');
    }

    const ethereumAddress = verifyMessage(
        message,
        signature
    );

    return convertAddress(
        network,
        ethereumAddress
    );
}

export function verifyOwnership(
    network,
    address,
    message,
    signature
) {
    try {
        const recovered = recoverOwnershipAddress(
            network,
            message,
            signature
        );

        if (network === 'ethereum') {
            return getAddress(address) === recovered;
        }

        return address === recovered;

    } catch {
        return false;
    }
}
