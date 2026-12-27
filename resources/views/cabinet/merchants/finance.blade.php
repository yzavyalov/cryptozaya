@extends('cabinet.layout.template')

@section('page-title', 'Merchant finance')

@section('content')
    @php
        $format = static fn($units,$network,$asset) => \App\Services\Merchants\MerchantFinanceHistory::amount(
            $units, \App\Services\Operations\Balances\MerchantBalancePolicy::assets($network)[$asset] ?? 6);
        $networks = ['tron'=>'TRON','ethereum'=>'Ethereum'];
        $assets = static fn($network) => \App\Services\Operations\Balances\MerchantBalancePolicy::assets($network);
    @endphp
    <a href="{{ route('my-merchants') }}" class="text-decoration-none">&larr; My merchants</a>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 my-3">
        <h3 class="mb-0 text-break">{{ $owner->name }}</h3>
        <span class="badge {{ $active?'text-bg-success':'text-bg-secondary' }}">{{ \App\Http\Enums\MerchantStatusEnum::tryFrom((int)$owner->status)?->label()??'Unknown' }}</span>
    </div>
    <nav class="nav nav-pills mb-3">
        <a class="nav-link" href="{{ route('merchant.integration',$owner->id) }}">Integration</a>
        <a class="nav-link active" href="{{ route('merchant.finance',$owner->id) }}">Finance</a>
    </nav>
    <nav class="nav nav-tabs mb-4">
        @foreach(['balances'=>'Balances','funding'=>'Payout funding','deposits'=>'Deposits','payouts'=>'Payouts','fees'=>'Service fees','ledger'=>'Ledger'] as $key=>$label)
            <a class="nav-link {{ $tab===$key?'active':'' }}" href="{{ route('merchant.finance',['merchant'=>$owner->id,'tab'=>$key]) }}">{{ $label }}</a>
        @endforeach
    </nav>
    @if(session('finance_notice'))
        <div class="alert alert-info" role="status">{{ session('finance_notice') }}</div>
    @endif
    @if($tab==='balances')
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <h5 class="mb-0">Balances by network and asset</h5>
            <span class="badge {{ $refreshEnabled?'text-bg-success':'text-bg-secondary' }}">Refresh {{ $refreshEnabled?'enabled':'disabled' }}</span>
        </div>
        <p class="text-secondary small">Last valid balance observations, not spend authorization. Unknown means missing, stale or inconsistent evidence. Reserved native gas is shown separately. No balances are converted or combined across networks.</p>
        <div class="row g-3 mb-4">
            @foreach($balances as $balance)
                <div class="col-12 col-md-6 col-xl-4">
                    <section class="card shadow-sm border-0 h-100">
                        <div class="card-body">
                            <div class="d-flex justify-content-between gap-2 align-items-center">
                                <h5 class="mb-0">{{ $balance['asset'] }}</h5>
                                <span class="badge text-bg-light">{{ $networks[$balance['network']] }}</span>
                            </div>
                            <div class="small text-secondary mt-3">Observed total</div>
                            <div class="fs-4 fw-semibold text-break">{{ $format($balance['observed_total_units'],$balance['network'],$balance['asset']) }}</div>
                            <div class="small text-secondary">{{ array_sum($balance['fresh_count']) }} / {{ array_sum($balance['wallet_count']) }} wallets with usable observations</div>
                            <hr>
                            @foreach([1=>['deposit','Deposits'],3=>['main','Main wallet'],2=>['payout','Payout wallet']] as $role=>$label)
                                <div class="d-flex justify-content-between gap-3 mb-1">
                                    <span class="text-secondary">{{ $label[1] }}</span>
                                    <span class="text-break text-end">{{ $balance['wallet_count'][$role]===0 ? 'Not created' : $format($balance[$label[0].'_observed_units'],$balance['network'],$balance['asset']) }}</span>
                                </div>
                            @endforeach
                            <hr>
                            <div class="d-flex justify-content-between mb-1 gap-2"><span class="text-secondary">Payout holds</span><span>{{ $format($balance['payout_reserved_units'],$balance['network'],$balance['asset']) }}</span></div>
                            <div class="d-flex justify-content-between mb-1 gap-2"><span class="text-secondary">Native gas holds</span><span>{{ $format($balance['gas_reserved_units'],$balance['network'],$balance['asset']) }}</span></div>
                            <div class="d-flex justify-content-between mb-1 gap-2"><span class="text-secondary">Sweep reserved</span><span>{{ $format($balance['sweep_reserved_units'],$balance['network'],$balance['asset']) }}</span></div>
                            <div class="d-flex justify-content-between mb-1 gap-2"><span class="text-secondary">Service fee due</span><span>{{ $format($balance['fee_due_units'],$balance['network'],$balance['asset']) }}</span></div>
                            <div class="d-flex justify-content-between mt-3 gap-2"><strong>Estimated payout available</strong><strong class="text-break text-end text-primary">{{ $format($balance['payout_available_estimate_units'],$balance['network'],$balance['asset']) }}</strong></div>
                            @if($balance['payout_identity_review']||$balance['fee_review_count'])
                                <div class="small text-danger mt-2">Accounting review required.</div>
                            @elseif($balance['payout_busy'])
                                <div class="small text-warning mt-2">Payout wallet has an unresolved transfer.</div>
                            @endif
                        </div>
                    </section>
                </div>
            @endforeach
        </div>
        <h5>Main and payout wallets</h5>
        <div class="row g-3 mb-4">
            @foreach($networks as $network=>$networkName)
                @foreach([3=>'Main wallet',2=>'Payout wallet'] as $role=>$label)
                    @php($matching=$wallets->where('network',$network)->where('status',$role))
                    <div class="col-12 col-lg-6">
                        <section class="card border-0 shadow-sm h-100">
                            <div class="card-body">
                                <div class="d-flex justify-content-between gap-2"><h6>{{ $label }}</h6><span class="badge text-bg-light">{{ $networkName }}</span></div>
                                @if($matching->isEmpty())
                                    <p class="text-secondary mb-2">Not created. Provision the wallet before accepting funds.</p>
                                    @if(in_array((int)$owner->status,[1,2],true))
                                        <form method="POST" action="{{ route('merchant.finance.wallet',$owner->id) }}">
                                            @csrf
                                            <input name="network" type="hidden" value="{{ $network }}">
                                            <input name="role" type="hidden" value="{{ $role }}">
                                            <label class="form-label">Current password</label>
                                            <div class="d-flex flex-wrap gap-2">
                                                <input class="form-control form-control-sm" name="password" type="password" autocomplete="current-password" required>
                                                <button class="btn btn-sm btn-outline-primary" type="submit">Create wallet</button>
                                            </div>
                                        </form>
                                    @endif
                                @else
                                    @foreach($matching as $wallet)
                                        @if($wallet->valid)
                                            <div class="font-monospace text-break mb-2">{{ $wallet->number }}</div>
                                            <div class="small mb-2 {{ $wallet->opening?'text-success':'text-secondary' }}">{{ $wallet->opening?'Ledger opening approved':'Ledger opening not approved' }}</div>
                                            @if($active && $refreshEnabled)
                                                <div class="d-flex flex-wrap gap-2">
                                                    @foreach($assets($network) as $asset=>$decimals)
                                                        <form method="POST" action="{{ route('merchant.finance.refresh',$owner->id) }}">
                                                            @csrf
                                                            <input type="hidden" name="wallet_id" value="{{ $wallet->id }}">
                                                            <input type="hidden" name="asset" value="{{ $asset }}">
                                                            <button class="btn btn-sm btn-outline-primary" type="submit">Refresh {{ $asset }}</button>
                                                        </form>
                                                    @endforeach
                                                </div>
                                            @endif
                                        @else
                                            <p class="text-danger">Wallet identity ambiguous. Do not send funds to this wallet.</p>
                                        @endif
                                    @endforeach
                                @endif
                            </div>
                        </section>
                    </div>
                @endforeach
            @endforeach
        </div>
        <h5>Deposit wallets</h5>
        <div class="card border-0 shadow-sm">
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr><th>Network</th><th>Allocated address</th><th>Refresh observations</th></tr></thead>
                    <tbody>
                    @forelse($depositWallets as $wallet)
                        <tr><td>{{ $networks[$wallet->network] }}</td><td class="font-monospace text-break">{{ $wallet->number }}</td>
                            <td><div class="d-flex flex-wrap gap-2">
                                @if($active && $refreshEnabled)
                                    @foreach($assets($wallet->network) as $asset=>$d)
                                        <form method="POST" action="{{ route('merchant.finance.refresh',$owner->id) }}">
                                            @csrf
                                            <input type="hidden" name="wallet_id" value="{{ $wallet->id }}">
                                            <input type="hidden" name="asset" value="{{ $asset }}">
                                            <button class="btn btn-sm btn-outline-primary" type="submit">{{ $asset }}</button>
                                        </form>
                                    @endforeach
                                @else
                                    <span class="text-secondary">Unavailable</span>
                                @endif
                            </div></td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="text-secondary p-4">No allocated deposit wallets.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        <div class="mt-3">{{ $depositWallets->links() }}</div>
    @elseif($tab==='funding')
        <div class="d-flex flex-wrap gap-2 mb-3">
            <span class="badge {{ $fundingEnabled?'text-bg-success':'text-bg-secondary' }}">Planning {{ $fundingEnabled?'enabled':'disabled' }}</span>
            <span class="badge {{ $executionEnabled?'text-bg-success':'text-bg-secondary' }}">Execution {{ $executionEnabled?'enabled':'disabled' }}</span>
            <span class="badge {{ $broadcastEnabled?'text-bg-warning':'text-bg-secondary' }}">Broadcast switch {{ $broadcastEnabled?'on':'off' }}</span>
        </div>
        <p class="small text-secondary">Transfers are from the merchant's main wallet to its payout wallet in the selected network. Requests are queued, not broadcast by this form. Network fees and existing liabilities are checked by the worker.</p>
        <section class="card border-0 shadow-sm mb-4">
            <div class="card-body p-4">
                <h5>Manual funding</h5>
                <form method="POST" action="{{ route('merchant.finance.funding',[$owner->id,'manual']) }}">
                    @csrf
                    <input type="hidden" name="request_key" value="{{ $requestKey }}">
                    <fieldset @disabled(!$active||!$fundingEnabled)>
                        <div class="row g-3 align-items-end">
                            <div class="col-md-4"><label class="form-label">Network / asset</label>
                                <select class="form-select" name="pair" required>
                                    @foreach($networks as $network=>$name)
                                        @foreach($assets($network) as $asset=>$d)
                                            <option value="{{ $network.':'.$asset }}">{{ $asset }} — {{ $name }}</option>
                                        @endforeach
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-4"><label class="form-label">Amount</label><input class="form-control" name="amount" inputmode="decimal" maxlength="40" placeholder="0.00" required></div>
                            <div class="col-md-4"><label class="form-label">Current password</label><input name="password" type="password" class="form-control" autocomplete="current-password" required></div>
                        </div>
                        <button class="btn btn-primary mt-3" type="submit">Queue transfer</button>
                    </fieldset>
                </form>
            </div>
        </section>
        <h5>Automatic funding policies</h5>
        <div class="row g-3 mb-4">
            @foreach($networks as $network=>$name)
                @foreach($assets($network) as $asset=>$d)
                    @php($pair=$network.':'.$asset)
                    @php($policy=$policies->get($pair))
                    <div class="col-12 col-lg-6">
                        <section class="card border-0 shadow-sm h-100">
                            <div class="card-body">
                                <div class="d-flex justify-content-between gap-2 mb-3"><strong>{{ $asset }} — {{ $name }}</strong><span class="badge {{ $policy?->automatic?'text-bg-success':'text-bg-secondary' }}">{{ $policy?->automatic?'Automatic':'Off' }}</span></div>
                                <form method="POST" action="{{ route('merchant.finance.funding',[$owner->id,'configure']) }}">
                                    @csrf
                                    <input type="hidden" name="pair" value="{{ $pair }}">
                                    <input type="hidden" name="revision" value="{{ $policy->revision??0 }}">
                                    <fieldset @disabled(!$active||!$fundingEnabled)>
                                        <div class="row g-2">
                                            <div class="col-6"><label class="form-label">Minimum</label><input class="form-control" name="minimum" inputmode="decimal" required maxlength="40" value="{{ $policy?$format($policy->minimum_units,$network,$asset):'' }}"></div>
                                            <div class="col-6"><label class="form-label">Target</label><input class="form-control" name="target" inputmode="decimal" required maxlength="40" value="{{ $policy?$format($policy->target_units,$network,$asset):'' }}"></div>
                                        </div>
                                        <div class="mt-3"><label class="form-label">Mode</label><select class="form-select" name="automatic"><option value="0" @selected(!$policy?->automatic)>Off</option><option value="1" @selected($policy?->automatic)>Automatic</option></select></div>
                                        <label class="form-label mt-3">Current password</label><input class="form-control" name="password" type="password" autocomplete="current-password" required>
                                        <button class="btn btn-outline-primary mt-3" type="submit">Save policy</button>
                                    </fieldset>
                                </form>
                                @if($policy?->automatic)
                                    <form class="border-top pt-3 mt-3" method="POST" action="{{ route('merchant.finance.funding',[$owner->id,'disable']) }}">
                                        @csrf
                                        <input name="pair" value="{{ $pair }}" type="hidden">
                                        <label class="form-label">Current password to stop automatic funding</label><input class="form-control mb-2" name="password" type="password" autocomplete="current-password" required>
                                        <button class="btn btn-sm btn-outline-danger" type="submit">Disable and cancel unclaimed automatic requests</button>
                                    </form>
                                @endif
                            </div>
                        </section>
                    </div>
                @endforeach
            @endforeach
        </div>
        <h5>Funding requests</h5>
    @else
        <h5>{{ ['deposits'=>'Deposit orders','payouts'=>'Payout orders','fees'=>'Service fee accruals','ledger'=>'Finalized ledger movements'][$tab] }}</h5>
    @endif
    @if($tab!=='balances')
        <div class="card border-0 shadow-sm">
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr>
                        @if(in_array($tab,['deposits','payouts'],true))
                            <th>Order</th><th>Asset / network</th><th>Requested</th>
                            @if($tab==='deposits')<th>Received</th><th>Receipts</th>@endif
                            <th>Status</th><th>Recipient</th><th>Date</th>
                        @elseif($tab==='fees')
                            <th>Asset / network</th><th>Class</th><th>Base</th><th>Fee</th><th>Status</th><th>Date</th>
                        @elseif($tab==='ledger')
                            <th>Asset / network</th><th>Component</th><th>Amount</th><th>Block</th><th>Hash</th><th>Date</th>
                        @else
                            <th>Request</th><th>Asset / network</th><th>Amount</th><th>Status</th><th>Date</th><th>Action</th>
                        @endif
                    </tr></thead>
                    <tbody>
                    @forelse($rows as $row)
                        <tr>
                            @if(in_array($tab,['deposits','payouts'],true))
                                <td><div class="text-break">{{ $row->merchant_system_transaction_id }}</div><small class="text-secondary">#{{ $row->id }}</small></td>
                                <td>{{ $row->currency??'Unknown' }}<small class="d-block text-secondary">{{ $row->network }}</small></td>
                                <td>{{ $row->sum }}</td>
                                @if($tab==='deposits')<td>{{ $row->received }}</td><td>{{ $row->receipts??'Unknown' }}</td>@endif
                                <td><span class="badge text-bg-light">{{ $row->payment_state }}</span></td>
                                <td class="text-break font-monospace">{{ $row->wallet_to }}
                                    @if($tab==='payouts' && $row->tx_hash)<small class="d-block text-secondary">{{ $row->tx_hash }}</small>@endif
                                </td><td class="text-nowrap">{{ $row->created_at }}</td>
                            @elseif($tab==='fees')
                                <td>{{ $row->asset }}<small class="d-block text-secondary">{{ $row->network }}</small></td><td>{{ $row->classification }}</td>
                                <td>{{ \App\Services\Merchants\MerchantFinanceHistory::amount($row->base_units,(int)$row->decimals) }}</td>
                                <td>{{ \App\Services\Merchants\MerchantFinanceHistory::amount($row->fee_units,(int)$row->decimals) }}<small class="text-secondary d-block">{{ $row->rate_bps }} bps</small></td>
                                <td>{{ $row->state }} @if($row->batch_state)<small class="d-block text-secondary">Batch: {{ $row->batch_state }}</small>@endif</td><td>{{ $row->created_at }}</td>
                            @elseif($tab==='ledger')
                                <td>{{ $row->asset }}<small class="d-block text-secondary">{{ $row->network }}</small></td><td>{{ $row->classification }} / {{ $row->component }}</td>
                                <td>{{ $row->direction==='debit'?'-':'+' }}{{ $format($row->amount_units,$row->network,$row->asset) }}</td><td>{{ $row->block_number }}</td>
                                <td class="text-break font-monospace">{{ $row->tx_hash }}</td><td>{{ $row->created_at }}</td>
                            @else
                                <td class="text-break">{{ $row->id }}<small class="d-block text-secondary">{{ $row->kind }}</small></td><td>{{ $row->asset }}<small class="d-block text-secondary">{{ $row->network }}</small></td>
                                <td>{{ $row->amount_units===null?'Not quoted':$format($row->amount_units,$row->network,$row->asset) }}</td>
                                <td>{{ $row->state }} @if($row->transfer_status)<small class="d-block text-secondary">{{ $row->transfer_status }}</small>@endif
                                    @if($row->tx_hash)<small class="d-block text-break font-monospace">{{ $row->tx_hash }}</small>@endif</td><td>{{ $row->created_at }}</td>
                                <td>@if(in_array($row->state,['checking','planned'],true) && !$row->transfer_id)
                                    <form method="POST" action="{{ route('merchant.finance.funding',[$owner->id,'cancel']) }}">
                                        @csrf
                                        <input type="hidden" name="request_id" value="{{ $row->id }}">
                                        <input type="password" aria-label="Current password" name="password" class="form-control form-control-sm mb-2" placeholder="Current password" autocomplete="current-password" required>
                                        <button type="submit" class="btn btn-sm btn-outline-danger">Cancel</button>
                                    </form>
                                @endif</td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-center text-secondary p-4">No records yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        <div class="mt-3">{{ $rows->links() }}</div>
    @endif
@endsection
