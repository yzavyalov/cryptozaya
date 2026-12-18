<?php

namespace App\Livewire;

use App\Http\Enums\BlockChainEnum;
use App\Models\Currency;
use App\Models\MerchantWallet;
use App\Models\Wallet;
use App\Services\Ethereum\EthereumService;
use App\Services\Operations\CurrencyService;
use App\Services\Tron\TronService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Component;
use Livewire\Attributes\Locked;
use App\Services\Operations\OutgoingTransferService;
use Illuminate\Support\Str;

class SendMoney extends Component
{
    #[Locked]
    public $user;

    #[Locked]
    public string $operationId;
    #[Locked]
    public string $walletType;
    #[Locked]
    public int|string $walletId;

    #[Locked]
    public $wallet;
    public $walletBalances = [];

    #[Locked]
    public $currencies;

    public $blockchain = '';
    public $currency = '';
    public $amount = '';
    public $to = '';
    #[Locked]
    public string $securityQuestion = '';
    public string $securityAnswer = '';

    public function mount(string $walletType, $walletId): void
    {
        $this->user = Auth::user();
        $this->operationId = (string) Str::uuid();
        $this->walletType = $walletType;
        $this->walletId = $walletId;

        $this->loadWallet();
        $this->currencies = $this->loadCurrencies();

        if ($this->wallet) {
            $this->blockchain = strtolower(
                (string) $this->wallet->network
            );
        }

        $this->loadWalletBalances();
        $recipientId = request()->query('recipient');
        if (is_string($recipientId) && Str::isUuid($recipientId) && $this->wallet && $walletType === 'wallet') {
            $recipient = \Illuminate\Support\Facades\DB::table('outgoing_transfer_attempts')
                ->where('id',$recipientId)->where('user_id',Auth::id())->where('source','manual')
                ->where('wallet_type','wallet')->where('status','confirmed')->where('network',$this->blockchain)->first();
            abort_unless($recipient,404);
            $this->to = \App\Services\Operations\RecipientAddress::canonical($recipient->network,$recipient->recipient) ?? '';
        }
    }

    protected function loadWallet(): void
    {
        $this->wallet = null;

        if ($this->walletType === 'wallet') {
            $wallet = Wallet::where('user_id', Auth::id())->find($this->walletId);

            if (!$wallet) {
                Log::error('Wallet not found', [
                    'wallet_id' => $this->walletId,
                    'wallet_type' => $this->walletType,
                ]);

                session()->flash('error', 'Wallet not found.');

                return;
            }

            $this->wallet = $wallet;

            return;
        }

        if ($this->walletType === 'merchant_wallet') {
            $merchantWallet = MerchantWallet::find(
                $this->walletId
            );

            if (!$merchantWallet) {
                Log::error('Merchant wallet not found', [
                    'wallet_id' => $this->walletId,
                    'wallet_type' => $this->walletType,
                ]);

                session()->flash('error', 'Wallet not found.');

                return;
            }

            $merchant = $merchantWallet->merchant;

            if (!$merchant) {
                Log::error(
                    'Merchant not found for merchant wallet',
                    [
                        'wallet_id' => $this->walletId,
                        'wallet_type' => $this->walletType,
                    ]
                );

                session()->flash('error', 'Merchant not found.');

                return;
            }

            $hasAccess = Auth::user()
                && $merchant->users->contains(
                    'id',
                    Auth::id()
                );

            if (!$hasAccess) {
                Log::warning(
                    'Unauthorized merchant wallet access attempt',
                    [
                        'wallet_id' => $this->walletId,
                        'wallet_type' => $this->walletType,
                        'user_id' => $this->user->id ?? null,
                    ]
                );

                session()->flash(
                    'error',
                    'You do not have access to this wallet.'
                );

                return;
            }

            $this->wallet = $merchantWallet;

            return;
        }

        Log::error('Invalid wallet type', [
            'wallet_id' => $this->walletId,
            'wallet_type' => $this->walletType,
            'user_id' => $this->user->id ?? null,
        ]);

        session()->flash('error', 'Invalid wallet type.');
    }

