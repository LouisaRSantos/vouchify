<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Vouchify')</title>
    @include('partials.icons')
    @include('partials.enter-script')
    {{-- Only the two fonts the first screen needs. Self-hosted, so no third-party request. --}}
    <link rel="preload" as="font" type="font/woff2" crossorigin href="{{ Vite::asset('node_modules/@fontsource-variable/anybody/files/anybody-latin-wdth-normal.woff2') }}">
    <link rel="preload" as="font" type="font/woff2" crossorigin href="{{ Vite::asset('node_modules/@fontsource-variable/plus-jakarta-sans/files/plus-jakarta-sans-latin-wght-normal.woff2') }}">
    @vite(['resources/css/app.css', 'resources/css/login.css', 'resources/js/app.js'])
    @yield('head')
</head>
<body>
@include('partials.splash')
@include('partials.egg-symbols')
@yield('content')
<div id="flood" aria-hidden="true"></div>
</body>
</html>
