<div
    class="cz-wallet-dashboard"
    wire:poll.120s.visible="refreshWallets"

    x-data="{
        activePage: 0,
        pages: 1,
        showSearch: false,
        walletMode: 'send',
        expandedWallet: null,
        receiveWallet: null,
        copiedAddress: null,
        copyError: false,

        updateSlider() {
            const slider = this.$refs.balanceSlider;

            if (!slider || !slider.clientWidth) {
                return;
            }

            this.pages = Math.max(
                1,
                Math.ceil(
                    (slider.scrollWidth - 1) / slider.clientWidth
                )
            );

            this.activePage = Math.min(
                this.pages - 1,
                Math.round(
                    slider.scrollLeft / slider.clientWidth
                )
            );
        },

        slide(direction) {
            this.$refs.balanceSlider.scrollBy({
                left: direction * this.$refs.balanceSlider.clientWidth,
                behavior: 'smooth'
            });
        },

        goToPage(page) {
            this.$refs.balanceSlider.scrollTo({
                left: page * this.$refs.balanceSlider.clientWidth,
                behavior: 'smooth'
            });
        },

        openSelector(mode) {
            this.walletMode = mode;
            this.$refs.walletSelector.showModal();
        },

        openReceive(wallet) {
            this.receiveWallet = wallet;

            if (this.$refs.walletSelector.open) {
                this.$refs.walletSelector.close();
            }

            this.$refs.receiveDialog.showModal();
        },

        async copyAddress(address) {
            try {
                await navigator.clipboard.writeText(address);

                this.copiedAddress = address;
                this.copyError = false;

                setTimeout(() => {
                    this.copiedAddress = null;
                }, 1800);

            } catch (error) {
                this.copyError = true;
            }
        }
    }"

    x-init="$nextTick(() => updateSlider())"
    x-on:resize.window="updateSlider()"
