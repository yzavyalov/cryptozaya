<?php

namespace App\Livewire;

use App\Http\Enums\MerchantWalletStatusEnum;
use App\Models\Merchant;
use App\Services\MerchantTokenService;
use Livewire\Component;
use Illuminate\Support\Facades\Auth;

class MyMerchants extends Component
{
    public $merchants = [];
    #[\Livewire\Attributes\Locked]
    public $generatedTokens = [];

    public array $cburls = [];


    public function mount()
    {
        $this->loadMerchants();
    }

    public function render()
    {
        return view('livewire.my-merchants');
    }

    public function loadMerchants()
    {
        $this->merchants = Auth::user()->merchants()->get();
    }

    public function createToken($id)
    {
        Auth::user()->merchants()->where('merchants.id',$id)->firstOrFail();
        $token = app(MerchantTokenService::class)->createToken();
        $this->generatedTokens[$id] = $token;
    }

    public function storeToken($id)
    {
        $token = $this->generatedTokens[$id] ?? null;
        if (!$token) return;

        $merchant = Auth::user()->merchants()->where('merchants.id',$id)->firstOrFail();
        $merchant->token = hash('sha256', $token);
        $merchant->save();
        $this->dispatch('copy-token', token: $token);

        unset($this->generatedTokens[$id]);

        $this->loadMerchants();
    }

    public function updateToken($id)
    {
        // Сначала генерируем новое
        $this->createToken($id);

        // Потом сохраняем
        $this->storeToken($id);
    }

    public function saveCburl(int $merchantId): void
    {
        $this->validate([
            "cburls.$merchantId" => ['required', 'url', 'max:255'],
        ]);

        $merchant = Auth::user()->merchants()->where('merchants.id',$merchantId)->firstOrFail();
        $merchant->cburl = $this->cburls[$merchantId];
        $merchant->save();

        // чтобы обновилось в таблице
        $this->cburls[$merchantId] = null;
        $this->loadMerchants();
    }


    public function createMainWallet($merchantId)
    {
        Auth::user()->merchants()->where('merchants.id',$merchantId)->firstOrFail();
        return $this->redirectRoute('merchants-main-wallets');
    }

    public function createWithdrawWallet($merchantId)
    {
        Auth::user()->merchants()->where('merchants.id',$merchantId)->firstOrFail();
        return $this->redirectRoute('merchants-main-wallets');
    }
}