    private function sanitizeNodeResponse($data)
    {
        if (is_array($data)) {
            array_walk_recursive($data, function (&$item) {
                if (is_string($item)) {
                    $item = preg_replace(
                        '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u',
                        '',
                        $item
                    );
                }
            });
        }

        return $data;
    }

    public function updatedBlockchain(): void
    {
        $this->currency = '';

        $this->loadWalletBalances();
    }

    #[Locked]
    public ?array $feePreview = null;

    public function loadWalletBalances(): void
    {
        abort_unless(Auth::check() && (int)session()->get('security_verified_user_id') === (int)Auth::id(),403);
        $this->loadWallet();
        $this->walletBalances = $this->wallet ? app(\App\Services\Operations\WalletBalanceSnapshot::class)->read(strtolower($this->wallet->network), $this->wallet->number) : [];
    }

    public function updated($property): void
    {
        if (in_array($property, ['amount','to','currency','blockchain'], true)) {
            $this->feePreview = null;
            $this->securityAnswer = '';
        }
    }

    public function previewFee(): void
    {
        $this->feePreview = null;
        $this->resetErrorBag();
        abort_unless(Auth::check() && (int)session()->get('security_verified_user_id') === (int)Auth::id(),403);
        $this->loadWallet();
        abort_unless($this->wallet,404);
        try {
            $network = strtolower($this->wallet->network);
            $currency = Currency::find((int)$this->currency);
            if (!$currency || $currency->network !== $network || $this->blockchain !== $network) throw new \RuntimeException();
            $asset = $this->resolveCurrencyForSend($network,$currency->name);
            $amount = trim((string)$this->amount);
            $to = trim((string)$this->to);
            \App\Services\Operations\TransferForm::validate($network,$asset ?? '',$amount,$to);
            $key='send-fee-quote:'.Auth::id();
            if (!\Illuminate\Support\Facades\RateLimiter::attempt($key,12,fn()=>true,60)) throw new \RuntimeException();
            $this->feePreview = app(\App\Services\Operations\OutgoingPreflight::class)->quote($network,$asset,$this->wallet->number,$to,$amount);
            $this->feePreview['to']=$to;
        } catch (\Throwable) {
            $this->addError('preview','Unable to estimate fee. Check amount, address and network availability.');
        }
    }

    protected function loadCurrencies()
    {
        return Currency::all();
    }

    protected function resolveCurrencyForSend(
        string $blockchain,
        string $currency
    ): ?string {
        $blockchain = strtolower($blockchain);

        if (in_array(
            $blockchain,
            ['tron', 'ethereum'],
            true
        )) {
            return CurrencyService::curencyForTronBlockchain(
                $currency
            );
        }

        throw new \RuntimeException(
            "Unsupported blockchain {$blockchain}"
        );
    }

    protected function resolveCurrencyForTransaction(
        string $blockchain,
        string $currency
    ): ?int {
        $blockchain = strtolower($blockchain);

        if (in_array(
            $blockchain,
            ['tron', 'ethereum'],
            true
        )) {
            return CurrencyService::tronToken($currency);
        }

        return null;
    }

    protected function resolveBalanceSymbol(
        string $blockchain,
        string $currency
    ): string {
        $blockchain = strtolower($blockchain);

        if (in_array(
            $blockchain,
            ['tron', 'ethereum'],
            true
        )) {
            $dbName = CurrencyService::tronDBNameToken(
                $currency
            );

            if (!$dbName) {
                return '';
            }

            return BlockChainEnum::exchangeCurrency(
                $dbName
            );
        }

        return strtoupper($currency);
    }

