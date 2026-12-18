@extends('cabinet.layout.template')
@section('page-title', $admin ? 'Financial monitor' : 'Transactions')
@push('styles')
    <link rel="stylesheet" href="{{ asset('css/financial-history.css') }}">
@endpush
@section('content')
<h2 class="h4 d-lg-none">{{ $admin ? 'Financial monitor' : 'Transactions' }}</h2>
<nav class="d-flex flex-wrap gap-2 mb-3" aria-label="Transaction type">
    @foreach(['outgoing'=>'Outgoing','incoming'=>'Incoming','legacy'=>'Historical'] as $key=>$label)
        <a class="btn {{ $kind === $key ? 'btn-primary' : 'btn-outline-primary' }}"
           href="{{ route($historyRoute, array_merge(\Illuminate\Support\Arr::except($filters,['status','kind']),['kind'=>$key])) }}" @if($kind===$key) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
@if($kind==='legacy')
    <div class="alert alert-warning">Historical records are not verified blockchain evidence. They may overlap with the new journal and are not included in balance calculations.</div>
@elseif($kind==='incoming')
    <p class="text-secondary">{{ $admin ? 'Incoming events and their verification status.' : 'Confirmed transfers to your own wallets and independently verified, credited incoming transfers.' }} Balances are read from the blockchain.</p>
@else
    <p class="text-secondary">Submitted and unknown transfers are not confirmed payments.</p>
@endif
<form method="GET" action="{{ route($historyRoute) }}" class="card p-3 mb-3">
    <input type="hidden" name="kind" value="{{ $kind }}">
    <div class="cz-final-grid">
        <label>Network<select name="network" class="form-select"><option value="">All networks</option>@foreach(['tron','ethereum'] as $n)<option @selected(($filters['network']??'')===$n)>{{ $n }}</option>@endforeach</select></label>
        <label>Asset<select name="asset" class="form-select"><option value="">All assets</option>@foreach(['ETH','TRX','USDT','USDC'] as $a)<option @selected(($filters['asset']??'')===$a)>{{ $a }}</option>@endforeach</select></label>
        @if($kind!=='legacy')
        <label>Status<select name="status" class="form-select"><option value="">All statuses</option>@foreach($statusOptions as $s)<option @selected(($filters['status']??'')===$s)>{{ $s }}</option>@endforeach</select></label>
        @endif
        @if($admin)
            <label>Personal wallet ID<input type="number" min="1" name="wallet" class="form-control" value="{{ $filters['wallet']??'' }}"></label>
        @else
            <label>Wallet<select name="wallet" class="form-select"><option value="">All my wallets</option>@foreach($wallets as $w)<option value="{{ $w->id }}" @selected((string)($filters['wallet']??'')===(string)$w->id)>{{ $w->label ?: $w->network.' · '.substr($w->number,0,10).'…'.substr($w->number,-6) }}</option>@endforeach</select></label>
        @endif
        <label>Date from<input type="date" name="date_from" class="form-control" value="{{ $filters['date_from']??'' }}"></label>
        <label>Date to<input type="date" name="date_to" class="form-control" value="{{ $filters['date_to']??'' }}"></label>
        <label>Recipient address<input name="recipient" class="form-control" maxlength="42" value="{{ $filters['recipient']??'' }}"></label>
    </div>
    <div class="d-flex flex-wrap gap-2 mt-3"><button class="btn btn-primary">Filter</button><a class="btn btn-outline-secondary" href="{{ route($historyRoute,['kind'=>$kind]) }}">Reset</a></div>
    @if($errors->any())<div class="text-danger mt-2">{{ $errors->first() }}</div>@endif
</form>
<div class="cz-history-table card">
    <div class="table-responsive" tabindex="0" role="region" aria-label="Transactions table">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col">Date and time</th>
                    <th scope="col">Network</th>
                    <th scope="col" class="text-end">Amount</th>
                    <th scope="col">From</th>
                    <th scope="col">To</th>
                    <th scope="col">Status</th>
                    <th scope="col">Transaction</th>
                </tr>
            </thead>
            <tbody>
            @if($rows->isEmpty())
                <tr><td colspan="7" class="text-center text-secondary py-4">No matching operations.</td></tr>
            @else
            @foreach($rows as $r)
                <tr>
                    <td class="cz-history-date">{{ $r->created_at }}</td>
                    <td class="cz-history-network">{{ strtoupper($r->network) }}</td>
                    <td class="cz-history-amount text-end">
                        <span class="fw-semibold">{{ $r->displayAmount }}</span>
                        <small class="d-block text-secondary">{{ $r->asset ?? '—' }}</small>
                    </td>
                    <td class="cz-history-address" title="{{ $r->sender }}">{{ $r->shortSender }}</td>
                    <td class="cz-history-address" title="{{ $r->recipient }}">{{ $r->shortRecipient }}</td>
                    <td>
                        <span class="badge text-bg-{{ $r->statusColor }}">{{ $r->status }}</span>
                        @if($r->isInternal)
                            <small class="d-block text-secondary mt-1">Own wallet</small>
                        @endif
                    </td>
                    <td>
                        @if($r->explorerUrl)
                            <a class="cz-history-hash" href="{{ $r->explorerUrl }}" target="_blank" rel="noopener noreferrer" title="{{ $r->displayHash }}">{{ $r->shortHash }}</a>
                        @elseif($r->displayHash)
                            <span class="cz-history-hash" title="{{ $r->displayHash }}">{{ $r->shortHash }}</span>
                        @else
                            <small class="text-secondary">No hash</small>
                        @endif
                        <details class="cz-history-details mt-1">
                            <summary>Details</summary>
                            <dl class="small mb-0 mt-2">
                                <dt>From</dt><dd>{{ $r->sender }}</dd>
                                <dt>To</dt><dd>{{ $r->recipient }}</dd>
                                <dt>Record</dt><dd>{{ $r->id }}</dd>
                                <dt>Hash</dt><dd>{{ $r->displayHash ?? 'Not available' }}</dd>
                                @if(isset($r->event_key))<dt>Event</dt><dd>{{ $r->event_key }}</dd>@endif
                                @if($r->isInternal)
                                    <dt>Source</dt><dd>Confirmed outgoing journal. No separate credit has been created by this view.</dd>
                                @endif
                            </dl>
                        </details>
                    </td>
                </tr>
            @endforeach
            @endif
            </tbody>
        </table>
    </div>
</div>
@if($rows->hasPages())
    <div class="cz-history-pagination mt-3">
        {{ $rows->onEachSide(1)->links('pagination::bootstrap-5') }}
    </div>
@endif
@endsection
