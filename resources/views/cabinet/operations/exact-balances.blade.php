@extends('cabinet.layout.template')
@section('content')
<div class="container py-3"><h3>{{ $title }}</h3><p class="text-muted">Live blockchain balances. Unavailable does not mean zero.</p>
@forelse($rows as $row)
<div class="card mb-3"><div class="card-body"><strong>{{ $row->network }} · #{{ $row->id }}</strong><div class="text-break">{{ $row->number }}</div>
@foreach($balances[$row->id] as $asset=>$amount)<div>{{ $asset }}: {{ $amount ?? 'Unavailable' }}</div>@endforeach
</div></div>
@empty<p>No wallets.</p>@endforelse
{{ $rows->links('pagination::bootstrap-5') }}</div>
@endsection