    public function sendMoney(): void
    {
        $answer = $this->securityAnswer;
        $this->securityAnswer = '';
        abort_unless(Auth::check() && (int)session()->get('security_verified_user_id') === (int)Auth::id(),403);
        session()->forget(['error', 'success']);

        $this->resetErrorBag();
        $this->resetValidation();

        $this->user = Auth::user();

        if (!$this->user) {
            session()->flash(
                'error',
                'Authentication required.'
            );

            return;
        }

        $this->loadWallet();

        if (!$this->wallet) {
            return;
        }

        $walletNetwork = strtolower(
            (string) $this->wallet->network
        );

        $selectedBlockchain = strtolower(
            (string) $this->blockchain
        );

        if ($selectedBlockchain !== $walletNetwork) {
            $this->addError(
                'blockchain',
                'Selected blockchain does not match wallet network.'
            );

            return;
        }

        $blockchainLabels = array_map(
            fn ($enum) => $enum->label(),
            BlockChainEnum::cases()
        );

        /*
         * Проверяем параметры перевода.
         */

        $this->validate([
            'blockchain' => [
                'required',
                'in:' . implode(',', $blockchainLabels),
            ],

            'currency' => [
                'required',
                'integer',

                function ($attribute, $value, $fail) {
                    $allowed = BlockChainEnum::currencies()[
                    $this->blockchain
                    ] ?? [];

                    if (!in_array($value, $allowed)) {
                        $fail(
                            'The selected currency is invalid '
                            . 'for the selected blockchain.'
                        );
                    }
                },
            ],

            'amount' => ['required','string','max:37'],

            'to' => [
                'required',
                'string',
            ],
        ]);

        /*
         * Получаем реальный ID валюты.
         */

        $currencyId = (int) $this->currency;

        $currency = Currency::find($currencyId);

        if (!$currency) {
            session()->flash(
                'error',
                'Invalid currency.'
            );

            return;
        }

        if (
            strtolower((string) $currency->network)
            !== $selectedBlockchain
        ) {
            session()->flash(
                'error',
                'Currency does not match blockchain network.'
            );

            return;
        }

        $currencyForSend = $this->resolveCurrencyForSend(
            $selectedBlockchain,
            (string) $currency->name
        );

        if (!$currencyForSend) {
            session()->flash(
                'error',
                'Unsupported currency.'
            );

            return;
        }

        $amount = trim((string) $this->amount);

        $to = trim((string) $this->to);

        try {
            \App\Services\Operations\TransferForm::validate($selectedBlockchain,$currencyForSend,$amount,$to);
        } catch (\InvalidArgumentException $e) {
            $this->addError('amount',$e->getMessage());
            return;
        }
        $this->feePreview = null;

        $wallet = $this->wallet;

        Log::info('Preparing to send', [
            'wallet_type' => $this->walletType,
            'blockchain' => $selectedBlockchain,
            'currency_id' => $currencyId,
            'currency' => $currencyForSend,
            'to' => $to,
            'amount' => $amount,
            'wallet_number' => $wallet->number,
        ]);

        /*
         * Этап 1.
         * Отправляем транзакцию в блокчейн.
         */

        try {
            $tx = app(OutgoingTransferService::class)->submit(
                $this->operationId, (int) Auth::id(), $this->walletType,
                (int) $this->walletId, $selectedBlockchain, $currencyForSend,
                $to, $amount,
                fn ($claimedWallet) => app($selectedBlockchain === 'tron' ? TronService::class : EthereumService::class)
                    ->send($currencyForSend, $claimedWallet->privateKey ?? $claimedWallet->private_key, $to, $amount, $claimedWallet->number),
                $answer
            );
            $this->securityQuestion = '';

        } catch (\App\Services\Operations\WithdrawalChallengeRequired $e) {
            $this->operationId = (string) Str::uuid();
            $this->securityQuestion = $e->question;
            $this->addError('securityAnswer', $e->getMessage());
            return;
        } catch (\Throwable $e) {
            Log::error('Transaction submission error', [
                'wallet_type' => $this->walletType,
                'exception' => get_class($e),
                'currency' => $currencyForSend,
                'to' => $to,
                'amount' => $amount,
                'blockchain' => $selectedBlockchain,
            ]);

            $message = $this->extractReadableNetworkError(
                $e
            );

            session()->flash(
                'error',
                $message
                . ' Check the transaction status before retrying.'
            );

            return;
        }

        /*
         * Этап 2.
         * Проверяем ответ блокчейн-сервиса.
         */

        $txHash = null;

        if (is_array($tx)) {
            $txHash = $tx['data']['hash']
                ?? $tx['data']['txHash']
                ?? $tx['data']['txid']
                ?? $tx['hash']
                ?? $tx['txHash']
                ?? $tx['txid']
                ?? null;
        }

        if (
            $selectedBlockchain === 'ethereum'
            && (
                !is_string($txHash)
                || !preg_match(
                    '/^0x[a-fA-F0-9]{64}$/D',
                    $txHash
                )
            )
        ) {
            Log::warning(
                'Ethereum transaction hash missing or invalid',
                [
                    'wallet_number' => $wallet->number,
                    'currency' => $currencyForSend,
                    'amount' => $amount,
                    'to' => $to,
                ]
            );

            session()->flash(
                'error',
                'Transaction status is unknown. '
                . 'Check the blockchain before repeating the transfer.'
            );

            return;
        }

        if (
            $selectedBlockchain === 'tron'
            && (
                !is_array($tx)
                || ($tx['code'] ?? null) !== 'SUCCESS'
                || !is_string($txHash)
                || !preg_match(
                    '/^[a-fA-F0-9]{64}$/D',
                    $txHash
                )
            )
        ) {
            Log::warning(
                'Tron transaction response could not be verified',
                [
                    'wallet_number' => $wallet->number,
                    'currency' => $currencyForSend,
                    'amount' => $amount,
                    'to' => $to,
                ]
            );

            session()->flash(
                'error',
                'Transaction status is unknown. '
                . 'Check the blockchain before repeating the transfer.'
            );

            return;
        }

        Log::info('Transaction submitted', [
            'wallet_type' => $this->walletType,
            'blockchain' => $selectedBlockchain,
            'wallet_number' => $wallet->number,
            'currency' => $currencyForSend,
            'amount' => $amount,
            'to' => $to,
            'tx_hash' => $txHash,
        ]);

        // The durable outgoing journal is the source of truth. Do not duplicate it in the legacy table.
        $this->operationId = (string) Str::uuid();
        $this->reset([
            'amount',
            'to',
            'currency',
        ]);

        $this->blockchain = $walletNetwork;

        try {
            $this->loadWalletBalances();

        } catch (\Throwable $balanceError) {
            Log::warning(
                'Balance refresh failed after transaction',
                [
                    'tx_hash' => $txHash,
                    'exception' => get_class($balanceError),
                ]
            );
        }

        /*
         * Этап 5.
         * Показываем результат пользователю.
         */

        $message = 'Transaction submitted. Confirmation is pending.';

        if ($txHash) {
            $message .= ' TX: ' . $txHash;
        }

        session()->flash('success', $message);
    }

