<?php

namespace App\Livewire;

use Livewire\Component;

class MerchantsWallets extends Component
{
    /** Compatibility for old page snapshots; no wallet mutations or RPC polling. */
    public function render()
    {
        abort_unless(auth()->check() && (int)session('security_verified_user_id')===(int)auth()->id(),403);
        return view('livewire.merchants-wallets');
    }
}
