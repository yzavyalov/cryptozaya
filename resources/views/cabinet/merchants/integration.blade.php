@extends('cabinet.layout.template')

@section('page-title', 'Merchant integration')

@section('content')
    <a href="{{ route('my-merchants') }}" class="text-decoration-none">&larr; My merchants</a>
    <div class="d-flex flex-wrap align-items-center gap-3 my-3">
        <h3 class="mb-0 text-break">{{ $owner->name }}</h3>
        <span class="badge {{ (int)$owner->status===2 ? 'text-bg-success' : 'text-bg-secondary' }}">
            {{ \App\Http\Enums\MerchantStatusEnum::tryFrom((int)$owner->status)?->label() ?? 'Unknown' }}
        </span>
    </div>
    <nav class="nav nav-pills mb-4"><a class="nav-link active" href="{{ route('merchant.integration',$owner->id) }}">Integration</a><a class="nav-link" href="{{ route('merchant.finance',$owner->id) }}">Finance</a></nav>
    @if(session('merchant_notice'))
        <div class="alert alert-success">{{ session('merchant_notice') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger">Check integration settings and try again.</div>
    @endif
    @php($editable=in_array((int)$owner->status,[1,2],true))
    <div class="row g-4">
        <div class="col-12 col-xl-5">
            <section class="card shadow-sm border-0 mb-4">
                <div class="card-body p-4">
                    <h5>API token</h5>
                    @if($owner->has_token)
                        <p class="text-success mb-1">Token configured</p>
                        @if($settings?->retrievable_token)
                            <p class="text-secondary small">Last issued: {{ $settings->token_issued_at }}</p>
                        @else
                            <p class="text-secondary small">Legacy token: only its hash exists. To retrieve a token, issue a replacement.</p>
                        @endif
                    @else
                        <p class="text-secondary">No API token issued yet.</p>
                    @endif
                    @if($editable)
                        <form method="POST" action="{{ route('merchant.token',[$owner->id,'issue']) }}">
                            @csrf
                            <input type="hidden" name="expected_revision" value="{{ $owner->has_token ? ($settings->token_revision??'legacy') : 'none' }}">
                            <label class="form-label" for="token-password">Current password</label>
                            <input class="form-control mb-3" id="token-password" type="password" name="password" autocomplete="current-password" required>
                            @if($owner->has_token && $settings?->retrievable_token)
                                <div class="d-flex flex-wrap gap-2 mb-3">
                                    <button class="btn btn-primary" type="submit" formaction="{{ route('merchant.token',[$owner->id,'reveal']) }}">Show token</button>
                                    <button class="btn btn-outline-primary" type="submit" formaction="{{ route('merchant.token',[$owner->id,'download']) }}">Download TXT</button>
                                </div>
                            @endif
                            @if($owner->has_token)
                                <label class="form-check mb-3">
                                    <input type="checkbox" class="form-check-input" name="confirm_replace" value="1">
                                    <span class="form-check-label">Invalidate the old token immediately</span>
                                </label>
                            @endif
                            <button class="btn {{ $owner->has_token ? 'btn-outline-danger' : 'btn-primary' }}" type="submit">
                                {{ $owner->has_token ? 'Replace token' : 'Generate token' }}
                            </button>
                        </form>
                    @else
                        <p class="text-secondary">Token management is unavailable for this merchant status.</p>
                    @endif
                </div>
            </section>
            <section class="card shadow-sm border-0">
                <div class="card-body p-4">
                    <h5>Live callback</h5>
                    <p class="text-break mb-1">{{ $activeCallback ?? 'Not provisioned' }}</p>
                    <small class="text-secondary">Operator-configured destination. Delivery also requires global enablement.</small>
                    <hr>
                    <a href="{{ route('sandbox.index') }}" class="btn btn-outline-primary">Integration sandbox</a>
                    <a href="{{ route('documentation') }}" class="btn btn-link">API documentation</a>
                </div>
            </section>
        </div>
        <div class="col-12 col-xl-7">
            <section class="card shadow-sm border-0">
                <div class="card-body p-4">
                    <h5>Payment integration</h5>
                    <form method="POST" action="{{ route('merchant.integration.save',$owner->id) }}">
                        @csrf
                        <fieldset @disabled(!$editable)>
                            <div class="row g-2 mb-4">
                                @foreach(['h2h'=>['H2H','Merchant displays payment details on its own website.'],'redirect'=>['Redirect','Customer opens a hosted CryptoZaYa payment page.']] as $mode=>$option)
                                    <div class="col-12 col-sm-6">
                                        <label class="border rounded-3 p-3 d-block h-100">
                                            <input class="form-check-input me-1" type="radio" name="integration_mode" value="{{ $mode }}" @checked(($settings->integration_mode??'h2h')===$mode)>
                                            <strong>{{ $option[0] }}</strong>
                                            <small class="text-secondary d-block mt-2">{{ $option[1] }}</small>
                                        </label>
                                    </div>
                                @endforeach
                            </div>
                            <div class="small text-secondary mb-3">Hosted checkout: {{ \App\Services\Merchants\Payments\MerchantCheckout::enabled() ? 'enabled' : 'disabled' }}.
                                @if($returnDestination=\App\Services\Merchants\Payments\MerchantCheckout::returnUrl((int)$owner->id))
                                    Return destination: {{ $returnDestination }}
                                @else
                                    Return destination not configured by operator.
                                @endif
                            </div>
                            <h6>Wallet preferences</h6>
                            <p class="small text-secondary">Applied to new H2H orders when payment links are enabled by the operator. Existing orders keep their saved preferences. Hosted checkout requires operator enablement and an approved HTTPS origin.</p>
                            <div class="row g-2 mb-4">
                                @foreach($wallets as $id=>$name)
                                    <div class="col-12 col-sm-6">
                                        <label class="form-check border rounded-3 px-3 py-2 d-flex align-items-center gap-2">
                                            <input class="form-check-input m-0" type="checkbox" name="payment_wallets[]" value="{{ $id }}" @checked(in_array($id,is_array($selected)?$selected:[],true))>
                                            <span>{{ $name }} <small class="d-block text-secondary">{{ match($id) {'metamask'=>'Ethereum payments','trust'=>'TRON / Ethereum payments','tronlink'=>'TRON: open wallet, manual payment',default=>'Adapter pending'} }}</small></span>
                                        </label>
                                    </div>
                                @endforeach
                            </div>
                            <label class="form-label" for="callback-url">Requested live callback URL</label>
                            <input class="form-control" id="callback-url" type="url" name="requested_callback_url" maxlength="512" placeholder="https://merchant.example/callback" value="{{ $settings->requested_callback_url??$owner->cburl??'' }}">
                            <div class="form-text mb-4">Requires operator provisioning. Saving this URL does not change the active destination.</div>
                            <label class="form-label" for="settings-password">Current password</label>
                            <input class="form-control mb-3" id="settings-password" type="password" name="password" autocomplete="current-password" required>
                            <button class="btn btn-primary" type="submit">Save integration settings</button>
                        </fieldset>
                    </form>
                </div>
            </section>
        </div>
    </div>
@endsection
