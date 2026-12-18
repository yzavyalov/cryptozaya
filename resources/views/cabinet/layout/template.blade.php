@include('cabinet.layout.header')

<body class="cz-body">

@include('cabinet.layout.navbar')

<div class="cz-main">

    <header class="cz-topbar">

        <div class="d-flex align-items-center gap-3">

            {{-- Mobile menu button --}}

            <button
                class="btn btn-outline-primary d-lg-none"
                type="button"
                data-bs-toggle="offcanvas"
                data-bs-target="#cabinetSidebar"
                aria-controls="cabinetSidebar"
                aria-label="Open menu"
            >
                <svg
                    width="22"
                    height="22"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                >
                    <path d="M4 6h16M4 12h16M4 18h16"/>
                </svg>
            </button>

            {{-- Mobile logo --}}

            <a
                href="{{ route('cabinet') }}"
                class="d-lg-none"
            >
                <img
                    src="{{ asset('images/zaya_logo2.png') }}"
                    class="cz-mobile-logo"
                    alt="CryptoZaYa"
                >
            </a>

            {{-- Desktop page title --}}

            <span class="cz-page-title d-none d-lg-block">
                    @yield('page-title', 'Dashboard')
                </span>

        </div>

        {{-- Account menu --}}

        <div class="dropdown">

            <button
                class="cz-profile"
                type="button"
                data-bs-toggle="dropdown"
                aria-expanded="false"
                aria-label="Account menu"
                title="{{ auth()->user()->email }}"
            >

                    <span class="cz-profile-email">
                        {{ auth()->user()->email }}
                    </span>

                <svg
                    width="16"
                    height="16"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                >
                    <path d="m6 9 6 6 6-6"/>
                </svg>

            </button>

            <ul class="dropdown-menu dropdown-menu-end shadow-sm">

                <li>

                    <form
                        method="POST"
                        action="{{ route('logout') }}"
                    >

                        @csrf

                        <button
                            type="submit"
                            class="dropdown-item text-danger d-flex align-items-center gap-2"
                        >

                            <svg
                                width="18"
                                height="18"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="1.7"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            >
                                <path d="M10 17l5-5-5-5M15 12H3"/>
                                <path d="M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"/>
                            </svg>

                            <span>Logout</span>

                        </button>

                    </form>

                </li>

            </ul>

        </div>

    </header>

    {{-- Main content --}}

    <main class="cz-content">

        @yield('content')

    </main>

</div>

@include('cabinet.layout.footer')
