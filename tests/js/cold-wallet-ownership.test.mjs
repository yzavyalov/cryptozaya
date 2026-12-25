import test from 'node:test';
import assert from 'node:assert/strict';

import {
    generateWallet,
} from '../../resources/js/cold-wallet/crypto.mjs';

import {
    signOwnership,
    verifyOwnership,
    recoverOwnershipAddress,
} from '../../resources/js/cold-wallet/ownership.mjs';

const message = [
    'ZAYA Cold Wallet Registration',
    'Purpose: wallet ownership verification',
    'User: 1',
    'Challenge: test-challenge-2026',
].join('\n');

for (const network of ['ethereum', 'tron']) {

    test(`${network}: valid ownership proof`, async () => {
        const wallet = generateWallet(network);

        const proof = await signOwnership(
            network,
            wallet.privateKey,
            message
        );

        assert.equal(
            proof.address,
            wallet.address
        );

        assert.equal(
            verifyOwnership(
                network,
                wallet.address,
                message,
                proof.signature
            ),
            true
        );
    });

    test(`${network}: recover signer address`, async () => {
        const wallet = generateWallet(network);

        const proof = await signOwnership(
            network,
            wallet.privateKey,
            message
        );

        assert.equal(
            recoverOwnershipAddress(
                network,
                message,
                proof.signature
            ),
            wallet.address
        );
    });

    test(`${network}: another wallet is rejected`, async () => {
        const wallet = generateWallet(network);
        const another = generateWallet(network);

        const proof = await signOwnership(
            network,
            wallet.privateKey,
            message
        );

        assert.equal(
            verifyOwnership(
                network,
                another.address,
                message,
                proof.signature
            ),
            false
        );
    });

    test(`${network}: changed message is rejected`, async () => {
        const wallet = generateWallet(network);

        const proof = await signOwnership(
            network,
            wallet.privateKey,
            message
        );

        assert.equal(
            verifyOwnership(
                network,
                wallet.address,
                message + '\nChanged',
                proof.signature
            ),
            false
        );
    });

    test(`${network}: private key is not exported`, async () => {
        const wallet = generateWallet(network);

        const proof = await signOwnership(
            network,
            wallet.privateKey,
            message
        );

        assert.deepEqual(
            Object.keys(proof).sort(),
            ['network', 'address', 'signature'].sort()
        );

        assert.equal(
            JSON.stringify(proof)
                .includes(wallet.privateKey),
            false
        );
    });

    test(`${network}: malformed signature is rejected`, () => {
        const wallet = generateWallet(network);

        assert.equal(
            verifyOwnership(
                network,
                wallet.address,
                message,
                'invalid-signature'
            ),
            false
        );
    });
}

test('Unsupported network is rejected', async () => {
    const wallet = generateWallet('ethereum');

    await assert.rejects(
        signOwnership(
            'bitcoin',
            wallet.privateKey,
            message
        ),
        /Unsupported network/
    );
});

test('Invalid private key is rejected', async () => {
    await assert.rejects(
        signOwnership(
            'ethereum',
            'invalid-key',
            message
        ),
        /Invalid private key/
    );
});
