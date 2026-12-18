@props([
    'name',
    'size' => 20,
])

<svg
    width="{{ $size }}"
    height="{{ $size }}"
    viewBox="0 0 24 24"
    fill="none"
    stroke="currentColor"
    stroke-width="1.7"
    stroke-linecap="round"
    stroke-linejoin="round"
    aria-hidden="true"
    {{ $attributes }}
>

    @switch($name)

        @case('send')
            <path d="M22 2L15 22L11 13L2 9L22 2Z"/>
            <path d="M22 2L11 13"/>
            @break

        @case('receive')
            <path d="M12 3V16M6 10L12 16L18 10"/>
            <path d="M4 16V21H20V16"/>
            @break

        @case('plus')
            <circle cx="12" cy="12" r="10"/>
            <path d="M12 7V17M7 12H17"/>
            @break

        @case('refresh')
            <path d="M20 7A9 9 0 0 0 4 8"/>
            <path d="M20 2V7H15"/>
            <path d="M4 17A9 9 0 0 0 20 16"/>
            <path d="M4 22V17H9"/>
            @break

        @case('search')
            <circle cx="10.5" cy="10.5" r="7"/>
            <path d="M16 16L21 21"/>
            @break

        @case('copy')
            <rect x="8" y="7" width="12" height="14" rx="2"/>
            <path d="M16 7V3H4V17H8"/>
            @break

        @case('check')
            <path d="M5 12L10 17L20 7"/>
            @break

        @case('tag')
            <path d="M3 3H12L21 12L12 21L3 12V3Z"/>
            <circle cx="8" cy="8" r="1.5"/>
            @break

        @case('qr')
            <rect x="3" y="3" width="7" height="7" rx="1"/>
            <rect x="14" y="3" width="7" height="7" rx="1"/>
            <rect x="3" y="14" width="7" height="7" rx="1"/>
            <path d="M14 14H17V17H21V21H17M14 18V21"/>
            @break

        @case('more')
            <circle cx="5" cy="12" r="1"/>
            <circle cx="12" cy="12" r="1"/>
            <circle cx="19" cy="12" r="1"/>
            @break

        @case('left')
            <path d="M15 5L8 12L15 19"/>
            @break

        @case('right')
            <path d="M9 5L16 12L9 19"/>
            @break

        @case('down')
            <path d="M5 9L12 16L19 9"/>
            @break

        @case('close')
            <path d="M5 5L19 19M19 5L5 19"/>
            @break

        @case('wallet')
            <rect x="3" y="5" width="18" height="15" rx="3"/>
            <path d="M3 8V5L16 2V5"/>
            <path d="M21 11H15V16H21"/>
            @break

        @case('layers')
            <path d="M12 3L22 8L12 13L2 8L12 3Z"/>
            <path d="M2 12L12 17L22 12"/>
            <path d="M2 16L12 21L22 16"/>
            @break

        @case('users')
            <circle cx="9" cy="7" r="4"/>
            <path d="M2 21V18A7 7 0 0 1 16 18V21"/>
            <path d="M17 3A4 4 0 0 1 17 11"/>
            <path d="M18 14A5 5 0 0 1 22 19V21"/>
            @break

        @case('menu')
            <path d="M3 6H21M3 12H21M3 18H21"/>
            @break

        @case('edit')
            <path d="M16 3L21 8L8 21H3V16L16 3Z"/>
            <path d="M13 6L18 11"/>
            @break

    @endswitch

</svg>
