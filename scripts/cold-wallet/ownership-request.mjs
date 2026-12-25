import {
    SigningKey,
    hashMessage,
    computeAddress,
} from 'ethers';

import {
    recoverOwnershipAddress,
    verifyOwnership,
} from '../../resources/js/cold-wallet/ownership.mjs';

// Pure verification: no RPC, private keys, persistence or payment operations.
export function verifyOwnershipRequest(request, expectedNetwork) {
    const expectedFields = [
        'address',
        'message',
        'network',
        'signature',
    ];

    if (
        !request ||
        typeof request !== 'object' ||
        Array.isArray(request) ||
        Object.keys(request).sort().join(',') !==
        expectedFields.sort().join(',')
    ) {
        throw new Error('Invalid request fields');
    }

    const {
        network,
        address,
        message,
        signature,
    } = request;

    if (
        network !== expectedNetwork ||
        !['ethereum', 'tron'].includes(network) ||
        typeof address !== 'string' ||
        !(network === 'ethereum'
            ? /^0x[0-9a-fA-F]{40}$/
            : /^T[1-9A-HJ-NP-Za-km-z]{33}$/).test(address) ||
        typeof message !== 'string' ||
        Buffer.byteLength(message, 'utf8') > 4096 ||
        typeof signature !== 'string' ||
        !/^0x[0-9a-fA-F]{130}$/.test(signature)
    ) {
        throw new Error('Invalid ownership proof');
    }

    if (!verifyOwnership(
        network,
        address,
        message,
        signature
    )) {
        throw new Error('Invalid ownership proof');
    }

    const recoveredAddress = recoverOwnershipAddress(
        network,
        message,
        signature
    );

    const publicKey = SigningKey.recoverPublicKey(
        hashMessage(message),
        signature
    );

    const ethereumAddress = computeAddress(publicKey);

    const hex = network === 'tron'
        ? `41${ethereumAddress.slice(2).toLowerCase()}`
        : ethereumAddress.slice(2).toLowerCase();

    return {
        valid: true,
        network,
        address: recoveredAddress,
        publicKey,
        hex,
    };
}

// Independent of payment preparation and broadcast flags.
export function ownershipResponse(request, expectedNetwork, enabled) {
    if (enabled !== '1') {
        return { status: 404, body: { ok: false, error: 'Cold wallet ownership verification disabled.' } };
    }
    try {
        return { status: 200, body: { ok: true, data: verifyOwnershipRequest(request, expectedNetwork) } };
    } catch {
        return { status: 422, body: { ok: false, error: 'Cold wallet ownership proof rejected.' } };
    }
}