    protected function extractReadableNetworkError(
        \Throwable $e
    ): string {
        $message = strtolower($e->getMessage());

        if (str_contains($message, 'insufficient funds')) {
            return 'Insufficient funds for transfer and network fee.';
        }

        if (
            str_contains(
                $message,
                'transfer amount exceeds balance'
            )
            || str_contains(
                $message,
                'insufficient token balance'
            )
        ) {
            return 'Insufficient token balance.';
        }

        if (
            str_contains(
                $message,
                'encrypted_private_key is required'
            )
        ) {
            return 'Encrypted private key is required '
                . 'by the blockchain node.';
        }

        if (
            str_contains($message, 'invalid address')
            || str_contains($message, 'invalid recipient')
        ) {
            return 'Invalid recipient wallet address.';
        }

        if (
            str_contains($message, 'timed out')
            || str_contains($message, 'timeout')
            || str_contains($message, 'curl error 28')
        ) {
            return 'Blockchain service timeout. '
                . 'Transaction status may be unknown.';
        }

        if (str_contains($message, 'service unavailable')) {
            return 'Blockchain service unavailable.';
        }

        if (
            str_contains($message, 'invalid signature')
            || str_contains($message, 'unauthorized')
            || str_contains($message, 'authentication')
        ) {
            return 'Blockchain service authentication failed.';
        }

        return 'Blockchain transaction could not be verified.';
    }

    public function getFilteredCurrenciesProperty()
    {
        if (!$this->blockchain) {
            return collect();
        }

        return $this->currencies->filter(
            function ($currency) {
                return strtolower(
                        (string) $currency->network
                    ) === strtolower(
                        (string) $this->blockchain
                    ) && $currency->name !== 'USDC (trc20)';
            }
        );
    }

    public function render()
    {
        return view('livewire.send-money');
    }
}