>

    {{-- =====================================
         Balance slider
         ===================================== --}}

    <section class="cz-balances-section">

        @if($this->hasBalanceErrors)

            <div class="alert alert-warning small py-2">
                Some balances are unavailable.
                Displayed totals may be incomplete.
            </div>

        @endif

        <div class="cz-slider-layout">

            <button
                type="button"
                class="cz-slider-arrow"
                x-on:click="slide(-1)"
                aria-label="Previous balances"
            >
                <x-wallet-icon name="left" :size="19"/>
            </button>

            <div
                class="cz-balance-slider"
                x-ref="balanceSlider"
                x-on:scroll.passive="updateSlider()"
            >

                @forelse($this->totalBalances as $balance)

                    @php
                        $asset = $balance['asset'];

                        $networkName = $balance['network'] === 'tron'
                            ? 'TRON'
                            : 'ETH';

                        $currencyName = match($asset) {
                            'USDT' => 'Tether (' . $networkName . ')',
                            'USDC' => 'USD Coin (' . $networkName . ')',
                            'ETH' => 'Ethereum',
                            'TRX' => 'TRON',
                            default => $networkName,
                        };
                    @endphp

                    <article
                        class="cz-balance-card cz-balance-{{ strtolower($asset) }}"
                        wire:key="balance-{{ $balance['network'] }}-{{ $asset }}"
                    >

                        <div class="cz-balance-header">

                            <x-crypto-icon
                                :asset="$asset"
                                :size="48"
                            />

                            <div>

                                <div class="cz-balance-asset">
                                    {{ $asset }}
                                </div>

                                <div class="cz-balance-network">
                                    {{ $currencyName }}
                                </div>

                            </div>

                        </div>

                        <div class="cz-balance-value">
                            {{ $balance['balance'] }}
                        </div>

                    </article>

                @empty

                    <div class="cz-no-balances">

                        @if($this->hasBalanceErrors)
                            No available non-zero balances.
                        @else
                            No non-zero balances.
                        @endif

                    </div>

                @endforelse

            </div>

            <button
                type="button"
                class="cz-slider-arrow"
                x-on:click="slide(1)"
                aria-label="Next balances"
            >
                <x-wallet-icon name="right" :size="19"/>
            </button>

        </div>

        {{-- Slider pagination --}}

        <div
            class="cz-slider-dots"
            x-show="pages > 1"
            x-cloak
        >

            <template
                x-for="page in pages"
                :key="page"
            >

                <button
                    type="button"
                    class="cz-slider-dot"
                    :class="{ 'active': activePage === page - 1 }"
                    :aria-label="'Balance page ' + page"
                    x-on:click="goToPage(page - 1)"
                ></button>

            </template>

        </div>

    </section>

    {{-- =====================================
         Main action buttons
         ===================================== --}}

    <section class="cz-main-actions">

        <button
            type="button"
            class="cz-main-action cz-main-action-primary"
            x-on:click="openSelector('send')"
        >

            <x-wallet-icon name="send" :size="26"/>

            <span>Send</span>

        </button>

        <button
            type="button"
            class="cz-main-action"
            x-on:click="openSelector('receive')"
        >

            <x-wallet-icon name="receive" :size="26"/>

            <span>Receive</span>

        </button>

        <div class="dropdown cz-create-dropdown">

            <button
                type="button"
                class="cz-main-action"
                data-bs-toggle="dropdown"
                wire:loading.attr="disabled"
                wire:target="createWallet"
            >

                <x-wallet-icon name="plus" :size="26"/>

                <span
                    wire:loading.remove
                    wire:target="createWallet"
                >
                    Create<span class="d-none d-md-inline"> wallet</span>
                </span>

                <span
                    wire:loading
                    wire:target="createWallet"
                >
                    Creating...
                </span>

            </button>

            <ul class="dropdown-menu dropdown-menu-end">

                <li>

                    <button
                        type="button"
                        class="dropdown-item d-flex align-items-center gap-2"
                        wire:click="createWallet('tron')"
                        wire:loading.attr="disabled"
                    >

                        <x-crypto-icon asset="TRX" :size="24"/>

                        TRON

                    </button>

                </li>

                <li>

                    <button
                        type="button"
                        class="dropdown-item d-flex align-items-center gap-2"
                        wire:click="createWallet('ethereum')"
                        wire:loading.attr="disabled"
                    >

                        <x-crypto-icon asset="ETH" :size="24"/>

                        Ethereum

                    </button>

                </li>

                @if(config('cold_wallet.registration_enabled') === true && Route::has('cold-wallet.index'))
                    <li><hr class="dropdown-divider"></li>
                    <li>
                        <a href="{{ route('cold-wallet.index') }}"
                           class="dropdown-item d-flex align-items-center gap-2">
                            <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink: 0; vertical-align: middle;" aria-hidden="true"><path d="M12 2v20 M4.2 7.5l15.6 9 M4.2 16.5l15.6-9 M9 4l3 3 3-3 M9 20l3-3 3 3 M3 11l4-1-1-4 M21 13l-4 1 1 4 M3 13l4 1-1 4 M21 11l-4-1 1-4"/></svg>
                            Create / Import Cold Wallet
                        </a>
                    </li>
                @endif

            </ul>

        </div>

        <button
            type="button"
            class="cz-main-action"
            wire:click="refreshWallets"
            wire:loading.attr="disabled"
            wire:target="refreshWallets"
        >

            <span
                wire:loading.remove
                wire:target="refreshWallets"
            >
                <x-wallet-icon name="refresh" :size="26"/>
            </span>

            <span
                wire:loading
                wire:target="refreshWallets"
                class="spinner-border spinner-border-sm"
            ></span>

            <span>
                Refresh<span class="d-none d-md-inline"> balances</span>
            </span>

        </button>

    </section>

    @error('walletAction')

    <div class="alert alert-danger mt-3">
        {{ $message }}
    </div>

    @enderror

    <div
        class="alert alert-warning mt-3"
        x-show="copyError"
        x-cloak
    >
        Unable to copy the address automatically.
        Please select and copy it manually.
    </div>

    {{-- =====================================
         Wallet list
         ===================================== --}}

    <section class="cz-wallet-panel">

        <div class="cz-wallet-panel-header">

            <div class="cz-wallet-panel-title">

                <h2>My Wallets</h2>

                <span class="cz-wallet-count">
                    {{ count($wallets) }} wallets
                </span>

            </div>

            <button
                type="button"
                class="cz-mobile-search-button"
                x-on:click="showSearch = !showSearch"
                aria-label="Search wallets"
                :aria-expanded="showSearch"
            >

                <x-wallet-icon name="search" :size="23"/>

            </button>

            <div
                class="cz-wallet-filters"
                :class="{ 'cz-filters-visible': showSearch }"
            >

                <div class="cz-search-field">

                    <x-wallet-icon name="search" :size="18"/>

                    <input
                        type="search"
                        class="form-control"
                        placeholder="Search by address, label or type..."
                        wire:model.live.debounce.300ms="search"
                        aria-label="Search wallets"
                    >

                </div>

                <select
                    class="form-select cz-network-filter"
                    wire:model.live="networkFilter"
                    aria-label="Filter by network"
                >

                    <option value="all">
                        All networks
                    </option>

                    <option value="tron">
                        TRON
                    </option>

                    <option value="ethereum">
                        Ethereum
                    </option>

                </select>

            </div>

        </div>

        {{-- Desktop table headings --}}

        <div class="cz-wallet-table-heading">

            <div>Wallet (Label / Address)</div>

            <div>Network</div>

            <div>Balance</div>

            <div>Created</div>

            <div>Actions</div>

        </div>

        {{-- Wallet rows --}}

        @forelse($this->filteredWallets as $wallet)

            @php
                $walletId = (int) $wallet['id'];

                $isTron = strtolower($wallet['network']) === 'tron';

                $networkName = $isTron
                    ? 'TRON'
                    : 'Ethereum';

                $networkAsset = $isTron
                    ? 'TRX'
                    : 'ETH';

                $walletName = $wallet['label']
                    ?: 'Add wallet label';

                $walletBalances = $wallet['balances'] ?? [];

                $nonZeroBalances = array_filter(
                    $walletBalances,
                    fn ($value) => bccomp(
                        (string) $value,
                        '0',
                        18
                    ) > 0
                );

                $displayBalances = $nonZeroBalances;

                if (
                    empty($displayBalances) &&
                    array_key_exists($networkAsset, $walletBalances)
                ) {
                    $displayBalances[$networkAsset] =
                        $walletBalances[$networkAsset];
                }
            @endphp

            <article
                class="cz-wallet-entry"
                wire:key="wallet-{{ $walletId }}"
            >

                {{-- Desktop row --}}

                <div class="cz-wallet-table-row">

                    {{-- Address and label --}}

                    <div class="cz-wallet-identity">

                        <button
                            type="button"
                            class="cz-mini-qr"
                            x-on:click="openReceive({{ $walletId }})"
                            aria-label="Show wallet QR code"
                        >

                            {!! \SimpleSoftwareIO\QrCode\Facades\QrCode::size(48)->margin(0)->generate($wallet['number']) !!}

                        </button>

                        <div class="cz-wallet-identity-text">

                            <button
                                type="button"
                                class="cz-wallet-label"
                                wire:click="editLabel({{ $walletId }})"
                                title="Edit wallet label"
                            >

                                <x-wallet-icon
                                    :name="empty($wallet['label']) ? 'plus' : 'tag'"
                                    :size="15"
                                />

                                <span>{{ $walletName }}</span>

                                @if(($wallet['storage_type'] ?? null) === 'cold')

                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink: 0; vertical-align: middle; margin-left: 6px;" role="img" aria-label="Cold Wallet"><title>Cold Wallet</title><path d="M12 2v20 M4.2 7.5l15.6 9 M4.2 16.5l15.6-9 M9 4l3 3 3-3 M9 20l3-3 3 3 M3 11l4-1-1-4 M21 13l-4 1 1 4 M3 13l4 1-1 4 M21 11l-4-1 1-4"/></svg>

                                @endif

                                @if(!empty($wallet['label']))
                                    <x-wallet-icon name="edit" :size="13"/>
                                @endif

                            </button>

                            <div class="cz-address-line">

                                <span
                                    class="cz-address-short"
                                    title="{{ $wallet['number'] }}"
                                >
                                    {{ $wallet['number'] }}
                                </span>

                                <button
                                    type="button"
                                    class="cz-copy-address"
                                    x-on:click="copyAddress(@js($wallet['number']))"
                                    aria-label="Copy wallet address"
                                >

                                    <span
                                        x-show="copiedAddress !== @js($wallet['number'])"
                                    >
                                        <x-wallet-icon name="copy" :size="17"/>
                                    </span>

                                    <span
                                        x-show="copiedAddress === @js($wallet['number'])"
                                        x-cloak
                                    >
                                        <x-wallet-icon name="check" :size="17"/>
                                    </span>

                                </button>

                            </div>

                        </div>

                    </div>

                    {{-- Network --}}

                    <div class="cz-wallet-network-cell">

                        <span class="cz-network-badge">

                            <x-crypto-icon
                                :asset="$networkAsset"
                                :size="24"
                            />

                            {{ strtoupper($networkName) }}

                        </span>

                    </div>

                    {{-- Balances --}}

                    <div class="cz-wallet-balance-cell">

                        @foreach($displayBalances as $asset => $value)

                            <div class="cz-table-balance">

                                {{ $value }}

                                <span>{{ $asset }}</span>

                            </div>

                        @endforeach

                        @if(!empty($wallet['balance_error']))

                            <div class="cz-balance-unavailable">
                                Live balance unavailable: {{ implode(', ', $wallet['unavailable_assets'] ?? []) ?: 'network' }}
                            </div>

                            @foreach($wallet['stale_balances'] ?? [] as $asset => $reading)
                                <div class="cz-balance-unavailable" style="display: block;">
                                    Last known: {{ $reading['balance'] }} {{ $asset }}
                                    ({{ \Carbon\Carbon::createFromTimestamp($reading['observed_at'], 'UTC')->format('d.m.Y H:i') }} UTC, stale)
                                </div>
                            @endforeach

                        @elseif(empty($displayBalances))

                            <div class="cz-table-balance">
                                &mdash;
                            </div>

                        @endif

                    </div>

                    {{-- Creation date --}}

                    <div class="cz-wallet-created">

                        {{ \Carbon\Carbon::parse($wallet['created_at'])->format('d.m.Y H:i') }}

                    </div>

                    {{-- Actions --}}

                    <div class="cz-table-actions">

                        @if(($wallet['storage_type'] ?? null) === 'hot')
                            <a
                                href="{{ route('send-form', [
                                'walletType' => 'wallet',
                                'walletId' => $walletId,
                            ]) }}"
                                class="cz-table-action"
                            >

                                <x-wallet-icon name="send" :size="17"/>

                                Send

                            </a>
                        @else
                            @if(($wallet['storage_type'] ?? null) === 'cold' && (app()->environment('local') || config('cold_payment.enabled') === true) && Route::has('cold-payment.send'))
