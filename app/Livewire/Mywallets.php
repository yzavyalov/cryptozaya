<?php

namespace App\Livewire;

use App\Models\Wallet;
use App\Services\Ethereum\EthereumService;
use App\Services\Operations\WalletBalanceSnapshot;
use App\Services\Tron\TronService;
use App\Services\WalletService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use RuntimeException;
use Throwable;

class Mywallets extends Component
{
    #[Locked]
    public array $wallets = [];

    public string $search = '';

    public string $networkFilter = 'all';

    #[Locked]
    public ?int $editingWalletId = null;

    public string $walletLabel = '';

    /*
    |--------------------------------------------------------------------------
    | Initialization
    |--------------------------------------------------------------------------
    */

    public function mount(): void
    {
        $this->refreshWallets();
    }

    /*
    |--------------------------------------------------------------------------
    | Security
    |--------------------------------------------------------------------------
    */

    private function verifiedUserId(): int
    {
        abort_unless(
            Auth::check() &&
            (int) session('security_verified_user_id')
            === (int) Auth::id(),
            403
        );

        return (int) Auth::id();
    }

    private function walletQuery()
    {
        return Wallet::query()
            ->where(
                'user_id',
                $this->verifiedUserId()
            )
            ->where(function ($query) {
                $query->whereNull('is_hidden')
                    ->orWhere('is_hidden', false);
            });
    }

    /*
    |--------------------------------------------------------------------------
    | Load wallets
    |--------------------------------------------------------------------------
    */

    private function loadWallets(): void
    {
        $this->wallets = $this->walletQuery()
            ->select([
                'id',
                'number',
                'label',
                'network',
                'storage_type',
                'created_at',
            ])
            ->latest()
            ->get()
            ->toArray();
    }

    /*
    |--------------------------------------------------------------------------
    | Load wallet balances
    |--------------------------------------------------------------------------
    |
    | Hot and Cold wallets use the same balance reader.
    | Private keys are not required to retrieve balances.
    |
    */

    private function loadWalletsBalancies(): void
    {
        $reader = app(
            WalletBalanceSnapshot::class
        );

        foreach ($this->wallets as &$wallet) {
            $snapshot = $reader->readDetailed(strtolower($wallet['network']), $wallet['number']);
            $wallet['balances'] = [];
            $wallet['stale_balances'] = [];
            $wallet['unavailable_assets'] = [];

            foreach ($snapshot as $asset => $reading) {
                if ($reading['status'] === 'fresh') {
                    $wallet['balances'][$asset] = $reading['balance'];
                } else {
                    $wallet['unavailable_assets'][] = $asset;
                    if ($reading['status'] === 'stale') {
                        $wallet['stale_balances'][$asset] = $reading;
                    }
                }
            }
            $wallet['balance_error'] = !$snapshot || $wallet['unavailable_assets'] !== [];
        }

        unset($wallet);
    }

    private function formatBalance(
        string $value
    ): string {
        if (str_contains($value, '.')) {
            $value = rtrim(
                rtrim($value, '0'),
                '.'
            );
        }

        return $value === '' ? '0' : $value;
    }

    /*
    |--------------------------------------------------------------------------
    | Refresh wallet list
    |--------------------------------------------------------------------------
    */

