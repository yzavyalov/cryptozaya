@extends('cabinet.layout.template')
@section('page-title','Recipients')
@section('content')
<div class="cz-recipient-page">
    <h2 class="h4">Recipients</h2><p class="text-secondary">Addresses from confirmed outgoing transfers.</p>
    <form class="d-flex gap-2 mb-3" method="GET" action="{{ route('recipients.index') }}">
        <input class="form-control" name="q" value="{{ $search }}" placeholder="Search name or address" aria-label="Search recipients"><button class="btn btn-outline-primary">Search</button>
    </form>
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    <div class="cz-recipient-grid">
    @forelse($recipients as $r)
        <article class="cz-recipient-card">
            <div class="cz-recipient-identity"><strong>{{ $r['label'] ?: 'Unnamed recipient' }}</strong><span class="badge text-bg-light">{{ strtoupper($r['network']) }}</span><div class="cz-recipient-address">{{ $r['address'] }}</div></div>
            <div><small class="text-secondary">Tokens</small><div>{{ implode(', ',array_keys($r['assets'])) }}</div><small class="text-secondary">Last confirmed</small><div>{{ str_contains((string)$r['last']->amount,'.') ? rtrim(rtrim((string)$r['last']->amount,'0'),'.') : $r['last']->amount }} {{ $r['last']->asset }} · {{ $r['last']->updated_at }}</div></div>
            <form method="POST" action="{{ route('recipients.label',$r['id']) }}" class="d-flex gap-2">@csrf<input class="form-control form-control-sm" name="label" maxlength="100" value="{{ $r['label'] }}" placeholder="Add label" aria-label="Recipient label"><button class="btn btn-outline-primary btn-sm">Save</button></form>
            <a class="btn btn-outline-primary" href="{{ route('transactions.index',['recipient'=>$r['last']->recipient,'network'=>$r['network']]) }}">History</a>
            <a class="btn btn-primary" href="{{ route('recipients.select',$r['id']) }}">Send again</a>
        </article>
    @empty <div class="alert alert-light border">No confirmed recipients yet.</div> @endforelse
    </div>
    <div class="mt-3">@if($recipients->previousPageUrl())<a class="btn btn-outline-primary" href="{{ $recipients->previousPageUrl() }}">Previous</a>@endif @if($recipients->nextPageUrl())<a class="btn btn-outline-primary" href="{{ $recipients->nextPageUrl() }}">Next</a>@endif</div>
</div>
@endsection
@push('styles')<link rel="stylesheet" href="{{ asset('css/recipients.css') }}">@endpush
