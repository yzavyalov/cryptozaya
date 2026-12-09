<?php

namespace App\Livewire;

use App\Http\Enums\BlockChainEnum;
use App\Models\Currency;
use App\Models\MerchantWallet;
use App\Models\Wallet;
use App\Services\Ethereum\EthereumService;
use App\Services\Operations\CurrencyService;
use App\Services\Operations\TransactionService;
use App\Services\Tron\TronService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Component;

class SendMoney extends Component
{
    public $user;

    public string $walletType;
    public int|string $walletId;

    public $wallet;
    public $walletBalances = [];

    public $currencies;

    public $blockchain = '';
    public $currency = '';
    public $amount = '';
    public $to = '';

    public function mount(string $walletType, $walletId): void
    {
        $this->user = Auth::user();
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
    }

    public function loadWallet(): void
    {
        $this->wallet = null;

        if ($this->walletType === 'wallet') {
            $wallet = Wallet::find($this->walletId);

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

            $hasAccess = $this->user
                && $merchant->users->contains(
                    'id',
                    $this->user->id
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

    public function loadWalletBalances(): void
    {
        $this->walletBalances = [];

        if (!$this->wallet) {
            return;
        }

        $network = strtolower(
            (string) (
                $this->wallet->network ?? $this->blockchain
            )
        );

        try {
            if ($network === 'tron') {
                $address = $this->wallet->hex
                    ?: $this->wallet->number;

                Log::info('Fetching balances from Tron node', [
                    'address' => $address,
                ]);

                $response = app(TronService::class)
                    ->getAllBalances($address);

                $response = $this->sanitizeNodeResponse(
                    $response
                );

                Log::info('Tron node response', [
                    'wallet' => $this->wallet->number,
                    'response' => $response,
                ]);

                $this->walletBalances =
                    $response['balances'] ?? [];

                return;
            }

            if ($network === 'ethereum') {
                $address = $this->wallet->number;

                Log::info(
                    'Fetching balances from Ethereum node',
                    [
                        'address' => $address,
                    ]
                );

                $response = app(EthereumService::class)
                    ->getAllBalances($address);

                $response = $this->sanitizeNodeResponse(
                    $response
                );

                Log::info('Ethereum node response', [
                    'wallet' => $this->wallet->number,
                    'response' => $response,
                ]);

                $this->walletBalances =
                    $response['balances'] ?? [];

                return;
            }

            $this->walletBalances = [];

        } catch (\Throwable $e) {
            $this->walletBalances = [
                'error' => $e->getMessage(),
            ];

            Log::error('Error fetching balances', [
                'wallet' => $this->wallet->number ?? null,
                'network' => $network,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function loadCurrencies()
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

            'amount' => [
                'required',
                'numeric',
                'gt:0',

                function (
                    $attribute,
                    $value,
                    $fail
                ) use ($selectedBlockchain) {
                    $symbol = $this->resolveBalanceSymbol(
                        $selectedBlockchain,
                        (string) $this->currency
                    );

                    $balance = (float) (
                        $this->walletBalances[$symbol] ?? 0
                    );

                    $amount = (float) str_replace(
                        ',',
                        '.',
                        (string) $value
                    );

                    if ($amount > $balance) {
                        $fail(
                            'The amount exceeds your available balance.'
                        );
                    }
                },
            ],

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

        $amount = str_replace(
            ',',
            '.',
            trim((string) $this->amount)
        );

        $to = trim((string) $this->to);

        $wallet = $this->wallet;

        $pk = $wallet->privateKey
            ?? $wallet->private_key
            ?? null;

        if (!$pk) {
            session()->flash(
                'error',
                'Private key not found.'
            );

            return;
        }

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
            if ($selectedBlockchain === 'tron') {
                $service = app(TronService::class);

                $tx = $service->send(
                    $currencyForSend,
                    $pk,
                    $to,
                    $amount
                );

            } elseif ($selectedBlockchain === 'ethereum') {
                $service = app(EthereumService::class);

                $tx = $service->send(
                    $currencyForSend,
                    $pk,
                    $to,
                    $amount
                );

            } else {
                throw new \RuntimeException(
                    "Unsupported blockchain {$selectedBlockchain}"
                );
            }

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

        /*
         * Этап 3.
         * Записываем отправленную транзакцию в БД.
         *
         * Ошибка записи не означает, что перевод
         * в блокчейне не состоялся.
         */

        $recorded = false;

        try {
            app(TransactionService::class)->create(
                $selectedBlockchain,
                $wallet->number,
                $to,
                $amount,
                $currencyId
            );

            $recorded = true;

            Log::info('Transaction recorded in DB', [
                'wallet_type' => $this->walletType,
                'blockchain' => $selectedBlockchain,
                'wallet_number' => $wallet->number,
                'to' => $to,
                'amount' => $amount,
                'currency_id' => $currencyId,
                'token' => $currencyForSend,
                'tx_hash' => $txHash,
            ]);

        } catch (\Throwable $recordError) {
            Log::error(
                'Transaction submitted but DB recording failed',
                [
                    'blockchain' => $selectedBlockchain,
                    'wallet_number' => $wallet->number,
                    'tx_hash' => $txHash,
                    'currency_id' => $currencyId,
                    'currency' => $currencyForSend,
                    'amount' => $amount,
                    'to' => $to,
                    'exception' => get_class($recordError),
                    'message' => $recordError->getMessage(),
                ]
            );
        }

        /*
         * Этап 4.
         * Очищаем форму и обновляем баланс.
         */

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

        if ($recorded) {
            $message = 'Transaction submitted successfully.';
        } else {
            $message = 'Transaction submitted, '
                . 'but local recording failed. '
                . 'Do not repeat the transfer.';
        }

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
                    );
            }
        );
    }

    public function render()
    {
        return view('livewire.send-money');
    }
}
