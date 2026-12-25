import { readFile, stat } from 'node:fs/promises';
import { stdin, stdout } from 'node:process';

import {
    decryptWallet,
    publicWalletData,
} from '../../resources/js/cold-wallet/crypto.mjs';

function readPassword(prompt) {
    return new Promise((resolve, reject) => {
        if (!stdin.isTTY) {
            reject(new Error('Interactive terminal required'));
            return;
        }

        let password = '';
        const previousRawMode = stdin.isRaw;

        stdout.write(prompt);

        stdin.setEncoding('utf8');
        stdin.setRawMode(true);
        stdin.resume();

        function cleanup() {
            stdin.removeListener('data', onData);
            stdin.setRawMode(previousRawMode ?? false);
            stdin.pause();
            stdout.write('\n');
        }

        function onData(chunk) {
            for (const char of chunk) {
                if (char === '\u0003') {
                    password = '';
                    cleanup();
                    reject(new Error('Operation cancelled'));
                    return;
                }

                if (char === '\r' || char === '\n') {
                    cleanup();

                    const result = password;
                    password = '';

                    resolve(result);
                    return;
                }

                if (char === '\u007f' || char === '\b') {
                    password = Array.from(password)
                        .slice(0, -1)
                        .join('');

                    continue;
                }

                if (char >= ' ' && char !== '\u007f') {
                    password += char;
                }

                if (Buffer.byteLength(password, 'utf8') > 1024) {
                    password = '';
                    cleanup();
                    reject(new Error('Password is too long'));
                    return;
                }
            }
        }

        stdin.on('data', onData);
    });
}

async function main() {
    const filePath = process.argv[2];
    const showPrivateKey =
        process.argv.includes('--show-private-key');

    if (!filePath || filePath.startsWith('--')) {
        console.log(
            'Usage: node recover.mjs <wallet.zwallet> [--show-private-key]'
        );

        process.exitCode = 1;
        return;
    }

    const info = await stat(filePath);

    if (!info.isFile() || info.size > 32768) {
        throw new Error('Invalid wallet file');
    }

    const content = await readFile(filePath, 'utf8');

    let password = await readPassword('Wallet password: ');
    let wallet;

    try {
        wallet = await decryptWallet(content, password);
    } finally {
        password = '';
    }

    const data = publicWalletData(wallet);

    console.log('\n===== WALLET RECOVERED =====\n');
    console.log('Network:    ', data.network);
    console.log('Address:    ', data.number);
    console.log('HEX:        ', data.hex);
    console.log('Public key: ', data.publicKey);
    console.log('Label:      ', data.label);
    console.log('Created:    ', wallet.createdAt);

    if (showPrivateKey) {
        console.log(
            '\nWARNING: The private key grants full access to funds.'
        );

        console.log(
            'Only continue on a trusted offline computer.'
        );

        const confirmation = await readPassword(
            'Type SHOW to reveal the private key: '
        );

        if (confirmation === 'SHOW') {
            console.log('\nPrivate key:', wallet.privateKey);
        } else {
            console.log('Private key remains hidden.');
        }
    }

    wallet.privateKey = '';
    wallet = null;

    console.log('\nRecovery completed.');
}

main().catch((error) => {
    console.error('\nRecovery failed:', error.message);
    process.exitCode = 1;
});
