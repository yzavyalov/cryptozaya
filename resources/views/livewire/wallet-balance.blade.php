<div class="container py-3" style="max-width:860px">
    <h3 class="h4 mb-3">Wallet balance</h3>
    <div class="card p-3 p-md-4">
        <form wire:submit="checkBalance">
            <label class="form-label">Network</label>
            <select wire:model.live="network" class="form-select mb-3"><option value="tron">TRON</option><option value="ethereum">Ethereum</option></select>
            <label class="form-label">Wallet address</label>
            <input wire:model.blur="wallet" class="form-control" maxlength="42" autocomplete="off">
            @if($errors->any())<div class="text-danger mt-2">{{ $errors->first() }}</div>@endif
            <button type="submit" class="btn btn-primary w-100 mt-3" wire:loading.attr="disabled"><span wire:loading.remove>Check balance</span><span wire:loading>Checking…</span></button>
        </form>
        @if($balance!==null)
        <div class="cz-final-grid mt-3">@foreach($balance as $asset=>$amount)<div class="border rounded p-3 text-break"><small>{{ $asset }}</small><div class="fw-semibold">{{ $amount ?? 'Unavailable' }}</div></div>@endforeach</div>
        <p class="small text-secondary mt-2 mb-0">Unavailable does not mean zero.</p>
        @endif
    </div>
</div>
