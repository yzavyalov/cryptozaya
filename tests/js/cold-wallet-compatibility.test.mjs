import test from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

import {
    generateWallet,
    encryptWallet,
    decryptWallet,
} from '../../resources/js/cold-wallet/crypto.mjs';

const requireTron = createRequire(
    new URL('../../tron-service/package.json', import.meta.url)
);

const { TronWeb } = requireTron('tronweb');

const requireEth = createRequire(
    new URL('../../eth-gateway/package.json', import.meta.url)
);

const { Wallet: GatewayWallet } = requireEth('ethers');

test('100 TRON addresses match TronWeb', () => {
    for (let i = 0; i < 100; i++) {
        const wallet = generateWallet('tron');

        const expectedAddress =
            TronWeb.address.fromPrivateKey(
                wallet.privateKey.slice(2)
            );

        const expectedHex =
            TronWeb.address.toHex(expectedAddress);

        assert.equal(
            wallet.address,
            expectedAddress
        );

        assert.equal(
            wallet.hex.toLowerCase(),
            expectedHex.toLowerCase()
        );

        assert.equal(
            TronWeb.isAddress(wallet.address),
            true
        );
    }
});

test('100 Ethereum addresses match gateway library', () => {
    for (let i = 0; i < 100; i++) {
        const wallet = generateWallet('ethereum');

        const independent = new GatewayWallet(
            wallet.privateKey
        );

        assert.equal(
            wallet.address,
            independent.address
        );

        assert.equal(
            wallet.publicKey,
            independent.signingKey.publicKey
        );
    }
});

test('Recovered TRON wallet matches TronWeb', async () => {
    const wallet = generateWallet('tron');

    const password = 'Compatibility-test-only-2026';

    const file = await encryptWallet(
        wallet,
        password
    );

    const restored = await decryptWallet(
        file,
        password
    );

    assert.equal(
        restored.address,
        TronWeb.address.fromPrivateKey(
            restored.privateKey.slice(2)
        )
    );
});

test('Recovered Ethereum wallet matches gateway', async () => {
    const wallet = generateWallet('ethereum');

    const password = 'Compatibility-test-only-2026';

    const file = await encryptWallet(
        wallet,
        password
    );

    const restored = await decryptWallet(
        file,
        password
    );

    const independent = new GatewayWallet(
        restored.privateKey
    );

    assert.equal(
        restored.address,
        independent.address
    );
});
