import {
    generateWallet,
    encryptWallet,
    decryptWallet,
    downloadWallet,
} from './crypto.mjs';

import {
    signOwnership,
} from './ownership.mjs';

const $ = (id) => document.getElementById(id);

let pendingFile = null;
let pendingAddress = null;
let busy = false;
let mode = 'create';
let generation = 0;
const passwordToggles = document.querySelectorAll('[data-password]');
function hidePasswords() {
    for (const button of passwordToggles) {
        $(button.dataset.password).type = 'password';
        button.textContent = 'Show';
        button.setAttribute('aria-pressed', 'false');
        button.setAttribute('aria-label', 'Show password');
    }
}
for (const button of passwordToggles) {
    button.addEventListener('click', () => {
        const input = $(button.dataset.password);
        const visible = input.type === 'password';
        input.type = visible ? 'text' : 'password';
        button.textContent = visible ? 'Hide' : 'Show';
        button.setAttribute('aria-pressed', String(visible));
        button.setAttribute('aria-label', visible ? 'Hide password' : 'Show password');
    });
}
function renderMode() {
    const backup = mode === 'create' && !!pendingFile;
    $('create-section').hidden = mode !== 'create' || backup;
    $('backup-section').hidden = !backup;
    $('open-section').hidden = mode !== 'import' && !backup;
    $('open-title').textContent = backup ? 'Confirm saved wallet file' : 'Import Existing Wallet';
    $('register-button').hidden = !backup;
    $('import-button').hidden = backup;
    $('mode-create').setAttribute('aria-pressed', String(mode === 'create'));
    $('mode-import').setAttribute('aria-pressed', String(mode === 'import'));
}
function switchMode(next) {
    if (busy) return;

    if (!['create', 'import'].includes(next)) {
        return;
    }

    if (next === mode) return;

    mode = next;

    clearPasswords();

    $('wallet-file').value = '';
    $('success-section').hidden = true;

    status('');

    renderMode();
}

$('mode-create').addEventListener('click', () => switchMode('create'));
$('mode-import').addEventListener('click', () => switchMode('import'));
function assertActive(token) {
    if (token !== generation) throw new Error('Operation cancelled.');
}

function status(message, error = false) {
    $('status').textContent = message;
    $('status').classList.toggle('error', error);
}

function setBusy(value) {
    busy = value;

    $('create-button').disabled = value;
    $('register-button').disabled = value;
    $('import-button').disabled = value;
    $('download-button').disabled = value;
    for (const id of ['mode-create', 'mode-import', 'network', 'label', 'password', 'password-confirm', 'import-password', 'wallet-file']) $(id).disabled = value;
    for (const button of passwordToggles) button.disabled = value;
}

function clearPasswords() {
    $('password').value = '';
    $('password-confirm').value = '';
    $('import-password').value = '';
    hidePasswords();
}

async function post(url, payload) {
    if (new URL(url, location.href).origin !== location.origin) throw new Error("Invalid request origin.");
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        redirect: 'error',

        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN':
            document.querySelector(
                'meta[name="csrf-token"]'
            ).content,
        },

        body: JSON.stringify(payload),
    });

    let result;
    try { result = await response.json(); }
    catch { throw new Error(`Server returned an unexpected response (HTTP ${response.status}).`); }

    if (!response.ok) {
        throw new Error(
            `HTTP ${response.status}: ${result.message || 'Request failed.'}`
        );
    }

    return result;
}

async function registerWallet(wallet, token) {
    const challenge = await post(
        $('cold-wallet-app').dataset.challengeUrl,
        {
            network: wallet.network,
            address: wallet.address,
        }
    );

    assertActive(token);
    const expectedAddress = wallet.network === 'ethereum' ? wallet.address.toLowerCase() : wallet.address;
    const lines = typeof challenge.message === 'string' ? challenge.message.split('\n') : [];
    if (challenge.network !== wallet.network || challenge.address !== expectedAddress ||
        lines[0] !== 'ZAYA Cold Wallet Registration v1' ||
        !lines.includes('Purpose: Register wallet ownership only') ||
        !lines.includes('This signature does not authorize a payment.') ||
        !lines.includes(`Network: ${wallet.network}`) ||
        !lines.includes(`Address: ${expectedAddress}`) ||
        !lines.includes(`Challenge: ${challenge.challenge_id}`)) {
        throw new Error('Invalid registration challenge.');
    }
    const proof = await signOwnership(
        wallet.network,
        wallet.privateKey,
        challenge.message
    );

    assertActive(token);
    return post(
        $('cold-wallet-app').dataset.registerUrl,
        {
            challenge_id: challenge.challenge_id,
            signature: proof.signature,
            label: wallet.label || '',
        }
    );
}

$('create-button').addEventListener(
    'click',
    async () => {
        if (busy) return;

        let wallet = null;
        const token = generation;

        setBusy(true);

        try {
            if (pendingFile) {
                throw new Error(
                    'Finish registering the current wallet first.'
                );
            }

            const password = $('password').value;

            if (password !== $('password-confirm').value) {
                throw new Error('Passwords do not match.');
            }

            status('Generating and encrypting wallet...');

            wallet = generateWallet(
                $('network').value,
                $('label').value.trim()
            );

            const encrypted = await encryptWallet(
                wallet,
                password
            );

            assertActive(token);
            pendingFile = encrypted;
            pendingAddress = wallet.address;

            downloadWallet(
                pendingFile,
                pendingAddress
            );

            renderMode();

            $('wallet-address').textContent =
                pendingAddress;

            status(
                'Encrypted wallet created. Save the file, then reopen it below to confirm your backup and register the wallet.'
            );

        } catch (error) {
            status(error.message, true);

        } finally {
            if (wallet) wallet.privateKey = '';

            clearPasswords();
            setBusy(false);
        }
    }
);

$('download-button').addEventListener(
    'click',
    () => {
        if (pendingFile && pendingAddress) {
            downloadWallet(
                pendingFile,
                pendingAddress
            );
        }
    }
);

async function importWallet(requirePendingAddress) {
    if (busy) return;

    let wallet = null;
    const token = generation;

    setBusy(true);

    try {
        const file = $('wallet-file').files[0];

        if (!file || file.size > 32768) {
            throw new Error(
                'Select a valid .zwallet file.'
            );
        }

        status('Decrypting wallet locally...');

        wallet = await decryptWallet(
            await file.text(),
            $('import-password').value
        );

        assertActive(token);
        if (
            requirePendingAddress &&
            wallet.address !== pendingAddress
        ) {
            throw new Error(
                'This file does not match the newly created wallet.'
            );
        }

        status('Verifying wallet ownership...');

        const result = await registerWallet(wallet, token);
        assertActive(token);

        if (!result.success) {
            throw new Error('Registration failed.');
        }

        if (
            requirePendingAddress ||
            wallet.address === pendingAddress
        ) {
            pendingFile = null;
            pendingAddress = null;
        }

        renderMode();

        $('wallet-file').value = '';

        $('success-section').hidden = false;

        status('Cold wallet successfully registered.');

    } catch (error) {
        status(error.message, true);

    } finally {
        if (wallet) wallet.privateKey = '';

        clearPasswords();
        setBusy(false);
    }
}

$('register-button').addEventListener(
    'click',
    () => importWallet(true)
);

$('import-button').addEventListener(
    'click',
    () => importWallet(false)
);

window.addEventListener('pagehide', () => {
    generation++;
    pendingFile = null;
    pendingAddress = null;
    clearPasswords();
    $('wallet-file').value = '';
});
