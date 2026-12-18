<?php

namespace App\Livewire;

use App\Http\Requests\CurrencyRequest;
use App\Models\Currency;
use Livewire\Component;

class Currencies extends Component
{
    public $name = '';

    public $currencies = [];

    public function mount()
    {
        abort_unless(auth()->user()?->hasRole('admin'),403);
        $this->currencies = Currency::all();
    }

    public function create()
    {
        abort_unless(auth()->user()?->hasRole('admin'),403);
        abort(410, 'Supported currencies are configured by the financial pipeline.');

        session()->flash('status','Currency was created');

        $this->loadCurrencies(); // ✅ обновление таблицы сразу
    }

    public function loadCurrencies()
    {
        abort_unless(auth()->user()?->hasRole('admin'),403);
        $this->currencies = Currency::all();
    }

    public function render()
    {
        return view('livewire.currencies');
    }
}
