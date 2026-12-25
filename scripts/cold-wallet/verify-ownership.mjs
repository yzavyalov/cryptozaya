import { stdin } from 'node:process';

import {
    SigningKey,
    hashMessage,
    computeAddress,
} from 'ethers';

import {
    recoverOwnershipAddress,
    verifyOwnership,
} from '../../resources/js/cold-wallet/ownership.mjs';

async function main() {
    const chunks = [];
    let size = 0;

    for await (const chunk of stdin) {
        size += chunk.length;

        if (size > 16384) {
            throw new Error('Request too large');
        }

        chunks.push(chunk);
    }

    const request = JSON.parse(
        Buffer.concat(chunks).toString('utf8')
    );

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

    console.log(JSON.stringify({
        valid: true,
        network,
        address: recoveredAddress,
        publicKey,
        hex,
    }));

    process.exitCode = 0;
}

main().catch(() => {
    console.log(JSON.stringify({
        valid: false,
    }));

    process.exitCode = 1;
});
