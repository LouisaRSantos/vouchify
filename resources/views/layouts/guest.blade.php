<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Vouchify')</title>
    {{-- Arriving from sign-in: the orange flood slides away (prototype "enter"). app.js sets vf-enter before it
         navigates; a Google sign-in arrives with #in. --}}
    <script>
        if (sessionStorage.getItem('vf-enter') || location.hash === '#in') {
            sessionStorage.removeItem('vf-enter');
            document.documentElement.className = 'entering';
            if (location.hash === '#in') history.replaceState(null, '', location.pathname);
        }
    </script>
    {{-- Only the two fonts the first screen needs. Self-hosted, so no third-party request. --}}
    <link rel="preload" as="font" type="font/woff2" crossorigin href="{{ Vite::asset('node_modules/@fontsource-variable/anybody/files/anybody-latin-wdth-normal.woff2') }}">
    <link rel="preload" as="font" type="font/woff2" crossorigin href="{{ Vite::asset('node_modules/@fontsource-variable/plus-jakarta-sans/files/plus-jakarta-sans-latin-wght-normal.woff2') }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
@include('partials.egg-symbols')
@yield('content')
<div id="flood" aria-hidden="true"></div>
</body>
</html>
