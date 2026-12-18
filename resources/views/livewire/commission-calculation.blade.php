<div class="container py-3" style="max-width:860px;min-width:0">
    <h3 class="h4 mb-3">Network fee calculator</h3>
    <div class="card p-3 p-md-4">
        <form wire:submit="recalculate">
            <div class="row g-3">
                <label class="col-12 col-md-6">Network<select wire:model.live="blockchain" class="form-select"><option value="">Select network</option><option value="ethereum">Ethereum</option><option value="tron">TRON</option></select></label>
                <label class="col-12 col-md-6">Asset<select wire:model.live="currency" class="form-select"><option value="">Select asset</option>@foreach($this->filteredCurrencies as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select></label>
                <label class="col-12">Sender address<input wire:model.blur="from" class="form-control" maxlength="42" autocomplete="off"></label>
                <label class="col-12">Recipient address<input wire:model.blur="to" class="form-control" maxlength="42" autocomplete="off"></label>
                <label class="col-12">Amount<input wire:model.blur="amount" class="form-control" inputmode="decimal" maxlength="37" placeholder="0.00"></label>
            </div>
            @if($errors->any())<div class="alert alert-danger mt-3">{{ $errors->first() }}</div>@endif
            @if($quote)
                <div class="border rounded p-3 mt-3 text-break" role="status">
                    <div>Transfer: <strong>{{ $quote['amount'] }} {{ $quote['asset'] }}</strong></div>
                    <div>{{ $quote['kind'] }}: <strong>{{ $quote['fee'] }} {{ $quote['native'] }}</strong></div>
                    <div>Native funds required: <strong>{{ $quote['native_required'] }} {{ $quote['native'] }}</strong></div>
                    <div>Asset balance: {{ $quote['asset_balance'] }} {{ $quote['asset'] }}</div>
                    <div>Native balance: {{ $quote['native_balance'] }} {{ $quote['native'] }}</div>
                    <div class="{{ $quote['sufficient']?'text-success':'text-danger' }}">{{ $quote['sufficient']?'Funds sufficient at quote time':'Insufficient amount or fee balance' }}</div>
                    <div class="small text-secondary mt-2">Read-only estimate. TRON reserves are conservative; actual costs may differ. No separate service fee is charged by this calculator.</div>
                </div>
            @endif
            <button type="submit" class="btn btn-primary w-100 mt-3" wire:loading.attr="disabled"><span wire:loading.remove>Calculate</span><span wire:loading>Calculating…</span></button>
        </form>
    </div>
</div>
