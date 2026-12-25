<?php

namespace App\Livewire;

use App\Models\Wallet;
use App\Services\Ethereum\EthereumService;
use App\Services\Tron\TronService;
use App\Services\WalletService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

class Mywallets extends Component
{
    #[Locked]
    public array $wallets = [];

    public string $search = '';
    public string $networkFilter = 'all';
    #[Locked]
    public ?int $editingWalletId = null;

    public string $walletLabel = '';

    public function mount(): void
    {
        $this->refreshWallets();
    }

    private function walletQuery()
    {
        abort_unless(Auth::check() && (int) session('security_verified_user_id') === (int) Auth::id(), 403);

        return Wallet::query()
            ->where('user_id', Auth::id())
            ->where(function ($query) {
                $query->whereNull('is_hidden')
                    ->orWhere('is_hidden', false);
            });
    }

    private function loadWallets(): void
    {
        $this->wallets = $this->walletQuery()
            ->select([
                'id',
                'number',
                'label',
                'network',
                'created_at',
            ])
            ->latest()
            ->get()
            ->toArray();
    }

    private function loadWalletsBalancies(): void
    {
        $reader = app(\App\Services\Operations\WalletBalanceSnapshot::class);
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

    private function formatBalance(string $value): string
    {
        if (str_contains($value, '.')) {
            $value = rtrim(rtrim($value, '0'), '.');
        }

        return $value === '' ? '0' : $value;
    }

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

    #[Computed]
    public function totalBalances(): array
    {
        $totals = [];

        foreach ($this->wallets as $wallet) {
            $network = strtolower($wallet['network']);

            foreach ($wallet['balances'] ?? [] as $asset => $balance) {

                if (bccomp($balance, '0', 18) <= 0) {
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
            $total['balance'] = $this->formatBalance(
                $total['balance']
            );
        }

        unset($total);

        return array_values($totals);
    }

    #[Computed]
    public function hasBalanceErrors(): bool
    {
        return collect($this->wallets)
            ->contains(fn ($wallet) =>
            !empty($wallet['balance_error'])
            );
    }

    #[Computed]
    public function filteredWallets(): array
    {
        $search = mb_strtolower(trim($this->search));
        $network = strtolower($this->networkFilter);

        return collect($this->wallets)
            ->filter(function (array $wallet) use ($search, $network) {

                if (
                    $network !== 'all' &&
                    strtolower($wallet['network']) !== $network
                ) {
                    return false;
                }

                if ($search === '') {
                    return true;
                }

                $haystack = mb_strtolower(
                    ($wallet['label'] ?? '') . ' ' .
                    ($wallet['number'] ?? '') . ' ' .
                    ($wallet['network'] ?? '')
                );

                return str_contains($haystack, $search);
            })
            ->values()
            ->toArray();
    }

    public function editLabel(int $walletId): void
    {
        $wallet = $this->walletQuery()
            ->select(['id', 'label'])
            ->findOrFail($walletId);

        $this->resetValidation();

        $this->editingWalletId = $wallet->id;
        $this->walletLabel = $wallet->label ?? '';
    }

    public function saveLabel(): void
    {
        $this->validate([
            'walletLabel' => ['nullable', 'string', 'max:255'],
        ]);

        if ($this->editingWalletId === null) {
            return;
        }

        $wallet = $this->walletQuery()
            ->findOrFail($this->editingWalletId);

        $label = trim($this->walletLabel);

        $wallet->update([
            'label' => $label === '' ? null : $label,
        ]);

        $this->wallets = collect($this->wallets)
            ->map(function (array $item) use ($wallet) {

                if ((int) $item['id'] === (int) $wallet->id) {
                    $item['label'] = $wallet->label;
                }

                return $item;
            })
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

    public function createWallet(string $blockchain): void
    {
        abort_unless(Auth::check() && (int) session('security_verified_user_id') === (int) Auth::id(), 403);

        $blockchain = strtolower($blockchain);

        if (!in_array($blockchain, ['tron', 'ethereum'], true)) {
            return;
        }

        $this->resetErrorBag('walletAction');

        try {
            $response = match ($blockchain) {
                'tron' => app(TronService::class)->createWallet(),
                'ethereum' => app(EthereumService::class)->createWallet(),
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
                empty($newWallet['address'] ?? $newWallet['number'] ?? null)
            ) {
                throw new \RuntimeException(
                    'Wallet address missing'
                );
            }

            $number = $newWallet['number']
                ?? $newWallet['address'];

            app(WalletService::class)->createWallet(
                $blockchain,
                $number,
                $newWallet['hex'] ?? null,
                $newWallet['publicKey'] ?? null,
                isset($newWallet['encrypted_private_key'])
                    ? json_encode(
                    $newWallet['encrypted_private_key'],
                    JSON_THROW_ON_ERROR
                )
                    : null,
                Auth::id()
            );

        } catch (\Throwable $e) {

            Log::error('Wallet creation failed', [
                'network' => $blockchain,
                'exception' => get_class($e),
            ]);

            $this->addError(
                'walletAction',
                'Unable to create wallet. Refresh the wallet list before retrying.'
            );

            return;
        }

        $this->refreshWallets();
    }

    public function deleteWallet(int $walletId): void
    {
        $wallet = $this->walletQuery()
            ->findOrFail($walletId);

        $wallet->update([
            'is_hidden' => true,
        ]);

        if ($this->editingWalletId === $walletId) {
            $this->cancelEditLabel();
        }

        $this->refreshWallets();
    }

    public function render()
    {
        return view('livewire.mywallets');
    }
}