    public function refreshWallets(): void
    {
        $this->loadWallets();

        $this->loadWalletsBalancies();

        unset(
            $this->totalBalances,
            $this->filteredWallets,
            $this->hasBalanceErrors
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Total balances
    |--------------------------------------------------------------------------
    |
    | Includes both Hot and Cold wallets.
    | Only positive balances are displayed.
    |
    */

    #[Computed]
    public function totalBalances(): array
    {
        $totals = [];

        foreach ($this->wallets as $wallet) {

            $network = strtolower(
                $wallet['network']
            );

            foreach (
                $wallet['balances'] ?? []
                as $asset => $balance
            ) {
                if (
                    bccomp($balance, '0', 18) <= 0
                ) {
                    continue;
                }

                $key = $network . ':' . $asset;

                if (!isset($totals[$key])) {
                    $totals[$key] = [
                        'asset' => $asset,
                        'network' => $network,
                        'balance' => '0',
                    ];
                }

                $totals[$key]['balance'] = bcadd(
                    $totals[$key]['balance'],
                    $balance,
                    18
                );
            }
        }

        foreach ($totals as &$total) {
            $total['balance'] =
                $this->formatBalance(
                    $total['balance']
                );
        }

        unset($total);

        return array_values($totals);
    }

    /*
    |--------------------------------------------------------------------------
    | Balance errors
    |--------------------------------------------------------------------------
    */

    #[Computed]
    public function hasBalanceErrors(): bool
    {
        return collect($this->wallets)
            ->contains(
                fn ($wallet) =>
                !empty($wallet['balance_error'])
            );
    }

    /*
    |--------------------------------------------------------------------------
    | Wallet search and network filter
    |--------------------------------------------------------------------------
    |
    | Search supports wallet name, address,
    | network and storage type.
    |
    */

    #[Computed]
    public function filteredWallets(): array
    {
        $search = mb_strtolower(
            trim($this->search)
        );

        $network = strtolower(
            $this->networkFilter
        );

        return collect($this->wallets)
            ->filter(
                function (
                    array $wallet
                ) use ($search, $network) {

                    if (
                        $network !== 'all' &&
                        strtolower(
                            $wallet['network']
                        ) !== $network
                    ) {
                        return false;
                    }

                    if ($search === '') {
                        return true;
                    }

                    $storageType =
                        $wallet['storage_type']
                        ?? Wallet::STORAGE_HOT;

                    $haystack = mb_strtolower(
                        ($wallet['label'] ?? '') . ' ' .
                        ($wallet['number'] ?? '') . ' ' .
                        ($wallet['network'] ?? '') . ' ' .
                        $storageType . ' wallet'
                    );

                    return str_contains(
                        $haystack,
                        $search
                    );
                }
            )
            ->values()
            ->toArray();
    }

    /*
    |--------------------------------------------------------------------------
    | Edit wallet label
    |--------------------------------------------------------------------------
    */

    public function editLabel(
        int $walletId
    ): void {
        $wallet = $this->walletQuery()
            ->select([
                'id',
                'label',
            ])
            ->findOrFail($walletId);

        $this->resetValidation();

        $this->editingWalletId = $wallet->id;

        $this->walletLabel =
            $wallet->label ?? '';
    }

    /*
    |--------------------------------------------------------------------------
    | Save wallet label
    |--------------------------------------------------------------------------
    */

    public function saveLabel(): void
    {
        $this->validate([
            'walletLabel' => [
                'nullable',
                'string',
                'max:255',
            ],
        ]);

        if ($this->editingWalletId === null) {
            return;
        }

        $wallet = $this->walletQuery()
            ->findOrFail(
                $this->editingWalletId
            );

        $label = trim(
            $this->walletLabel
        );

        $wallet->update([
            'label' => $label === ''
                ? null
                : $label,
        ]);

        $this->wallets = collect(
            $this->wallets
        )
            ->map(
                function (
                    array $item
                ) use ($wallet) {

                    if (
                        (int) $item['id']
                        === (int) $wallet->id
                    ) {
                        $item['label'] =
                            $wallet->label;
                    }

                    return $item;
                }
            )
            ->values()
            ->toArray();

        $this->cancelEditLabel();

        unset($this->filteredWallets);
    }

    public function cancelEditLabel(): void
    {
        $this->editingWalletId = null;

        $this->walletLabel = '';

        $this->resetValidation();
    }

    /*
    |--------------------------------------------------------------------------
    | Create Hot Wallet
    |--------------------------------------------------------------------------
    |
    | This method creates ordinary Hot Wallets.
    |
    | Cold Wallets are generated in the browser
    | and registered through ColdWalletController.
    |
    | Cold Wallet private keys must never be
    | passed to this method.
    |
    */

    public function createWallet(
        string $blockchain
    ): void {
        $userId = $this->verifiedUserId();

        $blockchain = strtolower(
            $blockchain
        );

        if (!in_array(
            $blockchain,
            ['tron', 'ethereum'],
            true
        )) {
            return;
        }

        $this->resetErrorBag(
            'walletAction'
        );

        try {

            $response = match ($blockchain) {
                'tron' => app(
                    TronService::class
                )->createWallet(),

                'ethereum' => app(
                    EthereumService::class
                )->createWallet(),
            };

            $newWallet = $response['wallet']
                ?? ($response['data']['wallet'] ?? null)
                ?? (
            isset($response['data']['address'])
                ? $response['data']
                : null
            )
                ?? (
                isset($response['address'])
                    ? $response
                    : null
                );

            if (
                !is_array($newWallet) ||
                empty(
                    $newWallet['address']
                    ?? $newWallet['number']
                    ?? null
                )
            ) {
                throw new RuntimeException(
                    'Wallet address missing.'
                );
            }

            $number = $newWallet['number']
                ?? $newWallet['address'];

            /*
            |--------------------------------------------------------------------------
            | Validate Hot Wallet key data
            |--------------------------------------------------------------------------
            */

            if (
                empty($newWallet['publicKey']) ||
                empty($newWallet['encrypted_private_key'])
            ) {
                throw new RuntimeException(
                    'Hot wallet key data missing.'
                );
            }

            $encryptedPrivateKey = json_encode(
                $newWallet['encrypted_private_key'],
                JSON_THROW_ON_ERROR
            );

            /*
            |--------------------------------------------------------------------------
            | Save Hot Wallet
            |--------------------------------------------------------------------------
            */

            $wallet = app(
                WalletService::class
            )->createWallet(
                $blockchain,
                $number,
                $newWallet['hex'] ?? null,
                $newWallet['publicKey'],
                $encryptedPrivateKey,
                $userId
            );

            /*
            |--------------------------------------------------------------------------
            | Verify storage type
            |--------------------------------------------------------------------------
            |
            | Existing Cold Wallets must never
            | be treated as newly created Hot Wallets.
            |
            */

            if (
                !$wallet instanceof Wallet ||
                !$wallet->isHot()
            ) {
                throw new RuntimeException(
                    'Unexpected wallet storage type.'
                );
            }

        } catch (Throwable $e) {

            Log::error(
                'Wallet creation failed',
                [
                    'network' => $blockchain,
                    'exception' => get_class($e),
                ]
            );

            $this->addError(
                'walletAction',
                'Unable to create wallet. Refresh the wallet list before retrying.'
            );

            return;
        }

        $this->refreshWallets();
    }

    /*
    |--------------------------------------------------------------------------
    | Hide wallet
    |--------------------------------------------------------------------------
    |
    | Wallet records are not physically deleted.
    | Both Hot and Cold Wallets remain in the database.
    |
    */

    public function deleteWallet(
        int $walletId
    ): void {
        $wallet = $this->walletQuery()
            ->findOrFail($walletId);

        $wallet->update([
            'is_hidden' => true,
        ]);

        if (
            $this->editingWalletId
            === $walletId
        ) {
            $this->cancelEditLabel();
        }

        $this->refreshWallets();
    }

    /*
    |--------------------------------------------------------------------------
    | Render
    |--------------------------------------------------------------------------
    */

    public function render()
    {
        return view(
            'livewire.mywallets'
        );
    }
}
