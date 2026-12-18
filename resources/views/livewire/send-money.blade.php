<div class="container py-3" style="max-width: 860px; min-width:0">
    <h3 class="mb-4 fw-bold">Send money</h3>
    @foreach(['error'=>'danger','success'=>'success'] as $key=>$style)
        @if(session()->has($key)) <div class="alert alert-{{ $style }} text-break" role="alert">{{ session($key) }}</div> @endif
    @endforeach
    @if($wallet)
    <div class="card shadow-sm p-3 p-md-4">
        <div class="text-secondary small">Sending wallet · {{ strtoupper($wallet->network) }}</div>
        <h5 class="mt-1">{{ $wallet->label ?? 'Wallet' }}</h5>
        <div class="text-break small mb-3">{{ $wallet->number }}</div>
        <div class="row g-2 mb-4">
            @foreach($walletBalances as $asset=>$balance)
                <div class="col-12 col-sm"><div class="border rounded p-2"><div class="small text-secondary">{{ $asset }}</div><strong class="text-break">{{ $balance ?? 'Unavailable' }}</strong></div></div>
            @endforeach
        </div>
        <form wire:submit.prevent="sendMoney">
            <div class="row g-3">
                <div class="col-12 col-sm-6"><label class="form-label" for="send-network">Network</label><input id="send-network" class="form-control" value="{{ strtoupper($wallet->network) }}" readonly>@error('blockchain') <div class="text-danger small">{{ $message }}</div> @enderror</div>
                <div class="col-12 col-sm-6"><label class="form-label" for="send-currency">Token</label><select id="send-currency" wire:model.live="currency" class="form-select"><option value="">Select token</option>@foreach($this->filteredCurrencies as $cur)<option value="{{ $cur->id }}">{{ $cur->name }}</option>@endforeach</select>@error('currency') <div class="text-danger small">{{ $message }}</div> @enderror</div>
                <div class="col-12"><label class="form-label" for="send-to">Recipient address</label><input id="send-to" wire:model.blur="to" class="form-control" autocomplete="off" spellcheck="false" maxlength="42">@error('to') <div class="text-danger small">{{ $message }}</div> @enderror</div>
                <div class="col-12"><label class="form-label" for="send-amount">Amount</label><input id="send-amount" wire:model.blur="amount" inputmode="decimal" class="form-control" placeholder="0.00" maxlength="37">@error('amount') <div class="text-danger small">{{ $message }}</div> @enderror</div>
            </div>
            <button type="button" wire:click="previewFee" wire:loading.attr="disabled" class="btn btn-outline-primary mt-3 w-100">Estimate network fee</button>
            @error('preview') <div class="text-danger small mt-2">{{ $message }}</div> @enderror
            @if($feePreview)
                <div class="border rounded p-3 mt-3 text-break" role="status">
                    <div>Amount: <strong>{{ $feePreview['amount'] }} {{ $feePreview['asset'] }}</strong></div>
                    <div>{{ $feePreview['kind'] }}: <strong>{{ $feePreview['fee'] }} {{ $feePreview['native'] }}</strong></div>
                    <div>Native funds required: <strong>{{ $feePreview['native_required'] }} {{ $feePreview['native'] }}</strong></div>
                    @if(!$feePreview['sufficient'])<div class="text-danger">Insufficient amount or fee balance.</div>@endif
                    <div class="small text-secondary">Estimate only. Final fee and funds are checked again before submission.</div>
                </div>
            @endif
            @if($securityQuestion !== '')
                <div class="border rounded p-3 mt-3"><label class="form-label" for="withdrawal-security-answer">{{ $securityQuestion }}</label><input id="withdrawal-security-answer" wire:model="securityAnswer" type="password" autocomplete="off" maxlength="200" class="form-control">@error('securityAnswer') <div class="text-danger small">{{ $message }}</div> @enderror</div>
            @endif
            <div class="small text-secondary mt-3">Verify the recipient and network. Blockchain transfers cannot normally be reversed.</div>
            <button type="submit" wire:confirm="Submit this transfer? Verify the recipient, network and amount." wire:loading.attr="disabled" class="btn btn-primary w-100 mt-3 py-2"><span wire:loading.remove wire:target="sendMoney">Confirm and send</span><span wire:loading wire:target="sendMoney">Submitting…</span></button>
        </form>
    </div>
    @else <div class="alert alert-warning">Wallet unavailable.</div> @endif
</div>
