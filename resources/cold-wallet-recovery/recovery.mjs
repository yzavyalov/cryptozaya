import {
    decryptWallet,
    publicWalletData,
} from '../js/cold-wallet/crypto.mjs';

const $ = (id) => document.getElementById(id);

const form = $('recovery-form');
const fileInput = $('wallet-file');
const passwordInput = $('password');
const decryptButton = $('decrypt-button');

let unlockedWallet = null;
let busy = false;
let lockTimer = null;
let generation = 0;

const AUTO_LOCK_MS = 120000;

const resultFields = [
    'result-network',
    'result-address',
    'result-hex',
    'result-public-key',
    'result-label',
    'result-created',
];

function setStatus(message = '', type = '') {
    $('status').textContent = message;
    $('status').className = type;
}

function hidePrivateKey() {
    $('private-key').textContent = '';
    $('private-key').hidden = true;

    $('show-private-key').textContent =
        'Reveal private key';
}

function clearWallet() {
    generation++;

    clearTimeout(lockTimer);
    lockTimer = null;

    hidePrivateKey();

    if (unlockedWallet) {
        unlockedWallet.privateKey = '';
        unlockedWallet = null;
    }

    for (const id of resultFields) {
        $(id).textContent = '';
    }

    $('result').hidden = true;

    passwordInput.value = '';
    passwordInput.type = 'password';

    $('toggle-password').textContent = 'Show';
}

function scheduleAutoLock() {
    clearTimeout(lockTimer);

    lockTimer = setTimeout(() => {
        clearWallet();
        setStatus('Wallet automatically locked.');
    }, AUTO_LOCK_MS);
}

function showWallet(wallet) {
    const data = publicWalletData(wallet);

    $('result-network').textContent =
        data.network.toUpperCase();

    $('result-address').textContent =
        data.number;

    $('result-hex').textContent =
        data.hex;

    $('result-public-key').textContent =
        data.publicKey;

    $('result-label').textContent =
        data.label || '—';

    $('result-created').textContent =
        wallet.createdAt;

    $('result').hidden = false;

    scheduleAutoLock();
}

$('toggle-password').addEventListener('click', () => {
    const visible = passwordInput.type === 'text';

    passwordInput.type =
        visible ? 'password' : 'text';

    $('toggle-password').textContent =
        visible ? 'Show' : 'Hide';
});

fileInput.addEventListener('change', () => {
    clearWallet();
    setStatus();
});

form.addEventListener('submit', async (event) => {
    event.preventDefault();

    if (busy) {
        return;
    }

    const file = fileInput.files?.[0];

    let password = passwordInput.value;

    clearWallet();

    const currentGeneration = generation;

    setStatus();

    if (!file || file.size > 32768) {
        password = '';

        setStatus(
            'Select a valid wallet file.',
            'error'
        );

        return;
    }

    if (!globalThis.crypto?.subtle) {
        password = '';

        setStatus(
            'This browser does not support Web Crypto.',
            'error'
        );

        return;
    }

    busy = true;
    decryptButton.disabled = true;
    fileInput.disabled = true;
    passwordInput.disabled = true;

    decryptButton.textContent = 'Decrypting...';

    try {
        const content = await file.text();

        const wallet = await decryptWallet(
            content,
            password
        );

        if (currentGeneration !== generation) {
            wallet.privateKey = '';
            return;
        }

        unlockedWallet = wallet;

        showWallet(wallet);

        setStatus(
            'Wallet successfully decrypted.',
            'success'
        );

    } catch (error) {
        if (currentGeneration === generation) {
            clearWallet();

            setStatus(
                error.message || 'Recovery failed.',
                'error'
            );
        }

    } finally {
        password = '';

        busy = false;

        decryptButton.disabled = false;
        fileInput.disabled = false;
        passwordInput.disabled = false;

        decryptButton.textContent = 'Decrypt wallet';
    }
});

$('show-private-key').addEventListener('click', () => {
    if (!unlockedWallet) {
        return;
    }

    if (!$('private-key').hidden) {
        hidePrivateKey();
        return;
    }

    const confirmed = window.confirm(
        'Anyone who sees your private key can access ' +
        'your funds. Reveal it only on a trusted device. ' +
        'Continue?'
    );

    if (!confirmed) {
        return;
    }

    $('private-key').textContent =
        unlockedWallet.privateKey;

    $('private-key').hidden = false;

    $('show-private-key').textContent =
        'Hide private key';
});

$('clear-wallet').addEventListener('click', () => {
    clearWallet();
    fileInput.value = '';

    setStatus('Wallet locked.');
});

document.addEventListener('visibilitychange', () => {
    if (document.hidden) {
        clearWallet();
        setStatus('Wallet locked.');
    }
});

window.addEventListener('pagehide', clearWallet);

if (!globalThis.crypto?.subtle) {
    decryptButton.disabled = true;

    setStatus(
        'Web Crypto is unavailable in this browser.',
        'error'
    );
}
