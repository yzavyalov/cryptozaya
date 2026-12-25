<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1">

    <meta name="csrf-token"
          content="{{ csrf_token() }}">

    <meta name="referrer" content="no-referrer">

    <title>Cold Wallet - CryptoZaYa</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #f3f6fb;
            color: #17243b;
            font-family: Arial, sans-serif;
        }

        main {
            max-width: 720px;
            margin: 32px auto;
            padding: 16px;
        }

        section {
            background: white;
            border: 1px solid #dce5f2;
            border-radius: 16px;
            padding: 24px;
            margin-bottom: 20px;
        }

        h1, h2 {
            margin-top: 0;
        }

        h1 {
            color: #2563eb;
        }

        .page-header {
            margin-bottom: 24px;
        }

        .back-link {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            color: #2563eb;
            font-size: 14px;
            font-weight: 500;
            text-decoration: none;
            margin-bottom: 18px;
        }

        .back-link:hover {
            text-decoration: underline;
        }

        .page-title {
            display: flex;
            align-items: center;
            gap: 12px;
            margin: 0;
            font-size: 30px;
            line-height: 1.3;
        }

        .cold-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 46px;
            height: 46px;
            flex-shrink: 0;
            background: #e8efff;
            color: #2563eb;
            border-radius: 12px;
        }

        .cold-icon svg {
            width: 28px;
            height: 28px;
        }

        label {
            display: block;
            margin: 16px 0 8px;
            font-weight: 600;
        }

        input, select {
            width: 100%;
            padding: 13px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 16px;
            color: #17243b;
            background: #ffffff;
        }

        input:focus, select:focus {
            outline: none;
            border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, .10);
        }

        button, .button {
            display: inline-block;
            border: 0;
            border-radius: 8px;
            padding: 13px 20px;
            background: #2563eb;
            color: white;
            font-size: 15px;
            cursor: pointer;
            text-decoration: none;
            margin-top: 16px;
        }

        button:disabled {
            opacity: .5;
            cursor: wait;
        }

        button:focus-visible,
        .button:focus-visible,
        .back-link:focus-visible {
            outline: 2px solid #2563eb;
            outline-offset: 3px;
        }

        .secondary {
            background: #e8efff;
            color: #2563eb;
        }

        .notice {
            padding: 16px;
            background: #eff6ff;
            border-radius: 8px;
            line-height: 1.6;
        }

        .address {
            overflow-wrap: anywhere;
            font-family: monospace;
            background: #f3f6fb;
            padding: 14px;
            border-radius: 8px;
            border: 1px solid #dce5f2;
        }

        #status {
            padding: 16px;
            margin-bottom: 16px;
            line-height: 1.5;
            color: #2563eb;
            background: #eff6ff;
            border-radius: 8px;
            overflow-wrap: anywhere;
        }

        #status:empty {
            display: none;
        }

        #status.error {
            color: #b91c1c;
            background: #fef2f2;
        }

        .password-wrap {
            position: relative;
        }

        .password-wrap input {
            padding-right: 72px;
        }

        .password-toggle {
            position: absolute;
            right: 6px;
            top: 50%;
            transform: translateY(-50%);
            margin: 0;
            padding: 8px;
            width: auto;
            background: transparent;
            color: #2563eb;
        }

        .mode-tabs {
            display: flex;
            gap: 8px;
            margin-bottom: 24px;
        }

        .mode-tabs button {
            flex: 1;
            min-width: 0;
            margin-top: 0;
        }

        .mode-tabs button[aria-pressed="false"] {
            background: #e8efff;
            color: #2563eb;
        }

        [hidden] {
            display: none !important;
        }

        @media (max-width: 600px) {
            main {
                margin: 0 auto;
                padding: 16px;
            }

            section {
                padding: 18px;
            }

            .page-title {
                font-size: 25px;
            }

            .cold-icon {
                width: 40px;
                height: 40px;
            }

            .cold-icon svg {
                width: 24px;
                height: 24px;
            }

            button, .button {
                width: 100%;
                text-align: center;
            }

            .password-toggle {
                width: auto;
            }

            .mode-tabs button {
                padding: 13px 10px;
            }
        }
    </style>

    @php
        $coldWalletManifest = json_decode(
            file_get_contents(public_path('build/manifest.json')),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $coldWalletScript = $coldWalletManifest[
            'resources/js/cold-wallet/create.mjs'
        ]['file'];
    @endphp

    <script
        type="module"
        src="{{ url('build/' . $coldWalletScript) }}"
    ></script>
</head>

<body>

<main id="cold-wallet-app"
      data-challenge-url="{{ route('cold-wallet.challenge') }}"
      data-register-url="{{ route('cold-wallet.register') }}">

    <header class="page-header">

        <a href="{{ route('my-wallets') }}"
           class="back-link">

            <svg xmlns="http://www.w3.org/2000/svg"
                 width="18"
                 height="18"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.8"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <path d="M19 12H5"/>
                <path d="m12 19-7-7 7-7"/>

            </svg>

            My Wallets

        </a>

        <h1 class="page-title">

            <span class="cold-icon" aria-hidden="true">

                <svg xmlns="http://www.w3.org/2000/svg"
                     viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="1.7"
                     stroke-linecap="round"
                     stroke-linejoin="round">

                    <path d="M12 2v20"/>
                    <path d="m4.93 4.93 14.14 14.14"/>
                    <path d="M2 12h20"/>
                    <path d="m4.93 19.07 14.14-14.14"/>

                    <path d="m9 4 3 3 3-3"/>
                    <path d="m9 20 3-3 3 3"/>

                    <path d="m4 9 3 3-3 3"/>
                    <path d="m20 9-3 3 3 3"/>

                </svg>

            </span>

            <span>Cold Wallet</span>

        </h1>

    </header>

    <nav class="mode-tabs"
         aria-label="Wallet action">

        <button id="mode-create"
                type="button"
                aria-pressed="true">

            Create wallet

        </button>

        <button id="mode-import"
                type="button"
                aria-pressed="false">

            Import wallet

        </button>

    </nav>

    <div id="status"
         role="status"
         aria-live="polite"></div>

    <section id="create-section">

        <h2>Create Cold Wallet</h2>

        <div class="notice">

            Your private key is generated and encrypted
            on your device. It is never sent to our
            server during wallet creation.

            Keep your encrypted wallet file and password
            safe. They cannot be recovered by CryptoZaYa.

        </div>

        <label for="network">
            Blockchain
        </label>

        <select id="network">

            <option value="ethereum">
                Ethereum
            </option>

            <option value="tron">
                TRON
            </option>

        </select>

        <label for="label">
            Wallet name
        </label>

        <input id="label"
               type="text"
               maxlength="255"
               placeholder="My savings">

        <label for="password">
            Encryption password
        </label>

        <div class="password-wrap">

            <input id="password"
                   type="password"
                   autocomplete="new-password">

            <button type="button"
                    class="password-toggle"
                    data-password="password"
                    aria-controls="password"
                    aria-pressed="false"
                    aria-label="Show password">

                Show

            </button>

        </div>

        <label for="password-confirm">
            Confirm password
        </label>

        <div class="password-wrap">

            <input id="password-confirm"
                   type="password"
                   autocomplete="new-password">

            <button type="button"
                    class="password-toggle"
                    data-password="password-confirm"
                    aria-controls="password-confirm"
                    aria-pressed="false"
                    aria-label="Show password">

                Show

            </button>

        </div>

        <button id="create-button"
                type="button">

            Create &amp; Download Wallet

        </button>

    </section>

    <section id="backup-section" hidden>

        <h2>Confirm your backup</h2>

        <p>Wallet address:</p>

        <p class="address"
           id="wallet-address"></p>

        <p>
            Save your encrypted file. Select the saved
            file in the next section and enter its password.
        </p>

        <button id="download-button"
                type="button"
                class="secondary">

            Download Again

        </button>

    </section>

    <section id="open-section" hidden>

        <h2 id="open-title">
            Import Existing Wallet
        </h2>

        <label for="wallet-file">
            Encrypted wallet file
        </label>

        <input id="wallet-file"
               type="file"
               accept=".zwallet">

        <label for="import-password">
            Wallet password
        </label>

        <div class="password-wrap">

            <input id="import-password"
                   type="password"
                   autocomplete="off">

            <button type="button"
                    class="password-toggle"
                    data-password="import-password"
                    aria-controls="import-password"
                    aria-pressed="false"
                    aria-label="Show password">

                Show

            </button>

        </div>

        <button id="register-button"
                type="button"
                hidden>

            Confirm New Wallet

        </button>

        <button id="import-button"
                type="button"
                class="secondary">

            Import Existing Wallet

        </button>

    </section>

    <section id="success-section" hidden>

        <h2>Wallet registered</h2>

        <p>
            Your cold wallet is now in My Wallets.
        </p>

        <a class="button"
           href="{{ route('my-wallets') }}">

            Return to My Wallets

        </a>

    </section>

</main>

</body>
</html>
