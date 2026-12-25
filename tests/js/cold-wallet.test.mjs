import test from 'node:test';
import assert from 'node:assert/strict';

import {
    generateWallet,
    encryptWallet,
    decryptWallet,
    publicWalletData,
} from '../../resources/js/cold-wallet/crypto.mjs';

const PASSWORD = 'Test-only-wallet-password-2026';

const wallets = {
    ethereum: generateWallet('ethereum', 'ETH test'),
    tron: generateWallet('tron', 'TRON test'),
};

test('Ethereum address format', () => {
    assert.match(
        wallets.ethereum.address,
        /^0x[0-9a-fA-F]{40}$/
    );
});

test('TRON address format', () => {
    assert.match(
        wallets.tron.address,
        /^T[1-9A-HJ-NP-Za-km-z]{33}$/
    );

    assert.match(
        wallets.tron.hex,
        /^41[0-9a-f]{40}$/
    );
});

test('Private keys have correct length', () => {
    for (const wallet of Object.values(wallets)) {
        assert.match(
            wallet.privateKey,
            /^0x[0-9a-f]{64}$/i
        );
    }
});

test('Wallet generation is random', () => {
    const first = generateWallet('ethereum');
    const second = generateWallet('ethereum');

    assert.notEqual(
        first.privateKey,
        second.privateKey
    );

    assert.notEqual(
        first.address,
        second.address
    );
});

test('Unsupported network is rejected', () => {
    assert.throws(
        () => generateWallet('bitcoin'),
        /Unsupported network/
    );
});

test('Ethereum encryption and recovery', async () => {
    const file = await encryptWallet(
        wallets.ethereum,
        PASSWORD
    );

    const restored = await decryptWallet(
        file,
        PASSWORD
    );

    assert.deepEqual(restored, wallets.ethereum);
});

test('TRON encryption and recovery', async () => {
    const file = await encryptWallet(
        wallets.tron,
        PASSWORD
    );

    const restored = await decryptWallet(
        file,
        PASSWORD
    );

    assert.deepEqual(restored, wallets.tron);
});

test('Encrypted file does not expose wallet data', async () => {
    const wallet = wallets.ethereum;

    const file = await encryptWallet(
        wallet,
        PASSWORD
    );

    for (const secret of [
        wallet.privateKey,
        wallet.privateKey.slice(2),
        wallet.publicKey,
        wallet.address,
        wallet.label,
        PASSWORD,
    ]) {
        assert.equal(file.includes(secret), false);
    }
});

test('Wrong password is rejected', async () => {
    const file = await encryptWallet(
        wallets.ethereum,
        PASSWORD
    );

    await assert.rejects(
        decryptWallet(
            file,
            'Incorrect-password-2026'
        ),
        /Incorrect password or damaged wallet file/
    );
});

test('Tampered ciphertext is rejected', async () => {
    const file = JSON.parse(
        await encryptWallet(wallets.tron, PASSWORD)
    );

    const first = file.ciphertext[0];

    file.ciphertext =
        (first === '0' ? '1' : '0') +
        file.ciphertext.slice(1);

    await assert.rejects(
        decryptWallet(JSON.stringify(file), PASSWORD),
        /Incorrect password or damaged wallet file/
    );
});

test('Tampered nonce is rejected', async () => {
    const file = JSON.parse(
        await encryptWallet(wallets.ethereum, PASSWORD)
    );

    const first = file.cipher.nonce[0];

    file.cipher.nonce =
        (first === '0' ? '1' : '0') +
        file.cipher.nonce.slice(1);

    await assert.rejects(
        decryptWallet(JSON.stringify(file), PASSWORD),
        /Incorrect password or damaged wallet file/
    );
});

test('Unsafe KDF parameters are rejected', async () => {
    const file = JSON.parse(
        await encryptWallet(wallets.ethereum, PASSWORD)
    );

    file.kdf.memorySize = 1;

    await assert.rejects(
        decryptWallet(JSON.stringify(file), PASSWORD),
        /Unsupported KDF parameters/
    );
});

test('Excessive KDF parameters are rejected', async () => {
    const file = JSON.parse(
        await encryptWallet(wallets.ethereum, PASSWORD)
    );

    file.kdf.memorySize = 999999999;

    await assert.rejects(
        decryptWallet(JSON.stringify(file), PASSWORD),
        /Unsupported KDF parameters/
    );
});

test('Unsupported file version is rejected', async () => {
    const file = JSON.parse(
        await encryptWallet(wallets.ethereum, PASSWORD)
    );

    file.version = 999;

    await assert.rejects(
        decryptWallet(JSON.stringify(file), PASSWORD),
        /Unsupported wallet format/
    );
});

test('Malformed file is rejected', async () => {
    await assert.rejects(
        decryptWallet('not-json', PASSWORD),
        /Invalid wallet file/
    );
});

test('Weak password is rejected', async () => {
    await assert.rejects(
        encryptWallet(wallets.ethereum, '123456'),
        /Password must contain/
    );
});

test('Wallet address substitution is rejected', async () => {
    const modified = {
        ...wallets.ethereum,
        address: generateWallet('ethereum').address,
    };

    await assert.rejects(
        encryptWallet(modified, PASSWORD),
        /Wallet integrity check failed/
    );
});

test('Encryption uses unique salt and nonce', async () => {
    const first = JSON.parse(
        await encryptWallet(wallets.ethereum, PASSWORD)
    );

    const second = JSON.parse(
        await encryptWallet(wallets.ethereum, PASSWORD)
    );

    assert.notEqual(first.kdf.salt, second.kdf.salt);

    assert.notEqual(
        first.cipher.nonce,
        second.cipher.nonce
    );

    assert.notEqual(
        first.ciphertext,
        second.ciphertext
    );
});

test('Public registration data excludes private key', () => {
    for (const wallet of Object.values(wallets)) {
        const data = publicWalletData(wallet);

        assert.equal(data.number, wallet.address);
        assert.equal(data.network, wallet.network);

        assert.equal(
            Object.hasOwn(data, 'privateKey'),
            false
        );

        assert.equal(
            JSON.stringify(data).includes(wallet.privateKey),
            false
        );

        assert.deepEqual(
            Object.keys(data).sort(),
            [
                'network',
                'number',
                'hex',
                'publicKey',
                'label',
            ].sort()
        );
    }
});
