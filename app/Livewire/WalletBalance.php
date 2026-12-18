<?php
namespace App\Livewire;

use App\Services\Operations\RecipientAddress;
use App\Services\Operations\WalletBalanceSnapshot;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Component;

class WalletBalance extends Component
{
    public string $wallet='';
    public string $network='tron';
    #[Locked]
    public ?array $balance=null;

    public function checkBalance(): void
    {
        abort_unless(Auth::check() && (int)session()->get('security_verified_user_id') === (int)Auth::id(),403);
        $this->balance=null;
        $this->validate(['network'=>'required|in:tron,ethereum','wallet'=>'required|string|max:42']);
        $address=RecipientAddress::canonical($this->network,trim($this->wallet));
        if (!$address) { $this->addError('wallet','Invalid address for selected network.'); return; }
        if (!RateLimiter::attempt('wallet-balance:'.Auth::id(),12,fn()=>true,60)) {
            $this->addError('wallet','Too many requests. Try again shortly.'); return;
        }
        $this->balance=app(WalletBalanceSnapshot::class)->read($this->network,$address);
    }

    public function updated($property): void
    {
        if (in_array($property,['wallet','network'],true)) $this->balance=null;
    }

    public function render()
    {
        return view('livewire.wallet-balance');
    }
}
