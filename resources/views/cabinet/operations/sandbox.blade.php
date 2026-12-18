@extends('cabinet.layout.template')
@section('page-title','Sandbox')
@section('content')
<h2 class="h4">Merchant Sandbox</h2><div class="alert alert-info">Test only. No blockchain transfers or real balances.</div>
@if(session('sandbox_result'))<div class="alert alert-secondary">{{ session('sandbox_result') }}</div>@endif
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
@if($merchants->isNotEmpty())<form method="POST" action="{{ route('sandbox.create') }}" class="card p-3 mb-3">@csrf<div class="cz-final-grid"><label>Merchant<select name="merchant_id" class="form-select">@foreach($merchants as $m)<option value="{{ $m->id }}">{{ $m->name }}</option>@endforeach</select></label><label>Type<select name="type" class="form-select"><option>deposit</option><option>withdraw</option></select></label><label>Currency<select name="currency" class="form-select">@foreach(['ETH','TRX','USDT (erc20)','USDC (erc20)','USDT (trc20)'] as $c)<option>{{ $c }}</option>@endforeach</select></label><label>Amount<input name="amount" inputmode="decimal" required class="form-control"></label><label>External user ID<input name="user_id" required class="form-control"></label><label>Transaction ID<input name="transaction_id" required class="form-control" maxlength="128"></label><label>Recipient (withdraw only)<input name="address" class="form-control" maxlength="42"></label></div><button class="btn btn-primary mt-3">Create test operation</button></form>@endif
<div class="cz-final-grid">@forelse($rows as $r)<article class="card p-3"><strong>{{ $r->type }} · {{ $r->amount }} {{ $r->currency }}</strong><div>{{ $r->status }}</div><small class="cz-final-address">{{ $r->transaction_id }} · {{ $r->id }}</small>@if($r->status==='created')<div class="d-flex flex-wrap gap-2 mt-2">@foreach(['confirm','cancel'] as $a)<form method="POST" action="{{ route('sandbox.transition',[$r->id,$a]) }}">@csrf<button class="btn btn-outline-primary">{{ ucfirst($a) }}</button></form>@endforeach</div>@endif</article>@empty<p>No test operations.</p>@endforelse</div>{{ $rows->links() }}
<h3 class="h5 mt-4">Sandbox callback settings</h3>
<p class="text-secondary">Use a separate HTTPS test endpoint and a random 64-character hexadecimal secret. Saved settings do not enable delivery; the operator must approve the exact URL.</p>
@if($merchants->isNotEmpty())
    <div class="cz-final-grid">
    @foreach($merchants as $m)
        @php($saved = $settings->get($m->id))
        <form method="POST" action="{{ route('sandbox.callback-settings') }}" class="card p-3" style="min-width:0">
            @csrf<input type="hidden" name="merchant_id" value="{{ $m->id }}">
            <strong>{{ $m->name }}</strong>
            <label class="mt-2">Test HTTPS URL<input name="url" type="url" required maxlength="512" class="form-control" value="{{ $saved?->url }}" placeholder="https://test.example.com/callback"></label>
            <label class="mt-2">New test secret<input name="secret" type="password" required minlength="64" maxlength="64" pattern="[0-9A-Fa-f]{64}" autocomplete="new-password" class="form-control"></label>
            <div class="small text-secondary mt-2">Delivery: {{ !config('sandbox_callbacks.enabled') ? 'globally disabled' : ($saved && \App\Services\Operations\SandboxCallbackSettings::approved($saved->url,config('sandbox_callbacks.approved_urls.'.$m->id)) ? 'URL approved' : 'awaiting approval') }}</div>
            <button type="submit" class="btn btn-outline-primary mt-3">Save test callback</button>
        </form>
    @endforeach
    </div>
@endif
<h3 class="h5 mt-4">Test callbacks</h3><div class="cz-final-grid">@foreach($callbacks as $c)<article class="card p-3"><strong>{{ $c->event }}</strong><span>{{ $c->status }} · Attempts: {{ $c->attempts }}</span><small>HTTP: {{ $c->http_status??'—' }}</small></article>@endforeach</div>{{ $callbacks->links() }}
@endsection
