<link rel="icon" href="/favicon.ico" sizes="48x48">
<link rel="icon" href="/logo/vouchify-logo.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<link rel="manifest" href="/manifest.webmanifest">
<meta name="theme-color" content="#ff9a00">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Vouchify">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
{{-- iPhone's still splash: it shows a picture only when the size is exactly the screen's, else plain white. A new iPhone size needs a new
     line here and its picture in public/splash (orange ground, the mark 160 wide in the middle). Width, height, pixel ratio. --}}
@foreach ([[320, 568, 2], [375, 667, 2], [414, 896, 2], [375, 812, 3], [390, 844, 3], [393, 852, 3], [402, 874, 3], [414, 736, 3], [414, 896, 3], [420, 912, 3], [428, 926, 3], [430, 932, 3], [440, 956, 3]] as [$w, $h, $r])
<link rel="apple-touch-startup-image" media="(device-width: {{ $w }}px) and (device-height: {{ $h }}px) and (-webkit-device-pixel-ratio: {{ $r }}) and (orientation: portrait)" href="/splash/{{ $w * $r }}x{{ $h * $r }}.png">
@endforeach
