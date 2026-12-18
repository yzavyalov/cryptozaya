<!doctype html>
<html lang="en">

<head>

    <meta charset="utf-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1"
    >

    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>@yield('title', 'CryptoZaYa')</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css"
        rel="stylesheet"
        integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB"
        crossorigin="anonymous"
    >

    <link
        rel="stylesheet"
        href="{{ asset('css/cabinet.css') }}"
    >

    <link
        rel="stylesheet"
        href="{{ asset('css/wallets.css') }}"
    >

    @livewireStyles

    @stack('styles')
    <link rel="stylesheet" href="{{ asset('css/cabinet-final.css') }}">

</head>