<a class="cz-table-action" href="{{ route('cold-payment.send', ['walletId' => $wallet['id']]) }}">
                                <x-wallet-icon name="send" :size="17"/>
                                Send
                            </a>
@else
<button type="button" class="cz-table-action" disabled title="Cold wallet signing is not available yet">
                                <x-wallet-icon name="send" :size="17"/>
                                Send
                            </button>
@endif
                        @endif

                        <button
                            type="button"
                            class="cz-table-action cz-square-action"
                            x-on:click="openReceive({{ $walletId }})"
                            aria-label="Receive funds"
                        >

                            <x-wallet-icon name="qr" :size="19"/>

                        </button>

                        <div class="dropdown">

                            <button
                                type="button"
                                class="cz-table-action cz-square-action"
                                data-bs-toggle="dropdown"
                                aria-label="Wallet actions"
                            >

                                <x-wallet-icon name="more" :size="19"/>

                            </button>

                            <ul class="dropdown-menu dropdown-menu-end">

                                <li>

                                    <button
                                        type="button"
                                        class="dropdown-item"
                                        wire:click="editLabel({{ $walletId }})"
                                    >
                                        Edit label
                                    </button>

                                </li>

                                <li>

                                    <button
                                        type="button"
                                        class="dropdown-item"
                                        x-on:click="copyAddress(@js($wallet['number']))"
                                    >
                                        Copy address
                                    </button>

                                </li>

                                <li><hr class="dropdown-divider"></li>

                                <li>

                                    <button
                                        type="button"
                                        class="dropdown-item text-danger"
                                        wire:click="deleteWallet({{ $walletId }})"
                                        wire:confirm="Hide this wallet? Its funds will remain on the blockchain, but it will disappear from your wallet list and displayed totals."
                                    >
                                        Hide wallet
                                    </button>

                                </li>

                            </ul>

                        </div>

                    </div>

                </div>

                {{-- Mobile wallet row --}}

                <button
                    type="button"
                    class="cz-mobile-wallet-row"
                    x-on:click="expandedWallet =
                        expandedWallet === {{ $walletId }}
                            ? null
                            : {{ $walletId }}"
                    :aria-expanded="expandedWallet === {{ $walletId }}"
                >

                    <x-crypto-icon
                        :asset="$networkAsset"
                        :size="42"
                    />

                    <div class="cz-mobile-wallet-info">

                        <span class="cz-mobile-wallet-label">
                            {{ $walletName }}
                            @if(($wallet['storage_type'] ?? null) === 'cold')
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink: 0; vertical-align: middle; margin-left: 6px;" role="img" aria-label="Cold Wallet"><title>Cold Wallet</title><path d="M12 2v20 M4.2 7.5l15.6 9 M4.2 16.5l15.6-9 M9 4l3 3 3-3 M9 20l3-3 3 3 M3 11l4-1-1-4 M21 13l-4 1 1 4 M3 13l4 1-1 4 M21 11l-4-1 1-4"/></svg>
                            @endif
                        </span>

                        @foreach($displayBalances as $asset => $value)

                            <span class="cz-mobile-wallet-balance">
                                {{ $value }} {{ $asset }}
                            </span>

                        @endforeach

                        @if(!empty($wallet['balance_error']))

                            <span class="cz-balance-unavailable">
                                Live balance unavailable: {{ implode(', ', $wallet['unavailable_assets'] ?? []) ?: 'network' }}
                            </span>

                            @foreach($wallet['stale_balances'] ?? [] as $asset => $reading)
                                <span class="cz-balance-unavailable" style="display: block;">
                                    Last known: {{ $reading['balance'] }} {{ $asset }}
                                    ({{ \Carbon\Carbon::createFromTimestamp($reading['observed_at'], 'UTC')->format('d.m.Y H:i') }} UTC, stale)
                                </span>
                            @endforeach

                        @endif

                    </div>

                    <span
                        class="cz-mobile-wallet-chevron"
                        :class="{
                            'expanded': expandedWallet === {{ $walletId }}
                        }"
                    >

                        <x-wallet-icon name="right" :size="19"/>

                    </span>

                </button>

                {{-- Expanded mobile wallet --}}

                <div
                    class="cz-mobile-wallet-details"
                    x-show="expandedWallet === {{ $walletId }}"
                    x-cloak
                >

                    <div class="cz-mobile-detail-network">

                        <span>{{ $networkName }}</span>

                        <span>
                            {{ \Carbon\Carbon::parse($wallet['created_at'])->format('d.m.Y') }}
                        </span>

                    </div>

                    <div class="cz-mobile-address">

                        <span>{{ $wallet['number'] }}</span>

                        <button
                            type="button"
                            class="cz-copy-address"
                            x-on:click="copyAddress(@js($wallet['number']))"
                            aria-label="Copy address"
                        >

                            <span
                                x-show="copiedAddress !== @js($wallet['number'])"
                            >
                                <x-wallet-icon name="copy" :size="18"/>
                            </span>

                            <span
                                x-show="copiedAddress === @js($wallet['number'])"
                                x-cloak
                            >
                                <x-wallet-icon name="check" :size="18"/>
                            </span>

                        </button>

                    </div>

                    <div class="cz-mobile-wallet-actions">

                        @if(($wallet['storage_type'] ?? null) === 'hot')
                            <a
                                href="{{ route('send-form', [
                                'walletType' => 'wallet',
                                'walletId' => $walletId,
                            ]) }}"
                                class="btn btn-primary"
                            >

                                <x-wallet-icon name="send" :size="17"/>

                                Send

                            </a>
                        @else
                            @if(($wallet['storage_type'] ?? null) === 'cold' && (app()->environment('local') || config('cold_payment.enabled') === true) && Route::has('cold-payment.send'))
