{{-- The 3D egg's first frame, on screen with the page until the canvas takes over ("Heavy visuals", docs/design.md).
     Placed by login.css. Draw both pictures again only if the egg, its lights or its place change (egg3d.js). --}}
<div id="eggstill" aria-hidden="true">
    <picture>
        <source media="(max-width: 820px)" srcset="{{ asset('img/egg-login-phone.webp') }}">
        <img src="{{ asset('img/egg-login.webp') }}" alt="" fetchpriority="high">
    </picture>
</div>
