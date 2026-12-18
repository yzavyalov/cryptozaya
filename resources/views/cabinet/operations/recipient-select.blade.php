@extends('cabinet.layout.template')
@section('page-title','Select wallet')
@section('content')
<div class="cz-recipient-page">
<a href="{{ route('recipients.index') }}">← Recipients</a><h2 class="h4 mt-3">Select sending wallet</h2>
<div class="cz-recipient-card mb-3"><strong>Recipient · {{ strtoupper($recipient->network) }}</strong><div class="cz-recipient-address">{{ $recipient->recipient }}</div></div>
<p class="text-secondary">Select your wallet. Balances are indicative; network fees and funds are checked again before sending.</p>
<div class="cz-recipient-grid">
@forelse($wallets as $wallet)
<article class="cz-recipient-card"><strong>{{ $wallet->label ?: 'Wallet #'.$wallet->id }}</strong><div class="cz-recipient-address">{{ $wallet->number }}</div>
<div class="d-flex flex-wrap gap-3">@foreach($balances[$wallet->id] as $asset=>$balance)<div><small class="text-secondary">{{ $asset }}</small><div>{{ $balance ?? 'Unavailable' }}</div></div>@endforeach</div>
<a class="btn btn-primary" href="{{ route('send-form',['walletType'=>'wallet','walletId'=>$wallet->id,'recipient'=>$recipient->id]) }}">Select wallet</a></article>
@empty <div class="alert alert-light border">No compatible wallets.</div> @endforelse
</div>
<div class="mt-3">@if($wallets->previousPageUrl())<a class="btn btn-outline-primary" href="{{ $wallets->previousPageUrl() }}">Previous</a>@endif @if($wallets->nextPageUrl())<a class="btn btn-outline-primary" href="{{ $wallets->nextPageUrl() }}">Next</a>@endif</div>
</div>
@endsection
@push('styles')<link rel="stylesheet" href="{{ asset('css/recipients.css') }}">@endpush