<a class="btn btn-primary" href="{{ route('cold-payment.send', ['walletId' => $wallet['id']]) }}">
                                <x-wallet-icon name="send" :size="17"/>
                                Send
                            </a>
@else
<button type="button" class="btn btn-primary" disabled title="Cold wallet signing is not available yet">
                                <x-wallet-icon name="send" :size="17"/>
                                Send
                            </button>
@endif
                        @endif

                        <button
                            type="button"
                            class="btn btn-outline-primary"
                            x-on:click="openReceive({{ $walletId }})"
                        >

                            <x-wallet-icon name="qr" :size="17"/>

                            Receive

                        </button>

                        <button
                            type="button"
                            class="btn btn-outline-primary"
                            wire:click="editLabel({{ $walletId }})"
                        >

                            <x-wallet-icon name="edit" :size="17"/>

                        </button>

                    </div>

                    <button
                        type="button"
                        class="cz-hide-wallet"
                        wire:click="deleteWallet({{ $walletId }})"
                        wire:confirm="Hide this wallet? Its funds will remain on the blockchain, but it will disappear from your wallet list and displayed totals."
                    >
                        Hide wallet
                    </button>

                </div>

                {{-- Edit label form --}}

                @if($editingWalletId === $walletId)

                    <form
                        class="cz-inline-label-form"
                        wire:submit="saveLabel"
                    >

                        <label
                            class="form-label"
                            for="wallet-label-{{ $walletId }}"
                        >
                            Wallet label
                        </label>

                        <div class="cz-inline-label-controls">

                            <input
                                type="text"
                                id="wallet-label-{{ $walletId }}"
                                class="form-control"
                                wire:model="walletLabel"
                                maxlength="255"
                                placeholder="Enter wallet label"
                            >

                            <button
                                type="submit"
                                class="btn btn-primary"
                                wire:loading.attr="disabled"
                                wire:target="saveLabel"
                            >
                                Save
                            </button>

                            <button
                                type="button"
                                class="btn btn-outline-secondary"
                                wire:click="cancelEditLabel"
                            >
                                Cancel
                            </button>

                        </div>

                        @error('walletLabel')

                        <div class="text-danger small mt-2">
                            {{ $message }}
                        </div>

                        @enderror

                    </form>

                @endif

            </article>

        @empty

            <div class="cz-wallet-empty">

                @if(trim($search) !== '' || $networkFilter !== 'all')

                    No wallets match your filters.

                @else

                    You do not have any wallets yet.

                @endif

            </div>

        @endforelse

    </section>

    {{-- =====================================
         Wallet selection dialog
         ===================================== --}}

    <dialog
        class="cz-wallet-dialog"
        x-ref="walletSelector"
        wire:ignore.self
    >

        <div class="cz-dialog-header">

            <h3
                x-text="walletMode === 'send'
                    ? 'Select wallet to send'
                    : 'Select wallet to receive'"
            ></h3>

            <button
                type="button"
                class="cz-dialog-close"
                x-on:click="$refs.walletSelector.close()"
                aria-label="Close"
            >

                <x-wallet-icon name="close"/>

            </button>

        </div>

        <div class="cz-dialog-wallets">

            @forelse($wallets as $wallet)

                @php
                    $isTron = strtolower($wallet['network']) === 'tron';

                    $networkName = $isTron
                        ? 'TRON'
                        : 'Ethereum';
                @endphp

                <div wire:key="selector-{{ $wallet['id'] }}">

                    @if(($wallet['storage_type'] ?? null) === 'hot')
                        <a
                            class="cz-select-wallet"
                            x-show="walletMode === 'send'"
                            href="{{ route('send-form', [
                            'walletType' => 'wallet',
                            'walletId' => $wallet['id'],
                        ]) }}"
                        >

                            <x-crypto-icon
                                :asset="$isTron ? 'TRX' : 'ETH'"
                                :size="38"
                            />

                            <div class="cz-select-wallet-info">

                                <strong>
                                    {{ $wallet['label'] ?: $networkName . ' wallet' }}
                                    @if(($wallet['storage_type'] ?? null) === 'cold')
                                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink: 0; vertical-align: middle; margin-left: 6px;" role="img" aria-label="Cold Wallet"><title>Cold Wallet</title><path d="M12 2v20 M4.2 7.5l15.6 9 M4.2 16.5l15.6-9 M9 4l3 3 3-3 M9 20l3-3 3 3 M3 11l4-1-1-4 M21 13l-4 1 1 4 M3 13l4 1-1 4 M21 11l-4-1 1-4"/></svg>
                                    @endif
                                </strong>

                                <span>{{ $wallet['number'] }}</span>

                                @foreach($wallet['balances'] ?? [] as $asset => $value)

                                    @if(bccomp((string) $value, '0', 18) > 0)

                                        <span>
                                        {{ $value }} {{ $asset }}
                                    </span>

                                    @endif

                                @endforeach

                            </div>

                            <x-wallet-icon name="right" :size="17"/>

                        </a>
                    @else
                        @if(($wallet['storage_type'] ?? null) === 'cold' && (app()->environment('local') || config('cold_payment.enabled') === true) && Route::has('cold-payment.send'))
