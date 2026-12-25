import test from 'node:test';
import assert from 'node:assert/strict';

import { spawnSync, execFile } from 'node:child_process';
import { promisify } from 'node:util';
import { createServer } from 'node:http';
import { verifier as hmacVerifier } from '../../tron-service/shared/internalHmac.mjs';
import { ownershipResponse } from '../../scripts/cold-wallet/ownership-request.mjs';

const execFileAsync = promisify(execFile);
const testSecret = 'a'.repeat(64);

async function startOwnershipServer(network) {
    const verify = hmacVerifier();
    const calls = [];
    let override = null;
    const server = createServer(async (req, res) => {
        const chunks = [];
        for await (const chunk of req) chunks.push(chunk);
        const body = Buffer.concat(chunks);
        const status = verify(testSecret, req.method, req.url, req.headers, body);
        let result;
        if (status !== 200 || req.method !== 'POST' || req.url !== '/cold-wallet/ownership') {
            result = { status: status === 200 ? 404 : status, body: { ok: false } };
        } else {
            const payload = JSON.parse(body.toString('utf8'));
            calls.push(payload);
            result = override ?? ownershipResponse(payload, network, '1');
        }
        res.writeHead(result.status, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify(result.body));
    });
    await new Promise((resolve, reject) => {
        server.once('error', reject);
        server.listen(0, '127.0.0.1', resolve);
    });
    return {
        url: 'http://127.0.0.1:' + server.address().port,
        calls,
        rejectWith: result => { override = result; },
        close: () => new Promise(resolve => server.close(resolve)),
    };
}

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

        const server = await startOwnershipServer(network);
        const php = `
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(\\Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
            if (function_exists('proc_open')) {
                throw new \\RuntimeException('Expected proc_open to be disabled.');
            }
            config([
                'services.${network}.url' => '${server.url}',
                'services.${network}.secret' => '${testSecret}',
            ]);
            $request = json_decode(
                base64_decode('${encoded}'),
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            try {
                $result = app(
                    App\\Services\\ColdWallet\\OwnershipVerifier::class
                )->verify(
                    $request["network"],
                    $request["address"],
                    $request["message"],
                    $request["signature"]
                );

                echo json_encode($result, JSON_THROW_ON_ERROR);
            } catch (\\RuntimeException $error) {
                echo json_encode(['rejected' => $error->getMessage()], JSON_THROW_ON_ERROR);
            }
        `;

        try {
            const runPhp = () => execFileAsync('php', [
                '-d', 'disable_functions=proc_open', '-r', php,
            ], { cwd: root, encoding: 'utf8', timeout: 30000, windowsHide: true });

            const result = await runPhp();
            const data = JSON.parse(result.stdout.trim());
            assert.equal(data.network, network);
            assert.equal(data.number, wallet.address);
            assert.equal(data.publicKey, wallet.publicKey);
            assert.equal(data.hex, wallet.hex);
            assert.deepEqual(server.calls, [payload]);

            for (const rejection of [
                { status: 422, body: { ok: false } },
                { status: 503, body: { ok: false } },
                { status: 200, body: { ok: true, data: { valid: false } } },
            ]) {
                server.rejectWith(rejection);
                const failed = await runPhp();
                const error = JSON.parse(failed.stdout.trim());
                assert.deepEqual(Object.keys(error), ['rejected']);
                assert.match(error.rejected, /Wallet ownership could not be verified|Invalid ownership verification response/);
            }
            assert.equal(server.calls.length, 4);
        } finally {
            await server.close();
        }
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


for (const network of ['ethereum', 'tron']) {
    test(network + ': ownership flag, strict network and input boundaries', async () => {
        const wallet = generateWallet(network);
        const proof = await signOwnership(network, wallet.privateKey, message);
        const payload = { network, address: wallet.address, message, signature: proof.signature };
        assert.equal(ownershipResponse(payload, network, undefined).status, 404);
        assert.equal(ownershipResponse(payload, network, '0').status, 404);
        assert.equal(ownershipResponse(payload, network, 'true').status, 404);
        assert.equal(ownershipResponse(payload, network, '1').status, 200);
        const other = network === 'tron' ? 'ethereum' : 'tron';
        assert.equal(ownershipResponse(payload, other, '1').status, 422);
        for (const changed of [
            { ...payload, message: message + '!' },
            { ...payload, signature: '0x' + '0'.repeat(130) },
            { ...payload, unexpected: true },
            { ...payload, message: 'é'.repeat(2049) },
            null, [],
        ]) {
            assert.equal(ownershipResponse(changed, network, '1').status, 422);
        }
    });
}
