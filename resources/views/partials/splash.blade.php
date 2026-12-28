{{-- The splash of the installed app on a phone, once per launch: "Crack open + name" (docs/design.md, Splash). It starts from the still picture the
     phone shows (the manifest's icon on Android, public/splash on iPhone), so nothing jumps. Its styles and drawings are here, not in a file, because
     it must be in the first paint. Only transform and opacity move. No data. First in <body>. --}}
@php
    $crack = '-418.5 45 -409 54 -399.5 45 -390 54 -380.5 45 -371 54 -361.5 45 -352 54 -342.5 45 -333 54 -323.5 45 -314 54 -304.5 45 -295 54 -285.5 45 -276 54 -266.5 45 -257 54 -247.5 45 -238 54 -228.5 45 -219 54 -209.5 45 -200 54 -190.5 45 -181 54 -171.5 45 -162 54 -152.5 45 -143 54 -133.5 45 -124 54 -114.5 45 -105 54 -95.5 45 -86 54 -76.5 45 -67 54 -57.5 45 -48 54 -38.5 45 -29 54 -19.5 45 -10 54 -0.5 45 9 54 18 50 27 45 36 54 46 45 56 54 65 46 73 53 82 48 91.5 54 101 45 110.5 54 120 45 129.5 54 139 45 148.5 54 158 45 167.5 54 177 45 186.5 54 196 45 205.5 54 215 45 224.5 54 234 45 243.5 54 253 45 262.5 54 272 45 281.5 54 291 45 300.5 54 310 45 319.5 54 329 45 338.5 54 348 45 357.5 54 367 45 376.5 54 386 45 395.5 54 405 45 414.5 54 424 45 433.5 54 443 45 452.5 54 462 45 471.5 54 481 45 490.5 54 500 45 509.5 54 519 45';
@endphp
<script>
    // window.splashDone: heavy work waits for it (flood.js, app.js). Not set when there is no splash.
    try {
        const root = document.documentElement;
        const app = navigator.standalone || matchMedia('(display-mode: standalone)').matches;
        const first = !sessionStorage.getItem('vf-splash');
        if (app && matchMedia('(pointer: coarse)').matches) sessionStorage.setItem('vf-splash', 1);
        if (app && first && matchMedia('(pointer: coarse)').matches && !root.classList.contains('entering')) {
            root.classList.add('splash');
            // the phone centres its picture on the whole screen; the page starts under the status bar (and above Android's buttons, 48 high)
            const bars = screen.height - innerHeight;
            const top = 'standalone' in navigator || bars < 60 ? bars : bars - 48;
            if (bars > 0 && bars < 140) root.style.setProperty('--sp-y', bars / 2 - top + 'px');
            // Android 11 and older draws the icon smaller and higher. The version comes late, so it is kept for the next launch.
            if (localStorage.getItem('vf-old-android')) root.classList.add('splash-old');
            navigator.userAgentData?.getHighEntropyValues(['platformVersion']).then((v) => {
                if (v.platform === 'Android' && parseInt(v.platformVersion) < 12) localStorage.setItem('vf-old-android', 1);
                else localStorage.removeItem('vf-old-android');
            }).catch(() => {});
        }
    } catch {}
</script>
<style>
    #splash { display: none; }
    .splash #splash { position: fixed; inset: 0; z-index: 99; display: block; overflow: hidden; contain: strict; }
    #splash div, #splash svg { position: absolute; }
    #splash .half, #splash .fit { inset: 0; }
    #splash .fit { top: var(--sp-y, 0px); bottom: calc(-1 * var(--sp-y, 0px)); }
    #splash svg { left: 50%; top: 50%; width: 160px; height: 160px; margin: -80px; }
    #splash .wide { width: 1440px; height: 1920px; margin: -960px -720px; }
    #splash .crack { top: calc(50% - 24px); width: 50%; height: 48px; overflow: hidden; }
    #splash .crack div { inset: 0; overflow: hidden; }
    #splash .crack .wide { top: -936px; margin: 0; left: auto; }
    #splash .l { left: 0; } #splash .r { left: 50%; }
    #splash .l .wide { right: -720px; } #splash .crack.r .wide { left: -720px; }
    #splash .name { left: 0; right: 0; top: calc(50% + 86px); height: 50px; overflow: hidden; }
    #splash .name svg { top: 9px; width: 239.4px; height: 37.4px; margin: 0 -119.7px; }

    .splash-old #splash .fit { animation: sp-old 0.16s ease-out both; }
    #splash .t1 { animation: sp-duck 0.56s 0.06s both; }
    #splash .t2 { animation: sp-duck 0.56s 0.1s both; }
    #splash .name svg { animation: sp-name 0.36s 0.3s cubic-bezier(0.2, 0.8, 0.2, 1) both; }
    #splash .l, #splash .r div { animation: sp-right 0.26s 0.68s cubic-bezier(0.4, 0, 0.6, 1) both; }
    #splash .r, #splash .l div { animation: sp-left 0.26s 0.68s cubic-bezier(0.4, 0, 0.6, 1) both; }
    #splash .up { animation: sp-up 0.46s 0.94s cubic-bezier(0.6, 0, 0.25, 1) both; }
    #splash .down { animation: sp-down 0.46s 0.94s cubic-bezier(0.6, 0, 0.25, 1) both; }
    @keyframes sp-old { from { transform: translateY(-16px) scale(0.8333); } }
    @keyframes sp-duck {
        0% { transform: none; animation-timing-function: cubic-bezier(0.5, 0, 0.8, 0.5); }
        38% { transform: translateY(82px); animation-timing-function: cubic-bezier(0.2, 0.8, 0.3, 1); }
        76% { transform: translateY(-13px); animation-timing-function: ease-in-out; }
        100% { transform: none; }
    }
    @keyframes sp-name { from { transform: translateY(-50px); } }
    @keyframes sp-right { from { transform: translateX(100%); } }
    @keyframes sp-left { from { transform: translateX(-100%); } }
    @keyframes sp-up { to { transform: translateY(-68%); } }
    @keyframes sp-down { to { transform: translateY(62%); } }
    @keyframes sp-fade { to { opacity: 0; } }
    @media (prefers-reduced-motion: reduce) {
        .splash #splash { animation: sp-fade 0.18s linear both !important; }
        #splash .name, #splash .crack { display: none; }
    }
</style>
<div id="splash" aria-hidden="true">
    <div class="half up"><div class="fit">
        <svg class="wide" viewBox="-400 -550 900 1200"><path d="M{{ $crack }} 500 -550 -400 -550Z" transform="translate(0 4)" fill="#ff9a00"/><path d="M-400-550H500V40H-400Z" fill="#ff9a00"/></svg>
        <svg viewBox="0 0 100 100"><path d="M20 50C26 41 38 38 50 38S74 41 80 50L76 60H24Z" fill="#c96f00"/></svg>
        <svg class="t1" viewBox="0 0 100 100"><path d="M13 33 21.5 28A5.2 5.2 0 0 0 30.5 22.5L38 18C52 24 60 38 62 60L38 62C35 48 27 38 13 33Z" fill="#f4596c"/><path d="M13 33 21.5 28A5.2 5.2 0 0 0 30.5 22.5L38 18C40.7 19.2 43.2 20.7 45.4 22.5 37 25.5 29 31 23.5 37.7 20.3 35.8 16.8 34.3 13 33Z" fill="#ff8391"/></svg>
        <svg class="t2" viewBox="0 0 100 100"><path d="M44 12 53.5 9A5.2 5.2 0 0 0 63.5 6L72 3.5C82 15 84 36 80 62H56C59 42 55 25 44 12Z" fill="#fff"/><path d="M44 12 53.5 9A5.2 5.2 0 0 0 63.5 6L72 3.5C74.6 6.5 76.7 10 78.3 14 68 13.5 58 16.2 50.3 21.2 48.5 18 46.4 14.9 44 12Z" fill="#ffd9dd"/><g fill="none" stroke="#f4596c" stroke-width="3.3" stroke-linecap="round"><circle cx="62.5" cy="27.5" r="3.7"/><circle cx="74" cy="38.5" r="3.7"/><path d="M72 24.5 65 42"/></g></svg>
    </div></div>
    <div class="half down"><div class="fit">
        <svg class="wide" viewBox="-400 -550 900 1200"><path d="M{{ $crack }} 500 650 -400 650Z" fill="#ff9a00"/></svg>
        @foreach (['l', 'r'] as $side)
            <div class="crack {{ $side }}"><div><svg class="wide" viewBox="-400 -550 900 1200"><path d="M{{ $crack }}" fill="none" stroke="#fff0d9" stroke-width="2.6" stroke-linejoin="round"/></svg></div></div>
        @endforeach
        <svg viewBox="0 0 100 100"><path d="M18 50 27 45 36 54 46 45 56 54 65 46 73 53 82 48C83 74 69 96 50 96S17 74 18 50Z" fill="#fff0d9"/><path d="M73 53 82 48C83 74 69 96 50 96 39 96 30.5 89 25 79 52 84 71 72 73 53Z" fill="#ffd79b"/><path d="M18 50 27 45 36 54 46 45 56 54 65 46 73 53 82 48 81.9 51.2 73 56.2 65 49.2 56 57.2 46 48.2 36 57.2 27 48.2 18.1 53.2Z" fill="#fff"/></svg>
        <div class="name"><svg viewBox="0 0 704 110"><path fill="#2b1a0d" d="M35.1 80H68.8L100.1 12.5H72.6L52.1 61.3H52L31.2 12.5H3.7ZM148.8 80.4Q168.5 80.4 181.7 72.8Q195 65.1 195 50.1Q195 35.1 181.7 27.8Q168.5 20.5 148.8 20.5Q129.2 20.5 115.9 27.8Q102.6 35.1 102.6 50.1Q102.6 65.1 115.9 72.8Q129.2 80.4 148.8 80.4ZM148.8 63.3Q140.6 63.3 135.1 60.3Q129.5 57.3 129.5 50.3Q129.5 43.4 135.1 40.5Q140.6 37.6 148.8 37.6Q157.1 37.6 162.6 40.5Q168.1 43.4 168.1 50.3Q168.1 57.3 162.6 60.3Q157.1 63.3 148.8 63.3ZM269.4 80H290.2V21.3H263.4V70.1ZM232.1 21.3H205.2V50.4Q205.2 65.9 213.1 73.2Q221 80.5 235.6 80.5Q256.2 80.5 266.4 69.7Q276.7 58.8 276.7 52.3L263.6 45.7Q263.6 53.3 257.8 58.1Q252 63 244.7 63Q238.2 63 235.2 59.8Q232.1 56.6 232.1 48.4ZM346.7 80.7Q362.1 80.7 373.2 76.7Q384.2 72.8 386.5 69.6L364.5 56.3Q363.6 58.5 358.6 60.9Q353.7 63.2 346.7 63.2Q339.9 63.2 334.5 60.3Q329.1 57.5 329.1 50.7Q329.1 44.1 334.5 41.2Q339.9 38.3 346.7 38.3Q353.8 38.3 358.7 40.6Q363.6 43 364.5 45.4L386.5 32.6Q384.2 29.4 373.2 25.1Q362.1 20.7 346.7 20.7Q326.7 20.7 314.1 28.1Q301.5 35.6 301.5 50.7Q301.5 66.1 314.1 73.4Q326.7 80.7 346.7 80.7ZM397.7 80H424.6V1.5H397.7ZM455.3 80H482.2V50.8Q482.2 35.3 474.1 28Q466 20.7 451.4 20.7Q432.9 20.7 421.9 31.6Q410.9 42.4 410.9 49L423.9 56.4Q423.9 48.8 429.5 43.6Q435 38.3 442.3 38.3Q448.8 38.3 452.1 41.5Q455.3 44.7 455.3 52.7ZM499.3 80H526.2V21.3H499.3ZM499.3 1.5V17H526.2V1.5ZM555.3 80H582.1V38.8H604.8V21.3H582.1V21.1Q582.1 18.4 586 17.7Q589.8 17.1 602.6 17.1H604.7V0.6H603.8Q579.5 0.6 567.4 4.8Q555.3 8.9 555.3 21V21.3H537.3V38.8H555.3ZM636.8 80H675.4L700.2 21.3H672L656.2 64.8H656L640.2 21.3H612.1ZM620 103.8Q643 103.8 655.9 99.2Q668.9 94.6 675.4 80L650.2 79.9Q647.9 85 641.6 85.9Q635.2 86.9 620 86.9Z"/></svg></div>
    </div></div>
</div>
<script>
    (() => {
        const el = document.getElementById('splash');
        if (!document.documentElement.classList.contains('splash')) return el.remove();
        // 3 s at most, whatever happens to the animations: the page must never stay covered
        window.splashDone = Promise.race([
            Promise.allSettled(el.getAnimations({ subtree: true }).map((a) => a.finished)),
            new Promise((r) => setTimeout(r, 3000)),
        ]).then(() => {
            el.remove();
            document.documentElement.classList.remove('splash', 'splash-old');
        });
    })();
</script>