<a class="cz-select-wallet" x-show="walletMode === 'send'" href="{{ route('cold-payment.send', ['walletId' => $wallet['id']]) }}">

                            <x-crypto-icon
                                :asset="$isTron ? 'TRX' : 'ETH'"
                                :size="38"
                            />

                            <div class="cz-select-wallet-info">

                                <strong>
                                    {{ $wallet['label'] ?: $networkName . ' wallet' }}
                                    @if(($wallet['storage_type'] ?? null) === 'cold')
                                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink: 0; vertical-align: middle; margin-left: 6px;" role="img" aria-label="Cold Wallet"><title>Cold Wallet</title><path d="M12 2v20 M4.2 7.5l15.6 9 M4.2 16.5l15.6-9 M9 4l3 3 3-3 M9 20l3-3 3 3 M3 11l4-1-1-4 M21 13l-4 1 1 4 M3 13l4 1-1 4 M21 11l-4-1 1-4"/></svg>
                                    @endif
                                </strong>

                                <span>{{ $wallet['number'] }}</span>

                                @foreach($wallet['balances'] ?? [] as $asset => $value)

                                    @if(bccomp((string) $value, '0', 18) > 0)

                                        <span>
                                        {{ $value }} {{ $asset }}
                                    </span>

                                    @endif

                                @endforeach

                            </div>

                            <span class="small">Sending unavailable</span>

                        </a>
