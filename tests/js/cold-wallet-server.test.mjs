import test from 'node:test';
import assert from 'node:assert/strict';

import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

import {
    generateWallet,
} from '../../resources/js/cold-wallet/crypto.mjs';

import {
    signOwnership,
} from '../../resources/js/cold-wallet/ownership.mjs';

const root = fileURLToPath(
    new URL('../../', import.meta.url)
);

const verifier = fileURLToPath(
    new URL(
        '../../scripts/cold-wallet/verify-ownership.mjs',
        import.meta.url
    )
);

const message = [
    'ZAYA Cold Wallet Registration',
    'Purpose: server integration test',
    'Challenge: test-only-2026',
].join('\n');

function runVerifier(payload) {
    return spawnSync(
        process.execPath,
        [verifier],
        {
            cwd: root,
            input: JSON.stringify(payload),
            encoding: 'utf8',
            timeout: 10000,
            windowsHide: true,
        }
    );
}

for (const network of ['ethereum', 'tron']) {

    test(`${network}: server recovers wallet data`, async () => {
        const wallet = generateWallet(network);

        const proof = await signOwnership(
            network,
            wallet.privateKey,
            message
        );

        const result = runVerifier({
            network,
            address: wallet.address,
            message,
            signature: proof.signature,
        });

        assert.equal(result.status, 0);

        const data = JSON.parse(result.stdout);

        assert.equal(data.valid, true);
        assert.equal(data.network, network);
        assert.equal(data.address, wallet.address);
        assert.equal(data.publicKey, wallet.publicKey);
        assert.equal(data.hex, wallet.hex);

        assert.equal(
            result.stdout.includes(wallet.privateKey),
            false
        );
    });

    test(`${network}: Laravel verifies ownership`, async () => {
        const wallet = generateWallet(network);

        const proof = await signOwnership(
            network,
            wallet.privateKey,
            message
        );

        const payload = {
            network,
            address: wallet.address,
            message,
            signature: proof.signature,
        };

        const encoded = Buffer.from(
            JSON.stringify(payload),
            'utf8'
        ).toString('base64');

        const php = `
            $request = json_decode(
                base64_decode('${encoded}'),
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            $result = app(
                App\\Services\\ColdWallet\\OwnershipVerifier::class
            )->verify(
                $request["network"],
                $request["address"],
                $request["message"],
                $request["signature"]
            );

            echo json_encode(
                $result,
                JSON_THROW_ON_ERROR
            );
        `;

        const result = spawnSync(
            'php',
            [
                'artisan',
                'tinker',
                `--execute=${php}`,
            ],
            {
                cwd: root,
                encoding: 'utf8',
                timeout: 30000,
                windowsHide: true,
            }
        );

        assert.equal(
            result.status,
            0,
            result.stderr
        );

        const data = JSON.parse(
            result.stdout.trim()
        );

        assert.equal(data.network, network);
        assert.equal(data.number, wallet.address);
        assert.equal(data.publicKey, wallet.publicKey);
        assert.equal(data.hex, wallet.hex);
    });

    test(`${network}: server rejects another address`, async () => {
        const wallet = generateWallet(network);
        const another = generateWallet(network);

        const proof = await signOwnership(
            network,
            wallet.privateKey,
            message
        );

        const result = runVerifier({
            network,
            address: another.address,
            message,
            signature: proof.signature,
        });

        assert.equal(result.status, 1);

        assert.deepEqual(
            JSON.parse(result.stdout),
            { valid: false }
        );
    });

    test(`${network}: server rejects modified message`, async () => {
        const wallet = generateWallet(network);

        const proof = await signOwnership(
            network,
            wallet.privateKey,
            message
        );

        const result = runVerifier({
            network,
            address: wallet.address,
            message: message + '\nModified',
            signature: proof.signature,
        });

        assert.equal(result.status, 1);

        assert.deepEqual(
            JSON.parse(result.stdout),
            { valid: false }
        );
    });
}

test('Server rejects unexpected fields', () => {
    const result = runVerifier({
        network: 'ethereum',
        address: 'invalid',
        message,
        signature: 'invalid',
        unexpected: 'invalid',
    });

    assert.equal(result.status, 1);

    assert.deepEqual(
        JSON.parse(result.stdout),
        { valid: false }
    );
});

test('Server rejects malformed input', () => {
    const result = spawnSync(
        process.execPath,
        [verifier],
        {
            cwd: root,
            input: 'not-json',
            encoding: 'utf8',
            timeout: 10000,
        }
    );

    assert.equal(result.status, 1);

    assert.deepEqual(
        JSON.parse(result.stdout),
        { valid: false }
    );
});
