@props([
    'asset' => 'ETH',
    'size' => 40,
])

@php
    $asset = strtoupper($asset);
@endphp

<svg
    width="{{ $size }}"
    height="{{ $size }}"
    viewBox="0 0 48 48"
    xmlns="http://www.w3.org/2000/svg"
    aria-hidden="true"
    {{ $attributes->merge(['class' => 'cz-crypto-icon']) }}
>

    @switch($asset)

        @case('ETH')
        @case('ETHEREUM')

            <circle cx="24" cy="24" r="24" fill="#627EEA"/>

            <path
                d="M24 7L13 25L24 31L35 25L24 7Z"
                fill="#FFFFFF"
            />

            <path
                d="M24 7V31L35 25L24 7Z"
                fill="#BFCBFF"
            />

            <path
                d="M13 28L24 42L35 28L24 34L13 28Z"
                fill="#FFFFFF"
            />

            @break

        @case('TRX')
        @case('TRON')

            <circle cx="24" cy="24" r="24" fill="#EB3349"/>

            <path
                d="M10 10L32 14L39 21L21 39L10 10Z
                   M10 10L21 39L26 23L32 14
                   M10 10L26 23L39 21"
                fill="none"
                stroke="#FFFFFF"
                stroke-width="1.8"
                stroke-linejoin="round"
            />

            @break

        @case('USDT')

            <circle cx="24" cy="24" r="24" fill="#26A17B"/>

            <path
                d="M13 12H35V17H27V36H21V17H13Z"
                fill="#FFFFFF"
            />

            <ellipse
                cx="24"
                cy="22"
                rx="15"
                ry="4"
                fill="none"
                stroke="#FFFFFF"
                stroke-width="2"
            />

            @break

        @case('USDC')

            <circle cx="24" cy="24" r="24" fill="#2775CA"/>

            <path
                d="M16 9A17 17 0 0 0 16 39
                   M32 9A17 17 0 0 1 32 39"
                fill="none"
                stroke="#FFFFFF"
                stroke-width="2.5"
                stroke-linecap="round"
            />

            <path
                d="M24 12V16M24 32V36
                   M30 19C30 13 17 13 17 20
                   C17 26 31 22 31 29
                   C31 35 17 35 17 29"
                fill="none"
                stroke="#FFFFFF"
                stroke-width="2.5"
                stroke-linecap="round"
            />

            @break

        @default

            <circle cx="24" cy="24" r="24" fill="#006BFF"/>

            <text
                x="24"
                y="29"
                text-anchor="middle"
                fill="#FFFFFF"
                font-size="12"
            >
                {{ $asset }}
            </text>

    @endswitch

</svg>
