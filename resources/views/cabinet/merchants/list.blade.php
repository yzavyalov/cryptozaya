<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
    <h3 class="mb-0">My merchants</h3>
    <a class="btn btn-primary" href="{{ route('new-merchant') }}">Add merchant</a>
</div>
<div class="row g-3">
    @forelse($merchants as $merchant)
        <div class="col-12 col-md-6 col-xl-4">
            <section class="card shadow-sm border-0 h-100">
                <div class="card-body d-flex flex-column gap-3">
                    <div class="d-flex align-items-start justify-content-between gap-2">
                        <div>
                            <h5 class="mb-1 text-break">{{ $merchant->name }}</h5>
                            <small class="text-secondary">Merchant #{{ $merchant->id }}</small>
                        </div>
                        <span class="badge {{ (int)$merchant->status===2 ? 'text-bg-success' : 'text-bg-secondary' }}">
                            {{ \App\Http\Enums\MerchantStatusEnum::tryFrom((int)$merchant->status)?->label() ?? 'Unknown' }}
                        </span>
                    </div>
                    <a class="btn btn-outline-primary mt-auto" href="{{ route('merchant.integration',$merchant->id) }}">Open merchant</a>
                    <a class="btn btn-primary" href="{{ route('merchant.finance',$merchant->id) }}">Finance</a>
                </div>
            </section>
        </div>
    @empty
        <p class="text-secondary">No merchants yet.</p>
    @endforelse
</div>
