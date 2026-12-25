@php
    $ru = $language === 'ru';
    $t = static fn (string $en, string $russian): string => $ru ? $russian : $en;
    $pageTitle = $t('Cold wallet guide', 'Инструкция по холодным кошелькам');
    $sections = [
        'overview' => $t('How it works', 'Как это работает'),
        'create' => $t('Create a wallet', 'Создание кошелька'),
        'register' => $t('Register or import', 'Регистрация и импорт'),
        'receive' => $t('Receive funds', 'Получение средств'),
        'send' => $t('Make a payment', 'Отправка платежа'),
        'recovery' => $t('Recover access', 'Восстановление доступа'),
        'faq' => $t('Safety and common questions', 'Безопасность и частые вопросы'),
    ];
@endphp

@extends('cabinet.layout.template')

@section('title', $pageTitle . ' | CryptoZaYa')
@section('page-title', $pageTitle)

@section('content')
<style>
    .cz-cwg{--cwg-blue:#0867ee;--cwg-ink:#17243b;--cwg-muted:#576981;--cwg-border:#e1e8f2;--cwg-light:#edf4ff;max-width:1450px;margin:0 auto;color:var(--cwg-ink);font-size:15px;line-height:1.6}
    .cz-cwg *{box-sizing:border-box}
    .cz-cwg h1,.cz-cwg h2,.cz-cwg h3,.cz-cwg p{margin-top:0}
    .cz-cwg h1{font-size:clamp(25px,3vw,34px);line-height:1.24;font-weight:750;letter-spacing:-.025em;margin-bottom:12px}
    .cz-cwg h2{font-size:clamp(19px,2.4vw,23px);line-height:1.35;letter-spacing:-.018em;font-weight:720;margin-bottom:16px}
    .cz-cwg h3{font-size:16px;font-weight:700;margin-bottom:6px;line-height:1.4}
    .cz-cwg p{margin-bottom:12px}
    .cz-cwg p:last-child{margin-bottom:0}
    .cz-cwg a{color:var(--cwg-blue)}
    .cz-cwg a:focus-visible,.cz-cwg summary:focus-visible{outline:2px solid var(--cwg-blue);outline-offset:3px;border-radius:4px}
    .cz-cwg-hero{position:relative;background:linear-gradient(112deg,#eef5ff,#f8fbff 72%);border:1px solid #dfe9fa;border-radius:20px;padding:clamp(20px,3vw,36px);margin-bottom:22px}
    .cz-cwg-hero-top{display:flex;justify-content:space-between;align-items:flex-start;gap:14px;flex-wrap:wrap;margin-bottom:16px}
    .cz-cwg-symbol{display:grid;place-items:center;width:52px;height:52px;border-radius:15px;background:#dceaff;color:var(--cwg-blue);font-size:30px;line-height:1;flex:none}
    .cz-cwg-lang{display:flex;align-items:center;gap:4px;padding:4px;background:white;border:1px solid var(--cwg-border);border-radius:11px;width:max-content}
    .cz-cwg-lang a{display:block;text-decoration:none;padding:7px 13px;border-radius:7px;line-height:1.25;font-weight:650;font-size:13px;color:var(--cwg-muted)}
    .cz-cwg-lang a[aria-current="page"]{background:var(--cwg-blue);color:#fff}
    .cz-cwg-lead{max-width:760px;color:var(--cwg-muted);font-size:16px}
    .cz-cwg-actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:18px}
    .cz-cwg-button{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:44px;padding:10px 16px;border:1px solid var(--cwg-blue);border-radius:10px;text-decoration:none;font-weight:650;text-align:center;line-height:1.35}
    .cz-cwg-button.primary{background:var(--cwg-blue);color:#fff}
    .cz-cwg-button.secondary{border-color:#d6e5fc;background:#e8f1ff;color:#075ccf}
    .cz-cwg-button:hover{filter:brightness(.96);text-decoration:none}
    .cz-cwg-layout{display:grid;grid-template-columns:minmax(0,1fr) minmax(210px,250px);gap:22px;align-items:start}
    .cz-cwg-content{min-width:0;display:grid;gap:18px}
    .cz-cwg-toc{position:sticky;top:18px;min-width:0;background:#fff;border:1px solid var(--cwg-border);border-radius:16px;padding:18px}
    .cz-cwg-toc h2{font-size:16px;margin-bottom:10px}
    .cz-cwg-toc a{display:block;padding:9px 10px;border-radius:8px;font-size:14px;text-decoration:none;color:var(--cwg-muted);line-height:1.35}
    .cz-cwg-toc a:hover{background:var(--cwg-light);color:var(--cwg-blue)}
    .cz-cwg-card{background:#fff;border:1px solid var(--cwg-border);border-radius:16px;padding:clamp(17px,2.6vw,27px);scroll-margin-top:24px;min-width:0}
    .cz-cwg-cardhead{display:flex;align-items:center;gap:11px;margin-bottom:15px}
    .cz-cwg-cardhead h2{margin:0}
    .cz-cwg-cardicon{display:grid;place-items:center;background:var(--cwg-light);color:var(--cwg-blue);font-weight:750;width:36px;height:36px;border-radius:10px;flex:none;font-size:18px}
    .cz-cwg-compare{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin:16px 0}
    .cz-cwg-mini{background:#f7f9fd;border:1px solid #e8edf5;border-radius:12px;padding:15px;min-width:0}
    .cz-cwg-mini p{color:var(--cwg-muted);font-size:14px}
    .cz-cwg-steps{list-style:none;padding:0;margin:0;counter-reset:cwg-step}
    .cz-cwg-steps li{counter-increment:cwg-step;position:relative;padding:0 0 17px 44px}
    .cz-cwg-steps li:last-child{padding-bottom:0}
    .cz-cwg-steps li::before{content:counter(cwg-step);position:absolute;top:1px;left:0;width:30px;height:30px;border-radius:9px;background:var(--cwg-light);color:var(--cwg-blue);font-size:14px;font-weight:750;display:grid;place-items:center}
    .cz-cwg-steps li:not(:last-child)::after{content:"";position:absolute;left:14px;top:37px;bottom:5px;width:1px;background:#dce7f7}
    .cz-cwg-steps p{color:var(--cwg-muted);margin:0}
    .cz-cwg-alert{padding:14px 16px;margin-top:16px;border-radius:10px;border:1px solid #d8e6fc;background:#edf5ff;color:#224e87;overflow-wrap:anywhere}
    .cz-cwg-alert.warning{background:#fffaed;border-color:#f0dfb0;color:#79541d}
    .cz-cwg-alert strong{display:block;margin-bottom:4px}
    .cz-cwg-list{margin:10px 0 0;padding-left:22px}
    .cz-cwg-list li{margin:7px 0}
    .cz-cwg-recovery-box{margin:17px 0;padding:17px;border-radius:12px;background:#f4f8ff;border:1px solid #dce8fc}
    .cz-cwg-recovery-box p{color:var(--cwg-muted)}
    .cz-cwg-checksum{margin-top:13px;font-size:13px;color:var(--cwg-muted)}
    .cz-cwg-checksum code{display:block;user-select:all;overflow-wrap:anywhere;color:var(--cwg-ink);font-size:12px;padding:9px;margin-top:7px;border-radius:7px;background:white;border:1px solid var(--cwg-border)}
    .cz-cwg-faq{border-top:1px solid var(--cwg-border)}
    .cz-cwg-faq details{border-bottom:1px solid var(--cwg-border);padding:13px 0}
    .cz-cwg-faq details:last-child{border-bottom:0;padding-bottom:0}
    .cz-cwg-faq summary{font-weight:650;cursor:pointer;color:var(--cwg-ink)}
    .cz-cwg-faq details p{padding:11px 0 0 18px;color:var(--cwg-muted)}
    .cz-cwg-muted{color:var(--cwg-muted)}
    .cz-cwg-kbd{font-weight:650;color:var(--cwg-ink)}
    @media(max-width:1050px){.cz-cwg-layout{grid-template-columns:minmax(0,1fr)}.cz-cwg-toc{position:static;grid-row:1;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:3px}.cz-cwg-toc h2{grid-column:1/-1}}
    @media(max-width:575px){.cz-cwg{font-size:14px}.cz-cwg-hero{border-radius:14px;padding:19px}.cz-cwg-hero-top{margin-bottom:12px}.cz-cwg-compare{grid-template-columns:minmax(0,1fr)}.cz-cwg-layout,.cz-cwg-content{gap:13px}.cz-cwg-actions>a{flex:1 1 155px}.cz-cwg-card{padding:17px}.cz-cwg-toc{padding:13px}.cz-cwg-toc a{font-size:13px;padding:8px 7px}.cz-cwg-steps li{padding-left:40px}}
</style>

<div class="cz-cwg" lang="{{ $language }}">
    <div class="cz-cwg-hero">
        <div class="cz-cwg-hero-top">
            <span class="cz-cwg-symbol" aria-hidden="true">&#10052;</span>
            <nav class="cz-cwg-lang" aria-label="{{ $t('Guide language', 'Язык инструкции') }}">
                <a href="{{ route('cold-wallet.guide', ['language' => 'en']) }}" lang="en" hreflang="en" @if(!$ru) aria-current="page" @endif>English</a>
                <a href="{{ route('cold-wallet.guide', ['language' => 'ru']) }}" lang="ru" hreflang="ru" @if($ru) aria-current="page" @endif>Русский</a>
            </nav>
        </div>
        <h1>{{ $pageTitle }}</h1>
        <p class="cz-cwg-lead">{{ $t('Create, register and use your self-custody wallet. Learn how to keep access to your funds even when CryptoZaYa is unavailable.', 'Создавайте, регистрируйте и используйте кошелёк с самостоятельным хранением ключа. Узнайте, как сохранить доступ к средствам, даже если CryptoZaYa недоступна.') }}</p>
        <div class="cz-cwg-actions">
            @if(Route::has('cold-wallet.index'))
                <a class="cz-cwg-button primary" href="{{ route('cold-wallet.index') }}">{{ $t('Open cold wallets', 'Открыть холодные кошельки') }}</a>
            @else
                <a class="cz-cwg-button primary" href="{{ route('my-wallets') }}">{{ $t('My wallets', 'Мои кошельки') }}</a>
            @endif
            <a class="cz-cwg-button secondary" href="#recovery">{{ $t('Recovery instructions', 'Восстановление доступа') }}</a>
        </div>
    </div>

    <div class="cz-cwg-layout">
        <div class="cz-cwg-content">
            <section id="overview" class="cz-cwg-card">
                <h2>{{ $sections['overview'] }}</h2>
                <p>{{ $t('A CryptoZaYa cold wallet is a self-custody wallet. The browser creates the private key and encrypts it in a .zwallet file using your wallet password. CryptoZaYa registers the public address; it does not store your private key or wallet password.', 'Холодный кошелёк CryptoZaYa — это кошелёк с самостоятельным хранением ключа. Браузер создаёт приватный ключ и шифрует его в файле .zwallet с помощью пароля кошелька. CryptoZaYa регистрирует публичный адрес, но не хранит приватный ключ или пароль кошелька.') }}</p>
                <div class="cz-cwg-compare">
                    <div class="cz-cwg-mini"><h3>Ethereum</h3><p>{{ $t('ETH, USDT and USDC on Ethereum. Network fees are paid in ETH.', 'ETH, USDT и USDC в сети Ethereum. Комиссии сети оплачиваются в ETH.') }}</p></div>
                    <div class="cz-cwg-mini"><h3>TRON</h3><p>{{ $t('TRX and USDT (TRC-20). Bandwidth and energy may be required; keep TRX available for network fees.', 'TRX и USDT (TRC-20). Могут потребоваться bandwidth и energy; держите TRX для оплаты сетевых комиссий.') }}</p></div>
                </div>
                <div class="cz-cwg-alert">{{ $t('This is file-based self-custody, not an air-gapped hardware wallet. The file is encrypted, but a compromised device or browser can expose a key while it is unlocked.', 'Это самостоятельное хранение ключа в файле, а не аппаратный кошелёк, изолированный от интернета. Файл зашифрован, но заражённое устройство или браузер могут раскрыть ключ при расшифровке.') }}</div>
            </section>

            <section id="create" class="cz-cwg-card">
                <h2>{{ $sections['create'] }}</h2>
                <ol class="cz-cwg-steps">
                    <li><h3>{{ $t('Open the creation form', 'Откройте форму создания') }}</h3><p>{{ $t('Sign in to CryptoZaYa, complete the account security check and go to My wallets. Choose Create wallet and the cold wallet option.', 'Войдите в CryptoZaYa, пройдите проверку безопасности аккаунта и откройте My wallets. Выберите Create wallet и вариант холодного кошелька.') }}</p></li>
                    <li><h3>{{ $t('Choose a network and password', 'Выберите сеть и пароль') }}</h3><p>{{ $t('On the Create wallet tab, select TRON or Ethereum, enter a label if desired and set a unique wallet password of at least 12 characters. Do not reuse your account password.', 'На вкладке Create wallet выберите TRON или Ethereum, при желании задайте название и придумайте уникальный пароль кошелька длиной не менее 12 символов. Не используйте пароль от аккаунта.') }}</p></li>
                    <li><h3>{{ $t('Download the encrypted file', 'Скачайте зашифрованный файл') }}</h3><p>{{ $t('Create the wallet and save the downloaded .zwallet file. Keep at least two copies on separate secure devices or offline media, and store the password separately.', 'Создайте кошелёк и сохраните скачанный файл .zwallet. Храните как минимум две копии на отдельных защищённых устройствах или офлайн-носителях, а пароль — отдельно.') }}</p></li>
                    <li><h3>{{ $t('Verify the backup and registration', 'Проверьте резервную копию и регистрацию') }}</h3><p>{{ $t('Check that the wallet appears in My wallets and that its address is correct. Test local recovery of the file before receiving significant funds. Downloading a file alone does not mean registration succeeded.', 'Убедитесь, что кошелёк появился в My wallets и его адрес корректен. Проверьте локальное восстановление файла до получения значительных средств. Одно только скачивание файла не означает успешную регистрацию.') }}</p></li>
                </ol>
                <div class="cz-cwg-alert warning"><strong>{{ $t('Keep the file and password', 'Сохраните файл и пароль') }}</strong>{{ $t('If you lose either and have no usable independent backup of the private key, you may permanently lose access to the funds.', 'Если потеряете один из них и у вас нет пригодной независимой резервной копии приватного ключа, доступ к средствам может быть потерян навсегда.') }}</div>
            </section>

            <section id="register" class="cz-cwg-card">
                <h2>{{ $sections['register'] }}</h2>
                <p>{{ $t('If a downloaded wallet is missing from My wallets, or you need to connect an existing CryptoZaYa wallet, register the same address instead of creating a new wallet.', 'Если скачанный кошелёк отсутствует в My wallets или нужно подключить существующий кошелёк CryptoZaYa, зарегистрируйте тот же адрес, а не создавайте новый кошелёк.') }}</p>
                <ol class="cz-cwg-steps">
                    <li><h3>{{ $t('Choose Import wallet', 'Выберите Import wallet') }}</h3><p>{{ $t('Open the cold wallet page and select Import wallet.', 'Откройте страницу холодных кошельков и выберите Import wallet.') }}</p></li>
                    <li><h3>{{ $t('Select your existing .zwallet', 'Выберите существующий .zwallet') }}</h3><p>{{ $t('Select the encrypted wallet file and enter its original wallet password. The file is decrypted locally in your browser.', 'Выберите зашифрованный файл и введите исходный пароль этого кошелька. Файл расшифровывается локально в браузере.') }}</p></li>
                    <li><h3>{{ $t('Confirm ownership', 'Подтвердите владение') }}</h3><p>{{ $t('Click Import Existing Wallet. The browser signs a one-time registration challenge, which the service verifies. This is not a payment and does not transfer funds.', 'Нажмите Import Existing Wallet. Браузер подпишет одноразовое сообщение для регистрации, которое проверит сервис. Это не платёж, средства не переводятся.') }}</p></li>
                    <li><h3>{{ $t('Check My wallets', 'Проверьте список My wallets') }}</h3><p>{{ $t('Return to the list and compare the wallet address with your backup. If registration fails, keep the original file and try again after resolving the error; never send your file or password to support.', 'Вернитесь в список и сравните адрес с резервной копией. Если регистрация не удалась, сохраните исходный файл и повторите попытку после устранения ошибки. Не отправляйте файл или пароль в поддержку.') }}</p></li>
                </ol>
                @if(!Route::has('cold-wallet.index'))
                    <div class="cz-cwg-alert">{{ $t('Registration is currently disabled. You can read the guide and recover an existing file offline, but cannot register a wallet right now.', 'Регистрация сейчас отключена. Можно прочитать инструкцию и восстановить существующий файл офлайн, но зарегистрировать кошелёк пока нельзя.') }}</div>
                @endif
            </section>

            <section id="receive" class="cz-cwg-card">
                <h2>{{ $sections['receive'] }}</h2>
                <ol class="cz-cwg-steps">
                    <li><h3>{{ $t('Copy your public address', 'Скопируйте публичный адрес') }}</h3><p>{{ $t('In My wallets, find the relevant cold wallet and use the copy-address or Receive/QR option.', 'В My wallets найдите нужный холодный кошелёк и воспользуйтесь копированием адреса или Receive/QR.') }}</p></li>
                    <li><h3>{{ $t('Match the network and token', 'Проверьте сеть и токен') }}</h3><p>{{ $t('Send only the public address to the payer. Make sure both sides select the same blockchain and asset; an Ethereum address must not be used for a TRON transfer.', 'Передайте плательщику только публичный адрес. Убедитесь, что обе стороны выбрали одну сеть и валюту: нельзя использовать адрес Ethereum для перевода TRON.') }}</p></li>
                    <li><h3>{{ $t('Wait for confirmation', 'Дождитесь подтверждения') }}</h3><p>{{ $t('Check the transaction in the matching blockchain explorer and wait for confirmation. CryptoZaYa may display a delayed balance if its scanner or network provider is temporarily unavailable.', 'Проверьте транзакцию в обозревателе соответствующего блокчейна и дождитесь подтверждения. CryptoZaYa может показывать баланс с задержкой, если сканер или сетевой провайдер временно недоступен.') }}</p></li>
                </ol>
            </section>

            <section id="send" class="cz-cwg-card">
                <h2>{{ $sections['send'] }}</h2>
                @if(config('cold_payment.enabled') !== true || config('cold_payment.broadcast_enabled') !== true)
                    <div class="cz-cwg-alert warning mb-3"><strong>{{ $t('Real payments are not enabled', 'Реальные платежи не включены') }}</strong>{{ $t('The following steps describe the full payment workflow. In preview mode, a successful local signature does not transfer funds. Payment preparation may also be disabled.', 'Ниже описан полный процесс оплаты. В режиме предпросмотра успешная локальная подпись не переводит средства. Подготовка платежей также может быть отключена.') }}</div>
                @endif
                <ol class="cz-cwg-steps">
                    <li><h3>{{ $t('Choose Send', 'Выберите Send') }}</h3><p>{{ $t('Open My wallets, find the source cold wallet and click Send. Enter the recipient address, select an available currency and set the amount.', 'Откройте My wallets, найдите холодный кошелёк отправителя и нажмите Send. Укажите адрес получателя, доступную валюту и сумму.') }}</p></li>
                    <li><h3>{{ $t('Check balance and fee', 'Проверьте баланс и комиссию') }}</h3><p>{{ $t('Click Check balance & fee. Check the available balance, the native fee currency and the estimated fee or reserve. Adjust the maximum fee budget if necessary, then choose Prepare transaction.', 'Нажмите Check balance & fee. Проверьте доступный баланс, баланс нативной валюты и оценку комиссии или резерва. При необходимости задайте бюджет комиссии и нажмите Prepare transaction.') }}</p></li>
                    <li><h3>{{ $t('Review and unlock', 'Проверьте и разблокируйте') }}</h3><p>{{ $t('Check the sender, recipient, amount, fee budget and time remaining. Select the matching .zwallet and enter its password. If the preparation expires, prepare a fresh transaction; do not reuse an old signature.', 'Проверьте отправителя, получателя, сумму, бюджет комиссии и оставшееся время. Выберите соответствующий .zwallet и введите пароль. При истечении времени подготовьте новую транзакцию; не используйте старую подпись повторно.') }}</p></li>
                    <li><h3>{{ $t('Sign and confirm', 'Подпишите и подтвердите') }}</h3><p>{{ $t('When real payments are enabled, click Sign & send and complete the account security confirmation if requested. Your browser signs the transaction locally; the service receives the signed transaction for verification and submission.', 'Когда реальные платежи разрешены, нажмите Sign & send и при необходимости пройдите проверку безопасности аккаунта. Браузер подпишет транзакцию локально, а сервис получит подписанную транзакцию для проверки и отправки.') }}</p></li>
                    <li><h3>{{ $t('Track the result', 'Проверьте результат') }}</h3><p>{{ $t('Open Transaction history and check the transaction hash in the appropriate blockchain explorer. Submitted does not mean confirmed. If the status is unknown or pending, do not repeat the payment until the previous result is established.', 'Откройте Transaction history и проверьте хеш транзакции в соответствующем обозревателе блокчейна. Submitted не означает подтверждение. При неизвестном статусе или ожидании не повторяйте платёж, пока результат предыдущего не установлен.') }}</p></li>
                </ol>
                <div class="cz-cwg-alert warning">{{ $t('TRON fee estimates are reserves, not a guaranteed total on-chain fee cap. Verify the budget and network conditions before signing. Transfers sent to a wrong address or wrong network may be irreversible.', 'Оценка комиссии TRON — это резерв, а не гарантированный предел всей комиссии в блокчейне. Проверьте бюджет и условия сети перед подписью. Переводы на неверный адрес или в неправильной сети могут быть необратимы.') }}</div>
            </section>

            <section id="recovery" class="cz-cwg-card">
                <div class="cz-cwg-cardhead"><span class="cz-cwg-cardicon" aria-hidden="true">&#10052;</span><h2>{{ $sections['recovery'] }}</h2></div>
                <p>{{ $t('Your funds are recorded on the blockchain, not in your CryptoZaYa account. If CryptoZaYa or your account becomes unavailable, you can still recover control using your encrypted file and its original password.', 'Средства учитываются в блокчейне, а не в аккаунте CryptoZaYa. Если CryptoZaYa или ваш аккаунт станут недоступны, вы сможете восстановить контроль с помощью зашифрованного файла и исходного пароля.') }}</p>
                <div class="cz-cwg-recovery-box">
                    <h3>{{ $t('Download the offline recovery tool in advance', 'Заранее скачайте офлайн-инструмент восстановления') }}</h3>
                    <p>{{ $t('Save the official ZAYA Wallet Recovery HTML file together with your backups. The tool works without CryptoZaYa, an account or an internet connection. It decrypts a wallet file but does not itself send transactions.', 'Сохраните официальный HTML-файл ZAYA Wallet Recovery рядом с резервными копиями. Инструмент работает без CryptoZaYa, аккаунта и интернета. Он расшифровывает файл кошелька, но сам не отправляет транзакции.') }}</p>
                    @if($recoveryReady)
                        <a class="cz-cwg-button primary" href="{{ route('cold-wallet.guide.download') }}">{{ $t('Download ZAYA Wallet Recovery', 'Скачать ZAYA Wallet Recovery') }}</a>
                        <details class="cz-cwg-checksum"><summary>{{ $t('SHA-256 file checksum', 'Контрольная сумма SHA-256') }}</summary><code>{{ $recoveryChecksum }}</code><p>{{ $t('Keep this checksum with your downloaded copy to detect later file changes. It is not a substitute for obtaining the tool from a trusted source.', 'Сохраните контрольную сумму вместе со скачанной копией, чтобы обнаружить изменения файла в будущем. Она не заменяет получение инструмента из доверенного источника.') }}</p></details>
                    @else
                        <div class="cz-cwg-alert warning">{{ $t('The recovery tool download is temporarily unavailable. Do not rely solely on access to this website. Obtain and test a trusted offline copy before storing funds.', 'Скачивание инструмента восстановления временно недоступно. Не полагайтесь только на доступ к сайту. Получите и проверьте доверенную офлайн-копию до хранения средств.') }}</div>
                    @endif
                </div>
                <ol class="cz-cwg-steps">
                    <li><h3>{{ $t('Open your trusted offline copy', 'Откройте доверенную офлайн-копию') }}</h3><p>{{ $t('On a clean, trusted device, disconnect from the internet and open zaya-wallet-recovery.html in your browser. Do not use an unknown online decryptor.', 'На чистом доверенном устройстве отключитесь от интернета и откройте zaya-wallet-recovery.html в браузере. Не используйте неизвестные онлайн-сервисы расшифровки.') }}</p></li>
                    <li><h3>{{ $t('Decrypt your wallet', 'Расшифруйте кошелёк') }}</h3><p>{{ $t('Select Wallet file, enter the Wallet password and click Decrypt wallet. Compare the recovered network and public address with your records.', 'Выберите Wallet file, введите Wallet password и нажмите Decrypt wallet. Сравните восстановленные сеть и публичный адрес со своими записями.') }}</p></li>
                    <li><h3>{{ $t('Restore control in compatible wallet software', 'Восстановите контроль в совместимом кошельке') }}</h3><p>{{ $t('Only if necessary, use Reveal private key. Import that private key into trusted wallet software that explicitly supports private-key import and the correct network. Verify the resulting address before signing anything. Do not enter the key on a website, in a message or into a seed-phrase field.', 'Только при необходимости нажмите Reveal private key. Импортируйте приватный ключ в доверенную программу-кошелёк, которая явно поддерживает импорт приватного ключа и нужную сеть. Перед подписью проверьте полученный адрес. Не вводите ключ на сайтах, в сообщениях или в поле для seed-фразы.') }}</p></li>
                    <li><h3>{{ $t('Secure the restored wallet', 'Защитите восстановленный кошелёк') }}</h3><p>{{ $t('Use Lock and clear wallet and close the offline tool. Once a key has been exposed or imported into an online wallet, consider it potentially exposed; for continued long-term storage, use a newly generated, backed-up wallet after verifying any transfer.', 'Нажмите Lock and clear wallet и закройте офлайн-инструмент. После раскрытия ключа или импорта в онлайн-кошелёк считайте его потенциально раскрытым; для дальнейшего долгосрочного хранения используйте новый кошелёк с резервной копией, проверив любой перевод.') }}</p></li>
                </ol>
                <div class="cz-cwg-alert warning"><strong>{{ $t('No password reset for .zwallet', 'Пароль .zwallet нельзя сбросить') }}</strong>{{ $t('Neither the recovery tool nor CryptoZaYa can recover a missing password or recreate a lost private key from a public address. Without the required backup, recovery may be impossible.', 'Ни инструмент восстановления, ни CryptoZaYa не могут восстановить утраченный пароль или воссоздать потерянный приватный ключ из публичного адреса. Без необходимой резервной копии восстановление может быть невозможно.') }}</div>
            </section>

            <section id="faq" class="cz-cwg-card">
                <h2>{{ $sections['faq'] }}</h2>
                <ul class="cz-cwg-list">
                    <li>{{ $t('Keep the encrypted wallet file and password separately, with redundant secure backups.', 'Храните зашифрованный файл и пароль раздельно, создавайте несколько защищённых резервных копий.') }}</li>
                    <li>{{ $t('Use a trusted device and verify that the website is the official CryptoZaYa domain.', 'Используйте доверенное устройство и проверяйте, что открыли официальный домен CryptoZaYa.') }}</li>
                    <li>{{ $t('Never disclose the private key or wallet password, including to support staff. Do not send your encrypted wallet file either.', 'Никогда не раскрывайте приватный ключ или пароль кошелька, в том числе сотрудникам поддержки. Не отправляйте им и зашифрованный файл.') }}</li>
                </ul>
                <div class="cz-cwg-faq mt-3">
                    <details><summary>{{ $t('The file downloaded, but the wallet is missing from the list. What should I do?', 'Файл скачался, но кошелька нет в списке. Что делать?') }}</summary><p>{{ $t('Keep the downloaded file and its password. Use Import wallet to register the same address. Do not generate a replacement address just to fix the list.', 'Сохраните скачанный файл и его пароль. Используйте Import wallet для регистрации того же адреса. Не создавайте другой адрес только ради исправления списка.') }}</p></details>
                    <details><summary>{{ $t('Can I restore access using my CryptoZaYa login?', 'Можно ли восстановить доступ по логину CryptoZaYa?') }}</summary><p>{{ $t('No. Your account and the cryptographic wallet are separate. A login password reset does not decrypt the .zwallet file.', 'Нет. Аккаунт и криптографический кошелёк существуют отдельно. Сброс пароля аккаунта не расшифровывает файл .zwallet.') }}</p></details>
                    <details><summary>{{ $t('What if I lose the file or forget the wallet password?', 'Что делать, если потерян файл или забыт пароль кошелька?') }}</summary><p>{{ $t('Find a valid backup of the file and its password, or an independently secured private-key backup. If none exists, you may permanently lose control; neither your public address nor registration can recover the key.', 'Найдите действующую копию файла и пароля либо независимую защищённую резервную копию приватного ключа. Если их нет, контроль может быть потерян навсегда: ни публичный адрес, ни регистрация не помогут восстановить ключ.') }}</p></details>
                    <details><summary>{{ $t('A payment is pending or the balance is unavailable. Should I send again?', 'Платёж ожидает подтверждения или баланс недоступен. Повторить отправку?') }}</summary><p>{{ $t('No. Check the previous transaction hash and actual on-chain status first. A provider outage or an outdated balance is not evidence that a transfer failed.', 'Нет. Сначала проверьте хеш предыдущей транзакции и фактический статус в блокчейне. Недоступность провайдера или устаревший баланс не доказывают, что перевод не выполнен.') }}</p></details>
                    <details><summary>{{ $t('Why do I need ETH or TRX when sending a stablecoin?', 'Зачем нужны ETH или TRX при отправке стейблкоина?') }}</summary><p>{{ $t('A token transfer uses the underlying network. Ethereum charges fees in ETH; TRON uses bandwidth and energy and may charge TRX when resources are insufficient.', 'Перевод токена использует базовую сеть. В Ethereum комиссии оплачиваются в ETH; TRON использует bandwidth и energy и при недостатке ресурсов может списать TRX.') }}</p></details>
                </div>
            </section>
        </div>

        <nav class="cz-cwg-toc" aria-label="{{ $t('Contents', 'Содержание') }}">
            <h2>{{ $t('On this page', 'Содержание') }}</h2>
            @foreach($sections as $sectionId => $sectionLabel)
                <a href="#{{ $sectionId }}">{{ $sectionLabel }}</a>
            @endforeach
        </nav>
    </div>
</div>
@endsection