@else
<button type="button" class="cz-select-wallet" x-show="walletMode === 'send'" disabled title="Cold wallet signing is not available yet">

                            <x-crypto-icon
                                :asset="$isTron ? 'TRX' : 'ETH'"
                                :size="38"
                            />

                            <div class="cz-select-wallet-info">

                                <strong>
                                    {{ $wallet['label'] ?: $networkName . ' wallet' }}
                                    @if(($wallet['storage_type'] ?? null) === 'cold')
                                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink: 0; vertical-align: middle; margin-left: 6px;" role="img" aria-label="Cold Wallet"><title>Cold Wallet</title><path d="M12 2v20 M4.2 7.5l15.6 9 M4.2 16.5l15.6-9 M9 4l3 3 3-3 M9 20l3-3 3 3 M3 11l4-1-1-4 M21 13l-4 1 1 4 M3 13l4 1-1 4 M21 11l-4-1 1-4"/></svg>
                                    @endif
                                </strong>

                                <span>{{ $wallet['number'] }}</span>

                                @foreach($wallet['balances'] ?? [] as $asset => $value)

                                    @if(bccomp((string) $value, '0', 18) > 0)

                                        <span>
                                        {{ $value }} {{ $asset }}
                                    </span>

                                    @endif

                                @endforeach

                            </div>

                            <span class="small">Sending unavailable</span>

                        </button>
