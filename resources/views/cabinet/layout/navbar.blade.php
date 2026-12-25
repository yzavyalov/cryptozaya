<aside
    class="offcanvas-lg offcanvas-start cz-sidebar"
    tabindex="-1"
    id="cabinetSidebar"
    aria-labelledby="cabinetSidebarLabel"
>

    <div class="cz-sidebar-header">

        <a
            href="{{ route('cabinet') }}"
            id="cabinetSidebarLabel"
            class="cz-brand"
        >
            <img
                src="{{ asset('images/zaya_logo2.png') }}"
                alt="CryptoZaYa"
            >
        </a>

        <button
            type="button"
            class="btn-close d-lg-none"
            data-bs-dismiss="offcanvas"
            data-bs-target="#cabinetSidebar"
            aria-label="Close"
        ></button>

    </div>

    <div class="cz-sidebar-body">

        <nav class="cz-navigation">

            <div class="cz-nav-label">
                Workspace
            </div>

            <a
                href="{{ route('cabinet') }}"
                class="cz-nav-link {{ request()->routeIs('cabinet') ? 'active' : '' }}"
            >

                <svg viewBox="0 0 24 24">
                    <rect x="3" y="3" width="7" height="7" rx="1"/>
                    <rect x="14" y="3" width="7" height="7" rx="1"/>
                    <rect x="3" y="14" width="7" height="7" rx="1"/>
                    <rect x="14" y="14" width="7" height="7" rx="1"/>
                </svg>

                <span>Dashboard</span>

            </a>

            <a
                href="{{ route('my-wallets') }}"
                class="cz-nav-link {{ request()->routeIs('my-wallets', 'send-form') ? 'active' : '' }}"
            >

                <svg viewBox="0 0 24 24">
                    <rect x="3" y="5" width="18" height="15" rx="3"/>
                    <path d="M3 9V6a3 3 0 0 1 3-3h12"/>
                    <path d="M16 11h5v5h-5a2.5 2.5 0 0 1 0-5Z"/>
                </svg>

                <span>My wallets</span>

            </a>

            <a href="{{ route('recipients.index') }}" class="cz-nav-link {{ request()->routeIs('recipients.*') ? 'active' : '' }}">
                <svg viewBox="0 0 24 24"><circle cx="9" cy="7" r="3"/><path d="M3 20v-3a6 6 0 0 1 12 0v3M16 4a3 3 0 0 1 0 6M18 14a5 5 0 0 1 3 5"/></svg>
                <span>Recipients</span>
            </a>
            <a href="{{ route('transactions.index') }}" class="cz-nav-link {{ request()->routeIs('transactions.index') ? 'active' : '' }}"><svg viewBox="0 0 24 24"><path d="M4 7h16M4 12h16M4 17h16"/></svg><span>Transactions</span></a>
            <div class="cz-nav-label">
                Tools
            </div>

            <a
                href="{{ route('commission') }}"
                class="cz-nav-link {{ request()->routeIs('commission') ? 'active' : '' }}"
            >

                <svg viewBox="0 0 24 24">
                    <rect x="5" y="2" width="14" height="20" rx="2"/>
                    <path d="M8 6h8M8 11h2M14 11h2M8 15h2M14 15h2M8 19h2M14 19h2"/>
                </svg>

                <span>Commission calculation</span>

            </a>

            <a
                href="{{ route('wallet-balance') }}"
                class="cz-nav-link {{ request()->routeIs('wallet-balance') ? 'active' : '' }}"
            >

                <svg viewBox="0 0 24 24">
                    <path d="M3 3v18h18M7 16v-4M12 16V8M17 16V5"/>
                </svg>

                <span>Wallet balance</span>

            </a>

            <a
                href="{{ route('documentation') }}"
                class="cz-nav-link {{ request()->routeIs('documentation') ? 'active' : '' }}"
            >

                <svg viewBox="0 0 24 24">
                    <path d="M4 19V5a2 2 0 0 1 2-2h14v18H6a2 2 0 0 1 0-4h14"/>
                    <path d="M8 7h8M8 11h6"/>
                </svg>

                <span>API documentation</span>

            </a>

            <a
                href="{{ route('cold-wallet.guide') }}"
                class="cz-nav-link {{ request()->routeIs('cold-wallet.guide*') ? 'active' : '' }}"
                @if(request()->routeIs('cold-wallet.guide*')) aria-current="page" @endif
            >
                <svg viewBox="0 0 24 24">
                    <path d="M4 20V5a2 2 0 0 1 2-2h14v18H6a2 2 0 0 1 0-4h14"/>
                    <path d="M12 6v8M8.5 8l7 4M15.5 8l-7 4"/>
                </svg>
                <span>Cold wallet guide</span>
            </a>

            <div class="cz-nav-label">
                Business
            </div>

            @php
                $merchantLinks = [
                    'new-merchant' => 'Add merchant',
                    'my-merchants' => 'My merchants',
                    'merchants-main-wallets' => 'Main wallets',
                    'sandbox.index' => 'Sandbox',
                    'all-merchant-transactions' => 'All transactions',
                    'all-deposits' => 'All deposits',
                ];

                $merchantActive = request()->routeIs(
                    ...array_keys($merchantLinks)
                );
            @endphp

            <div x-data="{ open: @js($merchantActive) }">

                <button
                    type="button"
                    class="cz-nav-link cz-nav-toggle"
                    x-on:click="open = !open"
                    x-bind:aria-expanded="open"
                >

                    <svg viewBox="0 0 24 24">
                        <rect x="3" y="7" width="18" height="14" rx="2"/>
                        <path d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M3 13h18"/>
                    </svg>

                    <span>Merchants</span>

                    <svg
                        class="cz-chevron"
                        x-bind:class="{ 'cz-rotated': open }"
                        viewBox="0 0 24 24"
                    >
                        <path d="m9 18 6-6-6-6"/>
                    </svg>

                </button>

                <div
                    class="cz-submenu"
                    x-show="open"
                    x-cloak
                >

                    @foreach ($merchantLinks as $routeName => $label)

                        <a
                            href="{{ route($routeName) }}"
                            class="cz-sub-link {{ request()->routeIs($routeName) ? 'active' : '' }}"
                        >
                            {{ $label }}
                        </a>

                    @endforeach

                </div>

            </div>

            @hasrole('admin')

            <div class="cz-nav-label">
                Administration
            </div>

            @php
                $adminLinks = [
                    'new-user' => 'Add user',
                    'all-users' => 'All users',
                    'new-merchant' => 'Add merchant',
                    'my-merchants' => 'My merchants',
                    'all-merchant-transactions' => 'All transactions',
                    'operations' => 'All operations',
                    'financial.monitor' => 'Financial monitor',
                    'currencies' => 'Currencies',
                    'all-users-balance' => "Users' balances",
                    'all-merchants-balance' => "Merchants' balances",
                    'my-balance' => 'My balance',
                    'my-wallets' => 'My wallets',
                ];

                $adminActive = request()->routeIs(
                    'new-user',
                    'all-users',
                    'operations',
                    'currencies',
                    'all-users-balance',
                    'all-merchants-balance',
                    'my-balance',
                    'financial.monitor',
                    'show-keys'
                );
            @endphp

            <div x-data="{ open: @js($adminActive) }">

                <button
                    type="button"
                    class="cz-nav-link cz-nav-toggle"
                    x-on:click="open = !open"
                    x-bind:aria-expanded="open"
                >

                    <svg viewBox="0 0 24 24">
                        <path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/>
                        <path d="m9 12 2 2 4-4"/>
                    </svg>

                    <span>Admin</span>

                    <svg
                        class="cz-chevron"
                        x-bind:class="{ 'cz-rotated': open }"
                        viewBox="0 0 24 24"
                    >
                        <path d="m9 18 6-6-6-6"/>
                    </svg>

                </button>

                <div
                    class="cz-submenu"
                    x-show="open"
                    x-cloak
                >

                    @foreach ($adminLinks as $routeName => $label)

                        <a
                            href="{{ route($routeName) }}"
                            class="cz-sub-link {{ request()->routeIs($routeName) ? 'active' : '' }}"
                        >
                            {{ $label }}
                        </a>

                    @endforeach

                </div>

            </div>

            @endhasrole

        </nav>

    </div>

    <div class="cz-sidebar-footer">

        <form method="POST" action="{{ route('logout') }}">

            @csrf

            <button type="submit" class="cz-nav-link cz-logout">

                <svg viewBox="0 0 24 24">
                    <path d="M10 17l5-5-5-5M15 12H3"/>
                    <path d="M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"/>
                </svg>

                <span>Logout</span>

            </button>

        </form>

    </div>

</aside>
