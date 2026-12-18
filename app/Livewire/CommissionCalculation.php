<?php

namespace App\Livewire;

use App\Models\Currency;
use App\Services\Operations\CurrencyService;
use App\Services\Operations\OutgoingPreflight;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Component;

class CommissionCalculation extends Component
{
    public string $blockchain = '';
    public string $currency = '';
    public string $amount = '';
    public string $from = '';
    public string $to = '';
    #[Locked]
    public ?array $quote = null;

    public function recalculate(): void
    {
        abort_unless(Auth::check() && (int)session()->get('security_verified_user_id') === (int)Auth::id(),403);
        $this->quote = null;
        $this->resetErrorBag();
        $this->validate([
            'blockchain'=>'required|in:tron,ethereum','currency'=>'required|integer',
            'amount'=>'required|string|max:37','from'=>'required|string|max:42','to'=>'required|string|max:42',
        ]);
        $key='commission-quote:'.Auth::id();
        if (!RateLimiter::attempt($key,12,fn()=>true,60)) {
            $this->addError('quote','Too many requests. Try again shortly.');
            return;
        }
        try {
            $currency=Currency::where('network',$this->blockchain)->find((int)$this->currency);
            if (!$currency) throw new \RuntimeException('Currency mismatch');
            $asset=CurrencyService::curencyForTronBlockchain($currency->name);
            $this->quote=app(OutgoingPreflight::class)->quote($this->blockchain,$asset??'',trim($this->from),trim($this->to),trim($this->amount));
        } catch (\Throwable) {
            $this->addError('quote','Fee unavailable. Check addresses, amount, balance and network.');
        }
    }

    public function updated($property): void
    {
        if ($property==='blockchain') $this->currency='';
        if (in_array($property,['blockchain','currency','amount','from','to'],true)) $this->quote=null;
    }

    public function getFilteredCurrenciesProperty()
    {
        return Currency::where('network',$this->blockchain)->whereIn('name',['ETH','TRX','USDT (erc20)','USDC (erc20)','USDT (trc20)'])->get();
    }

    public function render()
    {
        return view('livewire.commission-calculation');
    }
}