@endif
                    @endif

                    <button
                        type="button"
                        class="cz-select-wallet"
                        x-show="walletMode === 'receive'"
                        x-on:click="openReceive({{ $wallet['id'] }})"
                    >

                        <x-crypto-icon
                            :asset="$isTron ? 'TRX' : 'ETH'"
                            :size="38"
                        />

                        <div class="cz-select-wallet-info">

                            <strong>
                                {{ $wallet['label'] ?: $networkName . ' wallet' }}
                                @if(($wallet['storage_type'] ?? null) === 'cold')
                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink: 0; vertical-align: middle; margin-left: 6px;" role="img" aria-label="Cold Wallet"><title>Cold Wallet</title><path d="M12 2v20 M4.2 7.5l15.6 9 M4.2 16.5l15.6-9 M9 4l3 3 3-3 M9 20l3-3 3 3 M3 11l4-1-1-4 M21 13l-4 1 1 4 M3 13l4 1-1 4 M21 11l-4-1 1-4"/></svg>
                                @endif
                            </strong>

                            <span>{{ $wallet['number'] }}</span>

                        </div>

                        <x-wallet-icon name="right" :size="17"/>

                    </button>

                </div>

            @empty

                <div class="cz-wallet-empty">
                    Create a wallet first.
                </div>

            @endforelse

        </div>

    </dialog>

    {{-- =====================================
         Receive funds dialog
         ===================================== --}}

    <dialog
        class="cz-wallet-dialog cz-receive-dialog"
        x-ref="receiveDialog"
        wire:ignore.self
    >

        <div class="cz-dialog-header">

            <h3>Receive funds</h3>

            <button
                type="button"
                class="cz-dialog-close"
                x-on:click="$refs.receiveDialog.close()"
                aria-label="Close"
            >

                <x-wallet-icon name="close"/>

            </button>

        </div>

        @foreach($wallets as $wallet)

            @php
                $isTron = strtolower($wallet['network']) === 'tron';

                $networkName = $isTron
                    ? 'TRON'
                    : 'Ethereum';
            @endphp

            <div
                class="cz-receive-content"
                wire:key="receive-{{ $wallet['id'] }}"
                x-show="receiveWallet === {{ $wallet['id'] }}"
                x-cloak
            >

                <x-crypto-icon
                    :asset="$isTron ? 'TRX' : 'ETH'"
                    :size="44"
                />

                <h4>
                    {{ $wallet['label'] ?: $networkName . ' wallet' }}
                    @if(($wallet['storage_type'] ?? null) === 'cold')
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink: 0; vertical-align: middle; margin-left: 6px;" role="img" aria-label="Cold Wallet"><title>Cold Wallet</title><path d="M12 2v20 M4.2 7.5l15.6 9 M4.2 16.5l15.6-9 M9 4l3 3 3-3 M9 20l3-3 3 3 M3 11l4-1-1-4 M21 13l-4 1 1 4 M3 13l4 1-1 4 M21 11l-4-1 1-4"/></svg>
                    @endif
                </h4>

                <div class="cz-receive-network">
                    {{ $networkName }}
                </div>

                <div class="cz-receive-qr">

                    {!! \SimpleSoftwareIO\QrCode\Facades\QrCode::size(210)->margin(1)->generate($wallet['number']) !!}

                </div>

                <div class="cz-receive-address">
                    {{ $wallet['number'] }}
                </div>

                <button
                    type="button"
                    class="btn btn-primary w-100"
                    x-on:click="copyAddress(@js($wallet['number']))"
                >

                    <span
                        x-show="copiedAddress !== @js($wallet['number'])"
                    >
                        Copy address
                    </span>

                    <span
                        x-show="copiedAddress === @js($wallet['number'])"
                        x-cloak
                    >
                        Address copied
                    </span>

                </button>

                <div
                    class="small text-danger"
                    x-show="copyError"
                    x-cloak
                >
                    Copy failed. Select the address manually.
                </div>

                <div class="cz-receive-warning">

                    Send only {{ $isTron ? 'TRX or USDT (TRC20)' : 'ETH, USDT or USDC (ERC20)' }} using
                    the {{ $networkName }} network.

                </div>

            </div>

        @endforeach

    </dialog>

</div>
