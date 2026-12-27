<?php

namespace App\Livewire;

use Livewire\Component;

class MyMerchants extends Component
{
    public function render()
    {
        abort_unless(auth()->check() && (int)session('security_verified_user_id')===(int)auth()->id(),403);
        $merchants=auth()->user()->merchants()->orderBy('merchants.id')->get([
            'merchants.id','merchants.name','merchants.status','merchants.created_at',
        ]);
        return view('livewire.my-merchants',compact('merchants'));
    }
}
