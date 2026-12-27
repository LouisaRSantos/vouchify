{{-- The 3D egg's files start downloading with the page, not after its script has run. Low priority: the card comes first. --}}
<link rel="preload" as="script" fetchpriority="low" href="{{ asset('vendor/three-r128/three.min.js') }}">
<link rel="modulepreload" fetchpriority="low" href="{{ Vite::asset('resources/js/egg3d.js') }}">
<link rel="modulepreload" fetchpriority="low" href="{{ Vite::asset('resources/js/shell3d.js') }}">
